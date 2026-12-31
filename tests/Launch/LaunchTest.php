<?php

declare(strict_types=1);

namespace Keepnew\Tests\Launch;

use Keepnew\Booking\BookingEditService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Launch\FormerClients;
use Keepnew\Launch\Welcome;
use Keepnew\Launch\WelcomeNotifier;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\SendingPause;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use PHPUnit\Framework\TestCase;

/**
 * Réglages → Lancement : e-mail de bienvenue (une fois par client) et relance
 * étalée des anciens clients. Tout est annulé à la fin de chaque test.
 */
final class LaunchTest extends TestCase
{
    private Database $db;
    private \PDO $pdo;
    private NotificationService $notifications;
    private Welcome $welcome;
    private FormerClients $former;
    /** @var list<array{to:string, subject:string, body:string}> */
    private array $sent = [];
    public bool $fail = false;
    private int $n = 0;

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $this->pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->db = new Database($this->pdo);
        $mailer = new class ($this->sent, $this) implements MailerInterface {
            /** @param list<array<string, string>> $sent */
            public function __construct(private array &$sent, private readonly LaunchTest $test)
            {
            }

            public function send(string $to, string $subject, string $htmlBody): string
            {
                if ($this->test->fail) {
                    throw new \RuntimeException('Boîte pleine');
                }
                $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $htmlBody];

                return 'test-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, new NullSmsProvider(), new Config(['app' => ['url' => 'https://booking.test']]));
        $catalog = new CatalogRepository($this->db);
        $this->notifications->registerEntityNotifier('launch', new WelcomeNotifier(
            $this->db, $this->notifications, new SubscriptionService($this->db, $catalog, new BookingEditService($this->db, $catalog)), 'https://booking.test',
        ));
        $this->welcome = new Welcome($this->db, $this->notifications);
        $this->former = new FormerClients($this->db, $this->notifications);

        $this->pdo->beginTransaction();
        // Seuls les clients de ce test comptent.
        $this->db->run("UPDATE customers SET email = CONCAT('x', id, '@demo.invalid')");
        $this->db->run('DELETE FROM launch_recipients');
        $this->db->run("DELETE FROM settings WHERE `key` LIKE 'launch.welcome%' OR `key` LIKE 'messages.%'");
        $this->db->run("UPDATE notification_events SET is_active = 1 WHERE event_key IN ('winback', 'maintenance_reminder') OR event_key LIKE 'launch\\_%'");
        $this->db->run("UPDATE notification_templates t JOIN notification_events e ON e.id = t.event_id SET t.is_active = 1
                         WHERE t.channel = 'email' AND (e.event_key IN ('winback', 'maintenance_reminder') OR e.event_key LIKE 'launch\\_%')");
        SendingPause::forget();
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        SendingPause::forget();
    }

    /** @param array<string, mixed> $more */
    private function client(string $first, array $more = []): int
    {
        return $this->db->insert('customers', $more + [
            'first_name' => $first, 'last_name' => 'Lancement', 'email' => 'lancement-' . bin2hex(random_bytes(5)) . '@exemple.be', 'phone' => '0470000000',
        ]);
    }

    /** Une commande d'une prestation. `$at` en heure de Bruxelles. */
    private function visit(int $customer, string $at, string $status = 'scheduled', ?int $subscription = null): int
    {
        $utc = (new \DateTimeImmutable($at, new \DateTimeZone(Clock::DISPLAY_TZ)))->setTimezone(new \DateTimeZone('UTC'));
        $service = $this->service();
        $booking = $this->db->insert('bookings', [
            'reference' => 'LC-' . bin2hex(random_bytes(4)) . ++$this->n, 'customer_id' => $customer,
            'status' => ['scheduled' => 'confirmed', 'cancelled' => 'cancelled'][$status] ?? 'completed',
            'total_cents' => 13500, 'manage_token' => bin2hex(random_bytes(24)), 'subscription_id' => $subscription,
        ]);
        $job = $this->db->insert('jobs', [
            'booking_id' => $booking, 'mode' => 'onsite', 'status' => $status,
            'scheduled_start' => $utc->format('Y-m-d H:i:s'), 'scheduled_end' => $utc->modify('+2 hours')->format('Y-m-d H:i:s'),
        ]);
        $this->db->insert('booking_items', [
            'booking_id' => $booking, 'job_id' => $job, 'service_id' => $service, 'mode' => 'onsite', 'quantity' => 1,
            'unit_price_cents' => 13500, 'line_total_cents' => 13500, 'label_snapshot' => 'Canapé 3 places',
        ]);

        return $booking;
    }

    private function service(): int
    {
        return (int) $this->db->scalar(
            'SELECT s.id FROM services s JOIN service_categories sc ON sc.id = s.category_id WHERE sc.rebook_after_days > 0 ORDER BY sc.rebook_after_days DESC, s.id LIMIT 1',
        );
    }

    private function afterDays(): int
    {
        return (int) $this->db->scalar('SELECT sc.rebook_after_days FROM services s JOIN service_categories sc ON sc.id = s.category_id WHERE s.id = :s', ['s' => $this->service()]);
    }

    private function subscription(int $customer): int
    {
        return $this->db->insert('subscriptions', [
            'customer_id' => $customer, 'service_id' => $this->service(), 'label' => 'Nettoyage complet auto', 'total_cleanings' => 6,
            'start_date' => date('Y-m-d'), 'manage_token' => bin2hex(random_bytes(24)), 'status' => 'active',
        ]);
    }

    /** @return array<int, array<string, mixed>> */
    private function list(): array
    {
        return array_column($this->welcome->recipients(), null, 'id');
    }

    private function at(string $day, string $hour): \DateTimeImmutable
    {
        return new \DateTimeImmutable($day . ' ' . $hour, new \DateTimeZone(Clock::DISPLAY_TZ));
    }

    // ------------------------------------------------------------------
    // Bienvenue
    // ------------------------------------------------------------------

    public function testEachClientGetsTheRightVersionOnce(): void
    {
        $one = $this->client('Une');
        $this->visit($one, '+20 days 09:00');
        $many = $this->client('Plusieurs');
        $a = $this->visit($many, '+12 days 08:30');
        $this->visit($many, '+40 days 14:00');
        $sub = $this->client('Abonnée');
        $s = $this->subscription($sub);
        foreach ([15, 45, 75, 105] as $d) {
            $this->visit($sub, "+{$d} days 10:00", 'scheduled', $s);
        }
        // Personne à qui écrire : annulé, passé, sans e-mail, lien déjà reçu.
        $this->visit($this->client('Annulé'), '+9 days 09:00', 'cancelled');
        $this->visit($this->client('Passée'), '-9 days 09:00', 'completed');
        $this->visit($this->client('Sans', ['email' => '']), '+9 days 09:00');
        $told = $this->client('Prévenue');
        $this->db->insert('notifications_log', [
            'booking_id' => $this->visit($told, '+9 days 09:00'), 'event_key' => 'booking_confirmed', 'channel' => 'email', 'recipient' => 'x@exemple.be', 'status' => 'sent',
        ]);

        $list = $this->list();
        self::assertEqualsCanonicalizing([$one, $many, $sub], array_keys($list));
        self::assertSame(Welcome::ONE, $list[$one]['event']);
        self::assertSame(Welcome::SEVERAL, $list[$many]['event']);
        self::assertSame(Welcome::SUBSCRIPTION, $list[$sub]['event']);
        self::assertStringStartsWith('1 rendez-vous, le ', $list[$one]['detail']);
        self::assertStringStartsWith('2 rendez-vous, premier le ', $list[$many]['detail']);
        self::assertStringStartsWith('Abonnement, 4 passages, prochain le ', $list[$sub]['detail']);
        self::assertTrue(Welcome::pending($this->db));

        self::assertSame(3, $this->welcome->send());
        self::assertCount(3, $this->sent);
        self::assertFalse(Welcome::pending($this->db));
        self::assertSame(['sent'], array_values(array_unique(array_column($this->list(), 'status'))));
        $byTo = array_column($this->sent, 'body', 'to');
        $mail = fn (int $c): string => $byTo[(string) $this->db->scalar('SELECT email FROM customers WHERE id = :c', ['c' => $c])];
        self::assertStringContainsString('Gérer ma réservation', $mail($one));
        self::assertStringContainsString('135', $mail($one));
        self::assertStringContainsString('Vos 2 rendez-vous', $mail($many));
        self::assertStringContainsString('à 8 h 30', $mail($many));
        self::assertStringContainsString('https://booking.test/rdv/' . $this->db->scalar('SELECT manage_token FROM bookings WHERE id = :b', ['b' => $a]), $mail($many));
        self::assertStringContainsString('Prochains passages', $mail($sub));
        self::assertStringContainsString('Et 1 autre passage, visible', $mail($sub));
        self::assertStringContainsString('Voir mon abonnement', $mail($sub));
        foreach ($this->sent as $m) {
            self::assertStringContainsString('/assets/logo-email.png', $m['body']);
            self::assertDoesNotMatchRegularExpression('/\{\{|l\'eau|électricité/u', $m['body']);
        }

        // Rechargement de la page, tâche planifiée, nouveau rendez-vous : jamais un deuxième e-mail.
        $this->visit($one, '+60 days 09:00');
        self::assertSame(0, $this->welcome->send());
        self::assertSame(0, $this->welcome->process());
        self::assertCount(3, $this->sent);

        // Un client importé ensuite peut encore le recevoir.
        $late = $this->client('Tardive');
        $this->visit($late, '+30 days 09:00');
        self::assertSame('new', $this->list()[$late]['status']);
        self::assertSame(1, $this->welcome->send());
        self::assertCount(4, $this->sent);
    }

    public function testAnEmailCaughtByTestModeDoesNotCount(): void
    {
        $log = fn (array $row): int => $this->db->insert('notifications_log', $row + ['channel' => 'email', 'recipient' => 'x@exemple.be', 'status' => 'sent']);
        // Encodés pendant le mode test : l'e-mail est parti à l'adresse de test, pas chez eux.
        $visit = $this->client('Test');
        $log(['booking_id' => $this->visit($visit, '+9 days 09:00'), 'event_key' => 'booking_confirmed', 'provider_ref' => 'test:<abc@brevo>']);
        $sub = $this->client('Abonnée');
        $s = $this->subscription($sub);
        $this->visit($sub, '+15 days 10:00', 'scheduled', $s);
        $log(['subscription_id' => $s, 'event_key' => 'subscription_welcome', 'provider_ref' => 'test:<def@brevo>']);
        // Vraiment prévenue, avant ou après un essai.
        $told = $this->client('Prévenue');
        $b = $this->visit($told, '+9 days 09:00');
        $log(['booking_id' => $b, 'event_key' => 'booking_confirmed', 'provider_ref' => 'test:<ghi@brevo>']);
        $log(['booking_id' => $b, 'event_key' => 'booking_confirmed', 'provider_ref' => '<jkl@brevo>']);

        self::assertEqualsCanonicalizing([$visit, $sub], array_keys($this->list()));
        self::assertSame(2, $this->welcome->send());
        self::assertSame(0, $this->welcome->send());
        self::assertCount(2, $this->sent);
    }

    public function testAnUntickedClientReceivesNothing(): void
    {
        $a = $this->client('Oui');
        $this->visit($a, '+20 days 09:00');
        $b = $this->client('Non');
        $this->visit($b, '+21 days 09:00');

        self::assertTrue($this->welcome->choose($b, false));
        self::assertSame('skipped', $this->list()[$b]['status']);
        self::assertTrue($this->welcome->choose($b, true));
        self::assertSame('new', $this->list()[$b]['status']);
        $this->welcome->choose($b, false);
        self::assertSame(1, $this->welcome->send());
        self::assertCount(1, $this->sent);
        self::assertSame('skipped', $this->list()[$b]['status']);

        // Une fois l'e-mail parti, décocher ne change plus rien.
        self::assertFalse($this->welcome->choose($a, false));
        self::assertSame('sent', $this->list()[$a]['status']);
    }

    public function testAFailedEmailIsKeptAndCanBeSentAgain(): void
    {
        $a = $this->client('Échec');
        $this->visit($a, '+20 days 09:00');
        $this->fail = true;
        $this->welcome->send();
        self::assertSame('failed', $this->list()[$a]['status']);
        self::assertSame('Boîte pleine', $this->list()[$a]['error']);
        self::assertSame(0, $this->welcome->process(), 'pas de nouvel essai sans demande');

        $this->fail = false;
        self::assertSame(1, $this->welcome->retry());
        self::assertSame('sent', $this->list()[$a]['status']);
        self::assertCount(1, $this->sent);
    }

    public function testACancelledVisitIsNotAnnounced(): void
    {
        $a = $this->client('Annule');
        $b = $this->visit($a, '+20 days 09:00');
        $this->db->run("INSERT INTO launch_recipients (customer_id, status) VALUES (:c, 'queued')", ['c' => $a]);
        $this->db->run("UPDATE bookings SET status = 'cancelled' WHERE id = :b", ['b' => $b]);
        self::assertSame(0, $this->welcome->process());
        self::assertSame([], $this->sent);
        self::assertSame([], $this->list());
    }

    // ------------------------------------------------------------------
    // Relance des anciens clients
    // ------------------------------------------------------------------

    public function testWhoIsRelaunchedAndWithWhichMessage(): void
    {
        $due = $this->afterDays() + 40;
        $gone = $this->former->awayDays() + 30;
        $late = $this->client('Entretien');
        $this->visit($late, "-{$due} days 10:00", 'completed');
        $away = $this->client('Absente');
        $this->visit($away, "-{$gone} days 10:00", 'completed');
        $recent = $this->client('Récente');
        $this->visit($recent, '-20 days 10:00', 'completed');
        $booked = $this->client('Réservée');
        $this->visit($booked, "-{$due} days 10:00", 'completed');
        $this->visit($booked, '+8 days 10:00');
        $out = $this->client('Désinscrite', ['unsubscribed_at' => '2026-01-01 10:00:00']);
        $this->visit($out, "-{$due} days 10:00", 'completed');
        $subscribed = $this->client('Abonnée');
        $this->visit($subscribed, "-{$due} days 10:00", 'completed');
        $this->subscription($subscribed);
        // Deux fiches, même adresse : un seul e-mail.
        $twin = $this->client('Double', ['email' => (string) $this->db->scalar('SELECT email FROM customers WHERE id = :c', ['c' => $late])]);
        $this->visit($twin, '-' . ($due + 5) . ' days 10:00', 'completed');

        $got = array_column($this->former->candidates(), 'kind', 'customer_id');
        self::assertSame([$late => 'maintenance', $away => 'winback'], $got);

        // Message coupé : ce groupe ne compte plus.
        $this->db->run("UPDATE notification_events SET is_active = 0 WHERE event_key = 'winback'");
        self::assertSame([$late], array_column($this->former->candidates(), 'customer_id'));
    }

    public function testTheRelaunchIsSpreadOverWorkingHours(): void
    {
        $due = $this->afterDays() + 40;
        $all = [];
        for ($i = 0; $i < 12; $i++) {
            $all[] = $c = $this->client('Ancienne' . $i);
            $this->visit($c, '-' . ($due + $i) . ' days 10:00', 'completed');
        }
        $monday = (new \DateTimeImmutable('next monday'))->format('Y-m-d');
        $day = static fn (int $n): string => (new \DateTimeImmutable($monday))->modify("+{$n} days")->format('Y-m-d');
        // Les envois du test sont datés de maintenant : on les date du jour simulé.
        $run = function (string $d, string $hour): int {
            $n = $this->former->run($this->at($d, $hour));
            $this->db->run('UPDATE notifications_log SET scheduled_at = :t WHERE followup_id IS NOT NULL AND scheduled_at <= :now', [
                't' => $this->at($d, $hour)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), 'now' => gmdate('Y-m-d H:i:s', time() + 5),
            ]);

            return $n;
        };

        self::assertSame(0, $run($monday, '12:00'), 'pas programmée');
        SendingPause::resume($this->db);
        SendingPause::setCatchup($this->db, 5, $day(1));
        self::assertSame(0, $run($monday, '12:00'), 'avant le premier jour');
        self::assertSame(0, $run($day(1), '08:59'), 'avant 9 h');
        self::assertSame(0, $run($day(1), '19:00'), 'après 19 h');
        self::assertSame(0, $run($day(6), '12:00'), 'le dimanche');
        SendingPause::pause($this->db);
        self::assertSame(0, $run($day(1), '12:00'), 'envois en pause');
        SendingPause::resume($this->db);
        SendingPause::setCatchup($this->db, 5, $day(1));

        $state = $this->former->state();
        self::assertSame(12, $state['left']);
        self::assertSame($day(3), $state['end'], '12 clients à 5 par jour : mardi, mercredi, jeudi');

        // Un premier à 9 h, le reste au fil de la journée, jamais plus de 5.
        self::assertSame(1, $run($day(1), '09:00'));
        self::assertSame(0, $run($day(1), '09:05'));
        self::assertGreaterThan(0, $run($day(1), '13:00'));
        $run($day(1), '18:30');
        self::assertCount(5, $this->sent);
        self::assertSame(0, $run($day(1), '18:55'));

        // Une ancienne cliente réserve entre-temps : elle n'est plus relancée.
        $next = $this->former->candidates()[0]['customer_id'];
        $this->visit($next, '+8 days 10:00');
        $run($day(2), '18:30');
        self::assertCount(10, $this->sent);
        $run($day(3), '18:30');
        self::assertCount(11, $this->sent);
        self::assertCount(11, array_unique(array_column($this->sent, 'to')), 'un seul e-mail par client');
        self::assertNotContains($this->db->scalar('SELECT email FROM customers WHERE id = :c', ['c' => $next]), array_column($this->sent, 'to'));

        // Terminé : la relance s'arrête seule.
        self::assertSame(0, SendingPause::catchupPerDay($this->db));
        $state = $this->former->state();
        self::assertTrue($state['done']);
        self::assertSame(11, $state['sent']);
        // Et les relances automatiques ne réécrivent pas aussitôt aux mêmes.
        $this->notifications->remindMaintenance();
        $this->notifications->remindWinback();
        self::assertCount(11, $this->sent);
    }

