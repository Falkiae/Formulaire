<?php

declare(strict_types=1);

namespace Keepnew\Tests\Notification;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Booking\HoldService;
use Keepnew\Booking\SeriesNotifier;
use Keepnew\Booking\SeriesService;
use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/** « Notifications au client » coupées par le bureau, pour un rendez-vous ou toute une série. */
final class ClientMuteTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private BookingService $bookings;
    private SeriesService $series;
    private NotificationService $notifications;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);
        $this->series = new SeriesService($this->db, $this->bookings, new SubscriptionService($this->db, $catalog, new BookingEditService($this->db, $catalog)), $this->notifications);
        $this->notifications->registerEntityNotifier('series', new SeriesNotifier($this->series, $this->db, 'https://booking.example.test'));
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private function book(bool $notify): int
    {
        return $this->bookings->createByAdmin(null, [
            'first_name' => 'Julie', 'last_name' => 'Muette', 'email' => 'muet-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00',
        ], 'onsite', null, ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'], [['service_id' => $this->seats, 'quantity' => 1]], [], $notify)['booking_id'];
    }

    /** Dans quatre jours : les rappels sont encore à venir. */
    private function fixDate(int $bookingId, bool $confirmed = true): void
    {
        $day = new \DateTimeImmutable('+4 days', new \DateTimeZone('UTC'));
        $this->db->run(
            "UPDATE jobs SET status = 'scheduled', technician_id = :t, scheduled_start = :s, scheduled_end = :e, arrival_from = :f WHERE booking_id = :b",
            ['t' => $this->tech['karim'], 's' => $day->format('Y-m-d 08:00:00'), 'e' => $day->format('Y-m-d 09:30:00'), 'f' => $day->format('Y-m-d 08:00:00'), 'b' => $bookingId],
        );
        if ($confirmed) {
            $this->db->run("UPDATE bookings SET status = 'confirmed' WHERE id = :b", ['b' => $bookingId]);
        }
    }

    /** @return list<string> messages partis ou en attente */
    private function messages(int $bookingId): array
    {
        return array_column($this->db->select(
            "SELECT DISTINCT event_key FROM notifications_log WHERE booking_id = :b AND status IN ('queued', 'sent') AND event_key NOT LIKE 'tracking_%' ORDER BY event_key",
            ['b' => $bookingId],
        ), 'event_key');
    }

    public function testMutedBookingSendsNothingButItsDocuments(): void
    {
        $id = $this->book(false);
        $this->fixDate($id, false);
        self::assertTrue(ClientMute::booking($this->db, $id));
        $this->bookings->afterScheduleChange($id, null);
        foreach (['booking_confirmed', 'booking_rescheduled', 'technician_en_route', 'job_completed', 'review_request'] as $event) {
            $this->notifications->trigger($event, $id);
        }
        $this->notifications->reconcileReminders($id);
        self::assertSame([], $this->messages($id));
        self::assertTrue(ClientMute::always(NotificationService::INVOICE_ISSUED));
        self::assertFalse(ClientMute::blocks($this->db, ['event_key' => NotificationService::INVOICE_ISSUED, 'booking_id' => $id]));
        self::assertTrue(ClientMute::blocks($this->db, ['event_key' => 'booking_confirmed', 'booking_id' => $id]));
    }

    /** Par défaut, rien ne change : confirmation et rappels. */
    public function testOtherBookingsAreStillTold(): void
    {
        $id = $this->book(true);
        $this->fixDate($id, false);
        $this->bookings->afterScheduleChange($id, null);
        self::assertContains('booking_confirmed', $this->messages($id));
        self::assertContains('appointment_reminder', $this->messages($id));
    }

    public function testSwitchingOffDropsTheRemindersAndSwitchingOnBringsThemBack(): void
    {
        $id = $this->book(true);
        $this->fixDate($id);
        $this->notifications->reconcileReminders($id);
        self::assertSame(['appointment_reminder'], $this->messages($id));

        ClientMute::setBooking($this->db, $id, false);
        $this->notifications->clientMuteChanged([$id], false);
        self::assertSame([], $this->messages($id));

        ClientMute::setBooking($this->db, $id, true);
        $this->notifications->clientMuteChanged([$id], true);
        self::assertSame(['appointment_reminder'], $this->messages($id));
    }

    /** Envoyer son lien au client, c'est vouloir qu'il reçoive ses messages. */
    public function testSendingTheLinkSwitchesNotificationsOn(): void
    {
        $id = $this->book(false);
        $this->notifications->sendBookingLink($id, ['email']);
        self::assertFalse(ClientMute::booking($this->db, $id));
    }

    public function testMutedSeriesCoversEveryDateAndFutureOnes(): void
    {
        $first = $this->book(false);
        $rule = $this->series->validate([
            'every_n' => 3, 'every_unit' => 'week', 'month_mode' => 'nth', 'first_date' => '2031-01-13', 'arrival_time' => '09:00',
            'technician_id' => $this->tech['karim'], 'end_mode' => 'count', 'count' => 3,
        ]);
        $s = $this->series->createFrom($first, $rule, SeriesService::rowsFrom('', SeriesService::datesFor($rule)), null);
        self::assertTrue($this->series->muted($s['id']));
        $ids = $this->series->upcomingIds($s['id']);
        self::assertCount(3, $ids);
        foreach ($ids as $id) {
            self::assertTrue(ClientMute::booking($this->db, $id));
            $this->notifications->reconcileReminders($id);
            self::assertSame([], $this->messages($id));
        }
        $this->series->notify('series_updated', $s['id']);
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE series_id = :s AND status IN ('queued', 'sent')", ['s' => $s['id']]));

        // Un seul rendez-vous réactivé, puis toute la série.
        ClientMute::setBooking($this->db, $ids[0], true);
        self::assertTrue(ClientMute::booking($this->db, $ids[1]));
        $this->series->setNotify($s['id'], true);
        self::assertFalse($this->series->muted($s['id']));
        self::assertFalse(ClientMute::booking($this->db, $ids[1]));
        self::assertTrue($this->series->notify('series_updated', $s['id']));
    }
}
