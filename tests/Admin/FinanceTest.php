<?php

declare(strict_types=1);

namespace Keepnew\Tests\Admin;

use Keepnew\Admin\FinanceService;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoiceService;
use PHPUnit\Framework\TestCase;

/**
 * Finances : état de paiement des factures, pointage par le bureau, chiffres
 * datés par la prestation.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class FinanceTest extends TestCase
{
    private Database $db;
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
        $this->tag = bin2hex(random_bytes(4));
        // Les commandes de test de 2031 d'un passage précédent fausseraient les
        // totaux : on les retire (le test reste rejouable).
        $this->db->run(
            "UPDATE bookings b JOIN jobs j ON j.booking_id = b.id SET b.status = 'cancelled'
              WHERE b.reference LIKE 'KN-F-%' AND j.scheduled_start >= '2031-01-01'",
        );
    }

    /** Une commande terminée, avec son rendez-vous à la date donnée (UTC). */
    private function completedBooking(string $startUtc, int $totalCents = 12100): int
    {
        $now = gmdate('Y-m-d H:i:s');
        $customer = $this->db->insert('customers', [
            'type' => 'b2c', 'first_name' => 'Fin', 'last_name' => 'Test' . $this->tag,
            'email' => 'fin-' . $this->tag . '-' . random_int(1, 99999) . '@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $booking = $this->db->insert('bookings', [
            'reference' => 'KN-F-' . strtoupper(bin2hex(random_bytes(4))), 'customer_id' => $customer, 'status' => 'completed',
            'subtotal_cents' => (int) round($totalCents / 1.21), 'vat_cents' => $totalCents - (int) round($totalCents / 1.21),
            'total_cents' => $totalCents, 'manage_token' => bin2hex(random_bytes(16)),
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->db->insert('jobs', [
            'booking_id' => $booking, 'mode' => 'onsite', 'status' => 'completed',
            'scheduled_start' => $startUtc, 'scheduled_end' => date('Y-m-d H:i:s', strtotime($startUtc . ' UTC') + 7200),
        ]);

        return $booking;
    }

    private function stateOf(FinanceService $finance, string $number): string
    {
        $rows = $finance->invoices($number, 'toutes', 5, 0)['rows'];
        self::assertCount(1, $rows);

        return (string) $rows[0]['pay_state'];
    }

    public function testPendingTransferBecomesPaidWithoutDuplicatePayment(): void
    {
        $finance = new FinanceService($this->db);
        $booking = $this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400));
        $invoice = (new InvoiceService($this->db))->createFromBooking($booking);
        $number = (string) $invoice['number'];

        self::assertSame('none', $this->stateOf($finance, $number));

        // Le technicien a noté « virement » : le paiement est attendu.
        $this->db->insert('payments', ['booking_id' => $booking, 'method' => 'transfer', 'amount_cents' => 12100, 'status' => 'pending']);
        self::assertSame('pending', $this->stateOf($finance, $number));

        self::assertTrue($finance->markPaid((int) $invoice['id'], 'cash', null));
        self::assertSame('paid', $this->stateOf($finance, $number));

        $payments = $this->db->select('SELECT method, status, paid_at FROM payments WHERE booking_id = :b', ['b' => $booking]);
        self::assertCount(1, $payments, 'Le paiement attendu est pointé, pas doublé.');
        self::assertSame('cash', $payments[0]['method']);
        self::assertSame('paid', $payments[0]['status']);
        self::assertNotNull($payments[0]['paid_at']);
        self::assertSame('paid', $this->db->scalar('SELECT payment_status FROM bookings WHERE id = :id', ['id' => $booking]));

        // Pointer deux fois ne crée rien de plus.
        $finance->markPaid((int) $invoice['id'], 'qr', null);
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM payments WHERE booking_id = :b', ['b' => $booking]));
    }

    public function testMarkPaidWithoutPaymentCreatesOne(): void
    {
        $finance = new FinanceService($this->db);
        $booking = $this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400), 9900);
        $invoice = (new InvoiceService($this->db))->createFromBooking($booking);

        self::assertTrue($finance->markPaid((int) $invoice['id'], 'nimporte', null));
        $p = $this->db->selectOne('SELECT method, status, amount_cents FROM payments WHERE booking_id = :b', ['b' => $booking]);
        self::assertSame(['method' => 'transfer', 'status' => 'paid', 'amount_cents' => 9900], ['method' => $p['method'], 'status' => $p['status'], 'amount_cents' => (int) $p['amount_cents']]);
    }

    public function testRevenueIsDatedByServiceInBrusselsTime(): void
    {
        $finance = new FinanceService($this->db);
        // 31 mai 2031 à 23 h 30 UTC = 1er juin 2031 à 1 h 30 à Bruxelles : compte en juin.
        $this->completedBooking('2031-05-31 23:30:00', 15000);
        $this->completedBooking('2031-06-15 08:00:00', 5000);

        $june = $finance->report($finance->period('mois', '2031-06'));
        self::assertSame(20000, $june['revenue']);
        self::assertSame(2, $june['count']);
        self::assertSame(10000, $june['avg']);
        self::assertSame(20000, $june['by_month'][5]['revenue']);
        self::assertSame(0, $june['by_month'][4]['revenue']);

        $q2 = $finance->period('trimestre', '2031-05');
        self::assertSame('2e trimestre 2031', $q2['label']);
        self::assertSame('2031-01', $q2['prev']);
        self::assertSame(20000, $finance->report($q2)['revenue']);
    }

    public function testRecordPaymentFollowsFieldRulesAndNeverDuplicates(): void
    {
        $finance = new FinanceService($this->db);
        $booking = $this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400), 12100);
        $payments = fn (): array => $this->db->select('SELECT method, status, amount_cents FROM payments WHERE booking_id = :b', ['b' => $booking]);

        self::assertSame('invalid', $finance->recordPayment($booking, 'bitcoin', 12100, null));
        // Virement : attendu, pas reçu.
        self::assertSame('pending', $finance->recordPayment($booking, 'transfer', 12100, null));
        // Le bureau voit l'argent arriver : le même paiement passe à « payé ».
        self::assertSame('paid', $finance->recordPayment($booking, 'transfer', 12100, null, true));
        self::assertCount(1, $payments());
        self::assertSame('paid', $payments()[0]['status']);
        self::assertSame('already', $finance->recordPayment($booking, 'cash', 12100, null));
        self::assertCount(1, $payments());
        self::assertSame('paid', $this->db->scalar('SELECT payment_status FROM bookings WHERE id = :id', ['id' => $booking]));

        // QR code : reçu tout de suite ; la facture existante passe payée.
        $other = $this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400), 8000);
        $invoice = (new InvoiceService($this->db))->createFromBooking($other);
        self::assertSame('paid', $finance->recordPayment($other, 'qr', 8000, null));
        self::assertSame('paid', $this->db->scalar('SELECT status FROM invoices WHERE id = :id', ['id' => (int) $invoice['id']]));
    }

    /**
     * Filtres de la liste : « À encaisser » regroupe paiement attendu et
     * paiement pas encore enregistré ; « Annulées » regroupe la facture
     * créditée et sa note de crédit ; les anciens filtres y mènent encore.
     */
    public function testListFiltersGroupStatesAndKeepOldLinks(): void
    {
        $finance = new FinanceService($this->db);
        $service = new InvoiceService($this->db);
        $open = $service->createFromBooking($this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400)));
        $wrong = $service->createFromBooking($this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400)));
        $credit = $service->creditNote((int) $wrong['id'], 'Erreur');
        $q = 'Test' . $this->tag;

        $numbers = static fn (array $list): array => array_map(static fn (array $r): string => (string) $r['number'], $list['rows']);
        $toCollect = $finance->invoices($q, 'a-encaisser', 50, 0);
        self::assertSame([(string) $open['number']], $numbers($toCollect));
        self::assertSame($numbers($toCollect), $numbers($finance->invoices($q, 'non-pointees', 50, 0)), 'ancien lien');

        $cancelled = $numbers($finance->invoices($q, 'annulees', 50, 0));
        sort($cancelled);
        $expected = [(string) $wrong['number'], (string) $credit['number']];
        sort($expected);
        self::assertSame($expected, $cancelled);

        $all = $finance->invoices($q, 'toutes', 50, 0);
        self::assertSame(['toutes' => 3, 'a-encaisser' => 1, 'payees' => 0, 'annulees' => 2], $all['counts']);
        // Total du mois : la note de crédit compte en négatif.
        self::assertSame(['n' => 3, 'total' => 12100], array_values($all['months'])[0]);

        // Filtre par type : seulement les notes de crédit.
        self::assertSame([(string) $credit['number']], $numbers($finance->invoices($q, 'toutes', 50, 0, 'NC')));
    }

    /** Le numéro annoncé sur le brouillon est celui que reçoit la facture. */
    public function testPeekNumberAnnouncesTheNextNumberWithoutTakingIt(): void
    {
        $service = new InvoiceService($this->db);
        $peek = InvoiceService::peekNumber($this->db, 'F');
        self::assertSame($peek, InvoiceService::peekNumber($this->db, 'F'), 'lire ne réserve rien');
        $booking = $this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400), 30000);
        $invoice = $service->createFromBooking($booking);
        self::assertSame($peek, (string) $invoice['number']);
    }

    /** Le ZIP du mois contient le PDF de chaque facture émise, rangé par série. */
    public function testMonthlyPdfArchiveHoldsEachIssuedInvoice(): void
    {
        $service = new InvoiceService($this->db);
        $invoice = $service->createFromBooking($this->completedBooking(gmdate('Y-m-d H:i:s', time() - 86400), 30000));
        $month = \Keepnew\Support\Clock::toDisplay(new \DateTimeImmutable((string) $invoice['issued_at'] . ' UTC'))->format('Y-m');
        $archive = new \Keepnew\Invoice\MonthlyPdfArchive($this->db, new \Keepnew\Invoice\InvoicePdf($this->db));

        $ids = array_column($archive->invoices($month, 'F'), 'id');
        self::assertContains((int) $invoice['id'], $ids);
        self::assertNotContains((int) $invoice['id'], array_column($archive->invoices($month, 'T'), 'id'));

        $zip = $archive->build($month, 'F');
        self::assertNotNull($zip);
        $z = new \ZipArchive();
        self::assertTrue($z->open($zip['path']));
        $names = [];
        for ($k = 0; $k < $z->numFiles; $k++) {
            $names[] = (string) $z->getNameIndex($k);
        }
        $z->close();
        @unlink($zip['path']);
        self::assertSame(count($ids), count($names));
        self::assertContains(\Keepnew\Invoice\InvoiceService::fileSafe((string) $invoice['number']), array_map(static fn (string $n): string => preg_replace('/^.*?-?(' . preg_quote(\Keepnew\Invoice\InvoiceService::fileSafe((string) $invoice['number']), '/') . ')\.pdf$/', '$1', $n), $names));

        self::assertNull($archive->build('2001-01'));
    }
}
