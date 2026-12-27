<?php

declare(strict_types=1);

namespace Keepnew\Tests\Cash;

use Keepnew\Cash\CashService;
use Keepnew\Core\Database;
use PHPUnit\Framework\TestCase;

/** Suivi du cash : soldes, fond de base, remises, corrections, annulations. */
final class CashServiceTest extends TestCase
{
    private Database $db;
    private CashService $cash;
    private int $tech;

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $this->db = new Database($pdo);
        if (!CashService::enabled($this->db)) {
            self::markTestSkipped('Migration 030 absente de la base de test.');
        }
        // Tout est annulé à la fin : la base de test ne bouge pas.
        $pdo->beginTransaction();
        $this->db->run('DELETE FROM cash_movements');
        $this->tech = $this->db->insert('technicians', ['first_name' => 'Zed', 'last_name' => 'Cash', 'is_active' => 1]);
        $this->cash = new CashService($this->db);
        $this->cash->start($this->cash->today(), [$this->tech => ['cash' => 5000, 'float' => 5000], CashService::OFFICE => ['cash' => 10000, 'float' => 0]], null);
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->pdo()->inTransaction()) {
            $this->db->pdo()->rollBack();
        }
    }

    private function add(string $kind, int $holder, int $amount, string $note = ''): int
    {
        return $this->cash->add($kind, $holder, $this->cash->today(), $amount, $note, null, null);
    }

    /** @return array<string, mixed> */
    private function row(): array
    {
        foreach ($this->cash->month(substr($this->cash->today(), 0, 7))['rows'] as $r) {
            if ($r['id'] === $this->tech) {
                return $r;
            }
        }
        self::fail('Ouvrier absent du tableau.');
    }

    public function testCashPaymentsGoToWhoeverHoldsTheMoney(): void
    {
        $booking = (int) $this->db->scalar('SELECT MIN(id) FROM bookings');
        $pay = fn (string $method, string $status): int => $this->db->insert('payments', [
            'booking_id' => $booking, 'method' => $method, 'status' => $status, 'amount_cents' => 11000, 'paid_at' => gmdate('Y-m-d H:i:s'),
        ] + CashService::holderColumn($this->db, $method, $this->tech));
        $pay('cash', 'paid');
        $pay('qr', 'paid');
        $pay('cash', 'pending');
        $cash = new CashService($this->db);
        self::assertSame(16000, $cash->balance($this->tech));
        self::assertSame(5000, $cash->floatOf($this->tech));
        self::assertSame(11000, CashService::receivedOn($this->db, $this->tech, $cash->today()));
    }

    public function testMovementsKeepMoneyInOnePlace(): void
    {
        $office = $this->cash->balance(CashService::OFFICE);
        $this->add('float', $this->tech, 2000);
        self::assertSame(7000, $this->cash->balance($this->tech));
        self::assertSame(7000, $this->cash->floatOf($this->tech));
        self::assertSame($office - 2000, $this->cash->balance(CashService::OFFICE));

        $this->add('handover', $this->tech, 1500);
        self::assertSame($office - 500, $this->cash->balance(CashService::OFFICE));
        $bank = $this->add('bank', $this->tech, 1000);
        $this->add('expense', $this->tech, 500, 'Parking');
        self::assertSame(4000, $this->cash->balance($this->tech));
        self::assertSame(-3000, $this->row()['due']);

        self::assertTrue($this->cash->cancel($bank, null));
        self::assertFalse($this->cash->cancel($bank, null));
        self::assertSame(5000, $this->cash->balance($this->tech));
    }

    public function testCountingTheWalletWritesTheGap(): void
    {
        self::assertSame(-750, $this->cash->count($this->tech, 4250, '', null));
        self::assertSame(4250, $this->cash->balance($this->tech));
        self::assertSame(0, $this->cash->count($this->tech, 4250, '', null));
    }

    public function testRefusals(): void
    {
        $tomorrow = (new \DateTimeImmutable($this->cash->today()))->modify('+1 day')->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable($this->cash->today()))->modify('-1 day')->format('Y-m-d');
        $bad = [
            fn () => $this->add('correction', $this->tech, 100),
            fn () => $this->add('bank', $this->tech, -100),
            fn () => $this->add('bank', $this->tech, 0),
            fn () => $this->add('handover', CashService::OFFICE, 100),
            fn () => $this->cash->add('bank', $this->tech, $tomorrow, 100, '', null, null),
            fn () => $this->cash->add('bank', $this->tech, $yesterday, 100, '', null, null),
        ];
        foreach ($bad as $i => $try) {
            try {
                $try();
                self::fail('Cas ' . $i . ' accepté.');
            } catch (\DomainException) {
            }
        }
        self::assertSame(5000, $this->cash->balance($this->tech));
    }

    public function testAmountsTypedByHand(): void
    {
        self::assertSame(124050, CashService::parse('1 240,50 €'));
        self::assertSame(-500, CashService::parse('-5'));
        self::assertNull(CashService::parse('douze'));
    }
}
