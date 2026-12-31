<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Admin\DispatchService;
use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\Utilities;
use Keepnew\Core\Database;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SendingPause;
use Keepnew\Rug\RugService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;
use Keepnew\Technician\TimeBlocks;
use Keepnew\Technician\WorkHours;

/**
 * Agenda de l'app technicien : les arrêts d'une ou plusieurs personnes, qui
 * est libre quand, et les deux gestes possibles depuis le téléphone (déplacer
 * un rendez-vous, le confier à quelqu'un d'autre).
 *
 * Les créneaux, le contrôle des chevauchements et le message au client sont
 * ceux du bureau : rien n'est recalculé autrement ici.
 */
final class AgendaService
{
    /** Pourquoi un rendez-vous est déplacé (facultatif, pour le bureau). */
    public const REASONS = ['Demande du client', 'Retard', 'Panne ou matériel', 'Autre'];

    /** Un trou plus court ne s'affiche pas : on n'y case pas de prestation. */
    private const MIN_FREE = 60;

    private const MOVABLE = ['scheduled', 'en_route'];
    private const UPCOMING = ['scheduled', 'en_route', 'in_progress'];

    public function __construct(
        private readonly Database $db,
        private readonly DispatchService $dispatch,
        private readonly RescheduleAvailabilityService $slots,
        private readonly BookingService $bookings,
    ) {
    }

    // ------------------------------------------------------------------
    // Droits
    // ------------------------------------------------------------------

    public static function isManager(string $role): bool
    {
        return in_array($role, ['admin', 'dispatcher'], true);
    }

    /**
     * Ce que la personne connectée peut faire. Sans la migration 032 : les
     * réglages de départ (toute l'équipe).
     *
     * @param array<string, mixed>|null $tech sa fiche technicien
     * @return array{me:int, manager:bool, sees_team:bool, move:string}
     */
    public static function access(?array $tech, string $role): array
    {
        $manager = self::isManager($role);
        $sees = $manager || (int) ($tech['sees_team'] ?? 1) === 1;
        $move = $manager ? 'team' : (string) ($tech['can_move'] ?? 'team');

        return [
            'me' => (int) ($tech['id'] ?? 0),
            'manager' => $manager,
            'sees_team' => $sees,
            'move' => !$sees && $move === 'team' ? 'own' : $move,
        ];
    }

    /**
     * @param array{me:int, manager:bool, sees_team:bool, move:string} $access
     * @param array<string, mixed> $job
     */
    public static function canMove(array $access, array $job): bool
    {
        if (!in_array($job['status'], self::MOVABLE, true) || empty($job['scheduled_start']) || (int) $job['technician_id'] === 0) {
            return false;
        }

        return $access['move'] === 'team' || ($access['move'] === 'own' && (int) $job['technician_id'] === $access['me']);
    }

    /** @return list<array{id:int, first:string, last:string, phone:string}> techniciens actifs */
    public function team(): array
    {
        return array_map(static fn (array $t): array => [
            'id' => (int) $t['id'], 'first' => trim((string) $t['first_name']), 'last' => trim((string) $t['last_name']), 'phone' => trim((string) ($t['phone'] ?? '')),
        ], $this->db->select('SELECT id, first_name, last_name, phone FROM technicians WHERE is_active = 1 ORDER BY first_name, last_name, id'));
    }

    // ------------------------------------------------------------------
    // Arrêts
    // ------------------------------------------------------------------

