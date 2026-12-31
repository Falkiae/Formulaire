<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Technician\TimeBlocks;

/**
 * Place une suite de dates au planning, pour les rendez-vous récurrents comme
 * pour les passages d'un abonnement.
 *
 *  - Technicien habituel, sinon un collègue libre, sinon un des jours suivants.
 *  - Le jour demandé est tenu (« le dimanche ») : si personne n'a d'horaire à
 *    ce moment-là, la date ne glisse pas au lendemain. Elle reste, avec le
 *    technicien choisi s'il n'est ni en congé ni déjà pris, et l'équipe est
 *    avertie.
 */
final class VisitPlanner
{
    /** Un rendez-vous complet cherche une place les jours suivants. */
    private const MAX_SHIFT_DAYS = 6;

    private readonly TimeBlocks $blocks;

    public function __construct(private readonly Database $db)
    {
        $this->blocks = new TimeBlocks($db);
    }

    /**
     * @param list<array{date:string, series_date?:?string, fixed?:bool, tech?:?int, cars?:?int, active?:int}> $rows
     *        « active » : durée propre à cette date (sinon celle de $work)
     * @param array{mode:string, active:int, occupancy:int, location_id:?int, skills:list<int>} $work
     * @param list<int> $ignoreBookings rendez-vous de la suite qui vont bouger
     * @param bool $keepDay le jour de la semaine fait partie de la demande
     * @return list<array<string, mixed>> state : free | adapted | off (hors horaires) | none (à attribuer)
     */
    public function plan(array $rows, string $time, array $work, ?int $preferredTech, array $ignoreBookings = [], bool $keepDay = false): array
    {
        $workshop = $work['mode'] === 'workshop';
        $names = array_column($this->db->select('SELECT id, first_name FROM technicians WHERE is_active = 1 ORDER BY first_name'), 'first_name', 'id');
        $skilled = [];
        foreach ($this->db->select('SELECT technician_id, skill_id FROM technician_skills') as $s) {
            $skilled[(int) $s['technician_id']][] = (int) $s['skill_id'];
        }
        $trained = array_values(array_filter(
            array_map('intval', array_keys($names)),
            static fn (int $id): bool => array_diff($work['skills'], $skilled[$id] ?? []) === [],
        ));
        $locationId = $workshop ? $this->workshopId($work['location_id']) : null;
        $out = [];
        $taken = [];
        foreach ($rows as $row) {
            $active = max(15, (int) ($row['active'] ?? $work['active']));
            $pref = ($row['tech'] ?? null) ?: $preferredTech;
            $order = array_map('intval', array_keys($names));
            if ($pref !== null && isset($names[$pref])) {
                $order = array_values(array_unique([$pref, ...$order]));
            }
            $wanted = (string) $row['date'];
            $fixed = !empty($row['fixed']);

            $off = $fixed || $keepDay ? $this->offHours($trained, $wanted, $time, $active, $work['mode']) : null;
            if ($off !== null) {
                $out[] = $this->keepOff($row, $wanted, $time, $active, $work, $locationId, $pref, $names, $trained, $ignoreBookings, $taken, $off);
                continue;
            }

            $picked = null;
            $prefWhy = null;
            $maxShift = $fixed ? 0 : self::MAX_SHIFT_DAYS;
            for ($shift = 0; $shift <= $maxShift && $picked === null; $shift++) {
                $day = (new \DateTimeImmutable($wanted))->modify('+' . $shift . ' days')->format('Y-m-d');
                [$start, $end, $busyEnd] = self::span($day, $time, $active, $work);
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
                    } elseif (!in_array($techId, $trained, true)) {
                        $why = 'pas formé à cette prestation';
                    } else {
                        $why = $this->unavailableReason($techId, $start, $end, $work['mode'], $ignoreBookings);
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

            if ($picked === null) {
                $out[] = self::row($row, $wanted, self::span($wanted, $time, $active, $work)[0], null, null, '', 'none', 'Personne n\'est libre : technicien à choisir');
                continue;
            }
            [$day, $start, $techId, $bay] = $picked;
            self::take($taken, $start, $techId, $bay);
            $note = '';
            if ($day !== $wanted) {
                $next = (new \DateTimeImmutable($wanted))->modify('+1 day')->format('Y-m-d') === $day;
                $note = SeriesService::ucfirst(DateFmt::long($wanted, false)) . ' complet : ' . ($next ? 'jour suivant' : 'premier jour libre');
            } elseif ($pref !== null && $techId !== $pref) {
                $why = $prefWhy ?? 'indisponible';
                $note = ($names[$pref] ?? 'Technicien') . ' ' . ($why === 'ne travaille pas à cette heure' ? $why : 'est ' . $why) . ' : ' . ($names[$techId] ?? '') . ' proposé';
            }
            $out[] = self::row($row, $day, $start, $techId, $bay, (string) ($names[$techId] ?? ''), $note === '' ? 'free' : 'adapted', $note);
        }

        return $out;
    }

    /** Date hors des horaires de tout le monde : elle reste, avec le technicien choisi si possible. */
    private function keepOff(array $row, string $day, string $time, int $active, array $work, ?int $locationId, ?int $pref, array $names, array $trained, array $ignore, array &$taken, string $off): array
    {
        [$start, $end, $busyEnd] = self::span($day, $time, $active, $work);
        $bay = null;
        $why = null;
        if ($work['mode'] === 'workshop' && ($bay = $this->freeBay($locationId, $start, $busyEnd, $ignore, $taken)) === null) {
            $why = 'Pas de poste libre à l\'atelier : à vérifier';
        } elseif ($pref !== null && isset($names[$pref])) {
            $busy = isset($taken['t' . $pref . '|' . $start->format('Y-m-d H:i')]) ? 'déjà pris'
                : (!in_array($pref, $trained, true) ? 'pas formé à cette prestation' : $this->unavailableReason($pref, $start, $end, $work['mode'], $ignore, false));
            if ($busy === null) {
                self::take($taken, $start, $pref, $bay);

                return self::row($row, $day, $start, $pref, $bay, (string) $names[$pref], 'off', '', $off);
            }
            $why = $names[$pref] . ' est ' . $busy . ' : technicien à choisir';
        }

        return self::row($row, $day, $start, null, $why === null ? $bay : null, '', 'none', $why ?? '', $off);
    }

    /**
     * Personne n'a d'horaire à ce moment-là ? « day » : personne ne travaille ce
     * jour de la semaine ; « hour » : on travaille ce jour-là, pas à cette heure.
     *
     * @param list<int> $techs
     */
    private function offHours(array $techs, string $day, string $time, int $active, string $mode): ?string
    {
        if ($techs === []) {
            return null;
        }
        $start = Clock::fromDisplay($day . ' ' . substr($time, 0, 5) . ':00');
        foreach ($techs as $id) {
            if ($this->works($id, $start, $start->modify('+' . $active . ' minutes'), $mode)) {
                return null;
            }
        }

        return $this->worksThatDay($techs, $day, $mode) ? 'hour' : 'day';
    }

    /** @param list<int> $techs L'un d'eux a-t-il un horaire ce jour de la semaine ? */
    public function worksThatDay(array $techs, string $day, string $mode = 'onsite'): bool
    {
        if ($techs === []) {
            return false;
        }

        return $this->db->scalar(
            'SELECT 1 FROM technician_availability
              WHERE technician_id IN (' . implode(',', array_map('intval', $techs)) . ") AND weekday = :w AND mode IN (:m, 'both')
                AND (valid_from IS NULL OR valid_from <= :d) AND (valid_until IS NULL OR valid_until >= :d) LIMIT 1",
            ['w' => (int) (new \DateTimeImmutable($day))->format('w'), 'm' => $mode === 'workshop' ? 'workshop' : 'onsite', 'd' => $day],
        ) !== null;
    }

    /**
     * Pourquoi ce technicien ne peut pas prendre ce créneau (null = libre).
     *
     * @param list<int> $ignoreBookings
     * @param bool $hours false : hors horaires accepté
     */
    public function unavailableReason(int $techId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc, string $mode = 'onsite', array $ignoreBookings = [], bool $hours = true): ?string
    {
        $span = ['t' => $techId, 's' => $startUtc->format('Y-m-d H:i:s'), 'e' => $endUtc->format('Y-m-d H:i:s')];
        if ($this->db->scalar('SELECT 1 FROM technician_time_off WHERE technician_id = :t AND starts_at < :e AND ends_at > :s LIMIT 1', $span) !== null) {
            return 'en congé';
        }
        if ($this->blocks->blocking($techId, $span['s'], $span['e']) !== null) {
            return 'occupé (créneau bloqué)';
        }
        if ($hours && !$this->works($techId, $startUtc, $endUtc, $mode)) {
            return 'ne travaille pas à cette heure';
        }
        $ignore = implode(',', array_map('intval', $ignoreBookings));
        $busy = $this->db->scalar(
            "SELECT 1 FROM jobs WHERE technician_id = :t AND status NOT IN ('cancelled')
                AND scheduled_start IS NOT NULL AND scheduled_end IS NOT NULL
                AND scheduled_start < :e AND scheduled_end > :s" . ($ignore !== '' ? " AND booking_id NOT IN ({$ignore})" : '') . ' LIMIT 1',
            $span,
        );

        return $busy !== null ? 'déjà pris' : null;
    }

    private function works(int $techId, \DateTimeImmutable $startUtc, \DateTimeImmutable $endUtc, string $mode): bool
    {
        $s = Clock::toDisplay($startUtc);

        return $this->db->scalar(
            "SELECT 1 FROM technician_availability
              WHERE technician_id = :t AND weekday = :w AND mode IN (:m, 'both')
                AND start_time <= :s AND end_time >= :e
                AND (valid_from IS NULL OR valid_from <= :d) AND (valid_until IS NULL OR valid_until >= :d)
              LIMIT 1",
            [
                't' => $techId, 'm' => $mode === 'workshop' ? 'workshop' : 'onsite', 'w' => (int) $s->format('w'),
                's' => $s->format('H:i:s'), 'e' => Clock::toDisplay($endUtc)->format('H:i:s'), 'd' => $s->format('Y-m-d'),
            ],
        ) !== null;
    }

    /** @return array{0:\DateTimeImmutable, 1:\DateTimeImmutable, 2:\DateTimeImmutable} début, fin du travail, fin d'occupation du poste */
    private static function span(string $day, string $time, int $active, array $work): array
    {
        $start = Clock::fromDisplay($day . ' ' . substr($time, 0, 5) . ':00');
        $end = $start->modify('+' . $active . ' minutes');

        return [$start, $end, $work['mode'] === 'workshop' ? $start->modify('+' . max(15, (int) $work['occupancy']) . ' minutes') : $end];
    }

    /** @param array<string, bool> $taken */
    private static function take(array &$taken, \DateTimeImmutable $start, int $tech, ?int $bay): void
    {
        $taken['t' . $tech . '|' . $start->format('Y-m-d H:i')] = true;
        if ($bay !== null) {
            $taken['b' . $bay . '|' . $start->format('Y-m-d H:i')] = true;
        }
    }

    /** @return array<string, mixed> */
    private static function row(array $row, string $day, \DateTimeImmutable $start, ?int $tech, ?int $bay, string $name, string $state, string $note, ?string $off = null): array
    {
        return [
            'date' => $day,
            'series_date' => $row['series_date'] ?? $row['date'],
            'fixed' => !empty($row['fixed']),
            'tech' => ($row['tech'] ?? null) ?: null,
            'cars' => $row['cars'] ?? null,
            'start_utc' => $start->format('Y-m-d H:i:s'),
            'tech_id' => $tech,
            'bay_id' => $bay,
            'tech_name' => $name,
            'state' => $state,
            'note' => $note,
            'off' => $off,
            'label' => SeriesService::ucfirst(DateFmt::long($day)),
            'hour' => SeriesService::hour(Clock::format($start, 'H:i')),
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

    // --- Dates du rythme --------------------------------------------------------

    /**
     * Lignes de l'aperçu envoyées par le formulaire (dates changées ou
     * retirées à la main, technicien choisi), ou les dates du rythme si rien
     * n'est posté.
     *
     * @param list<string> $dates
     * @param list<int> $cars voitures de chaque passage (abonnements)
     * @return list<array{date:string, series_date:?string, fixed:bool, tech:?int, cars:?int}>
     */
    public static function rowsFrom(string $json, array $dates, int $max, array $cars = []): array
    {
        $posted = json_decode($json, true);
        $rows = [];
        if (is_array($posted) && $posted !== []) {
            $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
            foreach (array_slice($posted, 0, $max) as $r) {
                if (!is_array($r)) {
                    continue;
                }
                $theory = self::isoDate($r['series_date'] ?? '');
                $fixed = !empty($r['fixed']);
                // Une date décalée par nos soins repart de la date du rythme.
                $date = $fixed ? self::isoDate($r['date'] ?? '') : ($theory ?? self::isoDate($r['date'] ?? ''));
                if ($date === null || $date < $today) {
                    continue;
                }
                $n = (int) ($r['cars'] ?? 0);
                $rows[] = [
                    'date' => $date, 'series_date' => $theory ?? $date, 'fixed' => $fixed,
                    'tech' => (int) ($r['tech'] ?? 0) ?: null, 'cars' => $n > 0 ? min(50, $n) : null,
                ];
            }
        }
        if ($rows === []) {
            foreach (array_values($dates) as $i => $d) {
                $rows[] = ['date' => $d, 'series_date' => $d, 'fixed' => false, 'tech' => null, 'cars' => $cars[$i] ?? null];
            }
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['date'], $b['date']));

        return $rows;
    }

    /**
     * Quel rendez-vous existant prend quelle nouvelle date : ceux qui restent le
     * même jour d'abord, les autres dans l'ordre.
     *
     * @param array<int, string> $old rendez-vous → jour actuel ('' s'il n'en a pas), dans l'ordre
     * @param list<array<string, mixed>> $rows plan()
     * @return array{0:list<?int>, 1:list<int>} rendez-vous de chaque ligne (null = à créer), et ceux en trop
     */
    public static function pair(array $old, array $rows): array
    {
        $out = array_fill(0, count($rows), null);
        foreach ($rows as $i => $r) {
            $same = array_search($r['date'], $old, true);
            if ($same !== false) {
                $out[$i] = (int) $same;
                unset($old[$same]);
            }
        }
        foreach ($rows as $i => $r) {
            if ($out[$i] === null && $old !== []) {
                $out[$i] = (int) array_key_first($old);
                unset($old[$out[$i]]);
            }
        }

        return [$out, array_map('intval', array_keys($old))];
    }

    /**
     * Le jour demandé tombe hors des horaires : ce qu'il faut dire à l'équipe.
     *
     * @param list<array<string, mixed>> $plan
     * @param string $anchor une date du rythme
     * @return array{title:string, text:string}|null
     */
    public function dayWarning(array $plan, string $anchor, string $time, ?int $preferredTech): ?array
    {
        $off = array_values(array_filter($plan, static fn (array $r): bool => ($r['off'] ?? null) !== null && !$r['fixed']));
        if ($off === []) {
            return null;
        }
        $day = (string) strtok(DateFmt::long($anchor), ' ');
        $name = $preferredTech !== null ? (string) $this->db->scalar('SELECT first_name FROM technicians WHERE id = :t', ['t' => $preferredTech]) : '';
        $hour = $off[0]['off'] === 'hour';
        $who = $name !== '' ? $name . ' ne travaille pas' : 'Personne ne travaille';
        $kept = $name !== '' && array_filter($off, static fn (array $r): bool => $r['state'] === 'off') !== [];

        return [
            'title' => $who . ' ' . ($hour ? 'à cette heure-là le ' . $day : 'le ' . $day) . ' d\'habitude.',
            'text' => 'Les dates restent bien le ' . $day . ($hour ? ', à ' . SeriesService::hour($time) : '')
                . ($kept ? ', avec ' . $name . '. Mettez-vous d\'accord avant d\'enregistrer.' : '. Choisissez le technicien.'),
        ];
    }

    public static function isoDate(mixed $v): ?string
    {
        $v = is_scalar($v) ? (string) $v : '';
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $v);

        return $d !== false && $d->format('Y-m-d') === $v ? $v : null;
    }
}