    public function testReturningOfferIsInTheEmail(): void
    {
        $c = $this->client('Retour');
        $this->visit($c, '-' . ($this->former->awayDays() + 30) . ' days 10:00', 'completed');
        $this->db->run("INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES ('winback.offer', '−15 % sur votre prochain nettoyage', 'string', 'messages', 'x'),
                          ('winback.coupon_code', 'RETOUR15', 'string', 'messages', 'x') ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        SendingPause::resume($this->db);
        SendingPause::setCatchup($this->db, 5, '2026-01-01');
        self::assertSame(1, $this->former->run($this->at((new \DateTimeImmutable('next monday'))->format('Y-m-d'), '12:00')));
        self::assertStringContainsString('RETOUR15', $this->sent[0]['body']);
        self::assertStringContainsString('Ne plus recevoir ces e-mails', $this->sent[0]['body']);
        self::assertSame(1500, (int) $this->db->scalar("SELECT discount_value FROM coupons WHERE code = 'RETOUR15'"));
    }

    public function testLastDaySkipsSundays(): void
    {
        $now = new \DateTimeImmutable('2027-01-11 10:00', new \DateTimeZone(Clock::DISPLAY_TZ));
        self::assertSame('2027-01-28', FormerClients::lastDay(513, 40, '2027-01-14', 0, $now));
        self::assertSame('2027-01-14', FormerClients::lastDay(40, 40, '2027-01-14', 0, $now));
        self::assertSame('2027-01-18', FormerClients::lastDay(121, 40, '2027-01-14', 0, $now), 'pas le dimanche 17');
        self::assertNull(FormerClients::lastDay(0, 40, '2027-01-14', 0, $now));
        self::assertSame('2027-01-12', FormerClients::lastDay(5, 40, '2027-01-11', 0, $now->setTime(20, 0)), 'journée finie');
    }
}
