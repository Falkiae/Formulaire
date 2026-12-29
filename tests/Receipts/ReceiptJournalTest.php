<?php

declare(strict_types=1);

namespace Keepnew\Tests\Receipts;

use Keepnew\Invoice\InvoiceService;
use Keepnew\Invoice\TicketRecap;
use Keepnew\Receipts\ReceiptJournal;
use Keepnew\Support\Clock;
use Keepnew\Tests\Invoice\InvoicingTestCase;

/**
 * Recettes du jour : le montant de chaque jour à recopier dans Accountable.
 * Tout se passe en mars 2031, loin des données de démonstration.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class ReceiptJournalTest extends InvoicingTestCase
{
    private ReceiptJournal $journal;

    protected function setUp(): void
    {
        parent::setUp();
        if (!ReceiptJournal::enabled($this->db)) {
            self::markTestSkipped('Migration 037 non importée.');
        }
        $this->db->run('DELETE FROM receipt_days');
        $this->db->run("REPLACE INTO settings (`key`, `value`, value_type, `group`) VALUES ('receipts.start_date', '2031-03-01', 'string', 'finance'), ('receipts.reminder_hour', '19', 'int', 'finance')");
        $this->journal = new ReceiptJournal($this->db);
    }

    /** Un ticket émis tel jour, payé tel jour (heure belge), ou pas encore payé. */
    private function ticket(int $ttc, string $issued, ?string $paid): int
    {
        $b = $this->booking((int) round($ttc / 1.21), $paid === null ? 'transfer' : 'cash');
        $r = $this->dispatcher->settle($b);
        self::assertSame('ticket', $r['kind']);
        $this->db->run('UPDATE invoices SET issued_at = :a, total_cents = :t WHERE booking_id = :b', ['a' => self::utc($issued), 't' => $ttc, 'b' => $b]);
        $this->db->run('UPDATE payments SET paid_at = :p, amount_cents = :t WHERE booking_id = :b', ['p' => $paid !== null ? self::utc($paid) : null, 't' => $ttc, 'b' => $b]);

        return $b;
    }

    private function job(string $start): int
    {
        $b = $this->booking(5000, 'invoice', ['status' => 'confirmed']);

        return $this->db->insert('jobs', ['booking_id' => $b, 'mode' => 'onsite', 'status' => 'scheduled', 'scheduled_start' => self::utc($start), 'scheduled_end' => self::utc($start)]);
    }

    private function number(int $booking): string
    {
        return (string) $this->db->scalar("SELECT number FROM invoices WHERE booking_id = :b AND invoice_type = 'simplified' ORDER BY id DESC LIMIT 1", ['b' => $booking]);
    }

    private static function utc(string $local): string
    {
        return Clock::toUtc(Clock::fromDisplay($local . ':00'))->format('Y-m-d H:i:s');
    }

    private static function at(string $local): \DateTimeImmutable
    {
        return Clock::toUtc(Clock::fromDisplay($local . ':00'));
    }

    private function reportNext(\DateTimeImmutable $now): string
    {
        $g = $this->journal->todo($now)[0];

        return $this->journal->report($g['from'], $g['to'], $g['seen'], null, $now);
    }

    public function testATicketCountsOnTheBelgianDayTheMoneyArrives(): void
    {
        $this->ticket(11000, '2031-03-03 14:00', '2031-03-03 14:00');
        // Payé à 0 h 30, heure belge : encore la veille en UTC.
        $this->ticket(9000, '2031-03-03 15:00', '2031-03-04 00:30');
        // Virement attendu, puis arrivé le 5.
        $late = $this->ticket(15000, '2031-03-03 16:00', null);
        $now = self::at('2031-03-05 20:00');

        $d = $this->journal->days($now);
        self::assertSame(['sales', 11000], [$d['2031-03-03']['kind'], $d['2031-03-03']['amount']]);
        self::assertSame([$this->number($late) => 15000], $d['2031-03-03']['waiting']);
        self::assertSame(9000, $d['2031-03-04']['amount']);
        self::assertSame('closed', $d['2031-03-05']['kind']);
        self::assertSame(['count' => 1, 'cents' => 15000], $this->journal->page('2031-03', $now)['waiting']);

        $this->db->run("UPDATE payments SET status = 'paid', paid_at = :p WHERE booking_id = :b", ['p' => self::utc('2031-03-05 09:00'), 'b' => $late]);
        $d = (new ReceiptJournal($this->db))->days($now);
        self::assertSame(11000, $d['2031-03-03']['amount'], 'le jour du ticket ne bouge pas');
        self::assertSame(15000, $d['2031-03-05']['amount']);
        self::assertSame(35000, (new ReceiptJournal($this->db))->page('2031-03', $now)['total']);
    }

    public function testATicketWithoutAppointmentCountsToo(): void
    {
        $b = $this->ticket(9000, '2031-03-03 10:00', '2031-03-03 10:00');
        $id = (int) $this->db->scalar('SELECT id FROM invoices WHERE booking_id = :b', ['b' => $b]);
        $this->db->run('UPDATE payments SET booking_id = NULL, invoice_id = :i WHERE booking_id = :b', ['i' => $id, 'b' => $b]);
        $this->db->run('UPDATE invoices SET booking_id = NULL WHERE id = :i', ['i' => $id]);
        $r = $this->journal->page('2031-03', self::at('2031-03-03 20:00'))['rows']['2031-03-03'];
        self::assertSame([9000, 'Zoé', 'Cash'], [$r['amount'], $r['lines'][0]['who'], $r['lines'][0]['method']]);
    }

    public function testInvoicesNeverEnterTheJournal(): void
    {
        foreach ([$this->booking(20662), $this->booking(9091, 'cash', ['full' => 1])] as $b) {
            self::assertSame('draft', $this->dispatcher->settle($b)['kind']);
            (new InvoiceService($this->db))->issue((int) $this->db->scalar('SELECT id FROM invoices WHERE booking_id = :b', ['b' => $b]));
            $this->db->run('UPDATE invoices SET issued_at = :a WHERE booking_id = :b', ['a' => self::utc('2031-03-03 10:00'), 'b' => $b]);
            $this->db->run('UPDATE payments SET paid_at = :a WHERE booking_id = :b', ['a' => self::utc('2031-03-03 10:00'), 'b' => $b]);
        }
        $this->job('2031-03-03 09:00');
        $d = $this->journal->days(self::at('2031-03-03 20:00'))['2031-03-03'];
        self::assertSame(['none', 0], [$d['kind'], $d['amount']], 'du travail, mais rien pour le journal');
    }

    public function testClosedDaysAreGroupedAndWorkWithoutTicketIsNot(): void
    {
        $this->job('2031-03-03 09:00');
        $this->ticket(9000, '2031-03-06 10:00', '2031-03-06 10:00');
        $now = self::at('2031-03-06 20:00');
        $todo = $this->journal->todo($now);
        self::assertSame([
            ['2031-03-01', '2031-03-02', 'closed', 2], ['2031-03-03', '2031-03-03', 'none', 1],
            ['2031-03-04', '2031-03-05', 'closed', 2], ['2031-03-06', '2031-03-06', 'sales', 1],
        ], array_map(static fn (array $g): array => [$g['from'], $g['to'], $g['kind'], $g['days']], $todo));

        self::assertSame('Du samedi 1er au dimanche 2 mars : noté comme reporté.', $this->reportNext($now));
        self::assertSame('Lundi 3 mars : noté comme reporté.', $this->reportNext($now));
        self::assertSame('Lundi 3 mars : à reporter de nouveau.', $this->journal->undo(null));
        self::assertSame('Du samedi 1er au dimanche 2 mars : à reporter de nouveau.', $this->journal->undo(null));
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM receipt_days'));
        self::assertSame(3 + 3, (int) $this->db->scalar("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'receipt_day.%' AND entity_id BETWEEN 20310301 AND 20310331"));
    }

    public function testTodayWaitsForTheEvening(): void
    {
        $this->ticket(9000, '2031-03-01 10:00', '2031-03-01 10:00');
        self::assertSame('open', $this->journal->days(self::at('2031-03-01 18:59'))['2031-03-01']['state']);
        self::assertSame([], $this->journal->todo(self::at('2031-03-01 18:59')));
        self::assertNull($this->journal->reminder(self::at('2031-03-01 18:59')));
        self::assertSame('todo', $this->journal->days(self::at('2031-03-01 19:00'))['2031-03-01']['state']);
        self::assertSame([], $this->journal->days(self::at('2031-02-28 20:00')), 'rien avant la date de départ');
        self::assertFalse($this->journal->page('', self::at('2031-02-28 20:00'))['started']);
    }

    public function testReportIsRefusedWhenTheAmountMovedAndHarmlessTwice(): void
    {
        $this->ticket(9000, '2031-03-01 10:00', '2031-03-01 10:00');
        $now = self::at('2031-03-01 20:00');
        $g = $this->journal->todo($now)[0];
        $this->ticket(5000, '2031-03-01 19:30', '2031-03-01 19:30');
        try {
            $this->journal->report($g['from'], $g['to'], $g['seen'], null, $now);
            self::fail('Le montant a changé : à revérifier.');
        } catch (\DomainException) {
            self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM receipt_days'));
        }
        $this->reportNext($now);
        self::assertStringContainsString('déjà', $this->journal->report('2031-03-01', '2031-03-01', $g['seen'], null, $now));
        self::assertSame(14000, (int) $this->db->scalar("SELECT amount_cents FROM receipt_days WHERE day = '2031-03-01'"));
    }

    public function testDaysAreReportedInOrder(): void
    {
        $this->ticket(9000, '2031-03-02 10:00', '2031-03-02 10:00');
        $now = self::at('2031-03-02 20:00');
        $second = $this->journal->todo($now)[1];
        $this->expectException(\DomainException::class);
        $this->journal->report($second['from'], $second['to'], $second['seen'], null, $now);
    }

    public function testAReportedDayThatChangesIsToFix(): void
    {
        $this->ticket(15000, '2031-03-01 10:00', '2031-03-01 10:00');
        $wrong = $this->ticket(9000, '2031-03-01 11:00', '2031-03-01 11:00');
        $credited = $this->ticket(6000, '2031-03-02 11:00', '2031-03-02 11:00');
        $now = self::at('2031-03-03 20:00');
        $this->reportNext($now);
        $this->reportNext($now);

        // Le virement noté payé n'est pas arrivé ; l'autre ticket est annulé.
        $this->db->run("UPDATE payments SET status = 'pending', paid_at = NULL WHERE booking_id = :b", ['b' => $wrong]);
        $nc = (new InvoiceService($this->db))->creditNote((int) $this->db->scalar('SELECT id FROM invoices WHERE booking_id = :b', ['b' => $credited]), 'Erreur');
        self::assertNotNull($nc);
        $j = new ReceiptJournal($this->db);
        [$a, $b] = $j->page('2031-03', $now)['fixes'];
        self::assertSame(['2031-03-01', 24000, 15000, 'paiement corrigé'], [$a['day'], $a['was'], $a['amount'], $a['reason']]);
        self::assertStringContainsString('ne l\'est plus', $a['lines'][0]);
        self::assertSame(['2031-03-02', 6000, 0, 'ticket annulé'], [$b['day'], $b['was'], $b['amount'], $b['reason']]);
        self::assertStringContainsString('note de crédit NC', $b['lines'][0]);
        self::assertSame(['title' => 'Recettes : 2 jours à corriger', 'body' => 'Un montant déjà reporté dans Accountable a changé.'], $this->reminderWith($j, '2031-03-04'));

        try {
            $j->correct('2031-03-01', 24000, null, $now);
            self::fail('Le montant montré n\'est plus le bon.');
        } catch (\DomainException) {
        }
        $j->correct('2031-03-01', 15000, null, $now);
        self::assertSame('done', $j->days($now)['2031-03-01']['state']);
        self::assertNotNull($this->db->scalar("SELECT corrected_at FROM receipt_days WHERE day = '2031-03-01'"));
    }

    /** @return array{title:string, body:string}|null rappel du soir, tout étant reporté jusqu'à la veille */
    private function reminderWith(ReceiptJournal $j, string $day): ?array
    {
        $this->job($day . ' 09:00');
        $now = self::at($day . ' 20:00');
        while ($j->todo($now) !== []) {
            $g = $j->todo($now)[0];
            $j->report($g['from'], $g['to'], $g['seen'], null, $now);
        }

        return $j->reminder($now);
    }

    public function testReminderTexts(): void
    {
        $this->ticket(11000, '2031-03-01 10:00', '2031-03-01 10:00');
        $this->ticket(9000, '2031-03-01 11:00', '2031-03-01 11:00');
        self::assertSame(['title' => 'Recettes du jour : 200 €', 'body' => '2 tickets à reporter dans Accountable.'], $this->journal->reminder(self::at('2031-03-01 19:00')));
        // Dimanche, magasin fermé : on ne dérange pas.
        self::assertNull($this->journal->reminder(self::at('2031-03-02 19:00')));
        $this->job('2031-03-03 09:00');
        self::assertSame(['title' => '3 jours à reporter : 200 €', 'body' => 'Depuis le samedi 1er mars, dans Accountable.'], (new ReceiptJournal($this->db))->reminder(self::at('2031-03-03 19:00')));
        $this->reportNext(self::at('2031-03-03 19:00'));
        $this->reportNext(self::at('2031-03-03 19:00'));
        self::assertSame(['title' => 'Recettes du jour : aucune vente', 'body' => 'À noter dans Accountable.'], $this->journal->reminder(self::at('2031-03-03 19:00')));
        $this->reportNext(self::at('2031-03-03 19:00'));
        self::assertNull($this->journal->reminder(self::at('2031-03-03 19:00')));
    }

    public function testTheMonthlyRecapAndTheJournalNeverCountTheSameTicketTwice(): void
    {
        $this->db->run("UPDATE settings SET `value` = '2031-03-15' WHERE `key` = 'receipts.start_date'");
        $before = $this->ticket(9000, '2031-03-14 18:00', '2031-03-16 10:00');
        $early = $this->ticket(5000, '2031-03-15 09:00', '2031-03-14 18:00');
        $j = new ReceiptJournal($this->db);
        $now = self::at('2031-03-20 20:00');
        self::assertSame([$this->number($before)], array_column((new TicketRecap($this->db))->data('2031-03')['rows'], 'number'));
        self::assertSame([], (new TicketRecap($this->db))->data('2031-04')['rows']);
        self::assertSame(5000, $j->page('2031-03', $now)['total']);
        self::assertSame([$this->number($early) => 5000], $j->days($now)['2031-03-15']['paid'], 'payé avant le départ : au jour du ticket');

        (new InvoiceService($this->db))->creditNote((int) $this->db->scalar('SELECT id FROM invoices WHERE booking_id = :b', ['b' => $before]), 'Erreur');
        $this->db->run("UPDATE invoices SET issued_at = :a WHERE invoice_type = 'credit_note' AND booking_id = :b", ['a' => self::utc('2031-03-18 10:00'), 'b' => $before]);
        self::assertSame($this->number($before), $j->page('2031-03', $now)['old_credits'][0]['ticket']);
    }

    public function testPageShowsWhoWhatAndHow(): void
    {
        $this->ticket(9000, '2031-03-01 10:00', '2031-03-01 10:00');
        $p = $this->journal->page('2031-09', self::at('2031-03-01 20:00'));
        self::assertSame(['2031-03', 'Mars 2031', null, null], [$p['month'], $p['label'], $p['prev'], $p['next']]);
        $line = $p['rows']['2031-03-01']['lines'][0];
        self::assertSame(['Zoé, Visé', 'Canapé 2-3 places', 'Cash', 9000], [$line['who'], $line['what'], $line['method'], $line['cents']]);
        self::assertSame([2100 => 9000], $p['todo'][0]['rates']);
    }
}
