<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

use Keepnew\Booking\BookingEditService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Subscription\SubscriptionService;
use PHPUnit\Framework\TestCase;

/**
 * Abonnements auto prépayés : 1 voiture = 1 nettoyage, décompte à la fin du
 * passage, voitures en trop facturées au prix normal.
 *
 * Catalogue du seed : service 1 « Nettoyage intérieur véhicule », à domicile
 * 69 € HTVA et 90 min par voiture.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class SubscriptionTest extends TestCase
{
    private Database $db;
    private SubscriptionService $subs;
    private BookingEditService $edits;

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->db = new Database($pdo);
        $catalog = new CatalogRepository($this->db);
        $this->edits = new BookingEditService($this->db, $catalog);
        $this->subs = new SubscriptionService($this->db, $catalog, $this->edits);
    }

    /** @return array{0:int, 1:int} client, adresse */
    private function customer(): array
    {
        $tag = bin2hex(random_bytes(4));
        $now = gmdate('Y-m-d H:i:s');
        $c = $this->db->insert('customers', [
            'type' => 'b2c', 'first_name' => 'Marc', 'last_name' => 'Abo' . $tag,
            'email' => 'abo-' . $tag . '@example.test', 'created_at' => $now, 'updated_at' => $now,
        ]);
        $a = $this->db->insert('addresses', [
            'customer_id' => $c, 'street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4000', 'city' => 'Liège', 'country' => 'BE',
        ]);

        return [$c, $a];
    }

    /** @param array<string, mixed> $over */
    private function create(array $over = [], int $passages = 3): int
    {
        [$c, $a] = $this->customer();
        $v = $this->subs->validate($over + [
            'kind' => 'new', 'customer_id' => $c, 'address_id' => $a, 'service_id' => 1,
            'total_cleanings' => 6, 'price' => '350', 'start_date' => '2027-03-01',
            'utilities' => 'yes', 'rhythm' => 'monthly_nth', 'cars_per_passage' => 2, 'arrival_from' => '08:30', 'arrival_to' => '09:30',
            'first_date' => '2027-03-10', 'technician_id' => 1,
        ]);
        $dates = SubscriptionService::dates($v['rhythm'], $v['first_date'], $passages, $v['limit_date']);
        $plan = $this->subs->plan($dates, $v['arrival_from'], $v['unit_duration'] * $v['cars_per_passage'], $v['technician_id']);

        return $this->subs->create($v, $plan, null);
    }

    public function testDatesFollowTheRhythm(): void
    {
        // 10 mars 2027 = 2ᵉ mercredi.
        self::assertSame(['2027-03-10', '2027-04-14', '2027-05-12'], SubscriptionService::dates('monthly_nth', '2027-03-10', 3));
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31'], SubscriptionService::dates('monthly_day', '2027-01-31', 3));
        self::assertSame(['2027-03-10', '2027-03-24'], SubscriptionService::dates('biweekly', '2027-03-10', 2));
        // La date limite (facultative) coupe la série.
        self::assertSame(['2027-03-10', '2027-03-17'], SubscriptionService::dates('weekly', '2027-03-10', 10, '2027-03-20'));
    }

    public function testCreationMakesPassagesAndAnInvoiceDraft(): void
    {
        $id = $this->create();
        $s = $this->subs->summary($id);

        self::assertSame(6, $s['balance']);
        self::assertSame(6, $s['planned_cars']);
        self::assertSame(0, $s['to_plan']);
        self::assertCount(3, $s['passages']);
        foreach ($s['passages'] as $p) {
            self::assertSame(2, $p['cars']);
            self::assertSame(0, $p['extra_cents']);
            self::assertSame('scheduled', $p['status']);
        }
        // Facture de l'abonnement en brouillon, au prix TVAC saisi.
        self::assertNotNull($s['invoice']);
        self::assertSame('draft', $s['invoice']['status']);
        self::assertSame(35000, (int) $s['invoice']['total_cents']);
    }

    public function testRepriseHasNoInvoiceAndStartsFromTheRemainingBalance(): void
    {
        $id = $this->create(['kind' => 'reprise', 'total_cleanings' => 24, 'used_before' => 20, 'price' => ''], 2);
        $s = $this->subs->summary($id);

        self::assertSame(4, $s['balance']);
        self::assertSame(20, $s['used']);
        self::assertNull($s['invoice']);
        self::assertCount(2, $s['passages']);
    }

    public function testPassageInfoForTheFinishScreen(): void
    {
        $id = $this->create([], 3);
        $passages = $this->subs->summary($id)['passages'];
        $info = $this->subs->passageInfo($passages[0]['booking_id']);
        self::assertNotNull($info);
        self::assertSame($id, (int) $info['id']);
        self::assertSame(6, (int) $info['balance']);
        self::assertSame(2, (int) $info['planned']);
        self::assertSame(0, (int) $info['debited']);

        $this->subs->recordPassage($passages[0]['booking_id'], 2, null);
        self::assertSame(2, (int) $this->subs->passageInfo($passages[0]['booking_id'])['debited']);
        self::assertSame(4, (int) $this->subs->passageInfo($passages[1]['booking_id'])['balance']);
    }

    public function testPassageIsDeductedOnlyWhenDoneAndExtraCarsAreBilled(): void
    {
        $id = $this->create([], 3);
        $passages = $this->subs->summary($id)['passages'];

        // Passage 1 : 2 voitures, dans le solde → rien à payer, pas de facture.
        $r = $this->subs->recordPassage($passages[0]['booking_id'], 2, null);
        self::assertSame(['included' => 2, 'extra' => 0, 'balance_before' => 6, 'balance_after' => 4], array_slice($r, 0, 4, true));
        self::assertSame(InvoiceService::NOT_NEEDED, (new InvoiceService($this->db))->draftFromBooking($passages[0]['booking_id'])['status']);
        // Double clic : pas de second décompte.
        self::assertSame(4, $this->subs->recordPassage($passages[0]['booking_id'], 2, null)['balance_after']);

        // Une correction retire 3 nettoyages : il en reste 1.
        self::assertNull($this->subs->adjust($id, -3, 'Test', null));
        // Passage 2 : 3 voitures pour 1 restant → 2 hors abonnement, au prix normal.
        $r = $this->subs->recordPassage($passages[1]['booking_id'], 3, null);
        self::assertSame(1, $r['included']);
        self::assertSame(2, $r['extra']);
        self::assertSame(0, $r['balance_after']);
        self::assertSame(16698, $r['extra_cents']); // 2 × 69 € HTVA = 166,98 € TVAC
        $draft = (new InvoiceService($this->db))->draftFromBooking($passages[1]['booking_id']);
        self::assertSame('draft', $draft['status']);
    }

    public function testLowThenFinished(): void
    {
        $id = $this->create(['total_cleanings' => 4], 2);
        $passages = $this->subs->summary($id)['passages'];
        $complete = function (int $bookingId): void {
            $this->db->run("UPDATE jobs SET status = 'completed' WHERE booking_id = :b", ['b' => $bookingId]);
            $this->db->run("UPDATE bookings SET status = 'completed' WHERE id = :b", ['b' => $bookingId]);
        };

        $this->subs->recordPassage($passages[0]['booking_id'], 2, null);
        $complete($passages[0]['booking_id']);
        self::assertSame(['low' => true, 'finished' => false], $this->subs->afterPassage($id));
        // « Plus que N » une seule fois.
        self::assertFalse($this->subs->afterPassage($id)['low']);

        $this->subs->recordPassage($passages[1]['booking_id'], 2, null);
        $complete($passages[1]['booking_id']);
        self::assertSame(['low' => false, 'finished' => true], $this->subs->afterPassage($id));
        self::assertSame('finished', $this->subs->find($id)['status']);
    }

    public function testClientCannotPlanMoreCarsThanTheBalance(): void
    {
        $id = $this->create([], 2); // 6 nettoyages, 2 passages de 2 → 2 à planifier
        self::assertSame(2, $this->subs->summary($id)['to_plan']);
        $passage = $this->subs->summary($id)['passages'][0];

        self::assertNotNull($this->subs->setPassageCars($passage['booking_id'], 5, true));
        self::assertNull($this->subs->setPassageCars($passage['booking_id'], 4, true));
        self::assertSame(0, $this->subs->summary($id)['to_plan']);

        self::assertNull($this->subs->setPassageCars($passage['booking_id'], 2, true));
        $token = $this->subs->planByClient($id, 2);
        self::assertSame(48, strlen($token));
        $s = $this->subs->summary($id);
        self::assertSame(0, $s['to_plan']);
        self::assertSame('unscheduled', $s['passages'][2]['status']);
    }

    public function testStopCancelsUpcomingPassages(): void
    {
        $id = $this->create([], 3);
        self::assertCount(3, $this->subs->stop($id, null));
        self::assertSame('cancelled', $this->subs->find($id)['status']);
        self::assertSame(0, $this->subs->summary($id)['planned_cars']);
    }
}
