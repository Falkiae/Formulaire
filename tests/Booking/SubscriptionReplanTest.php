<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

use Keepnew\Booking\BookingEditService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Abonnements : rythmes libres (toutes les 3 semaines…) et tous les passages à
 * venir modifiés d'un coup (le lundi devient le dimanche).
 */
final class SubscriptionReplanTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private SubscriptionService $subs;

    private function connect(): void
    {
        $this->db = $this->sandbox();
        $catalog = new CatalogRepository($this->db);
        $this->subs = new SubscriptionService($this->db, $catalog, new BookingEditService($this->db, $catalog));
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** 12 nettoyages, 2 voitures par passage, toutes les 2 semaines le lundi à 8 h 30 avec Karim. */
    private function create(array $over = []): int
    {
        $c = $this->db->insert('customers', ['type' => 'b2b', 'company_name' => 'Garage Test', 'email' => 'abo-' . bin2hex(random_bytes(5)) . '@example.test']);
        $a = $this->db->insert('addresses', ['customer_id' => $c, 'street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé', 'country' => 'BE']);
        $v = $this->subs->validate($over + [
            'kind' => 'new', 'customer_id' => $c, 'address_id' => $a, 'service_id' => $this->seats, 'total_cleanings' => 12, 'price' => '700',
            'start_date' => '2031-01-01', 'rhythm' => 'biweekly', 'cars_per_passage' => 2, 'arrival_from' => '08:30', 'arrival_to' => '09:30',
            'first_date' => '2031-01-13', 'technician_id' => $this->tech['karim'],
        ]);

        return $this->subs->create($v, $this->subs->planNew($v), null);
    }

    /** @return list<string> « Y-m-d H:i · voitures » des passages non annulés, dans l'ordre */
    private function lines(int $id): array
    {
        $out = [];
        foreach ($this->subs->passages($id) as $p) {
            if ($p['status'] !== 'cancelled' && $p['start'] !== null) {
                $out[] = Clock::format($p['start'], 'Y-m-d H:i') . ' · ' . $p['cars'];
            }
        }
        sort($out);

        return $out;
    }

    /** @return array<string, mixed> */
    private function change(array $over = []): array
    {
        return $over + [
            'rhythm' => 'biweekly', 'first_date' => '2031-01-13', 'arrival_from' => '08:30', 'arrival_to' => '09:30',
            'technician_id' => $this->tech['karim'], 'cars_per_passage' => 2, 'address_id' => 0,
        ];
    }

    /** @return array{count:int, adapted:int, touched:list<int>, cancelled:int} */
    private function replan(int $id, array $in, string $rows = ''): array
    {
        $sub = $this->subs->find($id);
        $v = $this->subs->validateReplan($sub, $in + ['address_id' => (int) $sub['address_id']]);

        return $this->subs->replan($id, $v, $this->subs->planReplan($sub, $v, $rows)['rows'], null);
    }

    public function testFreeRhythms(): void
    {
        self::assertSame(['2027-01-11', '2027-02-01', '2027-02-22'], SubscriptionService::dates('w3', '2027-01-11', 3));
        self::assertSame(['2027-01-11', '2027-03-08'], SubscriptionService::dates('m2', '2027-01-11', 2));
        self::assertSame(['2027-01-31', '2027-04-30'], SubscriptionService::dates('m3_day', '2027-01-31', 2));
        self::assertSame('Toutes les 3 semaines, le lundi', SubscriptionService::rhythmLabel('w3', '2027-01-11'));
        self::assertSame('Chaque mois, le 2ᵉ lundi', SubscriptionService::rhythmLabel('monthly_nth', '2027-01-11'));
        foreach (['', 'w0', 'x3', 'daily', 'w3_day'] as $bad) {
            self::assertFalse(SubscriptionService::isRhythm($bad), $bad);
        }
    }

    public function testEveryThreeWeeksIsCreatedAndRemembered(): void
    {
        $this->connect();
        $id = $this->create(['rhythm' => 'w3']);
        self::assertSame(
            ['2031-01-13', '2031-02-03', '2031-02-24', '2031-03-17', '2031-04-07', '2031-04-28'],
            array_map(static fn (string $l): string => substr($l, 0, 10), $this->lines($id)),
        );
        self::assertSame('w3', $this->subs->find($id)['rhythm']);
    }

    /** « J'ai mis lundi et j'aimerais que ce soit dimanche » : mêmes passages, même solde, même technicien. */
    public function testMondayBecomesSunday(): void
    {
        $this->connect();
        $id = $this->create();
        $before = array_column($this->subs->passages($id), 'booking_id');
        sort($before);

        $sub = $this->subs->find($id);
        $v = $this->subs->validateReplan($sub, $this->change(['first_date' => '2031-01-19', 'address_id' => (int) $sub['address_id']]));
        $plan = $this->subs->planReplan($sub, $v);
        self::assertSame(['2031-01-13', '2031-01-27'], array_slice($plan['was'], 0, 2));
        // Personne ne travaille le dimanche : la date reste, avec Karim, et l'écran le dit.
        foreach ($plan['rows'] as $row) {
            self::assertSame('off', $row['state']);
            self::assertSame($this->tech['karim'], $row['tech_id']);
        }

        $r = $this->subs->replan($id, $v, $plan['rows'], null);
        self::assertSame(['count' => 6, 'adapted' => 0, 'cancelled' => 0], array_diff_key($r, ['touched' => 1]));
        self::assertSame(
            ['2031-01-19 08:30 · 2', '2031-02-02 08:30 · 2', '2031-02-16 08:30 · 2', '2031-03-02 08:30 · 2', '2031-03-16 08:30 · 2', '2031-03-30 08:30 · 2'],
            $this->lines($id),
        );
        $after = array_column($this->subs->passages($id), 'booking_id');
        sort($after);
        self::assertSame($before, $after);
        $s = $this->subs->summary($id);
        self::assertSame([12, 12, 0], [$s['balance'], $s['planned_cars'], $s['to_plan']]);
        self::assertSame('Toutes les 2 semaines, le dimanche', SubscriptionService::rhythmLabel($s['sub']['rhythm'], SubscriptionService::anchorOf($s['sub'])));
    }

    public function testPassagesBeforeTheChosenDateDoNotMove(): void
    {
        $this->connect();
        $id = $this->create();
        // Le passage de la même semaine (lundi 10) suit ; ceux d'avant restent.
        $r = $this->replan($id, $this->change(['first_date' => '2031-02-13', 'arrival_from' => '10:00', 'arrival_to' => '11:00']));
        self::assertSame(4, $r['count']);
        self::assertSame(
            ['2031-01-13 08:30 · 2', '2031-01-27 08:30 · 2', '2031-02-13 10:00 · 2', '2031-02-27 10:00 · 2', '2031-03-13 10:00 · 2', '2031-03-27 10:00 · 2'],
            $this->lines($id),
        );
    }

    /** 3 voitures au lieu de 2 : 4 passages suffisent, le solde ne bouge pas. */
    public function testMoreCarsPerPassageMakesFewerPassages(): void
    {
        $this->connect();
        $id = $this->create();
        $r = $this->replan($id, $this->change(['cars_per_passage' => 3]));
        self::assertSame([4, 2], [$r['count'], $r['cancelled']]);
        $s = $this->subs->summary($id);
        self::assertSame([12, 12, 0], [$s['balance'], $s['planned_cars'], $s['to_plan']]);
        self::assertSame(['3', '3', '3', '3'], array_map(static fn (string $l): string => substr($l, -1), $this->lines($id)));
    }

    /** Une date retirée de la liste : ses nettoyages redeviennent « à planifier ». */
    public function testRemovedDateGoesBackToPlan(): void
    {
        $this->connect();
        $id = $this->create();
        $rows = [];
        foreach (['2031-01-15', '2031-01-29', '2031-02-12', '2031-02-26', '2031-03-12'] as $d) {
            $rows[] = ['date' => $d, 'series_date' => $d, 'fixed' => false, 'tech' => 0, 'cars' => 2];
        }
        $r = $this->replan($id, $this->change(['first_date' => '2031-01-15']), (string) json_encode($rows));
        self::assertSame([5, 1], [$r['count'], $r['cancelled']]);
        $s = $this->subs->summary($id);
        self::assertSame([12, 10, 2], [$s['balance'], $s['planned_cars'], $s['to_plan']]);
    }

    public function testRefusals(): void
    {
        $this->connect();
        $id = $this->create();
        foreach (['rhythm' => 'daily', 'first_date' => '2020-01-06', 'cars_per_passage' => 0] as $field => $bad) {
            try {
                $this->replan($id, $this->change([$field => $bad]));
                self::fail($field);
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors());
            }
        }
    }
}
