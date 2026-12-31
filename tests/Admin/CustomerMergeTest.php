<?php

declare(strict_types=1);

namespace Keepnew\Tests\Admin;

use Keepnew\Core\Database;
use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Customer\CustomerDirectory;
use Keepnew\Request\RequestService;
use PHPUnit\Framework\TestCase;

/**
 * Doublons clients et fusion (irréversible : tout doit passer sur la fiche
 * gardée, rien ne doit se perdre).
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class CustomerMergeTest extends TestCase
{
    private Database $db;
    private CustomerDirectory $dir;
    private string $tag;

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
        $this->dir = new CustomerDirectory($this->db);
        $this->tag = bin2hex(random_bytes(4));
    }

    private function customer(array $data): int
    {
        return $this->db->insert('customers', $data + [
            'type' => 'b2c',
            'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    public function testPhoneKeyIgnoresFormatAndCountryCode(): void
    {
        self::assertSame(CustomerDirectory::phoneKey('0470 12 34 56'), CustomerDirectory::phoneKey('+32 470/12.34.56'));
        self::assertNull(CustomerDirectory::phoneKey('12 34'));
    }

    public function testDuplicatesGroupByEmailOrPhone(): void
    {
        $phone = '04' . random_int(60, 99) . ' ' . random_int(100000, 999999);
        $a = $this->customer(['first_name' => 'Ana', 'last_name' => 'T', 'email' => "ana.{$this->tag}@exemple.be", 'phone' => $phone]);
        $b = $this->customer(['first_name' => 'Ana', 'last_name' => 'T', 'email' => strtoupper("ana.{$this->tag}@exemple.be"), 'phone' => '']);
        $c = $this->customer(['first_name' => 'A.', 'last_name' => 'T', 'email' => "autre.{$this->tag}@exemple.be", 'phone' => '+32 ' . substr($phone, 1)]);

        $group = null;
        foreach ($this->dir->duplicates() as $g) {
            if (in_array($a, array_map('intval', array_column($g['customers'], 'id')), true)) {
                $group = $g;
            }
        }
        self::assertNotNull($group);
        $ids = array_map('intval', array_column($group['customers'], 'id'));
        sort($ids);
        self::assertSame([$a, $b, $c], $ids, 'e-mail (sans casse) et téléphone (sans format) relient les trois fiches');
        self::assertSame('même e-mail et même téléphone', $group['reason']);
    }

    public function testMergeMovesEverythingAndFillsBlanks(): void
    {
        $keep = $this->customer(['first_name' => 'Léa', 'last_name' => '', 'email' => "lea.{$this->tag}@exemple.be", 'phone' => '']);
        $dup = $this->customer([
            'first_name' => 'Léa', 'last_name' => 'Bastin', 'email' => "lea2.{$this->tag}@exemple.be",
            'phone' => '0471 00 11 22', 'unsubscribed_at' => '2026-01-01 10:00:00',
        ]);
        $this->db->insert('addresses', ['customer_id' => $dup, 'street' => 'Rue Haute', 'number' => '1', 'postal_code' => '4000', 'city' => 'Liège', 'country' => 'BE', 'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->insert('customer_notes', ['customer_id' => $dup, 'body' => 'Chien à la maison.', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $booking = $this->db->insert('bookings', [
            'reference' => 'KN-T-' . strtoupper($this->tag), 'customer_id' => $dup, 'status' => 'completed', 'payment_status' => 'paid',
            'subtotal_cents' => 10000, 'vat_cents' => 2100, 'total_cents' => 12100, 'manage_token' => bin2hex(random_bytes(16)),
            'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s'),
        ]);

        self::assertSame(1, $this->dir->merge($keep, [$keep, $dup], null));

        self::assertNull($this->db->selectOne('SELECT id FROM customers WHERE id = :id', ['id' => $dup]));
        self::assertSame($keep, (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :id', ['id' => $booking]));
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM addresses WHERE customer_id = :c', ['c' => $keep]));
        $notes = array_column($this->db->select('SELECT body FROM customer_notes WHERE customer_id = :c', ['c' => $keep]), 'body');
        self::assertContains('Chien à la maison.', $notes);
        self::assertTrue((bool) array_filter($notes, static fn (string $n): bool => str_starts_with($n, 'Fiche fusionnée')));

        $kept = $this->db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => $keep]);
        self::assertSame("lea.{$this->tag}@exemple.be", $kept['email'], 'l\'e-mail de la fiche gardée ne change pas');
        self::assertSame('Bastin', $kept['last_name'], 'les champs vides sont complétés');
        self::assertSame('0471 00 11 22', $kept['phone']);
        self::assertNotNull($kept['unsubscribed_at'], 'un désabonnement n\'est jamais perdu');
        self::assertSame(12100, $this->dir->profile($keep)['spent_cents']);
    }

    /**
     * Les groupes où figure cette fiche : [ids triés, …].
     *
     * @return list<list<int>>
     */
    private function groupsWith(int $id, bool $kept = false): array
    {
        $out = [];
        foreach ($this->dir->duplicates($kept) as $g) {
            $ids = array_map('intval', array_column($g['customers'], 'id'));
            sort($ids);
            if (in_array($id, $ids, true)) {
                $out[] = $ids;
            }
        }

        return $out;
    }

    public function testCardsKeptApartAreNoLongerFlagged(): void
    {
        $phone = '04' . random_int(60, 99) . ' ' . random_int(100000, 999999);
        $a = $this->customer(['first_name' => 'Ana', 'email' => "ana.{$this->tag}@exemple.be", 'phone' => $phone]);
        $b = $this->customer(['first_name' => 'Marc', 'email' => "marc.{$this->tag}@exemple.be", 'phone' => $phone]);
        self::assertSame([[$a, $b]], $this->groupsWith($a));
        $count = $this->dir->duplicateCount();

        self::assertSame(2, $this->dir->keepApart([$b, $a], null));
        self::assertSame([], $this->groupsWith($a), 'plus signalées');
        self::assertSame($count - 1, $this->dir->duplicateCount(), 'le compteur suit');
        self::assertSame([[$a, $b]], $this->groupsWith($a, true), 'mais listées à part');
        self::assertSame(2, $this->dir->keepApart([$a, $b], null), 'deux fois de suite : rien de cassé');

        // Une troisième fiche avec le même téléphone : le groupe revient.
        $c = $this->customer(['first_name' => 'A.', 'email' => "a.{$this->tag}@exemple.be", 'phone' => $phone]);
        self::assertSame([[$a, $b, $c]], $this->groupsWith($c));
        foreach ($this->dir->duplicates() as $g) {
            $apart = array_column($g['customers'], 'apart', 'id');
            if (isset($apart[$a])) {
                self::assertSame([[$b], [$a], []], [$apart[$a], $apart[$b], $apart[$c]], 'on dit lesquelles étaient déjà séparées');
            }
        }

        // C'était Ana : on fusionne, elle reste séparée de Marc.
        self::assertSame(1, $this->dir->merge($c, [$a], null));
        self::assertSame([], $this->groupsWith($c));
        self::assertSame([[$b, $c]], $this->groupsWith($c, true));

        $this->dir->flagAgain([$b, $c]);
        self::assertSame([[$b, $c]], $this->groupsWith($c), 'retour en arrière');
        self::assertSame([], $this->groupsWith($c, true));
    }

    public function testKeepingApartNeedsTwoRealCards(): void
    {
        $a = $this->customer(['first_name' => 'Seule', 'email' => "seule.{$this->tag}@exemple.be"]);
        self::assertSame(0, $this->dir->keepApart([], null));
        self::assertSame(0, $this->dir->keepApart([$a, $a, 0, 999999999], null));
        $this->dir->flagAgain([]);
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM customer_distinct WHERE customer_a_id = :a OR customer_b_id = :b', ['a' => $a, 'b' => $a]));
    }

    /** Toute table qui a une colonne customer_id doit suivre : la liste vient de la base, pas du code. */
    public function testMergeLeavesNothingOnTheDeletedCard(): void
    {
        $keep = $this->customer(['first_name' => 'Noé', 'email' => "noe.{$this->tag}@exemple.be"]);
        $dup = $this->customer(['first_name' => 'Noé', 'email' => "noe2.{$this->tag}@exemple.be", 'billing_email' => "compta.{$this->tag}@exemple.be"]);
        $service = (int) $this->db->scalar('SELECT MIN(id) FROM services');
        $token = static fn (): string => bin2hex(random_bytes(24));
        $this->db->insert('requests', ['kind' => 'quote', 'customer_id' => $dup, 'title' => 'Terrasse', 'status' => 'accepted', 'created_at' => '2026-03-01 10:00:00', 'updated_at' => '2026-03-02 10:00:00']);
        $this->db->insert('subscriptions', ['customer_id' => $dup, 'service_id' => $service, 'label' => 'Voiture', 'total_cleanings' => 10, 'start_date' => '2026-01-01', 'manage_token' => $token()]);
        $this->db->insert('rug_orders', ['customer_id' => $dup, 'manage_token' => $token()]);
        $this->db->insert('booking_series', ['customer_id' => $dup, 'anchor_date' => '2026-01-01', 'arrival_time' => '09:00', 'template' => '{}']);
        $this->db->insert('short_links', ['code' => substr($token(), 0, 10), 'kind' => 'test', 'customer_id' => $dup]);
        foreach ([$keep, $dup] as $c) { // la même relance sur les deux fiches
            $this->db->insert('customer_followups', ['customer_id' => $c, 'kind' => 'winback', 'last_service_on' => '2025-01-01']);
        }
        $this->db->insert('customer_followups', ['customer_id' => $dup, 'kind' => 'maintenance', 'last_service_on' => '2025-02-01']);
        // Bienvenue déjà reçue sur la fiche en double, cliente avant la plateforme.
        $this->db->insert('launch_recipients', ['customer_id' => $keep, 'status' => 'skipped']);
        $this->db->insert('launch_recipients', ['customer_id' => $dup, 'status' => 'sent']);
        $this->db->insert('notifications_log', ['customer_id' => $dup, 'event_key' => 'launch_booking', 'channel' => 'email', 'recipient' => 'x@exemple.be', 'status' => 'sent']);
        $this->db->run('UPDATE customers SET past_client = 1 WHERE id = :c', ['c' => $dup]);

        self::assertSame(1, $this->dir->merge($keep, [$dup], null));
        self::assertSame('sent', $this->db->scalar('SELECT status FROM launch_recipients WHERE customer_id = :c', ['c' => $keep]));
        self::assertSame(1, (int) $this->db->scalar('SELECT past_client FROM customers WHERE id = :c', ['c' => $keep]));

        $tables = array_column($this->db->select(
            "SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'customer_id'",
        ), 't');
        self::assertContains('requests', $tables);
        foreach ($tables as $t) {
            self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM {$t} WHERE customer_id = :c", ['c' => $dup]), "{$t} : lignes restées sur la fiche supprimée");
        }
        foreach (['requests' => 1, 'subscriptions' => 1, 'rug_orders' => 1, 'booking_series' => 1, 'short_links' => 1, 'customer_followups' => 2, 'notifications_log' => 1] as $t => $n) {
            self::assertSame($n, (int) $this->db->scalar("SELECT COUNT(*) FROM {$t} WHERE customer_id = :c", ['c' => $keep]), $t);
        }
        self::assertSame('2026-03-02 10:00:00', $this->db->scalar('SELECT updated_at FROM requests WHERE customer_id = :c', ['c' => $keep]), 'date d\'acceptation gardée');
        self::assertSame("compta.{$this->tag}@exemple.be", $this->db->scalar('SELECT billing_email FROM customers WHERE id = :c', ['c' => $keep]));
    }

    /** Le compteur et la liste parlent des mêmes demandes, même si une fiche a disparu. */
    public function testRequestWithoutCardIsCountedAndListed(): void
    {
        $requests = new RequestService(
            $this->db,
            (new \ReflectionClass(BookingService::class))->newInstanceWithoutConstructor(), // pas sollicités par la liste
            (new \ReflectionClass(BookingEditService::class))->newInstanceWithoutConstructor(),
        );
        $before = $requests->counts()['todo'];
        $c = $this->customer(['first_name' => 'Zoé', 'email' => "zoe.{$this->tag}@exemple.be"]);
        $id = $this->db->insert('requests', ['kind' => 'quote', 'customer_id' => $c, 'title' => 'Orphelin ' . $this->tag, 'status' => 'new', 'created_at' => gmdate('Y-m-d H:i:s')]);
        $this->db->run('DELETE FROM customers WHERE id = :c', ['c' => $c]);

        self::assertSame($before + 1, $requests->counts()['todo']);
        $rows = $requests->list('todo', '', 'Orphelin ' . $this->tag);
        self::assertSame([$id], array_map('intval', array_column($rows, 'id')));
        self::assertTrue((bool) $rows[0]['customer_gone']);
        $this->db->run('DELETE FROM requests WHERE id = :r', ['r' => $id]);
    }
}
