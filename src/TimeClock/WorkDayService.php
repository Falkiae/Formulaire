<?php

declare(strict_types=1);

namespace Keepnew\TimeClock;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Pointage de la journée : le technicien pointe en arrivant sur le premier
 * chantier (ou au point de rendez-vous) et dépointe en quittant le dernier.
 *
 * Immuable : on n'efface ni ne modifie jamais une ligne work_day_events. Le
 * bureau corrige en ajoutant une ligne qui remplace l'originale (replaces_id),
 * avec un motif ; l'historique garde les deux.
 */
final class WorkDayService
{
    public const STATUS_LABELS = [
        'none' => 'Pas pointé',
        'open' => 'En cours',
        'review' => 'À vérifier',
        'no_clock' => 'Pas pointé',
        'corrected' => 'Corrigé',
        'break_completed' => 'Pause complétée',
        'ok' => 'OK',
        'off' => 'Congé',
        'holiday' => 'Férié',
    ];

    private ?WorkDayCalculator $calculator = null;

    public function __construct(private readonly Database $db)
    {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'technicians', 'weekly_hours');
    }

    public static function today(): string
    {
        return Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
    }

    public function setting(string $key, int $default): int
    {
        $v = $this->db->scalar('SELECT value FROM settings WHERE `key` = :k', ['k' => $key]);

        return $v !== null && $v !== '' ? (int) $v : $default;
    }

    public function calculator(): WorkDayCalculator
    {
        return $this->calculator ??= new WorkDayCalculator(
            max(0, $this->setting('timeclock.min_break_min', 30)),
            max(0, $this->setting('timeclock.min_break_after_hours', 0)),
        );
    }

    // --- Pointage par le technicien --------------------------------------------

    /**
     * Pointe un événement de la journée en cours (bouton de l'app).
     *
     * @throws \DomainException si l'action ne correspond pas à l'état
     */
    public function punch(int $technicianId, string $type, string $source = 'tech', ?int $userId = null): void
    {
        $date = self::today();
        $state = $this->day($technicianId, $date)['state'];
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');

        $allowed = match ($type) {
            'day_start' => $state === 'none',
            'pause_start' => $state === 'working',
            'pause_end' => $state === 'paused',
            'day_end' => in_array($state, ['working', 'paused'], true),
            default => false,
        };
        if (!$allowed) {
            throw new \DomainException(match ($type) {
                'day_start' => $state === 'ended' ? 'Votre journée est déjà terminée.' : 'Votre journée est déjà commencée.',
                'pause_start' => 'Commencez votre journée avant de prendre une pause.',
                'pause_end' => "Vous n'êtes pas en pause.",
                default => "Votre journée n'est pas commencée.",
            });
        }

        $this->db->transaction(function (Database $db) use ($technicianId, $date, $type, $source, $userId, $state, $now): void {
            // Fin de journée pendant une pause : la pause s'arrête au même moment.
            if ($type === 'day_end' && $state === 'paused') {
                $this->insertEvent($db, $technicianId, $date, 'pause_end', $now, $source, $userId);
            }
            $this->insertEvent($db, $technicianId, $date, $type, $now, $source, $userId);
        });
    }

    /**
     * « En route » ou « Je suis arrivé » sans avoir pointé : la journée commence
     * à la même heure. Renvoie true si le pointage vient d'être fait.
     */
    public function ensureStarted(int $technicianId, ?int $userId = null): bool
    {
        if ($this->day($technicianId, self::today())['state'] !== 'none') {
            return false;
        }
        $this->insertEvent($this->db, $technicianId, self::today(), 'day_start', Clock::nowUtc()->format('Y-m-d H:i:s'), 'auto', $userId);

        return true;
    }

    private function insertEvent(Database $db, int $technicianId, string $date, string $type, string $utc, string $source, ?int $userId, ?int $replaces = null, bool $void = false, ?string $reason = null): int
    {
        return $db->insert('work_day_events', [
            'technician_id' => $technicianId,
            'work_date' => $date,
            'event_type' => $type,
            'occurred_at' => $utc,
            'source' => $source,
            'replaces_id' => $replaces,
            'is_void' => $void ? 1 : 0,
            'reason' => $reason,
            'created_by' => $userId,
        ]);
    }

    // --- Correction par le bureau ---------------------------------------------

    /**
     * Corrige une journée à partir du formulaire : début, fin et pauses en
     * heure locale (« 16:55 » ; vide = retirer). Seules les valeurs changées
     * ajoutent une ligne ; le motif est obligatoire.
     *
     * @param array{start?:string, end?:string, pauses?:list<array{start?:string,end?:string,start_id?:int|string,end_id?:int|string}>} $form
     * @return int nombre de lignes ajoutées
     */
    public function correct(int $technicianId, string $date, array $form, string $reason, ?int $userId): int
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \DomainException('Indiquez le motif de la correction.');
        }
        $effective = [];
        foreach ($this->effectiveEvents($technicianId, $date, $date)[$date] ?? [] as $ev) {
            $effective[(int) $ev['id']] = $ev;
        }
        $first = static function (string $type) use ($effective): ?array {
            foreach ($effective as $ev) {
                if ($ev['event_type'] === $type) {
                    return $ev;
                }
            }

            return null;
        };
        $last = static function (string $type) use ($effective): ?array {
            $found = null;
            foreach ($effective as $ev) {
                if ($ev['event_type'] === $type) {
                    $found = $ev;
                }
            }

            return $found;
        };

        // Ce qu'il faut changer : [type, ligne actuelle|null, heure voulue|''].
        $wanted = [
            ['day_start', $first('day_start'), trim((string) ($form['start'] ?? ''))],
            ['day_end', $last('day_end'), trim((string) ($form['end'] ?? ''))],
        ];
        foreach ($form['pauses'] ?? [] as $p) {
            foreach (['start' => 'pause_start', 'end' => 'pause_end'] as $k => $type) {
                $id = (int) ($p[$k . '_id'] ?? 0);
                $row = $id > 0 && isset($effective[$id]) && $effective[$id]['event_type'] === $type ? $effective[$id] : null;
                $wanted[] = [$type, $row, trim((string) ($p[$k] ?? ''))];
            }
        }

        $startTime = $wanted[0][2];
        $endTime = $wanted[1][2];
        if ($startTime === '' && $endTime !== '') {
            throw new \DomainException("Indiquez l'heure de début de journée.");
        }
        $toUtc = function (string $hm) use ($date): string {
            if (!preg_match('/^([01]?\d|2[0-3])[:h]([0-5]\d)$/', $hm, $m)) {
                throw new \DomainException('Heure invalide : « ' . $hm . ' » (format 16:55).');
            }

            return Clock::fromDisplay(sprintf('%s %02d:%02d:00', $date, (int) $m[1], (int) $m[2]))->format('Y-m-d H:i:s');
        };
        if ($startTime !== '' && $endTime !== '' && $toUtc($endTime) <= $toUtc($startTime)) {
            throw new \DomainException("L'heure de fin doit suivre l'heure de début.");
        }
        foreach ($form['pauses'] ?? [] as $p) {
            $a = trim((string) ($p['start'] ?? ''));
            $b = trim((string) ($p['end'] ?? ''));
            if (($a === '') !== ($b === '')) {
                throw new \DomainException('Une pause a besoin d\'une heure de début et de fin.');
            }
            if ($a !== '' && $toUtc($b) < $toUtc($a)) {
                throw new \DomainException('Une pause finit avant de commencer.');
            }
        }

        return $this->db->transaction(function (Database $db) use ($wanted, $toUtc, $technicianId, $date, $userId, $reason): int {
            $added = 0;
            foreach ($wanted as [$type, $row, $time]) {
                if ($row === null && $time === '') {
                    continue;
                }
                if ($row !== null && $time === '') {
                    $this->insertEvent($db, $technicianId, $date, $type, (string) $row['occurred_at'], 'admin', $userId, (int) $row['id'], true, $reason);
                    $added++;
                    continue;
                }
                $utc = $toUtc($time);
                if ($row !== null && substr((string) $row['occurred_at'], 0, 16) === substr($utc, 0, 16)) {
                    continue;
                }
                $this->insertEvent($db, $technicianId, $date, $type, $utc, 'admin', $userId, $row !== null ? (int) $row['id'] : null, false, $reason);
                $added++;
            }
            if ($added > 0) {
                $db->insert('audit_log', [
                    'user_id' => $userId,
                    'action' => 'work_day.correct',
                    'entity_type' => 'technician',
                    'entity_id' => $technicianId,
                    'old_values' => json_encode(['date' => $date, 'reason' => $reason], JSON_UNESCAPED_UNICODE),
                ]);
            }

            return $added;
        });
    }

    // --- Lecture ---------------------------------------------------------------

    /**
     * Événements effectifs (ni remplacés ni annulés), par jour.
     *
     * @return array<string, list<array<string,mixed>>>
     */
    public function effectiveEvents(int $technicianId, string $from, string $to): array
    {
        $rows = $this->allEvents($technicianId, $from, $to);
        $replaced = [];
        foreach ($rows as $r) {
            if ($r['replaces_id'] !== null) {
                $replaced[(int) $r['replaces_id']] = true;
            }
        }
        $out = [];
        foreach ($rows as $r) {
            if (isset($replaced[(int) $r['id']]) || (int) $r['is_void'] === 1) {
                continue;
            }
            $out[(string) $r['work_date']][] = $r;
        }
        foreach ($out as &$list) {
            usort($list, static fn (array $a, array $b): int => [(string) $a['occurred_at'], (int) $a['id']] <=> [(string) $b['occurred_at'], (int) $b['id']]);
        }

        return $out;
    }

    /** @return list<array<string,mixed>> */
    private function allEvents(int $technicianId, string $from, string $to): array
    {
        return $this->db->select(
            "SELECT e.*, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS author FROM work_day_events e LEFT JOIN users u ON u.id = e.created_by
              WHERE e.technician_id = :t AND e.work_date BETWEEN :f AND :to ORDER BY e.id",
            ['t' => $technicianId, 'f' => $from, 'to' => $to],
        );
    }

    /**
     * Historique des corrections d'une journée, du plus récent au plus ancien.
     *
     * @return list<array{at:string, author:string, reason:string, text:string}>
     */
    public function history(int $technicianId, string $date): array
    {
        $rows = $this->allEvents($technicianId, $date, $date);
        $byId = [];
        foreach ($rows as $r) {
            $byId[(int) $r['id']] = $r;
        }
        $names = ['day_start' => 'Début', 'day_end' => 'Fin', 'pause_start' => 'Début de pause', 'pause_end' => 'Fin de pause'];
        $time = static fn (string $utc): string => Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), 'H:i');
        $out = [];
        foreach (array_reverse($rows) as $r) {
            if ($r['source'] !== 'admin') {
                continue;
            }
            $old = $r['replaces_id'] !== null ? ($byId[(int) $r['replaces_id']] ?? null) : null;
            $label = $names[$r['event_type']] ?? $r['event_type'];
            $text = match (true) {
                (int) $r['is_void'] === 1 => $label . ' ' . ($old !== null ? $time((string) $old['occurred_at']) : '') . ' retiré',
                $old !== null => $label . ' ' . $time((string) $old['occurred_at']) . ' → ' . $time((string) $r['occurred_at']),
                default => $label . ' ajouté : ' . $time((string) $r['occurred_at']),
            };
            $out[] = [
                'at' => Clock::format(new \DateTimeImmutable((string) $r['created_at'], new \DateTimeZone('UTC')), 'd/m à H:i'),
                'author' => (string) ($r['author'] ?? ''),
                'reason' => (string) ($r['reason'] ?? ''),
                'text' => $text,
            ];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public function day(int $technicianId, string $date): array
    {
        return $this->days($technicianId, $date, $date)[$date];
    }

    /**
     * Aperçu de « Terminer ma journée » : la journée d'aujourd'hui calculée
     * comme si elle se terminait maintenant (pause minimum comprise).
     *
     * @return array<string,mixed>
     */
    public function previewEnd(int $technicianId): array
    {
        $date = self::today();
        $day = $this->day($technicianId, $date);
        if (!in_array($day['state'], ['working', 'paused'], true)) {
            return $day;
        }
        $now = Clock::nowUtc()->getTimestamp();
        $events = $day['events'];
        if ($day['state'] === 'paused') {
            $events[] = ['id' => 0, 'event_type' => 'pause_end', 'occurred_at' => $now, 'source' => 'tech'];
        }
        $events[] = ['id' => 0, 'event_type' => 'day_end', 'occurred_at' => $now, 'source' => 'tech'];
        $preview = $this->calculator()->compute($events, $this->jobsByDay($technicianId, $date, $date)[$date] ?? [], $now, true);

        return $preview + ['preview' => true, 'date' => $date, 'events' => $events, 'corrected' => $day['corrected'], 'auto_start' => $day['auto_start'], 'status' => 'open'];
    }

    /**
     * Toutes les journées d'un technicien entre deux dates locales (incluses).
     *
     * @return array<string, array<string,mixed>>
     */
    public function days(int $technicianId, string $from, string $to): array
    {
        $events = $this->effectiveEvents($technicianId, $from, $to);
        $jobs = $this->jobsByDay($technicianId, $from, $to);
        $corrected = [];
        foreach ($this->db->select(
            "SELECT DISTINCT work_date FROM work_day_events WHERE technician_id = :t AND source = 'admin' AND work_date BETWEEN :f AND :to",
            ['t' => $technicianId, 'f' => $from, 'to' => $to],
        ) as $r) {
            $corrected[(string) $r['work_date']] = true;
        }
        $today = self::today();
        $now = Clock::nowUtc()->getTimestamp();
        $off = $this->timeOffByDay($technicianId, $from, $to);
        $out = [];
        $d = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        while ($d <= $end) {
            $date = $d->format('Y-m-d');
            $ev = array_map(static fn (array $r): array => [
                'id' => (int) $r['id'],
                'event_type' => (string) $r['event_type'],
                'occurred_at' => (new \DateTimeImmutable((string) $r['occurred_at'], new \DateTimeZone('UTC')))->getTimestamp(),
                'source' => (string) $r['source'],
            ], $events[$date] ?? []);
            $day = $this->calculator()->compute($ev, $jobs[$date] ?? [], $now, $date === $today);
            $day['date'] = $date;
            $day['events'] = $ev;
            $day['corrected'] = isset($corrected[$date]);
            $day['auto_start'] = $ev !== [] && $ev[0]['source'] === 'auto';
            $day['status'] = match (true) {
                in_array($day['state'], ['working', 'paused'], true) => 'open',
                $day['state'] === 'missing_end' => 'review',
                $day['state'] === 'none' && $day['jobs'] !== [] && $date < $today => 'no_clock',
                $day['state'] === 'none' && BelgianCalendar::isHoliday($date) => 'holiday',
                $day['state'] === 'none' && ($off[$date] ?? 0) >= 24 * 60 => 'off',
                $day['state'] === 'none' => 'none',
                $day['corrected'] => 'corrected',
                $day['pause_added_min'] > 0 => 'break_completed',
                default => 'ok',
            };
            $out[$date] = $day;
            $d = $d->modify('+1 day');
        }

        return $out;
    }

    /**
     * Chronos des chantiers et heure « En route », jour par jour.
     *
     * @return array<string, list<array{id:int, label:string, planned_min:int, intervals:list<array{0:int,1:?int}>, en_route_at:?int}>>
     */
    private function jobsByDay(int $technicianId, string $from, string $to): array
    {
        $a = Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s');
        $b = Clock::fromDisplay((new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00')->format('Y-m-d H:i:s');
        $entries = $this->db->select(
            "SELECT t.job_id, t.entry_type, t.occurred_at, j.active_duration_min,
                    TRIM(CONCAT(COALESCE(c.company_name, ''), ' ', IF(c.company_name IS NULL OR c.company_name = '', CONCAT(c.first_name, ' ', c.last_name), ''))) AS customer,
                    (SELECT GROUP_CONCAT(bi.label_snapshot SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
               FROM time_entries t
               JOIN jobs j ON j.id = t.job_id
               JOIN bookings bk ON bk.id = j.booking_id
               JOIN customers c ON c.id = bk.customer_id
              WHERE t.technician_id = :t AND t.occurred_at >= :a AND t.occurred_at < :b
                AND NOT EXISTS (SELECT 1 FROM time_entries x WHERE x.corrects_id = t.id)
              ORDER BY t.occurred_at, t.id",
            ['t' => $technicianId, 'a' => $a, 'b' => $b],
        );
        $routes = [];
        foreach ($this->db->select(
            "SELECT h.job_id, MAX(h.created_at) AS at FROM booking_status_history h JOIN jobs j ON j.id = h.job_id
              WHERE j.technician_id = :t AND h.new_status = 'en_route' AND h.created_at >= :a AND h.created_at < :b
              GROUP BY h.job_id",
            ['t' => $technicianId, 'a' => $a, 'b' => $b],
        ) as $r) {
            $routes[(int) $r['job_id']] = (new \DateTimeImmutable((string) $r['at'], new \DateTimeZone('UTC')))->getTimestamp();
        }

        $jobs = [];
        foreach ($entries as $e) {
            $jid = (int) $e['job_id'];
            $ts = (new \DateTimeImmutable((string) $e['occurred_at'], new \DateTimeZone('UTC')))->getTimestamp();
            $jobs[$jid] ??= [
                'id' => $jid,
                'label' => trim((string) $e['customer']) . ($e['services'] ? ' · ' . $e['services'] : ''),
                'planned_min' => (int) $e['active_duration_min'],
                'intervals' => [],
                'en_route_at' => $routes[$jid] ?? null,
                'date' => Clock::toDisplay(new \DateTimeImmutable((string) $e['occurred_at'], new \DateTimeZone('UTC')))->format('Y-m-d'),
                'open' => null,
            ];
            $j = &$jobs[$jid];
            if (in_array($e['entry_type'], ['start', 'resume'], true)) {
                $j['open'] ??= $ts;
            } elseif ($j['open'] !== null) {
                $j['intervals'][] = [$j['open'], $ts];
                $j['open'] = null;
            }
            unset($j);
        }
        $out = [];
        foreach ($jobs as $j) {
            if ($j['open'] !== null) {
                $j['intervals'][] = [$j['open'], null];
            }
            $date = $j['date'];
            unset($j['open'], $j['date']);
            $out[$date][] = $j;
        }

        return $out;
    }

    // --- Contrat ---------------------------------------------------------------

    /**
     * Minutes dues entre deux dates locales : heures/semaine ÷ 5 par jour
     * ouvrable, sans les jours fériés ni les absences encodées.
     *
     * @param array<string,mixed> $technician
     */
    public function dueMinutes(array $technician, string $from, string $to): int
    {
        if ($to < $from) {
            return 0;
        }
        $daily = (int) round(((float) ($technician['weekly_hours'] ?? 37)) * 60 / 5);
        $off = $this->timeOffByDay((int) $technician['id'], $from, $to);
        $total = 0;
        $d = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        while ($d <= $end) {
            $date = $d->format('Y-m-d');
            if ((int) $d->format('N') <= 5 && !BelgianCalendar::isHoliday($date)) {
                $total += max(0, $daily - min($daily, $off[$date] ?? 0));
            }
            $d = $d->modify('+1 day');
        }

        return $total;
    }

    /**
     * Minutes d'absence par jour local. Une absence de 6 h ou plus dans la
     * journée compte pour la journée entière.
     *
     * @return array<string, int>
     */
    public function timeOffByDay(int $technicianId, string $from, string $to): array
    {
        $a = Clock::fromDisplay($from . ' 00:00:00');
        $b = Clock::fromDisplay((new \DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d') . ' 00:00:00');
        $rows = $this->db->select(
            'SELECT starts_at, ends_at FROM technician_time_off WHERE technician_id = :t AND starts_at < :b AND ends_at > :a',
            ['t' => $technicianId, 'a' => $a->format('Y-m-d H:i:s'), 'b' => $b->format('Y-m-d H:i:s')],
        );
        $out = [];
        foreach ($rows as $r) {
            $s = max($a->getTimestamp(), (new \DateTimeImmutable((string) $r['starts_at'], new \DateTimeZone('UTC')))->getTimestamp());
            $e = min($b->getTimestamp(), (new \DateTimeImmutable((string) $r['ends_at'], new \DateTimeZone('UTC')))->getTimestamp());
            $day = Clock::toDisplay((new \DateTimeImmutable('@' . $s)))->setTime(0, 0);
            while ($day->getTimestamp() < $e) {
                $next = $day->modify('+1 day');
                $overlap = min($e, $next->getTimestamp()) - max($s, $day->getTimestamp());
                if ($overlap > 0) {
                    $k = $day->format('Y-m-d');
                    $out[$k] = ($out[$k] ?? 0) + intdiv($overlap, 60);
                }
                $day = $next;
            }
        }
        foreach ($out as $k => $m) {
            if ($m >= 360) {
                $out[$k] = 24 * 60;
            }
        }

        return $out;
    }

    /**
     * Heures prestées et dues d'un technicien sur une période (jusqu'à
     * aujourd'hui). Le jour en cours ne compte que s'il est terminé.
     *
     * @param array<string,mixed> $technician
     * @return array{worked:int, due:int, diff:int, pct:float, review:int}
     */
    public function contract(array $technician, string $from, string $to): array
    {
        $today = self::today();
        $to = min($to, $today);
        if ($to < $from) {
            return ['worked' => 0, 'due' => 0, 'diff' => 0, 'pct' => 0.0, 'review' => 0];
        }
        // Les heures ne sont dues qu'à partir du premier pointage du technicien :
        // avant, il ne pointait pas encore (mise en route de l'outil).
        $first = $this->firstClockDate((int) $technician['id']);
        if ($first === null || $first > $to) {
            return ['worked' => 0, 'due' => 0, 'diff' => 0, 'pct' => 0.0, 'review' => 0];
        }
        $from = max($from, $first);
        $days = $this->days((int) $technician['id'], $from, $to);
        $worked = 0;
        $review = 0;
        foreach ($days as $d) {
            if ($d['state'] === 'ended') {
                $worked += $d['worked_min'];
            } elseif (in_array($d['status'], ['review', 'no_clock'], true)) {
                $review++;
            }
        }
        $dueTo = $to;
        if ($to === $today && ($days[$today]['state'] ?? 'none') !== 'ended') {
            $dueTo = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        }
        $due = $this->dueMinutes($technician, $from, $dueTo);
        $diff = $worked - $due;

        return ['worked' => $worked, 'due' => $due, 'diff' => $diff, 'pct' => $due > 0 ? $diff / $due * 100 : 0.0, 'review' => $review];
    }

    /** @var array<int, ?string> */
    private array $firstClock = [];

    /** Premier jour pointé par le technicien (date locale), ou null. */
    public function firstClockDate(int $technicianId): ?string
    {
        if (!array_key_exists($technicianId, $this->firstClock)) {
            $d = $this->db->scalar('SELECT MIN(work_date) FROM work_day_events WHERE technician_id = :t AND is_void = 0', ['t' => $technicianId]);
            $this->firstClock[$technicianId] = $d !== null && $d !== false ? (string) $d : null;
        }

        return $this->firstClock[$technicianId];
    }

    /** @return list<array<string,mixed>> */
    public function technicians(bool $activeOnly = true): array
    {
        return $this->db->select(
            'SELECT id, first_name, last_name, weekly_hours, is_active FROM technicians' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY first_name, last_name',
        );
    }

    /**
     * Journées à vérifier sur les 60 derniers jours : commencées mais pas
     * terminées, ou chantiers chronométrés sans pointage de la journée.
     *
     * @return list<array{technician_id:int, name:string, date:string, status:string, proposed_end:?int}>
     */
    public function toReview(int $days = 60): array
    {
        $today = self::today();
        $from = (new \DateTimeImmutable($today))->modify('-' . $days . ' days')->format('Y-m-d');
        $yesterday = (new \DateTimeImmutable($today))->modify('-1 day')->format('Y-m-d');
        $out = [];
        foreach ($this->technicians(false) as $t) {
            // Seuls les jours avec une activité valent la peine d'être calculés.
            $dates = $this->db->select(
                "SELECT DISTINCT work_date AS d FROM work_day_events WHERE technician_id = :t AND work_date BETWEEN :f AND :y
                 UNION SELECT DISTINCT DATE(occurred_at) FROM time_entries WHERE technician_id = :t2 AND occurred_at >= :fa AND occurred_at < :ya",
                ['t' => (int) $t['id'], 'f' => $from, 'y' => $yesterday, 't2' => (int) $t['id'],
                 'fa' => Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'),
                 'ya' => Clock::fromDisplay($today . ' 00:00:00')->format('Y-m-d H:i:s')],
            );
            if ($dates === []) {
                continue;
            }
            $list = array_map(static fn (array $r): string => (string) $r['d'], $dates);
            $min = min($list);
            $max = min(max($list), $yesterday);
            if ($max < $min) {
                continue;
            }
            foreach ($this->days((int) $t['id'], max($min, $from), $max) as $date => $d) {
                if (in_array($d['status'], ['review', 'no_clock'], true)) {
                    $out[] = [
                        'technician_id' => (int) $t['id'],
                        'name' => trim($t['first_name'] . ' ' . $t['last_name']),
                        'first_name' => (string) $t['first_name'],
                        'date' => $date,
                        'status' => $d['status'],
                        'proposed_end' => $d['proposed_end'],
                    ];
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['date'], $a['name']] <=> [$b['date'], $b['name']]);

        return $out;
    }
}
