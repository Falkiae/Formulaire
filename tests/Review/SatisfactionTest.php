<?php

declare(strict_types=1);

namespace Keepnew\Tests\Review;

use Keepnew\Customer\CustomerRepository;
use Keepnew\Notification\NotificationService;
use Keepnew\Review\SatisfactionService;
use Keepnew\Support\Clock;
use Keepnew\Tests\Invoice\InvoicingTestCase;

/**
 * Les trois visages : seule la réponse « Ravi » demande un avis, au bon
 * moment, une fois par an et par client.
 */
final class SatisfactionTest extends InvoicingTestCase
{
    private SatisfactionService $satisfaction;
    private int $user;

    protected function setUp(): void
    {
        parent::setUp();
        if (!SatisfactionService::enabled($this->db)) {
            self::markTestSkipped('Migration 033 non importée.');
        }
        $this->db->run("DELETE FROM settings WHERE `key` IN ('review.before_hour', 'review.evening_hour', 'review.morning_hour')");
        // Seules les demandes de ce test partent (tout est annulé à la fin).
        $this->db->run("UPDATE notifications_log SET status = 'skipped' WHERE status = 'queued'");
        $this->satisfaction = new SatisfactionService($this->db, $this->notifications);
        $this->user = $this->db->insert('users', ['email' => 'face-' . bin2hex(random_bytes(4)) . '@example.test', 'password_hash' => 'x', 'first_name' => 'Karim', 'last_name' => 'Test', 'role' => 'admin']);
    }

    /** Une prestation terminée il y a `$ago` heures. */
    private function closed(int $ago = 0, array $o = []): int
    {
        $b = $this->booking(9000, 'cash', $o);
        if (isset($o['customer'])) {
            $this->db->run('UPDATE bookings SET customer_id = :c WHERE id = :b', ['c' => $o['customer'], 'b' => $b]);
        }
        $this->visit($b, 'completed', $ago, $o['technician'] ?? null);

        return $b;
    }

    private function visit(int $booking, string $status, int $ago = 0, ?int $technician = null): int
    {
        $job = $this->db->insert('jobs', [
            'booking_id' => $booking, 'status' => $status, 'scheduled_start' => gmdate('Y-m-d H:i:s', time() - $ago * 3600 - 5400),
            'scheduled_end' => gmdate('Y-m-d H:i:s', time() - $ago * 3600), 'technician_id' => $technician,
        ]);
        if ($status === 'completed') {
            $this->db->run(
                "INSERT INTO booking_status_history (booking_id, job_id, new_status, created_at) VALUES (:b, :j, 'completed', TIMESTAMPADD(HOUR, :h, NOW()))",
                ['b' => $booking, 'j' => $job, 'h' => -$ago],
            );
        }

        return $job;
    }

    /** @return list<array<string, mixed>> */
    private function reviews(int $booking): array
    {
        return $this->db->select("SELECT * FROM notifications_log WHERE booking_id = :b AND event_key = 'review_request' AND channel = 'email' ORDER BY id", ['b' => $booking]);
    }

