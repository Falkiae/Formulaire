<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Notification\NotificationService;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Rendez-vous récurrents (hors abonnement).
 *
 *  - Une série = un rythme (« tous les 2 mois, le 2ᵉ mardi à 9 h »), une fin
 *    (nombre, date ou sans fin) et une commande type.
 *  - Chaque date est un rendez-vous normal : planning, app technicien,
 *    rappels, page client, paiement et facture fonctionnent tels quels.
 *  - Le prix est fixé à la création : la commande type garde les prestations
 *    et les montants, une hausse de tarif ne touche pas une série en cours.
 *  - `bookings.series_date` retient la date voulue par le rythme, même si le
 *    rendez-vous a été décalé : la suite se calcule toujours à partir d'elle.
 *  - « Sans fin » : les 6 prochains mois sont toujours remplis, la tâche
 *    planifiée ajoute la suite.
 *  - Un seul e-mail par action, jamais un par date.
 */
final class SeriesService
{
    /** Au plus autant de dates créées d'un coup. */
    public const MAX_DATES = 60;

    /** Horizon toujours rempli d'une série « sans fin ». */
    private const ENDLESS_MONTHS = 6;

    /** Un rendez-vous complet cherche une place les jours suivants. */
    private const MAX_SHIFT_DAYS = 6;

    private const UPCOMING = "b.status IN ('pending','confirmed') AND j.status IN ('unscheduled','scheduled')";

    public function __construct(
        private readonly Database $db,
        private readonly BookingService $bookings,
        private readonly SubscriptionService $subscriptions,
        private readonly NotificationService $notifications,
    ) {
        $this->utilities = new Utilities($db);
    }

    private readonly Utilities $utilities;