    /**
     * Les arrêts entre deux dates (heure belge), dans l'ordre : rendez-vous et
     * tournées tapis. Une tournée sans client n'y figure pas.
     *
     * @param list<int> $techIds
     * @param bool $withOpenTours aussi les tournées sans technicien (sa propre journée)
     * @return list<array<string, mixed>>
     */
    public function stops(string $from, string $to, array $techIds, bool $withOpenTours = false): array
    {
        $in = implode(',', array_map('intval', $techIds)) ?: '0';
        $sub = SchemaStatus::hasColumn($this->db, 'bookings', 'subscription_id') ? 'b.subscription_id' : 'NULL';
        $rugCount = SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')
            ? "(SELECT COUNT(*) FROM rug_orders o JOIN rugs r ON r.order_id = o.id WHERE o.visit_booking_id = b.id AND o.status = 'open' AND r.status = 'to_collect')"
            : '0';
        $stops = array_map(self::jobStop(...), $this->db->select(
            "SELECT j.id, j.technician_id, j.mode, j.status, j.scheduled_start, j.scheduled_end,
                    b.reference, b.total_cents, b.notes AS booking_notes, {$sub} AS subscription_id, {$rugCount} AS rugs_to_take,
                    EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'paid') AS is_paid,
                    EXISTS (SELECT 1 FROM audit_log al WHERE al.entity_type = 'job' AND al.entity_id = j.id AND al.action = 'tech.move' AND al.created_at >= :recent) AS is_moved,
                    c.first_name, c.last_name, c.company_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
             FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             JOIN customers c ON c.id = b.customer_id
             LEFT JOIN addresses a ON a.id = j.address_id
             WHERE j.technician_id IN ({$in}) AND j.status <> 'cancelled'
               AND j.scheduled_start BETWEEN :from AND :to
             ORDER BY j.scheduled_start, j.id",
            [
                'from' => Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'),
                'to' => Clock::fromDisplay($to . ' 23:59:59')->format('Y-m-d H:i:s'),
                'recent' => Clock::nowUtc()->modify('-1 day')->format('Y-m-d H:i:s'),
            ],
        ));
        if (RugService::enabled($this->db)) {
            foreach ($this->db->select(
                "SELECT t.id, t.technician_id, t.tour_date, t.window_from, t.window_to, t.status,
                        SUM(s.kind = 'pickup') AS pickups, SUM(s.kind = 'return') AS returns_n, SUM(s.status = 'planned') AS todo_n, COUNT(*) AS total_n
                   FROM rug_tours t JOIN rug_tour_stops s ON s.tour_id = t.id AND s.status <> 'cancelled'
                  WHERE t.tour_date BETWEEN :f AND :t AND (t.technician_id IN ({$in})" . ($withOpenTours ? ' OR t.technician_id IS NULL' : '') . ")
                  GROUP BY t.id, t.technician_id, t.tour_date, t.window_from, t.window_to, t.status ORDER BY t.window_from",
                ['f' => $from, 't' => $to],
            ) as $t) {
                $stops[] = self::tourStop($t);
            }
        }
        usort($stops, static fn (array $a, array $b): int => [$a['date'], $a['start_local'] ?? '99'] <=> [$b['date'], $b['start_local'] ?? '99']);