    private function customerOf(int $booking): int
    {
        return (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $booking]);
    }

    private static function utc(string $local): \DateTimeImmutable
    {
        return Clock::fromDisplay($local);
    }

    public function testMorningJobsAskTheSameEveningOthersTheNextMorning(): void
    {
        $at = fn (string $end, string $now): string => Clock::toDisplay($this->satisfaction->sendAt(self::utc($end), self::utc($now)))->format('Y-m-d H:i');

        self::assertSame('2027-01-12 19:00', $at('2027-01-12 10:42:00', '2027-01-12 10:43:00'));
        self::assertSame('2027-01-12 19:00', $at('2027-01-12 12:59:00', '2027-01-12 13:20:00'));
        self::assertSame('2027-01-13 10:00', $at('2027-01-12 13:00:00', '2027-01-12 13:01:00'));
        self::assertSame('2027-01-13 10:00', $at('2027-01-12 18:30:00', '2027-01-12 18:31:00'));
        // Noté le soir après 19 h, ou deux jours plus tard : jamais dans le passé.
        self::assertSame('2027-01-13 10:00', $at('2027-01-12 10:42:00', '2027-01-12 21:00:00'));
        self::assertSame('2027-01-14 19:00', $at('2027-01-12 10:42:00', '2027-01-14 09:00:00'));
        // Changement d'heure : toujours 10 h chez nous.
        self::assertSame('2027-03-28 10:00', $at('2027-03-27 16:00:00', '2027-03-27 16:01:00'));

        $this->db->run("INSERT INTO settings (`key`, value, updated_at) VALUES ('review.before_hour', '15', UTC_TIMESTAMP()), ('review.evening_hour', '20', UTC_TIMESTAMP()), ('review.morning_hour', '9', UTC_TIMESTAMP())");
        self::assertSame('2027-01-12 20:00', $at('2027-01-12 14:10:00', '2027-01-12 14:11:00'));
        self::assertSame('2027-01-13 09:00', $at('2027-01-12 15:10:00', '2027-01-12 15:11:00'));
    }

    public function testNothingIsAskedUntilTheCustomerIsRatedDelighted(): void
    {
        $b = $this->closed();
        $this->notifications->trigger('job_completed', $b);
        self::assertSame([], $this->reviews($b));

        $this->satisfaction->rate($b, 'ok', $this->user);
        self::assertSame([], $this->reviews($b));

        $this->satisfaction->rate($b, 'top', $this->user);
        $this->satisfaction->rate($b, 'top', $this->user);
        $rows = $this->reviews($b);
        self::assertCount(1, $rows, 'une seule demande, même touché deux fois');
        self::assertSame('queued', $rows[0]['status']);
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $rows[0]['scheduled_at']);

        // Finalement un souci : la demande est annulée, le bureau est prévenu.
        $this->satisfaction->rate($b, 'ko', $this->user, 'result', "  Une tache\nreste.  ");
        self::assertSame('skipped', $this->reviews($b)[0]['status']);
        $issue = array_values(array_filter(SatisfactionService::openIssues($this->db), static fn (array $i): bool => $i['booking_id'] === $b));
        self::assertCount(1, $issue);
        self::assertSame('Résultat : « Une tache reste. »', $issue[0]['problem']);
        self::assertStringStartsWith('Noté par Karim aujourd\'hui à ', $issue[0]['by']);

        // Réglé au bureau : la ligne disparaît, rien ne part encore.
        $this->satisfaction->resolve($b, $this->user);
        self::assertSame([], array_filter(SatisfactionService::openIssues($this->db), static fn (array $i): bool => $i['booking_id'] === $b));
        self::assertFalse($this->satisfaction->canRate($b), 'réglé au bureau : le technicien ne change plus rien');
        self::assertCount(1, $this->reviews($b));

        // Client finalement ravi : la demande repart.
        $this->satisfaction->rate($b, 'top', $this->user);
        self::assertSame('queued', $this->reviews($b)[1]['status']);
    }

    public function testEveryFaceKeepsACommentThatShowsOnTheCustomerPage(): void
    {
        $tech = $this->db->insert('technicians', ['first_name' => 'Karim', 'last_name' => 'Test', 'user_id' => $this->user]);
        $office = $this->db->insert('users', ['email' => 'bureau-' . bin2hex(random_bytes(4)) . '@example.test', 'password_hash' => 'x', 'first_name' => 'Odile', 'last_name' => 'Test', 'role' => 'admin']);
        $b = $this->closed(0, ['technician' => $tech]);
        $customer = $this->customerOf($b);
        $note = fn (): ?string => $this->satisfaction->find($b)['note'];
        $page = fn (int $except = 0): array => array_values(array_filter(CustomerRepository::notes($this->db, $customer, $except), static fn (array $n): bool => $n['face'] !== null));

        $this->satisfaction->rate($b, 'top', $this->user);
        self::assertSame([], $page(), 'rien d\'écrit, rien sur la fiche');
        $this->satisfaction->comment($b, "  Très content,\n deux chats. ");
        self::assertSame('Très content, deux chats.', $note());
        self::assertSame('queued', $this->reviews($b)[0]['status'], 'la demande d\'avis ne bouge pas');

        // Visage changé, par le technicien ou par le bureau : le commentaire reste, et reste à son nom.
        $this->satisfaction->rate($b, 'ok', $this->user);
        $this->satisfaction->rate($b, 'ko', $office);
        self::assertSame('Très content, deux chats.', $note());
        self::assertSame('Karim', $this->satisfaction->officeCard($b)['note_by']);
        self::assertSame(['Très content, deux chats.', 'Karim', 'ko'], [$page()[0]['body'], $page()[0]['first_name'], $page()[0]['face']]);
        self::assertCount(1, $page(), 'une seule fois, même corrigé');
        self::assertSame([], $page($b), 'déjà affiché sur sa propre fiche prestation');

        $this->satisfaction->rate($b, 'ok', $this->user, '', 'Tache restée.');
        self::assertSame('Tache restée.', $page()[0]['body']);
        $this->satisfaction->comment($b, ' ');
        self::assertNull($note());
        self::assertSame([], $page());
    }

    /** Au rendez-vous suivant, le technicien voit les commentaires et les soucis, pas les notes du bureau. */
    public function testTheNextTechnicianSeesWhatWasSaidBefore(): void
    {
        $tech = $this->db->insert('technicians', ['first_name' => 'Karim', 'last_name' => 'Test', 'user_id' => $this->user]);
        $first = $this->closed(72, ['technician' => $tech]);
        $customer = $this->customerOf($first);
        $next = $this->closed(0, ['customer' => $customer]);
        $seen = fn (): array => SatisfactionService::history($this->db, $customer, $next);

        $this->db->insert('customer_notes', ['customer_id' => $customer, 'author_id' => $this->user, 'body' => 'Note interne du bureau.']);
        self::assertSame([], $seen());

        // Ravi ou Correct sans un mot : rien d'utile à dire.
        $this->satisfaction->rate($first, 'ok', $this->user);
        self::assertSame([], $seen());
        $this->satisfaction->comment($first, 'Parking derrière la maison.');
        self::assertCount(1, $seen());
        self::assertSame(['ok', 'Correct', 'Parking derrière la maison.', ''], array_slice(array_values($seen()[0]), 0, 4));
        self::assertStringContainsString('Karim', $seen()[0]['by']);

        // Un souci se dit même sans commentaire, avec sa suite.
        $this->satisfaction->comment($first, '');
        $this->satisfaction->rate($first, 'ko', $this->user, 'late');
        self::assertSame(['Un souci : retard', ''], [$seen()[0]['title'], $seen()[0]['resolved']]);
        $this->satisfaction->resolve($first, $this->user);
        self::assertStringStartsWith('Réglé par le bureau le ', $seen()[0]['resolved']);

        // Le rendez-vous affiché ne se cite pas lui-même ; un autre client ne voit rien.
        self::assertSame([], SatisfactionService::history($this->db, $customer, $first));
        self::assertSame([], SatisfactionService::history($this->db, $this->customerOf($this->closed())));
    }

    public function testRequestQueuedBeforeTheChangeDoesNotLeaveForUnratedCustomers(): void
    {
        $mail = fn (): int => count(array_filter($this->sent, static fn (array $m): bool => $m['channel'] === 'email'));
        $b = $this->closed();
        $this->notifications->queueReviewRequest($b, Clock::nowUtc()->modify('-1 minute'));
        $before = $mail();
        $this->notifications->dispatchDue();
        self::assertSame('skipped', $this->reviews($b)[0]['status']);
        self::assertSame('Client pas noté « Ravi »', $this->reviews($b)[0]['error']);
        self::assertSame($before, $mail());

        // Ravi, puis le rendez-vous est rouvert : la demande attend aussi.
        $this->satisfaction->rate($b, 'top', $this->user);
        $this->db->run("UPDATE notifications_log SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE booking_id = :b AND status = 'queued'", ['b' => $b]);
        $this->db->run("UPDATE jobs SET status = 'in_progress' WHERE booking_id = :b", ['b' => $b]);
        $this->notifications->dispatchDue();
        self::assertSame('Rendez-vous rouvert', $this->reviews($b)[1]['error']);

        // De nouveau terminé : elle est reprogrammée, et part cette fois.
        $this->db->run("UPDATE jobs SET status = 'completed' WHERE booking_id = :b", ['b' => $b]);
        $this->notifications->trigger('job_completed', $b);
        $this->db->run("UPDATE notifications_log SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE booking_id = :b AND status = 'queued'", ['b' => $b]);
        $this->notifications->dispatchDue();
        self::assertSame('sent', $this->reviews($b)[2]['status']);
        self::assertStringStartsWith('envoyée le ', $this->satisfaction->officeCard($b)['review']);
        self::assertNull($this->satisfaction->officeCard($b)['send']);
    }

    public function testOneRequestAYearPerCustomer(): void
    {
        $first = $this->closed(30);
        $this->satisfaction->rate($first, 'top', $this->user);
        $second = $this->closed(0, ['customer' => $this->customerOf($first)]);
        $this->satisfaction->rate($second, 'top', $this->user);
        self::assertSame([], $this->reviews($second), 'déjà prévue pour l\'autre prestation');

        self::assertTrue($this->satisfaction->sendNow($first));
        $card = $this->satisfaction->officeCard($second);
        self::assertStringStartsWith('non, déjà envoyée le ', $card['review']);
        self::assertSame('Demander quand même', $card['send']);
        self::assertStringContainsString('déjà été sollicité', $this->satisfaction->techCard($second, 1, 'fiche')['sent_line']);

        // Le bureau peut insister.
        self::assertTrue($this->satisfaction->sendNow($second));
        self::assertSame('sent', $this->reviews($second)[0]['status']);

        // Un an plus tard, le client peut être sollicité de nouveau.
        $this->db->run("UPDATE notifications_log SET sent_at = sent_at - INTERVAL 400 DAY, scheduled_at = scheduled_at - INTERVAL 400 DAY WHERE booking_id IN ({$first}, {$second})");
        $third = $this->closed(0, ['customer' => $this->customerOf($first)]);
        $this->satisfaction->rate($third, 'top', $this->user);
        self::assertSame('queued', $this->reviews($third)[0]['status']);
    }

    public function testOfficeCanStopOrForceTheRequest(): void
    {
        $b = $this->closed();
        $this->satisfaction->rate($b, 'top', $this->user);
        self::assertTrue($this->satisfaction->officeCard($b)['stop']);
        $this->satisfaction->block($b);
        self::assertSame('skipped', $this->reviews($b)[0]['status']);
        // Le technicien touche « Ravi » une seconde fois : la décision du bureau tient.
        $this->satisfaction->rate($b, 'top', $this->user);
        self::assertCount(1, $this->reviews($b));
        self::assertSame('non, arrêtée par le bureau', $this->satisfaction->officeCard($b)['review']);

        $ok = $this->closed();
        $this->satisfaction->rate($ok, 'ok', $this->user);
        self::assertTrue($this->satisfaction->sendNow($ok));
        self::assertSame('sent', $this->reviews($ok)[0]['status']);
    }

    public function testCustomerWithoutAddressIsSaidSo(): void
    {
        $b = $this->closed();
        $this->db->run("UPDATE customers SET email = '' WHERE id = :c", ['c' => $this->customerOf($b)]);
        self::assertStringContainsString('pas d\'adresse e-mail', $this->satisfaction->techCard($b, 1, 'fiche')['hint']);
        $this->satisfaction->rate($b, 'top', $this->user);
        self::assertSame([], $this->reviews($b));
        self::assertStringContainsString('pas d\'adresse e-mail', $this->satisfaction->officeCard($b)['review']);

        // Adresse ajoutée ensuite : le bureau peut l'envoyer.
        $this->db->run("UPDATE customers SET email = 'plus-tard@example.test' WHERE id = :c", ['c' => $this->customerOf($b)]);
        self::assertSame('Envoyer maintenant', $this->satisfaction->officeCard($b)['send']);
    }

    public function testTheQuestionIsAskedAfterTheLastVisitAndNotForSubscriptions(): void
    {
        $tech = (int) $this->db->scalar('SELECT id FROM technicians ORDER BY id LIMIT 1');
        $ids = fn (): array => array_column($this->satisfaction->toRate($tech), 'job_id');
        $b = $this->closed(2, ['technician' => $tech]);
        $job = (int) $this->db->scalar('SELECT id FROM jobs WHERE booking_id = :b', ['b' => $b]);
        self::assertContains($job, $ids());
        self::assertTrue($this->satisfaction->canRate($b));

        // Reprise de l'ancien outil (ZH-…) : déjà terminée là-bas, on ne demande rien.
        $ref = $this->db->scalar('SELECT reference FROM bookings WHERE id = :b', ['b' => $b]);
        $this->db->run("UPDATE bookings SET reference = 'ZH-essai' WHERE id = :b", ['b' => $b]);
        self::assertNotContains($job, $ids());
        $this->db->run('UPDATE bookings SET reference = :r WHERE id = :b', ['r' => $ref, 'b' => $b]);

        // Un second rendez-vous est encore à venir : on attend.
        $next = $this->visit($b, 'scheduled', -48, $tech);
        self::assertNull($this->satisfaction->techCard($b, $job, 'fiche'));
        self::assertNotContains($job, $ids());
        $this->db->run("UPDATE jobs SET status = 'cancelled' WHERE id = :j", ['j' => $next]);
        self::assertContains($job, $ids());

        $this->satisfaction->rate($b, 'ok', $this->user);
        self::assertNotContains($job, $ids());

        // Terminé il y a une semaine : plus de question pour le technicien,
        // le bureau peut toujours répondre.
        $old = $this->closed(24 * 7, ['technician' => $tech]);
        self::assertNull($this->satisfaction->techCard($old, 1, 'fiche'));
        self::assertFalse($this->satisfaction->canRate($old));
        self::assertNotNull($this->satisfaction->officeCard($old));
    }
}