    /** La migration 031 est-elle importée ? */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'bookings', 'series_id');
    }

    // --- Rythme -----------------------------------------------------------------

    /**
     * Contrôle le rythme saisi.
     *
     * @param array<string, mixed> $in every_n, every_unit, month_mode, first_date,
     *        arrival_time, technician_id, end_mode, count, end_date
     * @return array<string, mixed> règle prête à l'emploi
     */
    public function validate(array $in): array
    {
        $errors = [];
        $unit = ($in['every_unit'] ?? '') === 'week' ? 'week' : 'month';
        $n = (int) ($in['every_n'] ?? 0);
        if ($n < 1 || $n > ($unit === 'week' ? 52 : 24)) {
            $errors['series.every_n'] = $unit === 'week' ? 'Indiquez un nombre de semaines entre 1 et 52.' : 'Indiquez un nombre de mois entre 1 et 24.';
        }
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        $first = self::isoDate($in['first_date'] ?? '');
        if ($first === null) {
            $errors['series.first_date'] = 'Indiquez la date du premier rendez-vous.';
        } elseif ($first < $today) {
            $errors['series.first_date'] = 'Le premier rendez-vous est dans le passé.';
        }
        $time = substr((string) ($in['arrival_time'] ?? ''), 0, 5);
        if (preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $errors['series.arrival_time'] = 'Indiquez l\'heure d\'arrivée.';
        }
        $tech = (int) ($in['technician_id'] ?? 0);
        if ($tech > 0 && $this->db->scalar('SELECT 1 FROM technicians WHERE id = :t AND is_active = 1', ['t' => $tech]) === null) {
            $errors['series.technician_id'] = 'Ce technicien n\'est plus actif.';
        }
        $endMode = in_array($in['end_mode'] ?? '', ['count', 'date', 'endless'], true) ? (string) $in['end_mode'] : 'count';
        $count = (int) ($in['count'] ?? 0);
        $endDate = null;
        if ($endMode === 'count' && ($count < 1 || $count > self::MAX_DATES)) {
            $errors['series.count'] = 'Indiquez entre 1 et ' . self::MAX_DATES . ' rendez-vous.';
        }
        if ($endMode === 'date') {
            $endDate = self::isoDate($in['end_date'] ?? '');
            if ($endDate === null || ($first !== null && $endDate < $first)) {
                $errors['series.end_date'] = 'Indiquez une date de fin après le premier rendez-vous.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        return [
            'every_n' => $n,
            'every_unit' => $unit,
            'month_mode' => ($in['month_mode'] ?? '') === 'day' ? 'day' : 'nth',
            'anchor_date' => (string) $first,
            'arrival_time' => $time,
            'technician_id' => $tech > 0 ? $tech : null,
            'end_mode' => $endMode,
            'count' => $endMode === 'count' ? $count : null,
            'end_date' => $endDate,
        ];
    }

    /** Date n° $i du rythme (0 = la première). */
    public static function occurrence(array $rule, int $i): string
    {
        $first = new \DateTimeImmutable((string) $rule['anchor_date'], new \DateTimeZone('Europe/Brussels'));
        $step = max(1, (int) $rule['every_n']) * $i;
        if ($rule['every_unit'] === 'week') {
            return $first->modify('+' . $step . ' weeks')->format('Y-m-d');
        }
        if ($rule['month_mode'] === 'day') {
            return SubscriptionService::sameDayOfMonth($first, $step)->format('Y-m-d');
        }
        [$nth, $last] = self::nth($first);

        return SubscriptionService::nthWeekday(
            $first->modify('first day of this month')->modify('+' . $step . ' months'),
            strtolower($first->format('l')),
            $nth,
            $last,
        )->format('Y-m-d');
    }

    /**
     * Dates théoriques du rythme, strictement après $after s'il est donné.
     *
     * @return list<string>
     */
    public static function dates(array $rule, int $count, ?string $after = null, ?string $until = null): array
    {
        $out = [];
        for ($i = 0; $i < 3000 && count($out) < $count; $i++) {
            $d = self::occurrence($rule, $i);
            if ($until !== null && $d > $until) {
                break;
            }
            if ($after === null || $d > $after) {
                $out[] = $d;
            }
        }

        return $out;
    }

    /**
     * Dates à créer pour une règle complète (nombre, date de fin ou sans fin).
     *
     * @return list<string>
     */
    public static function datesFor(array $rule): array
    {
        return match ($rule['end_mode']) {
            'date' => self::dates($rule, self::MAX_DATES, null, (string) $rule['end_date']),
            'endless' => self::dates($rule, max(2, count(self::dates($rule, self::MAX_DATES, null, self::horizon((string) $rule['anchor_date']))))),
            default => self::dates($rule, min(self::MAX_DATES, (int) $rule['count'])),
        };
    }

    private static function horizon(?string $from = null): string
    {
        $base = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');

        return (new \DateTimeImmutable(max($base, (string) $from)))->modify('+' . self::ENDLESS_MONTHS . ' months')->format('Y-m-d');
    }

    /** @return array{0:int, 1:bool} rang dans le mois, et « dernier du mois » */
    private static function nth(\DateTimeImmutable $d): array
    {
        return [(int) ceil((int) $d->format('j') / 7), (int) $d->format('j') + 7 > (int) $d->format('t')];
    }

    /** « tous les 2 mois », « chaque semaine ». */
    public static function every(array $rule): string
    {
        $n = (int) $rule['every_n'];
        if ($rule['every_unit'] === 'week') {
            return $n === 1 ? 'chaque semaine' : 'toutes les ' . $n . ' semaines';
        }

        return $n === 1 ? 'chaque mois' : 'tous les ' . $n . ' mois';
    }

    /** « le 2ᵉ mardi », « le 12 », « le mardi ». */
    public static function dayLabel(array $rule): string
    {
        $d = new \DateTimeImmutable((string) $rule['anchor_date']);
        $weekday = (string) strtok(DateFmt::long($d->format('Y-m-d')), ' ');
        if ($rule['every_unit'] === 'week') {
            return 'le ' . $weekday;
        }
        if ($rule['month_mode'] === 'day') {
            return 'le ' . ((int) $d->format('j') === 1 ? '1er' : (int) $d->format('j'));
        }
        [$nth, $last] = self::nth($d);

        return 'le ' . ($last ? 'dernier' : ($nth === 1 ? '1er' : $nth . 'ᵉ')) . ' ' . $weekday;
    }

    /** « tous les 2 mois, le 2ᵉ mardi à 9 h ». */
    public static function rhythm(array $rule): string
    {
        return self::every($rule) . ', ' . self::dayLabel($rule) . ' à ' . self::hour((string) $rule['arrival_time']);
    }

    /** « 09:30 » → « 9 h 30 ». */
    public static function hour(string $time): string
    {
        [$h, $m] = array_map('intval', explode(':', $time . ':0'));

        return $h . ' h' . ($m > 0 ? ' ' . sprintf('%02d', $m) : '');
    }

    // --- Planification ------------------------------------------------------------

    /**
     * Cherche une place pour chaque date : technicien habituel, sinon un
     * collègue libre, sinon un des jours suivants (sauf date choisie à la
     * main). À l'atelier, un poste libre est réservé en plus.
     *
     * @param list<array{date:string, series_date?:?string, fixed?:bool, tech?:?int}> $rows
     * @param array{mode:string, active:int, occupancy:int, location_id:?int, skills:list<int>} $work
     * @param list<int> $ignoreBookings rendez-vous de la série qui vont bouger
     * @return list<array<string, mixed>>
     */
    public function plan(array $rows, string $time, array $work, ?int $preferredTech, array $ignoreBookings = []): array
    {
        $workshop = $work['mode'] === 'workshop';
        $techs = $this->db->select('SELECT id, first_name FROM technicians WHERE is_active = 1 ORDER BY first_name');
        $names = array_column($techs, 'first_name', 'id');
        $skilled = [];
        foreach ($this->db->select('SELECT technician_id, skill_id FROM technician_skills') as $s) {
            $skilled[(int) $s['technician_id']][] = (int) $s['skill_id'];
        }
        $locationId = $workshop ? $this->workshopId($work['location_id']) : null;
        $out = [];
        $taken = [];
        foreach ($rows as $row) {
            $pref = ($row['tech'] ?? null) ?: $preferredTech;
            $order = array_map('intval', array_keys($names));
            if ($pref !== null && isset($names[$pref])) {
                $order = array_values(array_unique([$pref, ...$order]));
            }
            $picked = null;
            $prefWhy = null;
            $maxShift = !empty($row['fixed']) ? 0 : self::MAX_SHIFT_DAYS;
            for ($shift = 0; $shift <= $maxShift && $picked === null; $shift++) {
                $day = (new \DateTimeImmutable($row['date']))->modify('+' . $shift . ' days')->format('Y-m-d');
                $start = Clock::fromDisplay($day . ' ' . $time . ':00');
                $end = $start->modify('+' . max(15, $work['active']) . ' minutes');
                $busyEnd = $workshop ? $start->modify('+' . max(15, $work['occupancy']) . ' minutes') : $end;
                $bay = null;
                if ($workshop) {
                    $bay = $this->freeBay($locationId, $start, $busyEnd, $ignoreBookings, $taken);
                    if ($bay === null) {
                        continue;
                    }
                }
                foreach ($order as $techId) {
                    if (isset($taken['t' . $techId . '|' . $start->format('Y-m-d H:i')])) {
                        $why = 'déjà pris';
                    } elseif (array_diff($work['skills'], $skilled[$techId] ?? []) !== []) {
                        $why = 'pas formé à cette prestation';
                    } else {
                        $why = $this->subscriptions->unavailableReason($techId, $start, $end, null, $work['mode'], $ignoreBookings);
                    }
                    if ($why === null) {
                        $picked = [$day, $start, $techId, $bay];
                        break;
                    }
                    if ($shift === 0 && $techId === $pref) {
                        $prefWhy = $why;
                    }
                }
            }

            $wanted = (string) $row['date'];
            if ($picked === null) {
                $start = Clock::fromDisplay($wanted . ' ' . $time . ':00');
                $out[] = self::planRow($row, $wanted, $start, null, null, '', 'none', 'Personne n\'est libre : technicien à choisir');
                continue;
            }
            [$day, $start, $techId, $bay] = $picked;
            $taken['t' . $techId . '|' . $start->format('Y-m-d H:i')] = true;
            if ($bay !== null) {
                $taken['b' . $bay . '|' . $start->format('Y-m-d H:i')] = true;
            }
            $note = '';
            if ($day !== $wanted) {
                $next = (new \DateTimeImmutable($wanted))->modify('+1 day')->format('Y-m-d') === $day;
                $note = self::ucfirst(DateFmt::long($wanted, false)) . ' complet : ' . ($next ? 'jour suivant' : 'premier jour libre');
            } elseif ($pref !== null && $techId !== $pref) {
                $why = $prefWhy ?? 'indisponible';
                $note = ($names[$pref] ?? 'Technicien') . ' ' . ($why === 'ne travaille pas à cette heure' ? $why : 'est ' . $why) . ' : ' . ($names[$techId] ?? '') . ' proposé';
            }
            $out[] = self::planRow($row, $day, $start, $techId, $bay, (string) ($names[$techId] ?? ''), $note === '' ? 'free' : 'adapted', $note);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function planRow(array $row, string $day, \DateTimeImmutable $start, ?int $tech, ?int $bay, string $name, string $state, string $note): array
    {
        return [
            'date' => $day,
            'series_date' => $row['series_date'] ?? $row['date'],
            'fixed' => !empty($row['fixed']),
            'start_utc' => $start->format('Y-m-d H:i:s'),
            'tech_id' => $tech,
            'bay_id' => $bay,
            'tech_name' => $name,
            'state' => $state,
            'note' => $note,
            'label' => self::ucfirst(DateFmt::long($day)),
            'hour' => self::hour(Clock::format($start, 'H:i')),
        ];
    }

    /** @param array<string, bool> $taken */
    private function freeBay(?int $locationId, \DateTimeImmutable $start, \DateTimeImmutable $end, array $ignore, array $taken): ?int
    {
        if ($locationId === null) {
            return null;
        }
        $p = ['s' => $start->format('Y-m-d H:i:s'), 'e' => $end->format('Y-m-d H:i:s')];
        if ($this->db->scalar('SELECT 1 FROM location_closures WHERE location_id = :l AND starts_at < :e AND ends_at > :s LIMIT 1', $p + ['l' => $locationId]) !== null) {
            return null;
        }
        $ids = implode(',', array_map('intval', $ignore));
        $bays = $this->db->select(
            "SELECT id FROM workshop_bays wb
              WHERE wb.location_id = :l AND wb.is_active = 1
                AND NOT EXISTS (SELECT 1 FROM jobs j WHERE j.bay_id = wb.id AND j.status IN ('scheduled','en_route','in_progress')
                                   AND j.scheduled_start < :e AND (j.scheduled_end IS NULL OR j.scheduled_end > :s)"
                . ($ids !== '' ? " AND j.booking_id NOT IN ({$ids})" : '') . ')
              ORDER BY wb.sort_order, wb.id',
            $p + ['l' => $locationId],
        );
        foreach ($bays as $b) {
            if (!isset($taken['b' . $b['id'] . '|' . $start->format('Y-m-d H:i')])) {
                return (int) $b['id'];
            }
        }

        return null;
    }

    private function workshopId(?int $id): ?int
    {
        if ($id !== null) {
            return $id;
        }
        $v = $this->db->scalar('SELECT id FROM locations WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1');

        return $v !== null ? (int) $v : null;
    }

    /**
     * Lignes de l'aperçu envoyées par le formulaire (dates changées ou
     * retirées à la main), ou les dates du rythme si rien n'est posté.
     *
     * @return list<array{date:string, series_date:?string, fixed:bool, tech:?int}>
     */
    public static function rowsFrom(string $json, array $dates): array
    {
        $posted = json_decode($json, true);
        $rows = [];
        if (is_array($posted) && $posted !== []) {
            $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
            foreach (array_slice($posted, 0, self::MAX_DATES) as $r) {
                $theory = self::isoDate($r['series_date'] ?? '');
                $fixed = !empty($r['fixed']);
                // Une date décalée par nos soins repart de la date du rythme.
                $date = $fixed ? self::isoDate($r['date'] ?? '') : ($theory ?? self::isoDate($r['date'] ?? ''));
                if ($date === null || $date < $today) {
                    continue;
                }
                $rows[] = ['date' => $date, 'series_date' => $theory ?? $date, 'fixed' => $fixed, 'tech' => null];
            }
        }
        if ($rows === []) {
            $rows = array_map(static fn (string $d): array => ['date' => $d, 'series_date' => $d, 'fixed' => false, 'tech' => null], $dates);
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $rows;
    }

    // --- Commande type --------------------------------------------------------------

    /**
     * Prestations, montants et lieu d'une commande, sans code promo.
     *
     * @return array<string, mixed>
     */
    public function snapshot(int $bookingId): array
    {
        $b = $this->db->selectOne('SELECT * FROM bookings WHERE id = :id', ['id' => $bookingId]);
        $j = $this->db->selectOne("SELECT * FROM jobs WHERE booking_id = :id ORDER BY status = 'cancelled', id LIMIT 1", ['id' => $bookingId]);
        if ($b === null || $j === null) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }
        $items = [];
        foreach ($this->db->select('SELECT * FROM booking_items WHERE booking_id = :b ORDER BY id', ['b' => $bookingId]) as $it) {
            $items[] = [
                'service_id' => $it['service_id'] !== null ? (int) $it['service_id'] : null,
                'variant_id' => $it['variant_id'] !== null ? (int) $it['variant_id'] : null,
                'quantity' => (int) $it['quantity'],
                'unit_price_cents' => (int) $it['unit_price_cents'],
                'unit_duration_min' => (int) $it['unit_duration_min'],
                'line_total_cents' => (int) $it['line_total_cents'],
                'label_snapshot' => (string) $it['label_snapshot'],
                'config_snapshot' => $it['config_snapshot'],
                'extras' => array_map(static fn (array $x): array => [
                    'extra_id' => (int) $x['extra_id'],
                    'unit_price_cents' => (int) $x['unit_price_cents'],
                    'unit_duration_min' => (int) $x['unit_duration_min'],
                    'label_snapshot' => (string) $x['label_snapshot'],
                ], $this->db->select('SELECT * FROM booking_item_extras WHERE booking_item_id = :i ORDER BY id', ['i' => (int) $it['id']])),
            ];
        }

        return [
            'mode' => (string) $j['mode'],
            'location_id' => $j['location_id'] !== null ? (int) $j['location_id'] : null,
            'address_id' => $j['address_id'] !== null ? (int) $j['address_id'] : null,
            'active' => (int) $j['active_duration_min'],
            'occupancy' => (int) $j['occupancy_duration_min'],
            'discount_cents' => max(0, (int) $b['discount_cents'] - (int) ($b['coupon_discount_cents'] ?? 0)),
            'travel_cents' => (int) $b['travel_surcharge_cents'],
            'vat_rate_bp' => (int) $b['vat_rate_bp'],
            'total_duration_min' => (int) $b['total_duration_min'],
            'bill_full' => (int) ($b['bill_full'] ?? 0),
            'items' => $items,
        ];
    }

    /** @return array{subtotal:int, discount:int, vat:int, total:int} */
    public static function totals(array $tpl, int $couponCents = 0): array
    {
        $lines = array_map(static fn (array $i): int => (int) $i['line_total_cents'], $tpl['items']);
        $subtotal = array_sum($lines);
        $discount = min($subtotal, (int) $tpl['discount_cents'] + $couponCents);
        $t = Money::totalsFromTvacLines([...$lines, -$discount, (int) $tpl['travel_cents']], (int) $tpl['vat_rate_bp']);

        return ['subtotal' => $subtotal, 'discount' => $discount, 'vat' => $t['vat'], 'total' => $t['total']];
    }

    /** « Voiture, intérieur + Canapé 2 à 3 places ». */
    public static function label(array $tpl): string
    {
        return implode(' + ', array_map(
            static fn (array $i): string => ((int) $i['quantity'] > 1 ? (int) $i['quantity'] . ' × ' : '') . $i['label_snapshot'],
            $tpl['items'],
        ));
    }

    /** @return array{mode:string, active:int, occupancy:int, location_id:?int, skills:list<int>} */
    public function work(array $tpl): array
    {
        $services = array_filter(array_map(static fn (array $i): int => (int) $i['service_id'], $tpl['items']));

        return [
            'mode' => (string) $tpl['mode'], 'active' => (int) $tpl['active'], 'occupancy' => max((int) $tpl['occupancy'], (int) $tpl['active']),
            'location_id' => $tpl['location_id'], 'skills' => $this->skillsOf($services),
        ];
    }

    /** @param array<int> $serviceIds @return list<int> */
    private function skillsOf(array $serviceIds): array
    {
        if ($serviceIds === []) {
            return [];
        }

        return array_map('intval', array_column($this->db->select(
            'SELECT DISTINCT skill_id FROM service_skills WHERE service_id IN (' . implode(',', array_map('intval', $serviceIds)) . ')',
        ), 'skill_id'));
    }

    /** Deux commandes types identiques (même lieu, mêmes lignes, même prix) ? */
    private static function sameContent(array $a, array $b): bool
    {
        $key = static fn (array $t): string => (string) json_encode([
            $t['mode'], $t['address_id'], (int) $t['discount_cents'], (int) $t['travel_cents'],
            array_map(static fn (array $i): array => [
                $i['service_id'], $i['variant_id'], (int) $i['quantity'], (int) $i['line_total_cents'], $i['label_snapshot'],
                array_map(static fn (array $x): array => [$x['extra_id'], (int) $x['unit_price_cents']], $i['extras']),
            ], $t['items']),
        ]);

        return $key($a) === $key($b);
    }

    // --- Création ---------------------------------------------------------------------

    /**
     * Transforme une commande sans date (createByAdmin) en série : elle
     * devient la première date, les autres en sont des copies.
     *
     * @param list<array<string, mixed>> $rows rowsFrom()
     * @return array{id:int, count:int, first_job:int, adapted:int}
     */
    public function createFrom(int $bookingId, array $rule, array $rows, ?int $userId): array
    {
        $this->utilities->assertReady($bookingId);

        return $this->db->transaction(function (Database $db) use ($bookingId, $rule, $rows, $userId): array {
            $tpl = $this->snapshot($bookingId);
            $plan = $this->plan($rows, $rule['arrival_time'], $this->work($tpl), $rule['technician_id']);
            if ($plan === []) {
                throw new ValidationException(['series.count' => 'Aucune date à créer.'], 'Aucune date à créer.');
            }
            $id = $db->insert('booking_series', [
                'customer_id' => (int) $db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $bookingId]),
                'label' => mb_substr(self::label($tpl), 0, 255),
                'template' => json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_by' => $userId,
            ] + (Utilities::enabled($db) ? ['utilities_at' => $db->scalar('SELECT utilities_at FROM bookings WHERE id = :b', ['b' => $bookingId])] : []) + self::ruleColumns($rule));
            foreach ($plan as $i => $row) {
                $bid = $i === 0 ? $bookingId : $this->cloneBooking($id, $tpl);
                $this->place($bid, $row, $tpl, $id, $userId);
            }

            return [
                'id' => $id, 'count' => count($plan),
                'first_job' => (int) $db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => $bookingId]),
                'adapted' => count(array_filter($plan, static fn (array $r): bool => $r['state'] !== 'free')),
            ];
        });
    }

    /** @return array<string, mixed> */
    private static function ruleColumns(array $rule): array
    {
        return [
            'every_n' => $rule['every_n'], 'every_unit' => $rule['every_unit'], 'month_mode' => $rule['month_mode'],
            'anchor_date' => $rule['anchor_date'], 'arrival_time' => $rule['arrival_time'] . ':00',
            'technician_id' => $rule['technician_id'], 'end_mode' => $rule['end_mode'], 'end_date' => $rule['end_date'],
        ];
    }

    /** Nouveau rendez-vous (encore sans date) d'après la commande type. */
    private function cloneBooking(int $seriesId, array $tpl): int
    {
        $db = $this->db;
        $t = self::totals($tpl);
        $terms = $db->scalar('SELECT id FROM terms_versions WHERE is_current = 1 LIMIT 1');
        $columns = SchemaStatus::hasColumn($db, 'bookings', 'bill_full') ? ['bill_full' => (int) $tpl['bill_full']] : [];
        // Eau et électricité : la réponse vaut pour toute la série.
        if (Utilities::enabled($db) && $tpl['mode'] === 'onsite') {
            $at = $db->scalar('SELECT utilities_at FROM booking_series WHERE id = :s', ['s' => $seriesId]);
            $columns += $at !== null ? ['utilities_at' => $at, 'utilities_by' => 'office'] : [];
        }
        $bookingId = $db->insert('bookings', $columns + [
            'reference' => 'TMP-' . bin2hex(random_bytes(6)),
            'customer_id' => (int) $db->scalar('SELECT customer_id FROM booking_series WHERE id = :s', ['s' => $seriesId]),
            'series_id' => $seriesId,
            'address_id' => $tpl['address_id'],
            'booking_mode' => 'instant',
            'status' => 'pending',
            'payment_status' => 'not_required',
            'subtotal_cents' => $t['subtotal'],
            'discount_cents' => $t['discount'],
            'travel_surcharge_cents' => (int) $tpl['travel_cents'],
            'vat_cents' => $t['vat'],
            'total_cents' => $t['total'],
            'vat_rate_bp' => (int) $tpl['vat_rate_bp'],
            'terms_version_id' => $terms !== null ? (int) $terms : null,
            'total_duration_min' => (int) $tpl['total_duration_min'],
            'manage_token' => bin2hex(random_bytes(24)),
            'source' => json_encode(['origin' => 'recurrent']),
        ]);
        $db->run('UPDATE bookings SET reference = :r WHERE id = :id', ['r' => sprintf('KN-%d-%06d', (int) Clock::nowUtc()->format('Y'), $bookingId), 'id' => $bookingId]);
        $jobId = $db->insert('jobs', [
            'booking_id' => $bookingId,
            'mode' => $tpl['mode'],
            'location_id' => $tpl['location_id'],
            'address_id' => $tpl['address_id'],
            'active_duration_min' => (int) $tpl['active'],
            'occupancy_duration_min' => (int) $tpl['occupancy'],
            'status' => 'unscheduled',
        ]);
        $this->insertItems($bookingId, $jobId, $tpl);

        return $bookingId;
    }

    private function insertItems(int $bookingId, int $jobId, array $tpl): void
    {
        foreach ($tpl['items'] as $it) {
            $extras = $it['extras'];
            unset($it['extras']);
            $itemId = $this->db->insert('booking_items', $it + ['booking_id' => $bookingId, 'job_id' => $jobId, 'mode' => $tpl['mode']]);
            foreach ($extras as $x) {
                $this->db->insert('booking_item_extras', $x + ['booking_item_id' => $itemId]);
            }
        }
    }

    /** Pose le rendez-vous à la date trouvée par plan(). */
    private function place(int $bookingId, array $row, array $tpl, int $seriesId, ?int $userId): void
    {
        $workshop = $tpl['mode'] === 'workshop';
        $start = new \DateTimeImmutable($row['start_utc'], new \DateTimeZone('UTC'));
        $minutes = $workshop ? max((int) $tpl['occupancy'], (int) $tpl['active']) : (int) $tpl['active'];
        $this->db->run(
            "UPDATE jobs SET technician_id = :t, bay_id = :bay, scheduled_start = :s, scheduled_end = :e,
                    arrival_from = :af, arrival_to = :at, travel_in_min = NULL, travel_out_min = NULL, status = 'scheduled'
              WHERE booking_id = :b AND status IN ('unscheduled','scheduled')",
            [
                't' => $row['tech_id'], 'bay' => $row['bay_id'], 's' => $row['start_utc'],
                'e' => $start->modify('+' . $minutes . ' minutes')->format('Y-m-d H:i:s'),
                'af' => $workshop ? null : $row['start_utc'],
                'at' => $workshop ? null : $start->modify('+120 minutes')->format('Y-m-d H:i:s'),
                'b' => $bookingId,
            ],
        );
        $before = (string) $this->db->scalar('SELECT status FROM bookings WHERE id = :b', ['b' => $bookingId]);
        $this->db->run(
            "UPDATE bookings SET status = 'confirmed', series_id = :s, series_date = :d WHERE id = :b",
            ['s' => $seriesId, 'd' => $row['series_date'], 'b' => $bookingId],
        );
        $this->db->insert('booking_status_history', [
            'booking_id' => $bookingId, 'old_status' => $before, 'new_status' => 'confirmed', 'changed_by' => $userId,
            'note' => 'Rendez-vous récurrent : ' . DateFmt::long($row['date']) . ' à ' . $row['hour'],
        ]);
    }

    // --- Changements --------------------------------------------------------------------

    /**
     * « Celui-ci et les suivants » : le rendez-vous est déplacé par $move
     * (contrôles habituels du planning), puis les suivants reprennent le
     * rythme à partir de sa nouvelle date, avec le même technicien.
     *
     * @param callable():array<string, mixed> $move renvoie le résultat de DispatchService
     * @return array{result:array<string, mixed>, count:int, adapted:int}
     */
    public function moveWithFollowing(int $bookingId, callable $move, ?int $userId, ?BookingEditService $reprice = null): array
    {
        $series = $this->seriesOf($bookingId);
        if ($series === null) {
            throw new NotFoundException('Ce rendez-vous ne fait pas partie d\'une série.');
        }
        $following = $this->followingIds($bookingId);
        $failed = null;
        $adapted = 0;
        try {
            $modeBefore = $this->snapshot($bookingId)['mode'];
            $this->db->transaction(function (Database $db) use ($bookingId, $move, $userId, $series, $following, $modeBefore, $reprice, &$failed, &$adapted): void {
                // Les suivants libèrent leur place : celui-ci peut la prendre.
                if ($following !== []) {
                    $db->run("UPDATE jobs SET status = 'unscheduled', scheduled_start = NULL, scheduled_end = NULL WHERE status = 'scheduled' AND booking_id IN (" . implode(',', $following) . ')');
                }
                $result = $move();
                if (!($result['ok'] ?? false)) {
                    $failed = $result;
                    throw new \DomainException('Déplacement refusé');
                }
                $failed = null;
                $now = $this->snapshot($bookingId);
                $job = $db->selectOne("SELECT scheduled_start, technician_id FROM jobs WHERE booking_id = :b AND status <> 'cancelled' ORDER BY id LIMIT 1", ['b' => $bookingId]);
                $local = Clock::toDisplay(new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')));
                $rule = $this->rule($series);
                $rule['anchor_date'] = $local->format('Y-m-d');
                $rule['arrival_time'] = $local->format('H:i');
                $rule['technician_id'] = $job['technician_id'] !== null ? (int) $job['technician_id'] : null;

                $tpl = json_decode((string) $series['template'], true);
                $dates = self::dates($rule, count($following), $rule['anchor_date']);
                $rows = array_map(static fn (string $d): array => ['date' => $d, 'series_date' => $d], $dates);
                $plan = $this->plan($rows, $rule['arrival_time'], ['skills' => $this->work($tpl)['skills']] + $this->work($now), $rule['technician_id'], $following);
                foreach ($plan as $i => $row) {
                    $own = $this->snapshot($following[$i]);
                    if ($reprice !== null && $own['mode'] !== $now['mode']) {
                        $reprice->reprice($following[$i], (string) $now['mode']);
                        $own = $this->snapshot($following[$i]);
                    }
                    if ($own['mode'] !== $now['mode'] || $own['address_id'] !== $now['address_id']) {
                        $own = $this->relocate($following[$i], $own, $now);
                    }
                    $this->place($following[$i], $row, $own, (int) $series['id'], $userId);
                    $adapted += $row['state'] !== 'free' ? 1 : 0;
                }
                if ($reprice !== null && $tpl['mode'] !== $now['mode']) {
                    $tpl = $reprice->templateAt($tpl, (string) $tpl['mode'], (string) $now['mode']);
                }
                foreach (['mode', 'location_id', 'address_id'] as $k) {
                    $tpl[$k] = $now[$k];
                }
                // Changement de lieu : l'eau et l'électricité suivent aussi.
                if ($now['mode'] !== $modeBefore) {
                    $this->utilities->copyTo($bookingId, (int) $series['id'], $following);
                }
                if ($rule['end_mode'] === 'date' && $dates !== []) {
                    $rule['end_date'] = max((string) $rule['end_date'], end($dates));
                }
                $db->run("UPDATE bookings SET series_date = :d, status = IF(status = 'pending', 'confirmed', status) WHERE id = :b", ['d' => $rule['anchor_date'], 'b' => $bookingId]);
                $this->saveRule((int) $series['id'], $rule, $tpl);
            });
        } catch (\DomainException $e) {
            if ($failed === null) {
                throw $e;
            }

            return ['result' => $failed, 'count' => 0, 'adapted' => 0];
        }
        $this->refreshReminders([$bookingId, ...$following]);

        return ['result' => ['ok' => true], 'count' => count($following), 'adapted' => $adapted];
    }

    /** Nouveau lieu (domicile, atelier, autre adresse) d'un rendez-vous suivant. */
    private function relocate(int $bookingId, array $own, array $like): array
    {
        $own = ['mode' => $like['mode'], 'location_id' => $like['location_id'], 'address_id' => $like['address_id']]
            + ($own['mode'] !== $like['mode'] ? ['active' => $like['active'], 'occupancy' => $like['occupancy']] : []) + $own;
        $this->db->run(
            "UPDATE jobs SET mode = :m, location_id = :l, address_id = :a, bay_id = NULL, active_duration_min = :act, occupancy_duration_min = :occ
              WHERE booking_id = :b AND status IN ('unscheduled','scheduled')",
            ['m' => $own['mode'], 'l' => $own['location_id'], 'a' => $own['address_id'], 'act' => $own['active'], 'occ' => $own['occupancy'], 'b' => $bookingId],
        );
        $this->db->run('UPDATE bookings SET address_id = :a WHERE id = :b', ['a' => $own['address_id'], 'b' => $bookingId]);
        $this->db->run('UPDATE booking_items SET mode = :m WHERE booking_id = :b', ['m' => $own['mode'], 'b' => $bookingId]);

        return $own;
    }

    /**
     * « Appliquer aussi aux suivants » : prestations, prix et adresse de ce
     * rendez-vous deviennent ceux des suivants et de la commande type.
     *
     * @return array{count:int, tight:int} suivants modifiés, dont ceux qui débordent sur un autre rendez-vous
     */
    public function applyToFollowing(int $bookingId, ?int $userId): array
    {
        $series = $this->seriesOf($bookingId);
        if ($series === null) {
            throw new NotFoundException('Ce rendez-vous ne fait pas partie d\'une série.');
        }
        $following = $this->followingIds($bookingId);
        $tpl = $this->snapshot($bookingId);
        $tight = 0;
        $this->db->transaction(function (Database $db) use ($following, $tpl, $series, $userId, &$tight): void {
            foreach ($following as $bid) {
                $own = $this->snapshot($bid);
                if ($own['mode'] !== $tpl['mode']) {
                    // Passage domicile ↔ atelier : se fait en déplaçant le rendez-vous.
                    continue;
                }
                $coupon = (int) ($db->scalar('SELECT coupon_discount_cents FROM bookings WHERE id = :b', ['b' => $bid]) ?? 0);
                $t = self::totals($tpl, $coupon);
                $db->run(
                    'UPDATE bookings SET address_id = :a, subtotal_cents = :s, discount_cents = :d, travel_surcharge_cents = :tr, vat_cents = :v,
                            total_cents = :t, vat_rate_bp = :r, total_duration_min = :m WHERE id = :b',
                    [
                        'a' => $tpl['address_id'], 's' => $t['subtotal'], 'd' => $t['discount'], 'tr' => (int) $tpl['travel_cents'], 'v' => $t['vat'],
                        't' => $t['total'], 'r' => (int) $tpl['vat_rate_bp'], 'm' => (int) $tpl['total_duration_min'], 'b' => $bid,
                    ],
                );
                $db->run('DELETE FROM booking_items WHERE booking_id = :b', ['b' => $bid]);
                $jobId = (int) $db->scalar("SELECT MIN(id) FROM jobs WHERE booking_id = :b AND status IN ('unscheduled','scheduled')", ['b' => $bid]);
                $this->insertItems($bid, $jobId, $tpl);
                $minutes = $tpl['mode'] === 'workshop' ? max((int) $tpl['occupancy'], (int) $tpl['active']) : (int) $tpl['active'];
                $db->run(
                    'UPDATE jobs SET address_id = :a, active_duration_min = :act, occupancy_duration_min = :occ,
                            scheduled_end = IF(scheduled_start IS NULL, NULL, DATE_ADD(scheduled_start, INTERVAL ' . $minutes . ' MINUTE)) WHERE id = :j',
                    ['a' => $tpl['address_id'], 'act' => $tpl['active'], 'occ' => $tpl['occupancy'], 'j' => $jobId],
                );
                $db->insert('booking_status_history', ['booking_id' => $bid, 'job_id' => $jobId, 'new_status' => 'confirmed', 'changed_by' => $userId, 'note' => 'Rendez-vous récurrent : prestations et prix mis à jour']);
                $tight += $db->scalar(
                    "SELECT 1 FROM jobs a JOIN jobs o ON o.technician_id = a.technician_id AND o.id <> a.id AND o.status IN ('scheduled','en_route','in_progress')
                        AND o.scheduled_start < a.scheduled_end AND o.scheduled_end > a.scheduled_start WHERE a.id = :j LIMIT 1",
                    ['j' => $jobId],
                ) !== null ? 1 : 0;
            }
            $db->run('UPDATE booking_series SET template = :t, label = :l WHERE id = :id', [
                't' => json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'l' => mb_substr(self::label($tpl), 0, 255), 'id' => (int) $series['id'],
            ]);
        });

        return ['count' => count($following), 'tight' => $tight];
    }

    /**
     * « Modifier la série » : nouveau rythme pour toutes les dates à venir.
     * Les rendez-vous existants gardent leur lien client ; il en est ajouté
     * ou annulé selon le nombre de dates.
     *
     * @return array{count:int, adapted:int}
     */
    public function replan(int $seriesId, array $rule, array $rows, ?int $userId): array
    {
        $series = $this->find($seriesId);
        $this->assertUtilities($series);
        $upcoming = $this->rhythmIds($series);
        $cancelled = [];
        $kept = [];
        $plan = $this->db->transaction(function (Database $db) use ($series, $seriesId, $rule, $rows, $userId, $upcoming, &$cancelled, &$kept): array {
            $tpl = json_decode((string) $series['template'], true);
            $plan = $this->plan($rows, $rule['arrival_time'], $this->work($tpl), $rule['technician_id'], $upcoming);
            foreach ($plan as $i => $row) {
                $bid = $upcoming[$i] ?? $this->cloneBooking($seriesId, $tpl);
                $this->place($bid, $row, $i < count($upcoming) ? $this->snapshot($bid) : $tpl, $seriesId, $userId);
                $kept[] = $bid;
            }
            $cancelled = array_slice($upcoming, count($plan));
            $this->saveRule($seriesId, $rule, $tpl);
            $db->run("UPDATE booking_series SET status = 'active', closed_at = NULL WHERE id = :id", ['id' => $seriesId]);

            return $plan;
        });
        foreach ($cancelled as $bid) {
            $this->bookings->cancelById($bid, $userId, false, 'Série modifiée : date retirée');
            $this->db->run('UPDATE bookings SET series_date = NULL WHERE id = :b', ['b' => $bid]);
        }
        $this->refreshReminders($kept);

        return ['count' => count($plan), 'adapted' => count(array_filter($plan, static fn (array $r): bool => $r['state'] !== 'free'))];
    }

    /**
     * Ajoute des dates à la suite.
     *
     * @return array{count:int, adapted:int}
     */
    public function addDates(int $seriesId, array $rows, ?int $userId, bool $byCron = false): array
    {
        $series = $this->find($seriesId);
        // Une série sans fin commencée avant la règle continue : elle reste
        // dans la liste « à vérifier » de l'accueil.
        if (!$byCron) {
            $this->assertUtilities($series);
        }
        $added = [];
        $plan = $this->db->transaction(function (Database $db) use ($series, $seriesId, $rows, $userId, &$added): array {
            $tpl = json_decode((string) $series['template'], true);
            $rule = $this->rule($series);
            $plan = $this->plan($rows, $rule['arrival_time'], $this->work($tpl), $rule['technician_id']);
            foreach ($plan as $row) {
                $added[] = $bid = $this->cloneBooking($seriesId, $tpl);
                $this->place($bid, $row, $tpl, $seriesId, $userId);
            }
            if ($series['end_mode'] === 'date' && $plan !== []) {
                $db->run('UPDATE booking_series SET end_date = GREATEST(end_date, :d) WHERE id = :id', ['d' => max(array_column($plan, 'series_date')), 'id' => $seriesId]);
            }
            $db->run("UPDATE booking_series SET status = 'active', closed_at = NULL WHERE id = :id", ['id' => $seriesId]);

            return $plan;
        });
        $this->refreshReminders($added);

        return ['count' => count($plan), 'adapted' => count(array_filter($plan, static fn (array $r): bool => $r['state'] !== 'free'))];
    }

    /** Les $count dates qui suivent la dernière prévue par le rythme. */
    public function nextDates(array $series, int $count, ?string $until = null): array
    {
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        // Série arrêtée puis reprise : on repart après les rendez-vous faits,
        // pas après les dates annulées. Sinon une date annulée par le client
        // garde sa place (elle n'est pas proposée une deuxième fois).
        $last = $this->db->scalar(
            'SELECT MAX(series_date) FROM bookings WHERE series_id = :s' . ($series['status'] === 'cancelled' ? " AND status <> 'cancelled'" : ''),
            ['s' => (int) $series['id']],
        );

        // Une date supprimée pour de bon ne revient pas toute seule.
        $erased = $series['status'] === 'cancelled' ? '' : (string) ($series['dates_until'] ?? '');

        return self::dates($this->rule($series), $count, max($today, (string) $last, $erased), $until);
    }

    /**
     * « Celui-ci et les suivants » à l'annulation : les dates d'avant
     * restent, la série s'arrête là.
     *
     * @return int rendez-vous annulés
     */
    public function cancelWithFollowing(int $bookingId, ?int $userId): int
    {
        $series = $this->seriesOf($bookingId);
        if ($series === null) {
            throw new NotFoundException('Ce rendez-vous ne fait pas partie d\'une série.');
        }

        return $this->cancelMany((int) $series['id'], [$bookingId, ...$this->followingIds($bookingId)], $userId);
    }

    /** « Arrêter la série » : toutes les dates à venir. @return int rendez-vous annulés */
    public function stop(int $seriesId, ?int $userId): int
    {
        $this->find($seriesId);

        return $this->cancelMany($seriesId, $this->upcomingIds($seriesId), $userId);
    }

    /** @param list<int> $ids */
    private function cancelMany(int $seriesId, array $ids, ?int $userId): int
    {
        // L'arrêt d'abord : la tâche planifiée ne doit pas rajouter de dates.
        $this->db->run("UPDATE booking_series SET status = 'cancelled' WHERE id = :id", ['id' => $seriesId]);
        $n = 0;
        foreach ($ids as $bid) {
            try {
                $this->bookings->cancelById($bid, $userId, false, 'Série de rendez-vous arrêtée');
                $n++;
            } catch (HttpException) {
                // Déjà terminé ou annulé entre-temps : rien à faire.
            }
        }

        return $n;
    }

    /** « Ne pas prolonger » : retire la série terminée de la page d'accueil. */
    public function close(int $seriesId): void
    {
        $this->db->run('UPDATE booking_series SET closed_at = :n WHERE id = :id', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => $seriesId]);
    }

    /**
     * Séries « sans fin » : garde les 6 prochains mois remplis (tâche
     * planifiée). Pas d'e-mail : le rappel habituel part avant chaque date.
     */
    public function extendEndless(): int
    {
        if (!self::enabled($this->db)) {
            return 0;
        }
        $n = 0;
        foreach ($this->db->select(
            "SELECT s.* FROM booking_series s JOIN customers c ON c.id = s.customer_id
              WHERE s.status = 'active' AND s.end_mode = 'endless' AND c.anonymized_at IS NULL",
        ) as $s) {
            $dates = $this->nextDates($s, self::MAX_DATES, self::horizon());
            $missing = 2 - count($this->upcomingIds((int) $s['id']));
            if (count($dates) < $missing) {
                $dates = $this->nextDates($s, $missing);
            }
            if ($dates !== []) {
                $n += $this->addDates((int) $s['id'], self::rowsFrom('', $dates), null, true)['count'];
            }
        }

        return $n;
    }

    /** @param array<string, mixed> $series */
    private function assertUtilities(array $series): void
    {
        if ($this->utilities->seriesWaiting($series)) {
            throw new HttpException(422, Utilities::refusal());
        }
    }

    /** @param list<int> $ids */
    private function refreshReminders(array $ids): void
    {
        foreach ($ids as $id) {
            $this->notifications->reconcileReminders($id);
        }
    }

    private function saveRule(int $seriesId, array $rule, array $tpl): void
    {
        $set = self::ruleColumns($rule) + ['template' => json_encode($tpl, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
        $this->db->run(
            'UPDATE booking_series SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($set))) . ' WHERE id = :id',
            $set + ['id' => $seriesId],
        );
    }

    /**
     * Un seul e-mail au client, avec ses dates à jour.
     *
     * @return bool false : pas d'e-mail pour ce client, à prévenir par téléphone
     */
    public function notify(string $event, int $seriesId): bool
    {
        return $this->notifications->triggerEntity('series', $event, $seriesId) > 0;
    }

    // --- Lecture ---------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $s = self::enabled($this->db) ? $this->db->selectOne(
            'SELECT s.*, c.first_name, c.last_name, c.company_name, c.email, c.phone, t.first_name AS tech_name
               FROM booking_series s JOIN customers c ON c.id = s.customer_id LEFT JOIN technicians t ON t.id = s.technician_id
              WHERE s.id = :id',
            ['id' => $id],
        ) : null;
        if ($s === null) {
            throw new NotFoundException('Série introuvable.');
        }

        return $s;
    }

    /** @return array<string, mixed> règle telle qu'enregistrée */
    public function rule(array $series): array
    {
        return [
            'every_n' => (int) $series['every_n'], 'every_unit' => (string) $series['every_unit'], 'month_mode' => (string) $series['month_mode'],
            'anchor_date' => (string) $series['anchor_date'], 'arrival_time' => substr((string) $series['arrival_time'], 0, 5),
            'technician_id' => $series['technician_id'] !== null ? (int) $series['technician_id'] : null,
            'end_mode' => (string) $series['end_mode'], 'end_date' => $series['end_date'], 'count' => null,
        ];
    }

    /** @return array<string, mixed>|null série de ce rendez-vous */
    public function seriesOf(int $bookingId): ?array
    {
        if (!self::enabled($this->db)) {
            return null;
        }

        return $this->db->selectOne('SELECT s.* FROM booking_series s JOIN bookings b ON b.series_id = s.id WHERE b.id = :b', ['b' => $bookingId]);
    }

    /** @return list<int> rendez-vous à venir de la série, dans l'ordre */
    public function upcomingIds(int $seriesId): array
    {
        return array_map('intval', array_column($this->db->select(
            'SELECT b.id FROM bookings b JOIN jobs j ON j.booking_id = b.id
              WHERE b.series_id = :s AND ' . self::UPCOMING . ' AND (j.scheduled_start IS NULL OR j.scheduled_start > :now)
              GROUP BY b.id ORDER BY MIN(COALESCE(j.scheduled_start, b.series_date)), b.id',
            ['s' => $seriesId, 'now' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        ), 'id'));
    }

    /**
     * Rendez-vous à venir concernés par « Modifier la série » : ceux du rythme
     * actuel. Quand « celui-ci et les suivants » a changé le rythme en cours de
     * route, les dates d'avant ne bougent pas.
     *
     * @return list<int>
     */
    public function rhythmIds(array $series): array
    {
        $upcoming = $this->upcomingIds((int) $series['id']);
        if ($upcoming === []) {
            return [];
        }
        $current = array_map('intval', array_column($this->db->select(
            'SELECT id FROM bookings WHERE id IN (' . implode(',', $upcoming) . ') AND series_date >= :a',
            ['a' => $series['anchor_date']],
        ), 'id'));
        $kept = array_values(array_intersect($upcoming, $current));

        return $kept !== [] ? $kept : $upcoming;
    }

    /** @return list<int> rendez-vous à venir après celui-ci */
    public function followingIds(int $bookingId): array
    {
        $row = $this->db->selectOne(
            'SELECT b.series_id, MIN(COALESCE(j.scheduled_start, b.series_date)) AS at FROM bookings b JOIN jobs j ON j.booking_id = b.id WHERE b.id = :b GROUP BY b.id',
            ['b' => $bookingId],
        );
        if ($row === null || $row['series_id'] === null) {
            return [];
        }

        return array_map('intval', array_column($this->db->select(
            'SELECT b.id FROM bookings b JOIN jobs j ON j.booking_id = b.id
              WHERE b.series_id = :s AND b.id <> :b AND ' . self::UPCOMING . '
                AND COALESCE(j.scheduled_start, b.series_date) > :at
              GROUP BY b.id ORDER BY MIN(COALESCE(j.scheduled_start, b.series_date)), b.id',
            ['s' => (int) $row['series_id'], 'b' => $bookingId, 'at' => $row['at']],
        ), 'id'));
    }

    /**
     * Rendez-vous de la série (annulés par une replanification exclus).
     *
     * @return list<array<string, mixed>>
     */
    public function visits(int $seriesId): array
    {
        return $this->db->select(
            "SELECT b.id AS booking_id, b.reference, b.status, b.total_cents, b.series_date, b.manage_token, b.payment_status,
                    j.id AS job_id, j.mode, j.status AS job_status, j.scheduled_start, j.technician_id, t.first_name AS tech_name,
                    (SELECT p.status FROM payments p WHERE p.booking_id = b.id ORDER BY p.id DESC LIMIT 1) AS paid,
                    (SELECT i.id FROM invoices i WHERE i.booking_id = b.id AND i.status NOT IN ('draft','cancelled','credited') AND i.invoice_type <> 'credit_note' ORDER BY i.id DESC LIMIT 1) AS invoice_id,
                    (SELECT i.invoice_type FROM invoices i WHERE i.booking_id = b.id AND i.status NOT IN ('draft','cancelled','credited') AND i.invoice_type <> 'credit_note' ORDER BY i.id DESC LIMIT 1) AS invoice_type
               FROM bookings b
               JOIN jobs j ON j.id = (SELECT j2.id FROM jobs j2 WHERE j2.booking_id = b.id ORDER BY j2.status = 'cancelled', j2.id LIMIT 1)
               LEFT JOIN technicians t ON t.id = j.technician_id
              WHERE b.series_id = :s AND NOT (b.status = 'cancelled' AND b.series_date IS NULL)
              ORDER BY COALESCE(j.scheduled_start, b.series_date), b.id",
            ['s' => $seriesId],
        );
    }

    /**
     * Compteurs et état d'une série à partir de ses rendez-vous.
     *
     * @return array{total:int, done:int, left:int, unplanned:int, next:?array<string, mixed>, last:?array<string, mixed>, last_done:?array<string, mixed>, state:string, state_label:string}
     */
    public function summary(array $series, ?array $visits = null): array
    {
        $visits ??= $this->visits((int) $series['id']);
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $out = ['total' => 0, 'done' => 0, 'left' => 0, 'unplanned' => 0, 'next' => null, 'last' => null, 'last_done' => null];
        foreach ($visits as $v) {
            if ($v['status'] === 'cancelled' || $v['job_status'] === 'cancelled') {
                continue;
            }
            $out['total']++;
            $out['last'] = $v;
            if ($v['job_status'] === 'completed') {
                $out['done']++;
                $out['last_done'] = $v;
            } elseif ($v['job_status'] === 'unscheduled') {
                $out['left']++;
                $out['unplanned']++;
            } elseif (in_array($v['job_status'], ['scheduled', 'en_route', 'in_progress'], true)) {
                $out['left']++;
                if ($out['next'] === null && ($v['scheduled_start'] > $now || $v['job_status'] !== 'scheduled')) {
                    $out['next'] = $v;
                }
            }
        }
        [$out['state'], $out['state_label']] = match (true) {
            $series['status'] === 'cancelled' => $out['left'] > 0 ? ['soon', 'Se termine'] : ['stopped', 'Arrêtée'],
            $series['end_mode'] === 'endless' => ['active', 'En cours'],
            $out['left'] === 0 => ['done', 'Terminée'],
            $out['left'] <= 2 && $out['total'] > 2 => ['soon', 'Bientôt finie'],
            default => ['active', 'En cours'],
        };

        return $out;
    }

    /**
     * Toutes les séries, celles en cours d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public function all(?int $customerId = null): array
    {
        if (!self::enabled($this->db)) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT s.*, c.first_name, c.last_name, c.company_name FROM booking_series s JOIN customers c ON c.id = s.customer_id'
            . ($customerId !== null ? ' WHERE s.customer_id = :c' : '') . " ORDER BY s.status = 'cancelled', s.id DESC LIMIT 300",
            $customerId !== null ? ['c' => $customerId] : [],
        );
        foreach ($rows as &$r) {
            $r['sum'] = $this->summary($r);
        }
        unset($r);
        $rank = ['soon' => 0, 'active' => 0, 'done' => 1, 'stopped' => 2];
        usort($rows, static fn (array $a, array $b): int => [$rank[$a['sum']['state']], $a['sum']['next']['scheduled_start'] ?? '9', -$a['id']]
            <=> [$rank[$b['sum']['state']], $b['sum']['next']['scheduled_start'] ?? '9', -$b['id']]);

        return $rows;
    }

    /**
     * Ce que la fiche prestation affiche d'une série.
     *
     * @return array<string, mixed>|null
     */
    public function infoFor(int $bookingId): ?array
    {
        $series = $this->seriesOf($bookingId);
        if ($series === null) {
            return null;
        }
        $position = $total = 0;
        $upcoming = false;
        foreach ($this->visits((int) $series['id']) as $v) {
            if ($v['status'] === 'cancelled' && (int) $v['booking_id'] !== $bookingId) {
                continue;
            }
            $total++;
            if ((int) $v['booking_id'] === $bookingId) {
                $position = $total;
                $upcoming = in_array($v['status'], ['pending', 'confirmed'], true) && in_array($v['job_status'], ['unscheduled', 'scheduled'], true);
            }
        }
        $following = $upcoming ? count($this->followingIds($bookingId)) : 0;
        $tpl = json_decode((string) $series['template'], true);

        return [
            'id' => (int) $series['id'],
            'every' => self::every($this->rule($series)),
            'rhythm' => self::rhythm($this->rule($series)),
            'position' => $position,
            'total' => $total,
            'endless' => $series['end_mode'] === 'endless',
            'following' => $following,
            // Prix, prestation ou adresse retouchés ici seulement : l'équipe
            // peut étendre le changement aux dates suivantes.
            'changed' => $following > 0 && !self::sameContent($this->snapshot($bookingId), $tpl),
        ];
    }

    /**
     * Séries terminées à prolonger ou à classer (page d'accueil).
     *
     * @return list<array<string, mixed>>
     */
    public static function finished(Database $db): array
    {
        if (!self::enabled($db)) {
            return [];
        }

        return $db->select(
            "SELECT s.id, s.label, c.first_name, c.last_name, c.company_name, c.phone,
                    (SELECT MAX(j.scheduled_start) FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE b.series_id = s.id AND j.status = 'completed') AS last_at
               FROM booking_series s JOIN customers c ON c.id = s.customer_id
              WHERE s.status = 'active' AND s.end_mode <> 'endless' AND s.closed_at IS NULL
                AND EXISTS (SELECT 1 FROM bookings b JOIN jobs j ON j.booking_id = b.id WHERE b.series_id = s.id AND j.status = 'completed')
                AND NOT EXISTS (SELECT 1 FROM bookings b JOIN jobs j ON j.booking_id = b.id
                                 WHERE b.series_id = s.id AND j.status IN ('unscheduled','scheduled','en_route','in_progress') AND b.status <> 'cancelled')
              ORDER BY s.id",
        );
    }

    public static function ucfirst(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function isoDate(mixed $v): ?string
    {
        $v = (string) $v;
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }
}