        return $stops;
    }

    /**
     * @param array<string, mixed> $j
     * @return array<string, mixed>
     */
    private static function jobStop(array $j): array
    {
        $local = static fn (?string $utc, string $format): ?string => $utc !== null && $utc !== '' ? Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), $format) : null;
        $abo = !empty($j['subscription_id']);
        $company = trim((string) ($j['company_name'] ?? ''));

        return [
            'id' => (int) $j['id'],
            'tech' => (int) $j['technician_id'],
            'date' => $local($j['scheduled_start'], 'Y-m-d'),
            'type' => $abo ? 'abo' : ($j['mode'] === 'workshop' ? 'atl' : 'dom'),
            'href' => '/tech/job/' . (int) $j['id'],
            'status' => $j['status'],
            'moved' => !empty($j['is_moved']) && in_array($j['status'], self::MOVABLE, true),
            'customer' => $abo && $company !== '' ? $company : trim(($j['first_name'] ?? '') . ' ' . ($j['last_name'] ?? '')),
            'phone' => $j['phone'] ?? null,
            'services' => trim((string) ($j['services'] ?? '')) ?: 'Prestation',
            'place' => $j['mode'] === 'workshop' ? 'Atelier' : (string) ($j['city'] ?? ''),
            'address' => trim(($j['street'] ?? '') . ' ' . ($j['number'] ?? '') . ', ' . ($j['postal_code'] ?? '') . ' ' . ($j['city'] ?? ''), ' ,'),
            'due' => $abo || !empty($j['is_paid']) ? 0 : (int) $j['total_cents'],
            'rugs' => (int) ($j['rugs_to_take'] ?? 0),
            'start_local' => $local($j['scheduled_start'], 'H:i'),
            'end_local' => $local($j['scheduled_end'], 'H:i'),
            'notes' => trim(implode(' · ', array_filter([(string) ($j['access_notes'] ?? ''), (string) ($j['booking_notes'] ?? '')], static fn (string $s): bool => trim($s) !== ''))),
        ];
    }

    /**
     * @param array<string, mixed> $t
     * @return array<string, mixed>
     */
    private static function tourStop(array $t): array
    {
        $n = static fn (int $c, string $w): string => $c > 0 ? $c . ' ' . $w . ($c > 1 ? 's' : '') : '';
        $done = (int) $t['total_n'] - (int) $t['todo_n'];

        return [
            'id' => (int) $t['id'], 'tech' => (int) $t['technician_id'], 'date' => (string) $t['tour_date'],
            'type' => 'tap', 'href' => '/tech/tapis/' . (int) $t['id'],
            // Pas encore validée : on la voit, sans pouvoir la commencer.
            'locked' => in_array($t['status'], ['open', 'closed'], true),
            'status' => (int) $t['todo_n'] === 0 ? 'completed' : ($done > 0 ? 'in_progress' : 'scheduled'),
            'moved' => false,
            'customer' => 'Tournée tapis',
            'services' => implode(', ', array_filter([$n((int) $t['returns_n'], 'retour'), $n((int) $t['pickups'], 'enlèvement')]))
                . ($done > 0 && (int) $t['todo_n'] > 0 ? ' · ' . $done . ' fait' . ($done > 1 ? 's' : '') : ''),
            'place' => '', 'address' => '', 'phone' => null, 'due' => 0, 'rugs' => 0, 'notes' => '',
            'start_local' => substr((string) $t['window_from'], 0, 5), 'end_local' => substr((string) $t['window_to'], 0, 5),
        ];
    }

    /** @param array<string, mixed> $stop un client absent ne compte pas dans le nombre d'arrêts */
    public static function counts(array $stop): bool
    {
        return $stop['status'] !== 'no_show' && empty($stop['presence']);
    }

    /**
     * Créneaux où ces techniciens accueillent les clients des tapis à
     * l'atelier, en lignes de l'agenda. Ce ne sont pas des arrêts : rien ne
     * s'ouvre et rien n'est compté.
     *
     * @param list<array<string, mixed>> $slots voir RugTourService::atelierAgenda()
     * @param list<int> $techIds
     * @return list<array<string, mixed>>
     */
    public static function presence(array $slots, array $techIds): array
    {
        $out = [];
        foreach ($slots as $s) {
            foreach (array_intersect(array_map('intval', array_column($s['who'], 'id')), $techIds) as $id) {
                $n = count($s['expected']);
                $out[] = [
                    'id' => 0, 'tech' => $id, 'date' => $s['date'], 'type' => 'tap', 'href' => null, 'status' => 'scheduled',
                    'presence' => true, 'locked' => true, 'moved' => false,
                    'customer' => ($s['kind'] === 'pickup' ? 'Retraits' : 'Dépôts') . ' à l\'atelier',
                    'services' => $n === 0 ? 'Aucun client attendu pour l\'instant' : $n . ' client' . ($n > 1 ? 's' : '') . ' : ' . implode(', ', $s['expected']),
                    'place' => '', 'address' => '', 'phone' => null, 'due' => 0, 'rugs' => 0, 'notes' => '',
                    'start_local' => $s['from'], 'end_local' => $s['to'],
                ];
            }
        }

        return $out;
    }

    /**
     * Temps bloqué par le bureau (réunion, matériel…), en lignes de l'agenda.
     * On le voit, on ne l'ouvre pas, et il n'est pas compté comme un arrêt.
     *
     * @param list<int> $techIds
     * @return list<array<string, mixed>>
     */
    public function blocked(string $from, string $to, array $techIds): array
    {
        $blocks = (new TimeBlocks($this->db))->occurrences($from, $to, $techIds);
        $names = $blocks === [] ? [] : array_column($this->team(), 'first', 'id');
        $out = [];
        foreach ($blocks as $b) {
            foreach (array_intersect($b['techs'], $techIds) as $id) {
                $with = array_values(array_filter(array_map(static fn (int $t): string => $t === $id ? '' : ($names[$t] ?? ''), $b['techs'])));
                $out[] = [
                    'id' => 0, 'tech' => $id, 'date' => $b['date'], 'type' => 'bloc', 'href' => null, 'status' => 'scheduled',
                    'presence' => true, 'locked' => true, 'moved' => false,
                    'customer' => $b['title'],
                    'services' => $with === [] ? '' : 'avec ' . (count($with) > 3 && count($with) + 1 === count($names) ? 'toute l\'équipe' : TimeBlocks::names($with)),
                    'place' => '', 'address' => '', 'phone' => null, 'due' => 0, 'rugs' => 0, 'notes' => '',
                    'start_local' => TimeBlocks::hm($b['from']), 'end_local' => TimeBlocks::hm($b['to']),
                ];
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Semaines
    // ------------------------------------------------------------------

    public static function monday(string $date): string
    {
        $d = new \DateTimeImmutable($date);

        return $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
    }

    /** « Cette semaine », « Semaine prochaine », « Dans 3 semaines »… */
    public static function weekName(string $date, string $today): string
    {
        $n = intdiv((int) (new \DateTimeImmutable(self::monday($today)))->diff(new \DateTimeImmutable(self::monday($date)))->format('%r%a'), 7);

        return match (true) {
            $n === 0 => 'Cette semaine',
            $n === 1 => 'Semaine prochaine',
            $n === -1 => 'Semaine passée',
            $n > 0 => 'Dans ' . $n . ' semaines',
            default => 'Il y a ' . -$n . ' semaines',
        };
    }

    /** « 18 – 24 janvier », « 28 décembre – 3 janvier ». */
    public static function weekRange(string $date): string
    {
        $monday = self::monday($date);
        $sunday = (new \DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        $words = static fn (string $d): string => implode(' ', array_slice(explode(' ', DateFmt::long($d, false)), 1, 2));

        return (substr($monday, 0, 7) === substr($sunday, 0, 7) ? (string) (int) substr($monday, 8) : $words($monday)) . ' – ' . $words($sunday);
    }

    /** Le jour affiché en arrivant sur une semaine : aujourd'hui, sinon le lundi. */
    public static function weekStart(string $date, string $today): string
    {
        return self::monday($date) === self::monday($today) ? $today : self::monday($date);
    }

    /** Points sous une date : un par arrêt ; pour l'équipe, la charge moyenne par personne. */
    public static function dots(int $stops, int $people = 1): int
    {
        return min(4, (int) ceil($stops / max(1, $people)));
    }

    // ------------------------------------------------------------------
    // Horaires et temps libre
    // ------------------------------------------------------------------

    /**
     * Horaires de travail, congés retirés, en minutes depuis minuit (heure
     * belge) ; `off` = absent toute la journée, `until` = dernier jour
     * d'absence.
     *
     * @param list<int> $techIds
     * @return array<int, array<string, array{windows:list<array{0:int, 1:int}>, off:bool, until:?string}>>
     */
    public function schedules(string $from, string $to, array $techIds): array
    {
        return (new WorkHours($this->db))->schedules($from, $to, $techIds);
    }

    /**
     * Les trous d'au moins une heure dans les horaires d'une personne.
     *
     * @param list<array{0:int, 1:int}> $windows
     * @param list<array<string, mixed>> $stops ses arrêts du jour
     * @param int $after rien avant cette minute (maintenant, pour aujourd'hui)
     * @return list<array{0:int, 1:int, 2:bool}> début, fin, « jusqu'à la fin de sa journée »
     */
    public static function gaps(array $windows, array $stops, int $after = 0): array
    {
        $last = $windows !== [] ? $windows[count($windows) - 1][1] : 0;
        foreach ($stops as $s) {
            if (!in_array($s['status'], ['no_show', 'cancelled'], true) && $s['start_local'] !== null) {
                $windows = WorkHours::cut($windows, self::min($s['start_local']), $s['end_local'] !== null ? self::min($s['end_local']) : 1440);
            }
        }
        $out = [];
        foreach ($windows as [$a, $b]) {
            if ($b - max($a, $after) >= self::MIN_FREE) {
                $out[] = [$a, $b, $b === $last];
            }
        }

        return $out;
    }

    /** « 08:30 » → 510. */
    public static function min(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }

    /** 510 → « 08:30 ». */
    public static function hm(int $min): string
    {
        return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
    }

    /**
     * Où en est quelqu'un ce jour-là, en quelques mots.
     *
     * @param list<array<string, mixed>> $stops
     * @param array{windows:list<array{0:int, 1:int}>, off:bool, until:?string} $schedule
     * @param int $now minute de la journée (0 = peu importe)
     */
    public static function state(array $stops, array $schedule, string $date, string $today, int $now = 0): string
    {
        $stops = array_values(array_filter($stops, self::counts(...)));
        if ($schedule['off'] && $stops === []) {
            return $schedule['until'] !== null && $schedule['until'] > $date ? 'Absent jusqu\'au ' . self::day($schedule['until']) : 'Absent';
        }
        if ($stops === []) {
            return $schedule['windows'] === [] ? 'Ne travaille pas' : 'Aucun arrêt';
        }
        // En congé avec des arrêts encore à son nom : ils sont à confier, pas en retard.
        $status = array_count_values(array_column($stops, 'status'));
        $left = $status['scheduled'] ?? 0;
        if ($schedule['off'] && $date >= $today && $left > 0 && !isset($status['en_route']) && !isset($status['in_progress'])) {
            return 'Absent, ' . $left . ' arrêt' . ($left > 1 ? 's' : '') . ' à confier';
        }
        if ($date !== $today) {
            return 'De ' . $stops[0]['start_local'] . ' à ' . (max(array_filter(array_column($stops, 'end_local'))) ?: '?');
        }
        foreach ($stops as $s) {
            $at = $s['type'] === 'tap' ? 'En tournée tapis' : ($s['place'] === 'Atelier' ? 'À l\'atelier' : 'Sur place' . ($s['place'] !== '' ? ' à ' . $s['place'] : ''));
            if ($s['status'] === 'in_progress') {
                return $at;
            }
            if ($s['status'] === 'en_route') {
                return 'En route' . ($s['place'] !== '' ? ' vers ' . $s['place'] : '');
            }
        }
        $late = false;
        foreach ($stops as $s) {
            if ($s['status'] !== 'scheduled') {
                continue;
            }
            if ($s['end_local'] !== null && self::min($s['end_local']) <= $now) {
                $late = true; // l'heure est passée, rien n'a été pointé
            } else {
                return 'Prochain : ' . ($s['type'] === 'tap' ? 'tournée tapis' : ($s['place'] === 'Atelier' ? 'atelier' : $s['place'])) . ' à ' . $s['start_local'];
            }
        }

        return $late ? 'Pas à jour : arrêt non pointé' : 'Arrêts terminés';
    }

    /** « vendredi 15 », avec le mois s'il n'est pas celui d'aujourd'hui. */
    public static function day(string $date): string
    {
        $long = DateFmt::long($date, false);

        return substr($date, 0, 7) === Clock::format(Clock::nowUtc(), 'Y-m') ? implode(' ', array_slice(explode(' ', $long), 0, 2)) : $long;
    }

    // ------------------------------------------------------------------
    // Un rendez-vous
    // ------------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function job(int $id): ?array
    {
        $series = SchemaStatus::hasColumn($this->db, 'bookings', 'series_id') ? 'b.series_id' : 'NULL';
        $sub = SchemaStatus::hasColumn($this->db, 'bookings', 'subscription_id') ? 'b.subscription_id' : 'NULL';
        $j = $this->db->selectOne(
            "SELECT j.*, b.reference, b.total_cents, b.notes AS booking_notes, {$series} AS series_id, {$sub} AS subscription_id, " . ClientMute::select($this->db) . ",
                    EXISTS (SELECT 1 FROM payments p WHERE p.booking_id = b.id AND p.status = 'paid') AS is_paid,
                    c.first_name, c.last_name, c.company_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes,
                    t.first_name AS tech_first, t.last_name AS tech_last, t.phone AS tech_phone,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN addresses a ON a.id = j.address_id
               LEFT JOIN technicians t ON t.id = j.technician_id
              WHERE j.id = :id AND j.status <> 'cancelled' AND j.scheduled_start IS NOT NULL",
            ['id' => $id],
        );

        return $j === null ? null : $j + ['stop' => self::jobStop($j + ['rugs_to_take' => 0])];
    }

    /**
     * Jours du mois (« Y-m ») où ce rendez-vous tient chez son technicien.
     *
     * @param array<string, mixed> $job
     * @return list<string>
     */
    public function freeDays(array $job, string $month): array
    {
        return $this->slots->datesWithSlots((int) $job['id'], $month, null, null, (int) $job['technician_id']);
    }

    /**
     * Heures libres d'un jour chez son technicien, sans l'heure actuelle.
     *
     * @param array<string, mixed> $job
     * @return array<string, ?int> « 14:00 » => poste d'atelier
     */
    public function freeTimes(array $job, string $date): array
    {
        $out = [];
        foreach ($this->slots->slotsForDate((int) $job['id'], $date, null, null, (int) $job['technician_id']) as $time => $techs) {
            if ($date !== $job['stop']['date'] || $time !== $job['stop']['start_local']) {
                $out[(string) $time] = $techs[0]['bay_id'] ?? null;
            }
        }

        return $out;
    }

    /**
     * Déplace un rendez-vous chez le même technicien. Même suite qu'au bureau :
     * message « rendez-vous déplacé », rappels, statut de la commande. Une date
     * d'une série bouge seule.
     *
     * @param array<string, mixed> $job
     * @return array{ok:bool, error:string, told:bool}
     */
    public function move(array $job, string $date, string $time, string $reason, ?int $userId): array
    {
        $free = $this->freeTimes($job, $date);
        if (!array_key_exists($time, $free)) {
            return ['ok' => false, 'error' => 'Ce créneau n\'est plus libre. Choisissez-en un autre.', 'told' => false];
        }
        $id = (int) $job['id'];
        $techId = (int) $job['technician_id'];
        $bookingId = (int) $job['booking_id'];
        $previous = $this->bookings->nextAppointmentStart($bookingId);
        $start = Clock::fromDisplay($date . ' ' . $time)->format('c');

        // À l'atelier, le créneau dépend aussi d'un poste libre.
        $r = $job['mode'] === 'workshop'
            ? $this->dispatch->reschedule($id, $techId, 'workshop', $free[$time], null, $start, $userId)
            : $this->dispatch->reassign($id, $techId, $start, $userId);
        if (!$r['ok']) {
            return ['ok' => false, 'error' => !empty($r['utilities']) ? Utilities::refusal() : 'Ce créneau n\'est plus libre. Choisissez-en un autre.', 'told' => false];
        }
        $by = self::who($this->db, $userId);
        $this->backToScheduled($job, $userId);
        $this->trace('tech.move', $job, $techId, Clock::fromDisplay($date . ' ' . $time)->format('Y-m-d H:i:s'), $reason, $userId, 'Déplacé par ' . $by . ' : '
            . DateFmt::utc($job['scheduled_start']) . ' → ' . DateFmt::eu($date) . ' ' . $time . ($reason !== '' ? ' (' . mb_strtolower($reason) . ')' : ''));

        $last = (int) $this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log WHERE booking_id = :b', ['b' => $bookingId]);
        $this->bookings->afterScheduleChange($bookingId, $previous, $userId);
        $told = !SendingPause::isPaused($this->db) && (int) $this->db->scalar(
            "SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND id > :last AND event_key IN (:r, 'booking_confirmed') AND status IN ('queued','sent')",
            ['b' => $bookingId, 'last' => $last, 'r' => NotificationService::RESCHEDULED],
        ) > 0;

        return ['ok' => true, 'error' => '', 'told' => $told];
    }

    /** Un rendez-vous d'un jour à venir : ni trajet, ni arrivée, ni « absent » avant ce jour-là. */
    public static function isAhead(array $job): bool
    {
        return ($job['status'] ?? '') === 'scheduled' && !empty($job['scheduled_start'])
            && Clock::format(new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')), 'Y-m-d') > Clock::format(Clock::nowUtc(), 'Y-m-d');
    }

    /**
     * « Je le fais aujourd'hui » : le rendez-vous passe à maintenant, même
     * durée. Le technicien est chez le client, ou s'est arrangé avec lui : pas
     * de créneau à vérifier, pas de message de changement.
     *
     * @param array<string, mixed> $job
     */
    public function doToday(array $job, ?int $userId): bool
    {
        if (!self::isAhead($job)) {
            return false;
        }
        $utc = new \DateTimeZone('UTC');
        $now = Clock::nowUtc();
        $start = $now->setTime((int) $now->format('H'), intdiv((int) $now->format('i'), 5) * 5);
        $length = $job['scheduled_end'] !== null
            ? (new \DateTimeImmutable((string) $job['scheduled_end'], $utc))->getTimestamp() - (new \DateTimeImmutable((string) $job['scheduled_start'], $utc))->getTimestamp()
            : 60 * max(1, (int) $job['active_duration_min']);
        $at = $start->format('Y-m-d H:i:s');
        $bookingId = (int) $job['booking_id'];
        $previous = $this->bookings->nextAppointmentStart($bookingId);
        $this->db->run(
            "UPDATE jobs SET scheduled_start = :s, scheduled_end = :e,
                    arrival_from = IF(arrival_from IS NULL, NULL, :af), arrival_to = IF(arrival_to IS NULL, NULL, :at)
              WHERE id = :id AND status = 'scheduled'",
            ['s' => $at, 'e' => $start->modify('+' . $length . ' seconds')->format('Y-m-d H:i:s'), 'af' => $at, 'at' => $start->modify('+120 minutes')->format('Y-m-d H:i:s'), 'id' => (int) $job['id']],
        );
        $this->trace('tech.move', $job, (int) $job['technician_id'], $at, 'Fait plus tôt', $userId, 'Avancé à aujourd\'hui par ' . self::who($this->db, $userId)
            . ' (prévu le ' . DateFmt::utc($job['scheduled_start']) . ')');
        $this->bookings->afterScheduleChange($bookingId, $previous, $userId, false);

        return true;
    }

    /**
     * Qui peut reprendre ce rendez-vous, au même moment : libre, possible mais
     * à vérifier (hors horaire, compétence), ou pris.
     *
     * @param array<string, mixed> $job
     * @return list<array{id:int, first:string, last:string, level:string, note:string}> level : free | check | busy
     */
    public function candidates(array $job): array
    {
        $date = (string) $job['stop']['date'];
        $from = self::min((string) $job['stop']['start_local']);
        $to = $from + max(1, (int) $job['active_duration_min']);
        $team = array_values(array_filter($this->team(), static fn (array $t): bool => $t['id'] !== (int) $job['technician_id']));
        $ids = array_column($team, 'id');
        $schedules = $this->schedules($date, $date, $ids);
        $byTech = [];
        foreach ([...$this->stops($date, $date, $ids), ...$this->blocked($date, $date, $ids)] as $s) {
            $byTech[$s['tech']][] = $s;
        }
        $missing = $this->withoutSkill((int) $job['id'], $ids);

        $out = [];
        foreach ($team as $t) {
            $sched = $schedules[$t['id']][$date];
            $before = $clash = null;
            foreach ($byTech[$t['id']] ?? [] as $s) {
                if (!in_array($s['status'], self::UPCOMING, true)) {
                    continue;
                }
                $a = self::min((string) $s['start_local']);
                $b = $s['end_local'] !== null ? self::min($s['end_local']) : 1440;
                if ($a < $to && $b > $from) {
                    $clash ??= $s;
                } elseif ($b <= $from && $s['type'] !== 'bloc') {
                    $before = $s;
                }
            }
            $inHours = array_filter($sched['windows'], static fn (array $w): bool => $w[0] <= $from && $w[1] >= $to) !== [];
            $what = static fn (array $s): string => match (true) {
                $s['type'] === 'bloc' => $s['customer'],
                $s['type'] === 'tap' => 'tournée tapis',
                $s['place'] === 'Atelier' => 'atelier',
                default => $s['place'],
            };
            $place = static fn (array $s): string => $s['type'] === 'tap' ? 'la tournée tapis' : ($s['place'] === 'Atelier' ? 'l\'atelier' : $s['place']);
            [$level, $note] = match (true) {
                $clash !== null => ['busy', 'Occupé de ' . $clash['start_local'] . ' à ' . ($clash['end_local'] ?? '?') . ', ' . $what($clash)],
                $sched['off'] => ['busy', 'Absent'],
                in_array($t['id'], $missing, true) => ['check', 'Libre, sans la compétence dans sa fiche'],
                !$inHours => ['check', 'Libre, hors de ses horaires'],
                $before !== null => ['free', 'Libre · quitte ' . $place($before) . ' à ' . $before['end_local']],
                default => ['free', 'Libre'],
            };
            $out[] = ['id' => $t['id'], 'first' => $t['first'], 'last' => $t['last'], 'level' => $level, 'note' => $note];
        }
        $rank = ['free' => 0, 'check' => 1, 'busy' => 2];
        usort($out, static fn (array $a, array $b): int => $rank[$a['level']] <=> $rank[$b['level']]);

        return $out;
    }

    /**
     * Confie un rendez-vous à quelqu'un d'autre, même jour, même heure : le
     * client ne reçoit rien.
     *
     * @param array<string, mixed> $job
     * @return array{ok:bool, error:string, travel_fits:bool}
     */
    public function assign(array $job, int $technicianId, ?int $userId): array
    {
        $to = array_values(array_filter($this->candidates($job), static fn (array $c): bool => $c['id'] === $technicianId))[0] ?? null;
        if ($to === null) {
            return ['ok' => false, 'error' => 'Choisissez à qui confier ce rendez-vous.', 'travel_fits' => false];
        }
        $bookingId = (int) $job['booking_id'];
        $previous = $this->bookings->nextAppointmentStart($bookingId);
        $id = (int) $job['id'];
        $r = match (true) {
            $to['level'] === 'busy' => ['ok' => false],
            // Même heure, au choix de l'équipe : la route ne bloque pas ici.
            // À l'atelier, le poste reste occupé aussi longtemps qu'avant.
            $job['mode'] === 'workshop' && (int) $job['bay_id'] > 0 => $this->dispatch->reschedule($id, $technicianId, 'workshop', (int) $job['bay_id'], null, $job['scheduled_start'] . ' UTC', $userId, true),
            default => $this->dispatch->reassign($id, $technicianId, null, $userId, true),
        };
        if (!$r['ok']) {
            return ['ok' => false, 'error' => !empty($r['utilities']) ? Utilities::refusal() : $to['first'] . ' n\'est plus libre à ce moment-là. Rien n\'a changé.', 'travel_fits' => false];
        }
        $this->backToScheduled($job, $userId);
        $this->trace('tech.assign', $job, $technicianId, (string) $job['scheduled_start'], '', $userId,
            'Confié à ' . $to['first'] . ' par ' . self::who($this->db, $userId) . ' (avant : ' . $job['tech_first'] . ')');
        $this->bookings->afterScheduleChange($bookingId, $previous, $userId);

        return ['ok' => true, 'error' => '', 'travel_fits' => (bool) ($r['travel_fits'] ?? true)];
    }

    /**
     * Techniciens à qui il manque une compétence demandée par ce rendez-vous.
     *
     * @param list<int> $ids
     * @return list<int>
     */
    private function withoutSkill(int $jobId, array $ids): array
    {
        $in = implode(',', array_map('intval', $ids)) ?: '0';

        return array_map(static fn (array $r): int => (int) $r['id'], $this->db->select(
            "SELECT DISTINCT t.id FROM technicians t
               JOIN booking_items bi ON bi.job_id = :j
               JOIN service_skills ss ON ss.service_id = bi.service_id
              WHERE t.id IN ({$in})
                AND NOT EXISTS (SELECT 1 FROM technician_skills ts WHERE ts.technician_id = t.id AND ts.skill_id = ss.skill_id)",
            ['j' => $jobId],
        ));
    }

    /** « En route » n'a plus de sens si le rendez-vous change de jour ou de mains. */
    private function backToScheduled(array $job, ?int $userId): void
    {
        if ($job['status'] === 'en_route') {
            $this->db->run("UPDATE jobs SET status = 'scheduled' WHERE id = :id AND status = 'en_route'", ['id' => (int) $job['id']]);
            $this->history($job, 'scheduled', 'N\'est plus en route', $userId);
        }
    }

    /** @param array<string, mixed> $job */
    private function trace(string $action, array $job, int $techId, string $start, string $reason, ?int $userId, string $note): void
    {
        $this->db->insert('audit_log', [
            'user_id' => $userId,
            'action' => $action,
            'entity_type' => 'job',
            'entity_id' => (int) $job['id'],
            'old_values' => json_encode(['start' => (string) $job['scheduled_start'], 'technician_id' => (int) $job['technician_id']], JSON_UNESCAPED_UNICODE),
            'new_values' => json_encode(['start' => $start, 'technician_id' => $techId, 'reason' => $reason], JSON_UNESCAPED_UNICODE),
            'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ]);
        $this->history($job, 'scheduled', $note, $userId);
    }

    /** @param array<string, mixed> $job */
    private function history(array $job, string $status, string $note, ?int $userId): void
    {
        $this->db->insert('booking_status_history', [
            'booking_id' => (int) $job['booking_id'], 'job_id' => (int) $job['id'],
            'old_status' => null, 'new_status' => $status,
            'changed_by' => $userId, 'note' => mb_substr($note, 0, 255),
            'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ]);
    }

    private static function who(Database $db, ?int $userId): string
    {
        $name = $userId !== null ? trim((string) $db->scalar('SELECT first_name FROM users WHERE id = :u', ['u' => $userId])) : '';

        return $name !== '' ? $name : 'l\'équipe';
    }

    // ------------------------------------------------------------------
    // Ce qui a changé
    // ------------------------------------------------------------------

    /**
     * Rendez-vous déplacés ou confiés depuis l'app, depuis hier matin : le
     * dernier changement de chacun, s'il est encore à venir.
     *
     * @param int $techId seulement ce qui touche ce technicien (0 = tous)
     * @param int $exceptUser sans ses propres changements
     * @return list<array{job_id:int, action:string, at:string, user_id:int, by:string, by_tech:int, by_last:string, customer:string, from:string, to:string, from_tech:int, to_tech:int, from_name:string, to_name:string, reason:string}>
     */
    public static function changes(Database $db, int $techId = 0, int $exceptUser = 0): array
    {
        $since = Clock::fromDisplay(Clock::toDisplay(Clock::nowUtc())->modify('-1 day')->format('Y-m-d') . ' 00:00:00');
        $rows = $db->select(
            "SELECT al.id, al.action, al.entity_id, al.user_id, al.old_values, al.new_values, al.created_at,
                    u.first_name AS by_first, u.last_name AS by_last, bt.id AS by_tech,
                    c.first_name, c.last_name, c.company_name
               FROM audit_log al
               JOIN jobs j ON j.id = al.entity_id AND j.status IN ('scheduled','en_route','in_progress')
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN users u ON u.id = al.user_id
               LEFT JOIN technicians bt ON bt.user_id = u.id
              WHERE al.entity_type = 'job' AND al.action IN ('tech.move','tech.assign') AND al.created_at >= :since
              ORDER BY al.id DESC LIMIT 200",
            ['since' => $since->format('Y-m-d H:i:s')],
        );
        $names = [];
        foreach ($db->select('SELECT id, first_name FROM technicians') as $t) {
            $names[(int) $t['id']] = (string) $t['first_name'];
        }
        $out = $seen = [];
        foreach ($rows as $r) {
            $old = json_decode((string) $r['old_values'], true) ?: [];
            $new = json_decode((string) $r['new_values'], true) ?: [];
            $touched = [(int) ($old['technician_id'] ?? 0), (int) ($new['technician_id'] ?? 0)];
            if (isset($seen[$r['entity_id']]) || ($techId > 0 && !in_array($techId, $touched, true))) {
                continue;
            }
            $seen[$r['entity_id']] = true;
            if ($exceptUser > 0 && (int) $r['user_id'] === $exceptUser) {
                continue;
            }
            $company = trim((string) ($r['company_name'] ?? ''));
            $out[] = [
                'job_id' => (int) $r['entity_id'], 'action' => (string) $r['action'], 'at' => (string) $r['created_at'],
                'user_id' => (int) $r['user_id'], 'by' => trim((string) $r['by_first']) ?: 'L\'équipe', 'by_last' => (string) $r['by_last'], 'by_tech' => (int) $r['by_tech'],
                'customer' => $company !== '' ? $company : trim($r['first_name'] . ' ' . $r['last_name']),
                'from' => self::when((string) ($old['start'] ?? '')), 'to' => self::when((string) ($new['start'] ?? '')),
                'from_tech' => $touched[0], 'to_tech' => $touched[1],
                'from_name' => $names[$touched[0]] ?? '', 'to_name' => $names[$touched[1]] ?? '',
                'reason' => (string) ($new['reason'] ?? ''),
            ];
        }

        return $out;
    }

    /** Instant UTC → « vendredi 15, 14:00 » (heure belge). */
    public static function when(string $utc): string
    {
        if ($utc === '') {
            return '';
        }
        $d = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));

        return self::day(Clock::format($d, 'Y-m-d')) . ', ' . Clock::format($d, 'H:i');
    }
}
