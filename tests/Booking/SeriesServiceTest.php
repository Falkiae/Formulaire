<?php

declare(strict_types=1);

namespace Keepnew\Tests\Booking;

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
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Form\FormRepository;
use Keepnew\Notification\LogMailer;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\NullSmsProvider;
use Keepnew\Notification\TemplateRenderer;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Rendez-vous récurrents (hors abonnement).
 *
 * Les dates (rythme) se testent sans base ; le reste demande KN_TEST_DSN
 * (équipe et prestations du test : voir Sandbox).
 */
final class SeriesServiceTest extends TestCase
{
    use Sandbox;

    private const YEAR = 2031;

    private Database $db;
    private BookingService $bookings;
    private SeriesService $series;
    private NotificationService $notifications;

    private function connect(): void
    {
        $this->db = $this->sandbox();
        $catalog = new CatalogRepository($this->db);
        $resolver = new LineResolver($catalog);
        $calc = new PriceCalculator();
        $pricing = new CartPricingService($this->db, $resolver, new CartPricer($calc));
        $cart = new CartService($this->db, $catalog, $resolver, $calc, $pricing);
        $this->notifications = new NotificationService($this->db, new TemplateRenderer(), new LogMailer(sys_get_temp_dir() . '/keepnew-tests'), new NullSmsProvider(), new Config([]));
        $this->bookings = new BookingService($this->db, $cart, $catalog, $pricing, new HoldService($this->db), new FormRepository($this->db), new \Keepnew\Geo\NominatimGeocoder(), $this->notifications);
        $subs = new SubscriptionService($this->db, $catalog, new BookingEditService($this->db, $catalog));
        $this->series = new SeriesService($this->db, $this->bookings, $subs, $this->notifications);
        $this->notifications->registerEntityNotifier('series', new SeriesNotifier($this->series, $this->db, 'https://booking.example.test'));
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** @return array<string, mixed> */
    private function rule(array $over = []): array
    {
        return $this->series->validate($over + [
            'every_n' => 2, 'every_unit' => 'month', 'month_mode' => 'nth',
            // 2ᵉ mardi de janvier 2031.
            'first_date' => self::YEAR . '-01-14', 'arrival_time' => '09:00', 'technician_id' => $this->tech['karim'],
            'end_mode' => 'count', 'count' => 4,
        ]);
    }

    /** @return array{id:int, count:int, first_job:int, adapted:int} */
    private function create(array $over = [], string $mode = 'onsite', ?string $rowsJson = null): array
    {
        $rule = $this->rule($over);
        $r = $this->bookings->createByAdmin(null, [
            'first_name' => 'Julie', 'last_name' => 'Série', 'email' => 'serie-' . bin2hex(random_bytes(5)) . '@example.test', 'phone' => '0470 00 00 00',
        ], $mode, null, ['street' => 'Rue Haute', 'number' => '3', 'postal_code' => '4600', 'city' => 'Visé'], [['service_id' => $this->seats, 'quantity' => 1]]);

        return $this->series->createFrom($r['booking_id'], $rule, SeriesService::rowsFrom((string) $rowsJson, SeriesService::datesFor($rule)), null);
    }

    /** @return list<string> dates (heure belge) des rendez-vous non annulés */
    private function days(int $id, string $format = 'Y-m-d H:i'): array
    {
        $out = [];
        foreach ($this->series->visits($id) as $v) {
            if ($v['status'] !== 'cancelled') {
                $out[] = \Keepnew\Support\Clock::format(new \DateTimeImmutable($v['scheduled_start'], new \DateTimeZone('UTC')), $format);
            }
        }

        return $out;
    }

    private static function pure(array $over): array
    {
        return $over + ['every_n' => 1, 'every_unit' => 'month', 'month_mode' => 'nth', 'anchor_date' => '2027-01-12', 'arrival_time' => '09:00', 'end_mode' => 'count', 'count' => 6, 'end_date' => null];
    }

    public function testRhythms(): void
    {
        // Celui de la maquette : tous les 2 mois, le 2ᵉ mardi.
        self::assertSame(
            ['2027-01-12', '2027-03-09', '2027-05-11', '2027-07-13', '2027-09-14', '2027-11-09'],
            SeriesService::datesFor(self::pure(['every_n' => 2])),
        );
        self::assertSame('tous les 2 mois, le 2ᵉ mardi à 9 h', SeriesService::rhythm(self::pure(['every_n' => 2])));
        // Le 31 : dernier jour des mois plus courts, sans dériver ensuite.
        self::assertSame(['2027-01-31', '2027-02-28', '2027-03-31', '2027-04-30'], SeriesService::datesFor(self::pure(['month_mode' => 'day', 'anchor_date' => '2027-01-31', 'count' => 4])));
        // Toutes les 4 semaines, jusqu'à une date comprise.
        self::assertSame(['2027-01-12', '2027-02-09', '2027-03-09'], SeriesService::datesFor(self::pure(['every_n' => 4, 'every_unit' => 'week', 'end_mode' => 'date', 'end_date' => '2027-03-09'])));
        self::assertSame('toutes les 4 semaines, le mardi à 9 h 30', SeriesService::rhythm(self::pure(['every_n' => 4, 'every_unit' => 'week', 'arrival_time' => '09:30'])));
        self::assertSame('chaque mois, le dernier vendredi à 14 h', SeriesService::rhythm(self::pure(['anchor_date' => '2027-01-29', 'arrival_time' => '14:00'])));
        // La suite part de la date prévue, jamais d'une date décalée.
        self::assertSame(['2028-01-11', '2028-03-14'], SeriesService::dates(self::pure(['every_n' => 2]), 2, '2027-11-09'));
    }

    public function testValidation(): void
    {
        $this->connect();
        foreach ([['every_n' => 0], ['first_date' => '2020-01-01'], ['first_date' => ''], ['arrival_time' => '25:00'], ['count' => 0], ['count' => 61], ['end_mode' => 'date', 'end_date' => '2030-01-01'], ['technician_id' => $this->tech['ancien']]] as $bad) {
            try {
                $this->rule($bad);
                self::fail('Accepté : ' . json_encode($bad));
            } catch (ValidationException) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testCreationMakesIndependentConfirmedBookingsAtAFixedPrice(): void
    {
        $this->connect();
        $r = $this->create();
        self::assertSame(4, $r['count']);
        self::assertSame(['2031-01-14 09:00', '2031-03-11 09:00', '2031-05-13 09:00', '2031-07-08 09:00'], $this->days($r['id']));

        $visits = $this->series->visits($r['id']);
        self::assertCount(1, array_unique(array_column($visits, 'total_cents')));
        self::assertGreaterThan(0, (int) $visits[0]['total_cents']);
        self::assertCount(4, array_unique(array_column($visits, 'manage_token')));
        self::assertCount(4, array_unique(array_column($visits, 'reference')));
        foreach ($visits as $v) {
            self::assertSame('confirmed', $v['status']);
            self::assertSame($this->tech['karim'], (int) $v['technician_id']);
            self::assertStringStartsWith('KN-', $v['reference']);
            self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM booking_items WHERE booking_id = :b', ['b' => (int) $v['booking_id']]));
        }

        // Une hausse de tarif ne touche pas la série, dates ajoutées comprises.
        $this->db->run('UPDATE service_delivery_modes SET price_cents = price_cents + 5000 WHERE service_id = :s', ['s' => $this->seats]);
        $this->series->addDates($r['id'], SeriesService::rowsFrom('', $this->series->nextDates($this->series->find($r['id']), 2)), null);
        self::assertSame(['2031-09-09 09:00', '2031-11-11 09:00'], array_slice($this->days($r['id']), 4));
        self::assertCount(1, array_unique(array_column($this->series->visits($r['id']), 'total_cents')));
    }

    public function testDaylightSavingKeepsTheSameHour(): void
    {
        $this->connect();
        $r = $this->create(['every_n' => 1, 'every_unit' => 'week', 'first_date' => '2031-03-25', 'count' => 3]);
        self::assertSame(['09:00', '09:00', '09:00'], $this->days($r['id'], 'H:i'));
    }

    public function testHolidayProposesAColleagueAndAFullDayTheNextOne(): void
    {
        $this->connect();
        $this->db->insert('technician_time_off', ['technician_id' => $this->tech['karim'], 'starts_at' => '2031-03-10 22:00:00', 'ends_at' => '2031-03-11 22:00:00', 'reason' => 'test-serie']);
        $r = $this->create();
        self::assertSame(1, $r['adapted']);
        $visits = $this->series->visits($r['id']);
        self::assertSame($this->tech['lucas'], (int) $visits[1]['technician_id']);
        self::assertSame('2031-03-11', $visits[1]['series_date']);

        // Tout le monde absent le 13 mai : jour suivant, le rythme ne bouge pas.
        $work = $this->series->work(json_decode((string) $this->series->find($r['id'])['template'], true));
        foreach ($this->db->select('SELECT id FROM technicians WHERE is_active = 1') as $t) {
            $this->db->insert('technician_time_off', ['technician_id' => (int) $t['id'], 'starts_at' => '2031-08-11 22:00:00', 'ends_at' => '2031-08-12 22:00:00', 'reason' => 'test-serie']);
        }
        $plan = $this->series->plan([['date' => '2031-08-12']], '09:00', $work, $this->tech['karim']);
        self::assertSame('2031-08-13', $plan[0]['date']);
        self::assertSame('2031-08-12', $plan[0]['series_date']);
        self::assertSame('Mardi 12 août complet : jour suivant', $plan[0]['note']);
        // Date choisie à la main : jamais déplacée dans le dos du bureau.
        $fixed = $this->series->plan([['date' => '2031-08-12', 'fixed' => true]], '09:00', $work, $this->tech['karim']);
        self::assertSame(['2031-08-12', 'none', null], [$fixed[0]['date'], $fixed[0]['state'], $fixed[0]['tech_id']]);
    }

    public function testDatesChangedOrRemovedInThePreviewAreKept(): void
    {
        $this->connect();
        $r = $this->create([], 'onsite', (string) json_encode([
            ['date' => '2031-01-14', 'series_date' => '2031-01-14', 'fixed' => false],
            ['date' => '2031-03-12', 'series_date' => '2031-03-11', 'fixed' => true],
            ['date' => '2031-07-08', 'series_date' => '2031-07-08', 'fixed' => false],
        ]));
        self::assertSame(['2031-01-14 09:00', '2031-03-12 09:00', '2031-07-08 09:00'], $this->days($r['id']));
        self::assertSame(['2031-09-09'], $this->series->nextDates($this->series->find($r['id']), 1));
    }

    public function testMoveThisOneAndTheFollowing(): void
    {
        $this->connect();
        $r = $this->create();
        $v = $this->series->visits($r['id']);
        $move = function (string $utc, bool $ok = true) use ($v): callable {
            return function () use ($utc, $ok, $v): array {
                $this->db->run('UPDATE jobs SET scheduled_start = :s, scheduled_end = DATE_ADD(:s2, INTERVAL 60 MINUTE) WHERE id = :j', ['s' => $utc, 's2' => $utc, 'j' => (int) $v[1]['job_id']]);

                return ['ok' => $ok, 'conflict' => !$ok];
            };
        };
        // Refusé par le planning : rien ne bouge, ni celui-ci ni les suivants.
        $before = $this->days($r['id']);
        $out = $this->series->moveWithFollowing((int) $v[1]['booking_id'], $move('2031-03-13 13:00:00', false), null);
        self::assertFalse($out['result']['ok']);
        self::assertSame($before, $this->days($r['id']));

        // Jeudi 13 mars (2ᵉ jeudi) à 14 h : les suivants passent au 2ᵉ jeudi.
        $out = $this->series->moveWithFollowing((int) $v[1]['booking_id'], $move('2031-03-13 13:00:00'), null);
        self::assertSame(2, $out['count']);
        self::assertSame(['2031-01-14 09:00', '2031-03-13 14:00', '2031-05-08 14:00', '2031-07-10 14:00'], $this->days($r['id']));
        self::assertSame('tous les 2 mois, le 2ᵉ jeudi à 14 h', SeriesService::rhythm($this->series->rule($this->series->find($r['id']))));
        // « Modifier la série » part du rythme actuel : le rendez-vous d'avant ne bouge pas.
        $s = $this->series->find($r['id']);
        self::assertCount(3, $this->series->rhythmIds($s));
        $rule = $this->rule(['first_date' => '2031-03-14', 'count' => 3]);
        $this->series->replan($r['id'], $rule, SeriesService::rowsFrom('', SeriesService::datesFor($rule)), null);
        self::assertSame(['2031-01-14 09:00', '2031-03-14 09:00', '2031-05-09 09:00', '2031-07-11 09:00'], $this->days($r['id']));
        // Les liens envoyés au client restent valables.
        self::assertSame(array_column($v, 'manage_token'), array_column($this->series->visits($r['id']), 'manage_token'));
    }

    public function testReplanAddsOrRemovesDates(): void
    {
        $this->connect();
        $r = $this->create();
        $weekly = $this->rule(['every_n' => 4, 'every_unit' => 'week', 'first_date' => '2031-01-15', 'count' => 6]);
        $this->series->replan($r['id'], $weekly, SeriesService::rowsFrom('', SeriesService::datesFor($weekly)), null);
        self::assertSame(['2031-01-15', '2031-02-12', '2031-03-12', '2031-04-09', '2031-05-07', '2031-06-04'], $this->days($r['id'], 'Y-m-d'));

        $short = ['count' => 2] + $weekly;
        $this->series->replan($r['id'], $short, SeriesService::rowsFrom('', SeriesService::datesFor($short)), null);
        self::assertSame(['2031-01-15', '2031-02-12'], $this->days($r['id'], 'Y-m-d'));
        // Les dates en trop disparaissent de la fiche, sans e-mail d'annulation.
        self::assertCount(2, $this->series->visits($r['id']));
        self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log n JOIN bookings b ON b.id = n.booking_id WHERE b.series_id = :s AND n.event_key = 'booking_cancelled'", ['s' => $r['id']]));
        self::assertSame(['2031-03-12'], $this->series->nextDates($this->series->find($r['id']), 1));
    }

    /** Lundi devient dimanche pour toute la série : mêmes rendez-vous, le jour reste même si personne n'y travaille. */
    public function testWholeSeriesMovesToASunday(): void
    {
        $this->connect();
        $r = $this->create(['every_n' => 3, 'every_unit' => 'week', 'first_date' => '2031-01-13', 'count' => 3]);
        self::assertSame(['2031-01-13', '2031-02-03', '2031-02-24'], $this->days($r['id'], 'Y-m-d'));
        $ids = $this->series->upcomingIds($r['id']);

        $sunday = $this->rule(['every_n' => 3, 'every_unit' => 'week', 'first_date' => '2031-01-19', 'count' => 3]);
        $done = $this->series->replan($r['id'], $sunday, SeriesService::rowsFrom('', SeriesService::datesFor($sunday)), null);
        self::assertSame(['2031-01-19 09:00', '2031-02-09 09:00', '2031-03-02 09:00'], $this->days($r['id']));
        self::assertSame($ids, $this->series->upcomingIds($r['id']));
        self::assertSame(0, $done['adapted']);
        self::assertSame([$this->tech['karim']], array_values(array_unique(array_map('intval', array_column($this->db->select(
            'SELECT j.technician_id FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE b.series_id = :s',
            ['s' => $r['id']],
        ), 'technician_id')))));
        self::assertSame('toutes les 3 semaines, le dimanche à 9 h', SeriesService::rhythm($this->series->find($r['id'])));
    }

    public function testCancelOneThenThisAndTheFollowingThenResume(): void
    {
        $this->connect();
        $r = $this->create(['count' => 5]);
        $v = $this->series->visits($r['id']);
        $this->bookings->cancelById((int) $v[1]['booking_id'], null);
        self::assertSame(['2031-01-14', '2031-05-13', '2031-07-08', '2031-09-09'], $this->days($r['id'], 'Y-m-d'));

        self::assertSame(2, $this->series->cancelWithFollowing((int) $v[3]['booking_id'], null));
        self::assertSame(['2031-01-14', '2031-05-13'], $this->days($r['id'], 'Y-m-d'));
        $s = $this->series->find($r['id']);
        self::assertSame(['soon', 'Se termine'], [$this->series->summary($s)['state'], $this->series->summary($s)['state_label']]);
        // Reprise : juste après la dernière date gardée.
        self::assertSame(['2031-07-08'], $this->series->nextDates($s, 1));
    }

    public function testApplyPriceToTheFollowing(): void
    {
        $this->connect();
        $r = $this->create();
        $v = $this->series->visits($r['id']);
        $b = (int) $v[1]['booking_id'];
        self::assertFalse($this->series->infoFor($b)['changed']);
        $this->db->run('UPDATE booking_items SET line_total_cents = 10000, unit_price_cents = 10000 WHERE booking_id = :b', ['b' => $b]);
        $this->db->run('UPDATE bookings SET subtotal_cents = 10000, vat_cents = 2100, total_cents = 12100 WHERE id = :b', ['b' => $b]);
        $info = $this->series->infoFor($b);
        self::assertSame([2, 4, 2, true], [$info['position'], $info['total'], $info['following'], $info['changed']]);

        self::assertSame(2, $this->series->applyToFollowing($b, null)['count']);
        $totals = array_map('intval', array_column($this->series->visits($r['id']), 'total_cents'));
        self::assertSame([(int) $v[0]['total_cents'], 12100, 12100, 12100], $totals);
        self::assertFalse($this->series->infoFor($b)['changed']);
    }

    public function testEndlessSeriesStaysFilledAndStops(): void
    {
        $this->connect();
        $first = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Brussels')))->modify('+400 days')->format('Y-m-d');
        $r = $this->create(['every_n' => 1, 'first_date' => $first, 'end_mode' => 'endless']);
        self::assertGreaterThanOrEqual(6, $r['count']);
        $s = $this->series->find($r['id']);
        self::assertSame('active', $this->series->summary($s)['state']);

        // Il ne reste qu'une date : la tâche planifiée remet la suite.
        $ids = $this->series->upcomingIds($r['id']);
        foreach (array_slice($ids, 1) as $id) {
            $this->db->run("UPDATE bookings SET status = 'cancelled' WHERE id = :b", ['b' => $id]);
            $this->db->run("UPDATE jobs SET status = 'cancelled' WHERE booking_id = :b", ['b' => $id]);
        }
        $this->series->extendEndless();
        self::assertGreaterThanOrEqual(2, count($this->series->upcomingIds($r['id'])));
        $n = count($this->series->upcomingIds($r['id']));
        $this->series->extendEndless();
        self::assertCount($n, $this->series->upcomingIds($r['id']), 'rejouable');

        $this->series->stop($r['id'], null);
        $this->series->extendEndless();
        self::assertSame([], $this->series->upcomingIds($r['id']));
    }

    public function testFinishedSeriesAsksToExtendOnce(): void
    {
        $this->connect();
        $r = $this->create(['count' => 1]);
        $ids = static fn (array $rows): array => array_map('intval', array_column($rows, 'id'));
        self::assertNotContains($r['id'], $ids(SeriesService::finished($this->db)));
        $this->db->run("UPDATE jobs j JOIN bookings b ON b.id = j.booking_id SET j.status = 'completed', b.status = 'completed' WHERE b.series_id = :s", ['s' => $r['id']]);
        self::assertContains($r['id'], $ids(SeriesService::finished($this->db)));
        self::assertSame('done', $this->series->summary($this->series->find($r['id']))['state']);
        $this->series->close($r['id']);
        self::assertNotContains($r['id'], $ids(SeriesService::finished($this->db)));
    }

    public function testWorkshopSeriesTakesABay(): void
    {
        $this->connect();
        $r = $this->create(['count' => 2], 'workshop');
        foreach ($this->db->select('SELECT j.* FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE b.series_id = :s', ['s' => $r['id']]) as $j) {
            self::assertSame('workshop', $j['mode']);
            self::assertNotNull($j['location_id']);
            self::assertNotNull($j['bay_id']);
            self::assertNull($j['arrival_from']);
        }
    }

    public function testOneEmailListsAllTheDates(): void
    {
        $this->connect();
        $r = $this->create();
        self::assertTrue($this->series->notify('series_confirmed', $r['id']));
        $log = $this->db->select('SELECT n.* FROM notifications_log n LEFT JOIN bookings b ON b.id = n.booking_id WHERE n.series_id = :s OR (b.series_id = :s2 AND n.status = \'sent\')', ['s' => $r['id'], 's2' => $r['id']]);
        self::assertCount(1, $log);
        $ctx = (new SeriesNotifier($this->series, $this->db, 'https://booking.example.test'))->context($r['id'], 'series_confirmed');
        self::assertSame('Vos 4 rendez-vous sont fixés', $ctx['series']['fixed_label']);
        self::assertStringContainsString('Rue Haute 3, 4600 Visé', $ctx['series']['place']);
        self::assertStringContainsString('par rendez-vous', implode('', $ctx['_parts']['blocks']));
        self::assertStringContainsString('/rdv/', $ctx['_parts']['button']['url']);
    }

    /** « Prévenir le client ? Non » : rien ne part, ses rappels non plus. */
    public function testCancelWithoutTellingTheClient(): void
    {
        $this->connect();
        foreach ([true, false] as $notify) {
            $r = $this->create();
            $b = (int) $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :j', ['j' => $r['first_job']]);
            $this->db->insert('notifications_log', ['booking_id' => $b, 'event_key' => 'appointment_reminder', 'channel' => 'email', 'recipient' => 'x@example.test', 'status' => 'queued', 'scheduled_at' => self::YEAR . '-01-13 08:00:00']);
            $this->bookings->cancelById($b, null, $notify);
            self::assertSame('cancelled', $this->db->scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $b]));
            self::assertSame($notify ? 1 : 0, (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND event_key = 'booking_cancelled'", ['b' => $b]));
            self::assertSame(0, (int) $this->db->scalar("SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND status = 'queued' AND event_key = 'appointment_reminder'", ['b' => $b]));
        }
    }

    /** La dernière date supprimée ne doit pas être recréée par la tâche planifiée. */
    public function testErasedDateIsNotCreatedAgain(): void
    {
        $this->connect();
        if (!\Keepnew\Admin\EraseService::ready($this->db)) {
            self::markTestSkipped('Migration 038 non importée.');
        }
        $first = (new \DateTimeImmutable('+10 days', new \DateTimeZone('Europe/Brussels')))->format('Y-m-d');
        $r = $this->create(['every_n' => 1, 'first_date' => $first, 'end_mode' => 'endless']);
        $last = $this->db->selectOne('SELECT id, series_date FROM bookings WHERE series_id = :s ORDER BY series_date DESC LIMIT 1', ['s' => $r['id']]);
        (new \Keepnew\Admin\EraseService($this->db, new \Keepnew\Invoice\InvoicePdf($this->db)))->eraseBooking((int) $last['id']);
        self::assertGreaterThan($last['series_date'], $this->series->nextDates($this->series->find($r['id']), 1)[0]);
    }
}
