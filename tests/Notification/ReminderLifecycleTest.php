<?php

declare(strict_types=1);

namespace Keepnew\Tests\Notification;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use PHPUnit\Framework\TestCase;

/**
 * Cycle de vie des rappels et des messages liés au planning, contre une vraie
 * base (KN_TEST_DSN, comme BookingFlowTest).
 *
 * Les trois défauts corrigés, chacun couvert ici :
 *   - un rendez-vous annulé recevait quand même ses rappels ;
 *   - un rendez-vous déplacé gardait ses rappels à l'ancienne heure ;
 *   - une demande planifiée ensuite par l'équipe ne recevait ni confirmation
 *     ni rappel.
 */
final class ReminderLifecycleTest extends TestCase
{
    private Database $db;
    private BookingService $bookings;
    private CartService $cart;
    private NotificationService $notifications;
    /** @var list<array{channel:string, to:string, subject:string, body:string}> */
    private array $sent = [];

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
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }

        $this->db = new Database($pdo);
        // Libère les créneaux pris par les passages précédents de ce test
        // (clients « Nina Rappel ») : sinon ils finissent par occuper les
        // créneaux visés par les autres tests.
        $this->db->run(
            "UPDATE jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
                SET j.status = 'cancelled', b.status = 'cancelled'
              WHERE c.first_name = 'Nina' AND c.last_name = 'Rappel' AND c.email LIKE 'rappel-%@keepnew.be'
                AND j.status IN ('scheduled','en_route','in_progress')",
        );
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $this->cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);

        $sent = &$this->sent;
        $mailer = new class ($sent) implements MailerInterface {
            /** @param list<array<string, string>> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(string $to, string $subject, string $htmlBody): string
            {
                $this->sent[] = ['channel' => 'email', 'to' => $to, 'subject' => $subject, 'body' => $htmlBody];

                return 'test-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };
        $sms = new class ($sent) implements SmsProviderInterface {
            /** @param list<array<string, string>> $sent */
            public function __construct(private array &$sent)
            {
            }

            public function send(string $to, string $message): string
            {
                $this->sent[] = ['channel' => 'sms', 'to' => $to, 'subject' => '', 'body' => $message];

                return 'test-' . count($this->sent);
            }

            public function name(): string
            {
                return 'test';
            }
        };

        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), $mailer, $sms, new Config(['app' => ['url' => 'https://booking.test']]));
        $this->bookings = new BookingService($this->db, $this->cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);
    }

    /** Délais des deux modèles de rappel (e-mail 2 jours, SMS 2 h, valeurs par défaut). */
    private function reminderOffsets(): array
    {
        $rows = $this->db->select(
            "SELECT t.channel, t.offset_minutes FROM notification_templates t
               JOIN notification_events e ON e.id = t.event_id WHERE e.event_key = 'appointment_reminder'",
        );
        $out = [];
        foreach ($rows as $r) {
            $out[$r['channel']] = (int) $r['offset_minutes'];
        }

        return $out;
    }

    /**
     * Réservation confirmée à `$start` (UTC) ; un technicien et une minute
     * tirés au hasard pour ne pas entrer en conflit avec les exécutions
     * précédentes sur la même base.
     */
    private function book(\DateTimeImmutable &$start, bool $withSlot = true): int
    {
        // La base de test garde les réservations des exécutions précédentes :
        // un créneau déjà pris se décale de quelques minutes et on réessaie.
        for ($attempt = 0; ; $attempt++) {
            $token = $this->cart->create();
            $this->cart->addItem($token, 4, 'onsite', 21, [], 1); // canapé 3 places
            try {
                $result = $this->bookings->createFromCart(
                    $token,
                    ['first_name' => 'Nina', 'last_name' => 'Rappel', 'email' => 'rappel-' . uniqid() . '@keepnew.be', 'phone' => '+32 470 00 00 00'],
                    ['street' => 'Rue des Tests', 'number' => '7', 'postal_code' => '4000', 'city' => 'Liège', 'lat' => 50.64, 'lng' => 5.57],
                    $withSlot ? ['onsite' => ['start_utc' => $start->format('Y-m-d H:i:s'), 'technician_id' => random_int(1, 5)]] : [],
                    ['water_access' => 'yes'],
                );

                return (int) $result['booking_id'];
            } catch (\Keepnew\Core\Exception\HttpException $e) {
                if ($attempt >= 20) {
                    throw $e;
                }
                $start = $start->modify('+' . random_int(150, 400) . ' minutes');
            }
        }
    }

    private function randomStart(int $daysAhead): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('today', new \DateTimeZone('UTC')))
            ->modify("+{$daysAhead} days")
            ->setTime(random_int(6, 14), random_int(0, 59));
    }

    /** @return list<array<string, mixed>> */
    private function logs(int $bookingId, ?string $event = null): array
    {
        return $this->db->select(
            'SELECT * FROM notifications_log WHERE booking_id = :b' . ($event !== null ? ' AND event_key = :k' : '') . ' ORDER BY id',
            $event !== null ? ['b' => $bookingId, 'k' => $event] : ['b' => $bookingId],
        );
    }

    public function testEachChannelGetsItsOwnDelay(): void
    {
        $start = $this->randomStart(200);
        $bookingId = $this->book($start);
        $offsets = $this->reminderOffsets();

        // Trois jours avant le rendez-vous : les deux rappels sont à venir.
        $stats = $this->notifications->reconcileReminders($bookingId, $start->modify('-3 days'));
        self::assertSame(2, $stats['created']);

        $byChannel = [];
        foreach ($this->logs($bookingId, 'appointment_reminder') as $log) {
            $byChannel[$log['channel']] = $log;
        }
        self::assertSame($start->modify("{$offsets['email']} minutes")->format('Y-m-d H:i:s'), $byChannel['email']['scheduled_at']);
        self::assertSame($start->modify("{$offsets['sms']} minutes")->format('Y-m-d H:i:s'), $byChannel['sms']['scheduled_at']);
        self::assertSame($start->format('Y-m-d H:i:s'), $byChannel['sms']['anchor_at']);

        // Rejouer ne crée rien de plus.
        self::assertSame(0, $this->notifications->reconcileReminders($bookingId, $start->modify('-3 days'))['created']);

        // Délai SMS modifié dans l'admin (2 h → 1 jour) : le rappel est reprogrammé.
        $smsTpl = (int) $byChannel['sms']['template_id'];
        $this->db->run('UPDATE notification_templates SET offset_minutes = -1440 WHERE id = :id', ['id' => $smsTpl]);
        try {
            $stats = $this->notifications->reconcileReminders($bookingId, $start->modify('-3 days'));
            self::assertSame(1, $stats['updated']);
            $sms = $this->db->selectOne('SELECT scheduled_at FROM notifications_log WHERE id = :id', ['id' => (int) $byChannel['sms']['id']]);
            self::assertSame($start->modify('-1 day')->format('Y-m-d H:i:s'), $sms['scheduled_at']);
        } finally {
            $this->db->run('UPDATE notification_templates SET offset_minutes = :o WHERE id = :id', ['o' => $offsets['sms'], 'id' => $smsTpl]);
        }
    }

    public function testCancelledBookingGetsNoReminder(): void
    {
        $start = $this->randomStart(210);
        $bookingId = $this->book($start);
        $this->notifications->reconcileReminders($bookingId, $start->modify('-3 days'));
        self::assertCount(2, array_filter($this->logs($bookingId, 'appointment_reminder'), static fn ($l) => $l['status'] === 'queued'));

        $this->bookings->cancelById($bookingId, null);

        foreach ($this->logs($bookingId, 'appointment_reminder') as $log) {
            self::assertSame('skipped', $log['status'], 'Un rappel est resté en file après annulation.');
        }

        // Filet de sécurité à l'envoi : même un rappel remis en file à la main
        // n'est pas envoyé pour une réservation annulée.
        $this->db->run(
            "UPDATE notifications_log SET status = 'queued', scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE
              WHERE booking_id = :b AND event_key = 'appointment_reminder'",
            ['b' => $bookingId],
        );
        $this->sent = [];
        $this->notifications->dispatchDue(500);
        self::assertSame([], array_filter($this->sent, static fn ($m) => str_contains($m['body'], 'rappel') || str_contains($m['subject'], 'Rappel')));
    }

    public function testMovedAppointmentGetsRemindersForTheNewTimeAndOneMovedMessage(): void
    {
        // Assez proche pour que l'horizon des rappels inclue le rendez-vous
        // avec l'horloge réelle (afterScheduleChange n'injecte pas d'heure).
        $start = $this->randomStart(3);
        $bookingId = $this->book($start);
        $this->notifications->reconcileReminders($bookingId);
        $before = array_filter($this->logs($bookingId, 'appointment_reminder'), static fn ($l) => $l['status'] === 'queued');
        self::assertNotEmpty($before);

        // Deux déplacements successifs dans le planning.
        foreach ([1, 2] as $hours) {
            $previous = $this->bookings->nextAppointmentStart($bookingId);
            $this->db->run(
                'UPDATE jobs SET scheduled_start = scheduled_start + INTERVAL 1 HOUR, scheduled_end = scheduled_end + INTERVAL 1 HOUR,
                                 arrival_from = arrival_from + INTERVAL 1 HOUR, arrival_to = arrival_to + INTERVAL 1 HOUR
                  WHERE booking_id = :b',
                ['b' => $bookingId],
            );
            $this->bookings->afterScheduleChange($bookingId, $previous);
        }
        $newStart = $start->modify('+2 hours')->format('Y-m-d H:i:s');

        $reminders = $this->logs($bookingId, 'appointment_reminder');
        foreach ($reminders as $log) {
            if ($log['status'] === 'queued') {
                self::assertSame($newStart, $log['anchor_at'], 'Un rappel en file vise encore l\'ancien horaire.');
            }
        }
        self::assertNotEmpty(array_filter($reminders, static fn ($l) => $l['status'] === 'queued'));

        // Un seul « rendez-vous déplacé » en attente, malgré deux déplacements.
        $moved = array_filter($this->logs($bookingId, 'booking_rescheduled'), static fn ($l) => $l['status'] === 'queued' && $l['channel'] === 'email');
        self::assertCount(1, $moved);

        // Changer de technicien sans changer l'heure ne prévient personne.
        $previous = $this->bookings->nextAppointmentStart($bookingId);
        $this->bookings->afterScheduleChange($bookingId, $previous);
        self::assertCount(1, array_filter($this->logs($bookingId, 'booking_rescheduled'), static fn ($l) => $l['status'] === 'queued' && $l['channel'] === 'email'));

        // Le message, une fois dû, annonce la nouvelle date avec l'adresse.
        $this->db->run(
            "UPDATE notifications_log SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE booking_id = :b AND event_key = 'booking_rescheduled' AND status = 'queued'",
            ['b' => $bookingId],
        );
        $this->sent = [];
        $this->notifications->dispatchDue(500);
        $mail = array_values(array_filter($this->sent, static fn ($m) => str_contains($m['subject'], 'déplacé')));
        self::assertCount(1, $mail);
        self::assertStringContainsString('Rue des Tests 7, 4000 Liège', $mail[0]['body']);
        // Les prestations du rendez-vous sont disponibles pour les modèles.
        self::assertNotSame('', $this->notifications->context($bookingId)['job']['services']);
    }

    public function testDateChangedByTheCustomerIsAnnouncedRightAway(): void
    {
        $start = $this->randomStart(10);
        $bookingId = $this->book($start);
        $token = (string) $this->db->scalar('SELECT manage_token FROM bookings WHERE id = :id', ['id' => $bookingId]);
        $this->sent = [];

        // Page « Mon rendez-vous » : le client choisit une autre date.
        $moved = $start->modify('+1 day');
        for ($attempt = 0; ; $attempt++) {
            try {
                $this->bookings->schedule($token, ['onsite' => ['start_utc' => $moved->format('Y-m-d H:i:s'), 'technician_id' => random_int(1, 5)]]);
                break;
            } catch (\Keepnew\Core\Exception\HttpException $e) {
                if ($attempt >= 20) {
                    throw $e;
                }
                $moved = $moved->modify('+' . random_int(150, 400) . ' minutes');
            }
        }

        // Pas de délai de regroupement : l'e-mail part tout de suite.
        $logs = array_values(array_filter($this->logs($bookingId, 'booking_rescheduled'), static fn ($l) => $l['channel'] === 'email'));
        self::assertCount(1, $logs);
        self::assertSame('sent', $logs[0]['status']);
        self::assertCount(1, array_filter($this->sent, static fn ($m) => str_contains($m['subject'], 'déplacé')));
    }

    public function testRequestPlannedByTheTeamIsConfirmedAndReminded(): void
    {
        $unused = $this->randomStart(3);
        $bookingId = $this->book($unused, false);
        self::assertSame('pending', $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]));

        $start = $this->randomStart(3);
        $previous = $this->bookings->nextAppointmentStart($bookingId);
        self::assertNull($previous);
        $this->db->run(
            "UPDATE jobs SET status = 'scheduled', technician_id = :t, scheduled_start = :s, scheduled_end = :s + INTERVAL 2 HOUR,
                             arrival_from = :s, arrival_to = :s + INTERVAL 2 HOUR WHERE booking_id = :b",
            ['t' => random_int(1, 5), 's' => $start->format('Y-m-d H:i:s'), 'b' => $bookingId],
        );
        $this->sent = [];
        $this->bookings->afterScheduleChange($bookingId, $previous);

        self::assertSame('confirmed', $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]));
        // Un e-mail et un SMS de confirmation.
        $confirmed = array_values(array_filter($this->logs($bookingId, 'booking_confirmed'), static fn ($l) => $l['channel'] === 'email'));
        self::assertCount(1, $confirmed);
        self::assertCount(2, $this->logs($bookingId, 'booking_confirmed'));
        self::assertSame('sent', $confirmed[0]['status']);
        self::assertNotEmpty(array_filter($this->logs($bookingId, 'appointment_reminder'), static fn ($l) => $l['status'] === 'queued'));
        // Pas de « déplacé » pour une première planification.
        self::assertSame([], $this->logs($bookingId, 'booking_rescheduled'));
    }

    public function testReminderTooLateIsNotSentRightAfterBooking(): void
    {
        // Rendez-vous dans 90 minutes : le rappel e-mail (2 jours) et le SMS
        // (2 h) sont déjà « passés » ; le client vient de recevoir sa
        // confirmation, on ne lui envoie pas un « rappel » dans la foulée.
        $start = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify('+90 minutes')->setTime(
            (int) (new \DateTimeImmutable('now +90 minutes', new \DateTimeZone('UTC')))->format('H'),
            random_int(0, 59),
        );
        if ($start <= new \DateTimeImmutable('now +10 minutes', new \DateTimeZone('UTC'))) {
            $start = $start->modify('+1 hour');
        }
        $bookingId = $this->book($start);
        $this->notifications->reconcileReminders($bookingId);
        $offsets = $this->reminderOffsets();
        $expectedSms = $start->modify("{$offsets['sms']} minutes") > new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        self::assertCount($expectedSms ? 1 : 0, $this->logs($bookingId, 'appointment_reminder'));
    }

    public function testCartIsKeptForLaterWhileTheBookingPageIsMissing(): void
    {
        $token = $this->cart->create();
        $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
        $email = 'panier-' . uniqid() . '@keepnew.be';
        // Numéro unique : une seule relance par personne et par semaine.
        $phone = '0470 ' . str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        self::assertTrue($this->cart->captureContact($token, $email, 'Lou', $phone, '4000'));
        $cartId = (int) $this->db->scalar('SELECT id FROM carts WHERE token = :t', ['t' => $token]);
        $this->db->run('UPDATE carts SET contact_captured_at = UTC_TIMESTAMP() - INTERVAL 2 HOUR WHERE id = :id', ['id' => $cartId]);
        $page = (string) $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.booking_page_url'");
        try {
            // Page de réservation pas encore renseignée : on attend, sans écarter le panier.
            $this->db->run("UPDATE settings SET `value` = '' WHERE `key` = 'company.booking_page_url'");
            $this->notifications->remindAbandonedCarts();
            self::assertNull($this->db->scalar('SELECT reminded_at FROM carts WHERE id = :id', ['id' => $cartId]));

            // Renseignée : la relance part au passage suivant, avec le lien de reprise.
            $this->db->run("UPDATE settings SET `value` = 'https://keepnew.be/rendez-vous-en-ligne' WHERE `key` = 'company.booking_page_url'");
            $this->notifications->remindAbandonedCarts();
            $mail = array_values(array_filter($this->sent, static fn (array $m): bool => $m['to'] === $email));
            self::assertCount(1, $mail);
            self::assertStringContainsString('https://keepnew.be/rendez-vous-en-ligne?kn_cart=' . $token, $mail[0]['body']);

            // RGPD : les coordonnées ne servaient qu'à la relance, elles sont
            // effacées dès l'envoi ; le panier (prestations, code postal) reste.
            self::assertSame(
                ['email' => null, 'first_name' => null, 'phone' => null, 'postal_code' => '4000'],
                $this->db->selectOne('SELECT email, first_name, phone, postal_code FROM carts WHERE id = :id', ['id' => $cartId]),
            );
            self::assertSame(0, (int) $this->db->scalar(
                "SELECT COUNT(*) FROM notifications_log WHERE cart_id = :id AND recipient <> 'effacé (RGPD)'",
                ['id' => $cartId],
            ));
            self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM cart_items WHERE cart_id = :id', ['id' => $cartId]));

            // Plus personne à relancer : le bouton de test n'envoie plus rien.
            $r = $this->notifications->remindCartNow($cartId);
            self::assertSame(0, $r['sent']);
        } finally {
            $this->db->run("UPDATE settings SET `value` = :v WHERE `key` = 'company.booking_page_url'", ['v' => $page]);
        }
    }

    public function testCartContactsAreErasedSevenDaysAfterTheReminder(): void
    {
        $mk = function (string $who): array {
            $token = $this->cart->create();
            $this->cart->addItem($token, 4, 'onsite', 21, [], 1);
            $email = $who . '-' . uniqid() . '@keepnew.be';
            $this->cart->captureContact($token, $email, 'Lou', '0470 11 22 33', '4000');

            return [(int) $this->db->scalar('SELECT id FROM carts WHERE token = :t', ['t' => $token]), $email];
        };
        [$old] = $mk('relance-ancienne');
        [$recent] = $mk('relance-recente');
        [$silent] = $mk('sans-relance');
        $this->db->run('UPDATE carts SET reminded_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE id = :id', ['id' => $old]);
        $this->db->run('UPDATE carts SET reminded_at = UTC_TIMESTAMP() - INTERVAL 6 DAY WHERE id = :id', ['id' => $recent]);
        $this->db->run('UPDATE carts SET contact_captured_at = UTC_TIMESTAMP() - INTERVAL 8 DAY WHERE id = :id', ['id' => $silent]);
        $logId = $this->db->insert('notifications_log', [
            'cart_id' => $old, 'event_key' => 'cart_abandoned', 'channel' => 'email', 'recipient' => 'x@keepnew.be', 'status' => 'sent',
        ]);

        self::assertGreaterThanOrEqual(2, $this->cart->forgetStaleContacts());

        $row = fn (int $id): array => $this->db->selectOne('SELECT email, first_name, phone FROM carts WHERE id = :id', ['id' => $id]);
        self::assertSame(['email' => null, 'first_name' => null, 'phone' => null], $row($old), 'relancé il y a 8 jours : effacé');
        self::assertSame(['email' => null, 'first_name' => null, 'phone' => null], $row($silent), 'saisi il y a 8 jours sans relance : effacé');
        self::assertNotNull($row($recent)['email'], 'relancé il y a 6 jours : gardé, le lien de reprise vit encore');
        self::assertSame('effacé (RGPD)', $this->db->scalar('SELECT recipient FROM notifications_log WHERE id = :id', ['id' => $logId]));
    }

    /** Prestation créée dans l'admin sans date : pas de rendez-vous, prête pour le lien. */
    private function adminBooking(): array
    {
        return $this->bookings->createByAdmin(
            null,
            ['first_name' => 'Léa', 'last_name' => 'Lien', 'email' => 'lien-' . uniqid() . '@keepnew.be', 'phone' => '+32 470 11 22 33'],
            'onsite',
            null,
            ['street' => 'Rue des Tests', 'number' => '9', 'postal_code' => '4000', 'city' => 'Liège', 'lat' => 50.64, 'lng' => 5.57],
            [['service_id' => 4, 'variant_id' => 21, 'quantity' => 1]],
        );
    }

    public function testAdminBookingWaitsForTheCustomerAndTheLinkIsSentOnce(): void
    {
        $created = $this->adminBooking();
        $bookingId = (int) $created['booking_id'];
        self::assertSame('pending', $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]));
        self::assertSame('unscheduled', $this->db->scalar('SELECT status FROM jobs WHERE id = :id', ['id' => $created['job_id']]));

        $this->sent = [];
        $this->notifications->sendBookingLink($bookingId, ['email']);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('/rdv/' . $created['manage_token'], $this->sent[0]['body']);
        self::assertNotNull($this->db->scalar('SELECT link_sent_at FROM bookings WHERE id = :id', ['id' => $bookingId]));

        // Trois jours plus tard sans choix : une seule relance, par e-mail.
        $later = new \DateTimeImmutable('+4 days', new \DateTimeZone('UTC'));
        $this->sent = [];
        self::assertGreaterThanOrEqual(1, $this->notifications->remindBookingLinks($later));
        $reminders = array_values(array_filter($this->sent, static fn ($m) => str_contains($m['body'], $created['manage_token'])));
        self::assertCount(1, $reminders);
        self::assertSame('email', $reminders[0]['channel']);
        $this->sent = [];
        $this->notifications->remindBookingLinks($later);
        self::assertSame([], array_filter($this->sent, static fn ($m) => str_contains($m['body'], $created['manage_token'])));
    }

    public function testNoLinkReminderOnceTheDateIsChosen(): void
    {
        $created = $this->adminBooking();
        $bookingId = (int) $created['booking_id'];
        $this->notifications->sendBookingLink($bookingId, ['email']);

        $start = $this->randomStart(210);
        for ($attempt = 0; ; $attempt++) {
            try {
                $this->bookings->schedule($created['manage_token'], ['onsite' => ['start_utc' => $start->format('Y-m-d H:i:s'), 'technician_id' => random_int(1, 5)]]);
                break;
            } catch (\Keepnew\Core\Exception\HttpException $e) {
                if ($attempt >= 20) {
                    throw $e;
                }
                $start = $start->modify('+' . random_int(150, 400) . ' minutes');
            }
        }
        self::assertSame('confirmed', $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]));

        $this->sent = [];
        $this->notifications->remindBookingLinks(new \DateTimeImmutable('+4 days', new \DateTimeZone('UTC')));
        self::assertSame([], array_filter($this->sent, static fn ($m) => str_contains($m['body'], $created['manage_token'])));
    }

    public function testConfirmationUsesTheCommonLayoutAndAShortSmsLink(): void
    {
        $start = $this->randomStart(4);
        $bookingId = $this->book($start);
        $this->sent = [];
        $this->notifications->trigger('booking_confirmed', $bookingId);

        $mails = array_values(array_filter($this->sent, static fn ($m) => $m['channel'] === 'email'));
        $sms = array_values(array_filter($this->sent, static fn ($m) => $m['channel'] === 'sms'));
        self::assertNotEmpty($mails);
        self::assertStringContainsString('L&#039;équipe Keepnew', $mails[0]['body']);
        self::assertStringContainsString('Gérer ma réservation', $mails[0]['body']);
        self::assertStringContainsString('/agenda', $mails[0]['body']);
        self::assertStringStartsWith('C\'est confirmé : ', $mails[0]['subject']);

        self::assertCount(1, $sms);
        self::assertLessThanOrEqual(160, mb_strlen($sms[0]['body']), $sms[0]['body']);
        // À domicile : l'heure choisie, sans fourchette d'arrivée, et l'annonce
        // du SMS de départ du technicien dans l'e-mail.
        $local = \Keepnew\Support\Clock::toDisplay($start);
        $smsHour = 'à ' . (int) $local->format('G') . 'h' . ((int) $local->format('i') > 0 ? $local->format('i') : '');
        self::assertStringContainsString(', ' . $smsHour . '.', $sms[0]['body']);
        self::assertStringNotContainsString('entre', $sms[0]['body']);
        self::assertStringNotContainsString(' entre ', $mails[0]['subject']);
        self::assertStringContainsString('Vous recevrez un SMS quand le technicien partira chez vous.', $mails[0]['body']);
        self::assertSame(1, preg_match('#booking\.test/r/([A-Z0-9]{5})#', $sms[0]['body'], $m), $sms[0]['body']);
        $link = $this->notifications->links()->find($m[1]);
        self::assertNotNull($link);
        self::assertSame($bookingId, (int) $link['booking_id']);
        self::assertSame('manage', $link['kind']);
        // Même lien d'un message à l'autre.
        self::assertSame($m[1], $this->notifications->links()->code('manage', $bookingId));
    }

    public function testCompletedJobSchedulesOneReviewRequestForADelightedCustomer(): void
    {
        $start = $this->randomStart(2);
        $bookingId = $this->book($start);
        $this->db->run("UPDATE jobs SET status = 'completed' WHERE booking_id = :b", ['b' => $bookingId]);
        $this->db->run("INSERT INTO booking_satisfaction (booking_id, face, rated_at) VALUES (:b, 'top', UTC_TIMESTAMP())", ['b' => $bookingId]);

        $this->notifications->trigger('job_completed', $bookingId);
        $this->notifications->trigger('job_completed', $bookingId);
        $reviews = array_values(array_filter($this->logs($bookingId, 'review_request'), static fn ($l) => $l['channel'] === 'email'));
        self::assertCount(1, $reviews, 'une seule demande d\'avis par commande');
        self::assertSame('queued', $reviews[0]['status']);
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $reviews[0]['scheduled_at']);
        // « C'est terminé » est désactivé : rien ne part à la fin.
        self::assertSame([], array_filter($this->logs($bookingId, 'job_completed'), static fn ($l) => $l['status'] === 'sent'));

        // Le bouton de la fiche avance la demande programmée.
        $this->sent = [];
        self::assertTrue($this->notifications->sendReviewRequestNow($bookingId));
        self::assertSame('sent', $this->db->scalar('SELECT status FROM notifications_log WHERE id = :id', ['id' => (int) $reviews[0]['id']]));
        self::assertCount(1, array_filter($this->sent, static fn ($m) => $m['channel'] === 'email'));
    }

    public function testMaintenanceReminderIsSentOnceWhenTheCategoryDelayIsReached(): void
    {
        $start = $this->randomStart(5);
        $bookingId = $this->book($start);
        $days = (int) $this->db->scalar(
            'SELECT sc.rebook_after_days FROM services s JOIN service_categories sc ON sc.id = s.category_id WHERE s.id = 4',
        );
        self::assertGreaterThan(0, $days);
        $this->db->run(
            "UPDATE jobs SET status = 'completed', scheduled_start = UTC_TIMESTAMP() - INTERVAL :d DAY - INTERVAL 2 DAY WHERE booking_id = :b",
            ['d' => $days, 'b' => $bookingId],
        );
        $this->db->run("UPDATE bookings SET status = 'completed' WHERE id = :b", ['b' => $bookingId]);

        $this->sent = [];
        $this->notifications->remindMaintenance();
        $logs = array_values(array_filter($this->logs($bookingId, 'maintenance_reminder'), static fn ($l) => $l['channel'] === 'email'));
        self::assertCount(1, $logs);
        self::assertSame('sent', $logs[0]['status'], (string) $logs[0]['error']);
        $mail = array_values(array_filter($this->sent, static fn ($m) => $m['channel'] === 'email' && str_contains($m['body'], 'Reprendre le même rendez-vous')));
        self::assertNotEmpty($mail);
        self::assertStringContainsString('Ne plus recevoir ces e-mails', $mail[0]['body']);

        // Deuxième passage du cron : rien de plus.
        $this->notifications->remindMaintenance();
        self::assertCount(1, array_filter($this->logs($bookingId, 'maintenance_reminder'), static fn ($l) => $l['channel'] === 'email'));
    }

    public function testMaintenanceCatchUpIsSpreadAndOnlyAfterResume(): void
    {
        $start = $this->randomStart(5);
        $bookingId = $this->book($start);
        $days = (int) $this->db->scalar(
            'SELECT sc.rebook_after_days FROM services s JOIN service_categories sc ON sc.id = s.category_id WHERE s.id = 4',
        );
        // Échéance dépassée depuis 90 jours : hors de la fenêtre des relances normales.
        $this->db->run(
            "UPDATE jobs SET status = 'completed', scheduled_start = UTC_TIMESTAMP() - INTERVAL :d DAY - INTERVAL 90 DAY WHERE booking_id = :b",
            ['d' => $days, 'b' => $bookingId],
        );
        $this->db->run("UPDATE bookings SET status = 'completed' WHERE id = :b", ['b' => $bookingId]);
        $customerId = (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $bookingId]);
        $emails = fn (): int => count(array_filter($this->logs($bookingId, 'maintenance_reminder'), static fn ($l) => $l['channel'] === 'email'));
        $tuesday10h = new \DateTimeImmutable('next tuesday 09:00', new \DateTimeZone('UTC'));

        \Keepnew\Notification\SendingPause::forget();
        try {
            $this->notifications->remindMaintenance();
            self::assertSame(0, $emails(), 'relance normale : échéance trop ancienne');

            \Keepnew\Notification\SendingPause::pause($this->db);
            $this->notifications->catchUpMaintenance($tuesday10h);
            self::assertSame(0, $emails(), 'rien pendant la pause');

            \Keepnew\Notification\SendingPause::resume($this->db);
            \Keepnew\Notification\SendingPause::setCatchup($this->db, 300);
            $ids = array_map(static fn ($r) => (int) $r['customer_id'], $this->notifications->maintenanceCatchupCandidates((string) \Keepnew\Notification\SendingPause::activeSince($this->db)));
            self::assertContains($customerId, $ids);

            // Dimanche ou la nuit : rien.
            $this->notifications->catchUpMaintenance(new \DateTimeImmutable('next sunday 10:00', new \DateTimeZone('UTC')));
            $this->notifications->catchUpMaintenance($tuesday10h->setTime(21, 0));
            self::assertSame(0, $emails());

            for ($i = 0; $i < 100 && $emails() === 0; $i++) {
                if ($this->notifications->catchUpMaintenance($tuesday10h) === 0 && \Keepnew\Notification\SendingPause::catchupPerDay($this->db) === 0) {
                    break;
                }
            }
            self::assertSame(1, $emails());
            self::assertNotContains($customerId, array_map(static fn ($r) => (int) $r['customer_id'], $this->notifications->maintenanceCatchupCandidates((string) \Keepnew\Notification\SendingPause::activeSince($this->db))));
            $this->notifications->catchUpMaintenance($tuesday10h);
            self::assertSame(1, $emails(), 'une seule relance par client');
        } finally {
            $this->db->run("DELETE FROM settings WHERE `key` IN ('messages.paused', 'messages.paused_at', 'messages.active_since', 'messages.catchup_per_day')");
            \Keepnew\Notification\SendingPause::forget();
        }
    }

    public function testEmptyVariablesDoNotLeaveStrayPunctuation(): void
    {
        self::assertSame('Merci, c\'est confirmé.', \Keepnew\Notification\EmailComposer::tidy('Merci , c\'est confirmé.'));
        self::assertSame('À mardi.', \Keepnew\Notification\EmailComposer::tidy('À mardi, .'));
        self::assertSame('Cela fait un moment', \Keepnew\Notification\EmailComposer::tidy(', cela fait un moment'));
    }

    public function testPrepTipsAreGroupedByServiceWithCommonTipsAtTheEnd(): void
    {
        $prise = 'Une prise électrique à quelques mètres.';
        $this->db->run('UPDATE services SET prep_tips = :t WHERE id = 4', ['t' => "Dégagez le canapé.\n- " . $prise]);
        $this->db->run('UPDATE services SET prep_tips = :t WHERE id = 5', ['t' => "Retirez les draps.\n" . $prise]);
        $this->db->run('UPDATE services SET prep_tips = :t WHERE id = 1', ['t' => "Videz le véhicule.\n" . $prise]);
        try {
            // Une prestation : un seul groupe, sans titre.
            self::assertSame([['title' => '', 'tips' => ['Retirez les draps.', $prise]]], $this->notifications->prepTips([['service_id' => 5]]));

            // Deux prestations : un groupe par prestation, dans l'ordre, puis le commun.
            self::assertSame([
                ['title' => 'Nettoyage matelas', 'tips' => ['Retirez les draps.']],
                ['title' => 'Nettoyage canapé', 'tips' => ['Dégagez le canapé.']],
                ['title' => 'Pour les deux', 'tips' => [$prise]],
            ], $this->notifications->prepTips([['service_id' => 5], ['service_id' => 4], ['service_id' => 5]]));

            $three = $this->notifications->prepTips([['service_id' => 4], ['service_id' => 5], ['service_id' => 1]]);
            self::assertSame('Pour toutes les prestations', $three[3]['title']);

            // Rendu e-mail : sous-titres et numérotation continue.
            $html = \Keepnew\Notification\EmailLayout::tips('À préparer', [['title' => 'Matelas', 'tips' => ['A']], ['title' => 'Canapé', 'tips' => ['B']]], true);
            self::assertStringContainsString('Matelas', $html);
            self::assertStringContainsString('>2</div>', $html);
        } finally {
            $this->db->run('UPDATE services SET prep_tips = NULL WHERE id IN (1, 4, 5)');
        }
    }
}
