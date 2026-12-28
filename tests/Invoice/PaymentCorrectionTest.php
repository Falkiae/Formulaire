<?php

declare(strict_types=1);

namespace Keepnew\Tests\Invoice;

use Keepnew\Cash\CashService;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Invoice\PaymentCorrection;
use Keepnew\Support\Clock;

/**
 * « Corriger le paiement » : une ligne du tableau validé = un test.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class PaymentCorrectionTest extends InvoicingTestCase
{
    private PaymentCorrection $fix;
    private int $karim;
    private int $lucas;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        if (!CashService::enabled($this->db)) {
            self::markTestSkipped('Migration 030 absente de la base de test.');
        }
        $this->db->run('DELETE FROM cash_movements');
        $this->db->run("DELETE FROM payments WHERE method = 'cash'");
        $this->userId = $this->db->insert('users', ['email' => 'fix-' . bin2hex(random_bytes(4)) . '@example.test', 'password_hash' => 'x', 'first_name' => 'Karim', 'last_name' => 'Test', 'role' => 'technician']);
        $this->karim = $this->db->insert('technicians', ['first_name' => 'Karim', 'last_name' => 'Test', 'is_active' => 1, 'user_id' => $this->userId]);
        $this->lucas = $this->db->insert('technicians', ['first_name' => 'Elena', 'last_name' => 'Test', 'is_active' => 1]);
        $cash = new CashService($this->db);
        $cash->start($cash->today(), [$this->karim => ['cash' => 5000, 'float' => 5000], $this->lucas => ['cash' => 0, 'float' => 0], CashService::OFFICE => ['cash' => 0, 'float' => 0]], null);
        $this->fix = new PaymentCorrection($this->db, $this->dispatcher, new BillingProfile($this->db));
    }

    private function cashOf(int $holder): int
    {
        return (new CashService($this->db))->balance($holder);
    }

    /** Commande terminée, avec son ticket ou son brouillon. */
    private function done(string $method = 'qr', array $o = [], int $ht = 9091): int
    {
        $b = $this->booking($ht, $method, $o);
        $this->db->run('UPDATE payments SET collected_by = :u, cash_technician_id = :t WHERE booking_id = :b', ['u' => $this->userId, 't' => $method === 'cash' ? $this->karim : null, 'b' => $b]);
        $this->dispatcher->settle($b);
        $this->sent = [];

        return $b;
    }

    /** @param array<string, string> $in */
    private function apply(int $b, array $in, int $me = 0, string $from = 'office'): string
    {
        return $this->fix->apply($b, null, $in + ['seen' => (string) $this->fix->screen($b, null, $me)['seen']], $this->userId, $me, $from)['message'];
    }

    /** @return array<string, mixed> */
    private function payment(int $b): array
    {
        $rows = $this->db->select('SELECT * FROM payments WHERE booking_id = :b', ['b' => $b]);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    /** @return array<string, mixed> le document en vigueur */
    private function invoice(int $b): array
    {
        return $this->db->selectOne("SELECT * FROM invoices WHERE booking_id = :b AND status NOT IN ('credited', 'cancelled') AND invoice_type <> 'credit_note' ORDER BY id DESC LIMIT 1", ['b' => $b]) ?? [];
    }

    private function mention(int $invoiceId): string
    {
        $pdf = new InvoicePdf($this->db);

        return $pdf->paymentSentence($pdf->data($invoiceId), true);
    }

    public function testQrToTransferKeepsTheNumberAndOnlyChangesTheMention(): void
    {
        $b = $this->done('qr');
        $before = $this->invoice($b);
        $paidAt = $this->payment($b)['paid_at'];
        $message = $this->apply($b, ['method' => 'transfer', 'received' => '1']);

        $after = $this->invoice($b);
        self::assertSame([$before['id'], $before['number'], 'paid'], [$after['id'], $after['number'], $after['status']]);
        self::assertStringContainsString('par virement', $this->mention((int) $after['id']));
        self::assertSame($paidAt, $this->payment($b)['paid_at'], 'même jour : l\'heure d\'origine reste');
        self::assertSame('Paiement corrigé : virement, payé.', $message);
        self::assertSame([], $this->sent, 'rien ne part sans la case cochée');
        self::assertSame(5000, $this->cashOf($this->karim));
    }

    public function testQrToCashGoesToTheChosenPersonAndBack(): void
    {
        $b = $this->done('qr');
        $this->apply($b, ['method' => 'cash', 'cash_holder' => (string) $this->lucas]);
        self::assertSame([5000, 11000], [$this->cashOf($this->karim), $this->cashOf($this->lucas)]);
        self::assertStringContainsString('par cash', $this->mention((int) $this->invoice($b)['id']));

        // Mauvaise personne : le cash passe de l'une à l'autre.
        $this->apply($b, ['method' => 'cash', 'cash_holder' => (string) $this->karim]);
        self::assertSame([16000, 0], [$this->cashOf($this->karim), $this->cashOf($this->lucas)]);
        self::assertStringContainsString('Avant : cash, payé, chez Elena.', PaymentCorrection::traceSentence(PaymentCorrection::trace($this->db, $b)));

        // Finalement un QR code : il sort du cash.
        $this->apply($b, ['method' => 'qr', 'received' => '1']);
        self::assertSame([5000, 0], [$this->cashOf($this->karim), $this->cashOf($this->lucas)]);
        self::assertNull($this->payment($b)['cash_technician_id']);
    }

    public function testPaidButNothingArrivedGoesBackToCollect(): void
    {
        $b = $this->done('cash');
        self::assertSame(16000, $this->cashOf($this->karim));
        $number = $this->invoice($b)['number'];
        $this->apply($b, ['method' => 'transfer', 'received' => '0']);

        $p = $this->payment($b);
        self::assertSame(['pending', null], [$p['status'], $p['paid_at']]);
        self::assertSame([$number, 'issued'], [$this->invoice($b)['number'], $this->invoice($b)['status']]);
        self::assertStringContainsString('Pas encore payé', $this->mention((int) $this->invoice($b)['id']));
        self::assertSame('pending', $this->db->scalar('SELECT payment_status FROM bookings WHERE id = :b', ['b' => $b]));
        self::assertSame(5000, $this->cashOf($this->karim));

        // L'argent arrive : payé à nouveau, à la date choisie.
        $day = Clock::toDisplay(Clock::nowUtc())->modify('-1 day')->format('Y-m-d');
        $this->apply($b, ['method' => 'transfer', 'received' => '1', 'paid_on' => $day]);
        self::assertSame('paid', $this->invoice($b)['status']);
        self::assertSame($day, $this->fix->screen($b)['date']);
    }

    public function testToInvoiceCreditsTheTicketAndPreparesAFullInvoice(): void
    {
        $b = $this->done('qr');
        $ticket = $this->invoice($b);
        $message = $this->apply($b, ['method' => 'invoice']);

        self::assertSame('credited', $this->db->scalar('SELECT status FROM invoices WHERE id = :i', ['i' => $ticket['id']]));
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM invoices WHERE credits_invoice_id = :i', ['i' => $ticket['id']]));
        $draft = $this->invoice($b);
        self::assertSame(['draft', 1, 11000], [$draft['status'], (int) $draft['bill_full'], (int) $draft['total_cents']]);
        $p = $this->payment($b);
        self::assertSame(['invoice', 'pending', null], [$p['method'], $p['status'], $p['invoice_id']]);
        self::assertCount(1, $this->sent, 'seule la note de crédit part');
        self::assertStringContainsString('NC', $this->sent[0]['file']);
        self::assertStringContainsString('annulé par la note de crédit', $message);

        // Encore une erreur : le ticket est déjà annulé, la facture reste, avec la bonne mention.
        $this->apply($b, ['method' => 'cash', 'cash_holder' => (string) $this->karim]);
        self::assertSame('draft', $this->invoice($b)['status']);
        self::assertSame(16000, $this->cashOf($this->karim));
        self::assertCount(1, $this->sent);
    }

    public function testInvoiceByMistakeSendsTheTicketWhenTheRuleAllows(): void
    {
        $b = $this->done('invoice');
        self::assertSame('draft', $this->invoice($b)['status']);
        $this->apply($b, ['method' => 'cash', 'cash_holder' => (string) $this->karim]);
        $i = $this->invoice($b);
        self::assertSame(['paid', 'simplified'], [$i['status'], $i['invoice_type']]);
        self::assertStringStartsWith('T', $i['number']);
        self::assertCount(1, $this->sent);
        self::assertSame(0, (int) $this->db->scalar('SELECT bill_full FROM bookings WHERE id = :b', ['b' => $b]));
    }

    public function testInvoiceStaysWhenTheRuleRequiresIt(): void
    {
        $cases = [
            'entreprise' => $this->done('invoice', ['company' => 'Exemple SRL']),
            'facture demandée par le client' => $this->done('invoice', ['full' => 1]),
            '250 € ou plus' => $this->done('invoice', [], 20662),
        ];
        foreach ($cases as $label => $b) {
            $this->apply($b, ['method' => 'qr', 'received' => '1']);
            self::assertSame('draft', $this->invoice($b)['status'], $label);
            self::assertStringContainsString('La facture, encore en brouillon', $this->fix->screen($b)['conf']['states']['cash1'][0][1], $label);
        }
        self::assertSame([], $this->sent);
    }

    public function testCorrectedTicketIsSentAgainOnlyOnRequest(): void
    {
        $b = $this->done('qr');
        self::assertSame('Renvoyer le ticket corrigé au client', $this->fix->screen($b)['mail_label']);
        $message = $this->apply($b, ['method' => 'transfer', 'received' => '1', 'resend' => '1']);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('renvoyé à', $message);
        self::assertSame('', $this->fix->screen($this->done('qr', ['email' => '']))['mail_label'], 'jamais envoyé : rien à renvoyer');
    }

    public function testRefusals(): void
    {
        $b = $this->done('qr');
        $seen = $this->fix->screen($b)['seen'];
        $tomorrow = Clock::toDisplay(Clock::nowUtc())->modify('+1 day')->format('Y-m-d');
        $cases = [
            'Rien n\'a changé.' => ['method' => 'qr', 'received' => '1', 'seen' => $seen],
            'Choisissez comment le client a payé.' => ['method' => 'or', 'seen' => $seen],
            'La date de réception ne peut pas être dans le futur.' => ['method' => 'transfer', 'received' => '1', 'paid_on' => $tomorrow, 'seen' => $seen],
            'Choisissez qui a l\'argent.' => ['method' => 'cash', 'cash_holder' => '999999', 'seen' => $seen],
            'Le paiement a changé entre-temps : QR code, payé. Vérifiez, puis corrigez encore si besoin.' => ['method' => 'cash', 'seen' => 'vieux'],
        ];
        foreach ($cases as $expected => $in) {
            try {
                $this->fix->apply($b, null, $in, $this->userId);
                self::fail('Accepté : ' . $expected);
            } catch (\DomainException $e) {
                self::assertSame($expected, $e->getMessage());
            }
        }
        self::assertSame('qr', $this->payment($b)['method']);
        self::assertNull(PaymentCorrection::trace($this->db, $b));
        self::assertNull($this->fix->screen((int) $this->db->insert('bookings', ['reference' => 'ST-VIDE' . random_int(1, 99999), 'customer_id' => (int) $this->db->scalar('SELECT MIN(id) FROM customers'), 'status' => 'completed'])));
    }

    public function testTechnicianKeepsTheCashAndTheOfficeSeesIt(): void
    {
        $b = $this->done('qr');
        $screen = $this->fix->screen($b, null, $this->karim);
        self::assertSame([], $screen['holders']);
        self::assertSame("110 € s'ajoutent à votre cash.", $screen['conf']['to'][$this->karim]);
        // Une personne ou une date glissées dans l'envoi sont ignorées.
        $this->apply($b, ['method' => 'cash', 'cash_holder' => (string) $this->lucas, 'paid_on' => '2020-01-01'], $this->karim, 'app');
        self::assertSame([16000, 0], [$this->cashOf($this->karim), $this->cashOf($this->lucas)]);

        $row = PaymentCorrection::recent($this->db)[0];
        self::assertSame(['QR code, payé', 'cash, payé', '110 € de plus dans son cash', 'Karim', $this->karim], [$row['before'], $row['after'], $row['effect'], $row['by'], $row['by_tech']]);

        // Le bureau corrige à son tour : plus rien à lui signaler.
        $this->apply($b, ['method' => 'qr', 'received' => '1']);
        self::assertNotContains($row['job_id'] . $row['customer'], array_map(static fn (array $r): string => $r['job_id'] . $r['customer'], PaymentCorrection::recent($this->db)));
    }

    public function testWarnsWhenTheCashWasAlreadyHandedOver(): void
    {
        $b = $this->done('cash');
        self::assertSame('', $this->fix->screen($b)['conf']['short']);
        $cash = new CashService($this->db);
        $cash->add('handover', $this->karim, $cash->today(), 14000, '', null, null);
        self::assertStringContainsString('Le cash de Karim passera à', $this->fix->screen($b)['conf']['short']);
        self::assertStringContainsString('Prévenez le bureau', $this->fix->screen($b, null, $this->karim)['conf']['short']);
    }

    public function testWarnsAboutAFinishedMonth(): void
    {
        $b = $this->done('cash');
        self::assertSame('', $this->fix->screen($b)['conf']['month']);
        $this->db->run('UPDATE invoices SET issued_at = :d WHERE booking_id = :b', ['d' => '2024-11-24 15:20:00', 'b' => $b]);
        self::assertSame('novembre 2024', $this->fix->screen($b)['conf']['month']);
        self::assertSame('', $this->fix->screen($b, null, $this->karim)['conf']['month'], 'le récap concerne le bureau');
    }

    public function testDoubleWaitingPaymentIsCleanedUp(): void
    {
        $b = $this->done('transfer');
        $this->db->insert('payments', ['booking_id' => $b, 'method' => 'qr', 'status' => 'pending', 'amount_cents' => 11000]);
        $this->apply($b, ['method' => 'cash', 'cash_holder' => '0']);
        self::assertSame(['cash', 'paid'], [$this->payment($b)['method'], $this->payment($b)['status']]);
        self::assertSame(11000, $this->cashOf(CashService::OFFICE));
    }

    public function testSubscriptionInvoiceWithoutBooking(): void
    {
        $c = (int) $this->db->scalar('SELECT MIN(id) FROM customers');
        $i = $this->db->insert('invoices', ['customer_id' => $c, 'number' => 'TEST-' . random_int(1, 999999), 'series' => 'F', 'invoice_type' => 'full', 'status' => 'paid', 'issued_at' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'total_cents' => 36300]);
        $this->db->insert('payments', ['invoice_id' => $i, 'method' => 'transfer', 'status' => 'paid', 'amount_cents' => 36300, 'paid_at' => Clock::nowUtc()->format('Y-m-d H:i:s')]);
        self::assertNull($this->fix->bookingOf($i));
        $s = $this->fix->screen(null, $i);
        $this->fix->apply(null, $i, ['method' => 'transfer', 'received' => '0', 'seen' => $s['seen']], $this->userId);
        self::assertSame('issued', $this->db->scalar('SELECT status FROM invoices WHERE id = :i', ['i' => $i]));
        self::assertNotNull(PaymentCorrection::trace($this->db, null, $i));
        $this->expectException(\DomainException::class);
        $this->fix->apply(null, $i, ['method' => 'invoice', 'seen' => $this->fix->screen(null, $i)['seen']], $this->userId);
    }
}
