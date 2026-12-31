<?php

declare(strict_types=1);

namespace Keepnew\Technician;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;

/**
 * Temps bloqué dans l'agenda des techniciens : réunion, entretien du matériel,
 * administratif… une fois ou à répétition, pour une ou plusieurs personnes.
 *
 * Rien ne peut y être placé et il n'est plus proposé aux clients. Ce qui était
 * déjà prévu reste en place. Ce n'est ni un congé, ni un pointage, ni un
 * trajet : ces calculs l'ignorent.
 *
 * Les dates d'une série ne sont pas enregistrées une par une : elles se
 * calculent pour la période demandée. Heures en minutes de la journée, heure
 * belge.
 *
 * @phpstan-type Occurrence array{id:int, title:string, date:string, from:int, to:int, techs:list<int>, rhythm:string, days:list<int>, starts:string, until:?string}
 */
final class TimeBlocks
{
    /** Une fois, chaque semaine, toutes les 2 ou 3 semaines, chaque mois (« le 3ᵉ lundi »). */
    public const RHYTHMS = ['once', 'w1', 'w2', 'w3', 'm1'];

    public const MAX_TITLE = 80;

    /** Jusqu'où on cherche les rendez-vous déjà prévus dans une série. */
    private const LOOK_AHEAD = '+1 year';

    public function __construct(private readonly Database $db)
    {
    }

    /** Faux tant que la migration 046 n'est pas importée. */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'time_blocks', 'rhythm');
    }

    // ------------------------------------------------------------------
    // Lire
    // ------------------------------------------------------------------

    /**
     * Les créneaux bloqués entre deux dates, dans l'ordre. `techs` : toutes les
     * personnes actives concernées, même hors de $techIds.
     *
     * @param list<int>|null $techIds null : toute l'équipe active
     * @return list<Occurrence>
     */
    public function occurrences(string $from, string $to, ?array $techIds = null): array
    {
        if (!self::enabled($this->db) || $to < $from) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT b.*, GROUP_CONCAT(t.id ORDER BY t.first_name, t.last_name, t.id) AS techs
               FROM time_blocks b
               JOIN time_block_technicians bt ON bt.block_id = b.id
               JOIN technicians t ON t.id = bt.technician_id AND t.is_active = 1
              WHERE b.starts_on <= :to
                AND ((b.rhythm = 'once' AND b.starts_on >= :f1) OR (b.rhythm <> 'once' AND (b.until_date IS NULL OR b.until_date >= :f2)))
              GROUP BY b.id",
            ['to' => $to, 'f1' => $from, 'f2' => $from],
        );
        if ($rows === []) {
            return [];
        }
        $skips = [];
        foreach ($this->db->select('SELECT block_id, skip_date FROM time_block_skips WHERE skip_date BETWEEN :f AND :t', ['f' => $from, 't' => $to]) as $s) {
            $skips[(int) $s['block_id']][(string) $s['skip_date']] = true;
        }

        $out = [];
        foreach ($rows as $r) {
            $block = self::block($r);
            if ($techIds !== null && array_intersect($block['techs'], array_map('intval', $techIds)) === []) {
                continue;
            }
            foreach (self::dates($block, $from, $to) as $date) {
                if (!isset($skips[$block['id']][$date])) {
                    $out[] = ['date' => $date] + $block;
                }
            }
        }
        usort($out, static fn (array $a, array $b): int => [$a['date'], $a['from'], $a['id']] <=> [$b['date'], $b['from'], $b['id']]);

        return $out;
    }

    /**
     * Les mêmes, rangés par personne puis par jour.
     *
     * @param list<int>|null $techIds
     * @return array<int, array<string, list<Occurrence>>>
     */
    public function byTechnician(string $from, string $to, ?array $techIds = null): array
    {
        $out = [];
        foreach ($this->occurrences($from, $to, $techIds) as $o) {
            foreach ($o['techs'] as $id) {
                if ($techIds === null || in_array($id, $techIds, true)) {
                    $out[$id][$o['date']][] = $o;
                }
            }
        }

        return $out;
    }

    /**
     * Début et fin d'un créneau, en UTC.
     *
     * @param Occurrence $o
     * @return array{0:\DateTimeImmutable, 1:\DateTimeImmutable}
     */
    public static function span(array $o): array
    {
        return [Clock::fromDisplay($o['date'] . ' ' . self::hm($o['from']) . ':00'), Clock::fromDisplay($o['date'] . ' ' . self::hm($o['to']) . ':00')];
    }

    /**
     * Le temps de cette personne est-il bloqué à ce moment-là (heures UTC) ?
     * Même forme que Leave::blocking(), avec le créneau en plus.
     *
     * @return array{name:string, until:string, date:string, block:array{title:string, from:string, to:string}}|null
     */
    public function blocking(int $technicianId, string $startUtc, string $endUtc): ?array
    {
        $utc = new \DateTimeZone('UTC');
        $start = new \DateTimeImmutable($startUtc, $utc);
        $end = new \DateTimeImmutable($endUtc, $utc);
        foreach ($this->occurrences(Clock::format($start, 'Y-m-d'), Clock::format($end, 'Y-m-d'), [$technicianId]) as $o) {
            [$a, $b] = self::span($o);
            if ($a < $end && $b > $start) {
                return [
                    'name' => (string) $this->db->scalar('SELECT first_name FROM technicians WHERE id = :t', ['t' => $technicianId]),
                    'until' => $o['date'], 'date' => $o['date'],
                    'block' => ['title' => $o['title'], 'from' => self::hm($o['from']), 'to' => self::hm($o['to'])],
                ];
            }
        }

        return null;
    }

    /**
     * Les rendez-vous et tournées déjà prévus à ces moments-là. Rien ne bouge :
     * on prévient seulement.
     *
     * @param array<string, mixed> $in voir clean()
     * @return list<array{kind:string, tech:string, date:string, time:string, who:string, where:string}>
     */
    public function planned(array $in): array
    {
        $clean = $this->clean($in);
        if (is_string($clean)) {
            return [];
        }
        $today = Clock::format(Clock::nowUtc(), 'Y-m-d');
        $from = max($today, $clean['starts']);
        $to = $clean['rhythm'] === 'once' ? $clean['starts'] : (new \DateTimeImmutable($from))->modify(self::LOOK_AHEAD)->format('Y-m-d');
        $dates = array_fill_keys(self::dates($clean, $from, $to), true);
        if ($dates === []) {
            return [];
        }
        $in = implode(',', $clean['techs']);
        $rows = [];
        foreach ($this->db->select(
            "SELECT t.first_name AS tech, j.mode, j.scheduled_start, COALESCE(j.scheduled_end, j.scheduled_start) AS scheduled_end,
                    c.first_name, c.last_name, c.company_name, a.city
               FROM jobs j
               JOIN technicians t ON t.id = j.technician_id
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN addresses a ON a.id = j.address_id
              WHERE j.technician_id IN ({$in}) AND j.status IN ('scheduled','en_route','in_progress')
                AND j.scheduled_start BETWEEN :f AND :t",
            ['f' => Clock::fromDisplay($from . ' 00:00:00')->format('Y-m-d H:i:s'), 't' => Clock::fromDisplay($to . ' 23:59:59')->format('Y-m-d H:i:s')],
        ) as $r) {
            $utc = new \DateTimeZone('UTC');
            $a = Clock::toDisplay(new \DateTimeImmutable((string) $r['scheduled_start'], $utc));
            $b = Clock::toDisplay(new \DateTimeImmutable((string) $r['scheduled_end'], $utc));
            $name = trim($r['first_name'] . ' ' . $r['last_name']);
            $rows[] = [$a->format('Y-m-d'), self::min($a->format('H:i')), max(self::min($a->format('H:i')) + 1, self::min($b->format('H:i'))), [
                'kind' => 'job', 'tech' => (string) $r['tech'], 'who' => $name !== '' ? $name : (string) $r['company_name'],
                'where' => $r['mode'] === 'workshop' ? 'Atelier' : (string) $r['city'],
            ]];
        }
        if (SchemaStatus::hasColumn($this->db, 'rug_tours', 'id')) {
            foreach ($this->db->select(
                "SELECT t.first_name AS tech, r.tour_date, r.window_from, r.window_to
                   FROM rug_tours r JOIN technicians t ON t.id = r.technician_id
                  WHERE r.technician_id IN ({$in}) AND r.tour_date BETWEEN :f AND :t AND r.status IN ('open','closed','validated')
                    AND EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.tour_id = r.id AND s.status = 'planned')",
                ['f' => $from, 't' => $to],
            ) as $r) {
                $rows[] = [(string) $r['tour_date'], self::min((string) $r['window_from']), self::min((string) $r['window_to']), ['kind' => 'tour', 'tech' => (string) $r['tech'], 'who' => 'Tournée tapis', 'where' => '']];
            }
        }
        $out = [];
        foreach ($rows as [$date, $a, $b, $row]) {
            if (isset($dates[$date]) && $a < $clean['to'] && $b > $clean['from']) {
                $out[] = ['date' => $date, 'time' => self::hm($a)] + $row;
            }
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['date'] . $a['time'], $b['date'] . $b['time']));

        return $out;
    }

    // ------------------------------------------------------------------
    // Écrire
    // ------------------------------------------------------------------

    /**
     * Bloque un créneau, une fois ou à répétition.
     *
     * @param array<string, mixed> $in techs, title, on, from, to, rhythm, days, until
     * @return array{ok:bool, text:string}
     */
    public function create(array $in, ?int $userId): array
    {
        $clean = $this->clean($in);
        if (is_string($clean)) {
            return ['ok' => false, 'text' => $clean];
        }
        $this->db->transaction(fn (): int => $this->insert($clean, $userId));

        return ['ok' => true, 'text' => 'C\'est bloqué : plus rien ne peut y être placé.'];
    }

    /**
     * Change un créneau. Dans une série : ce jour seulement, ou ce jour et tous
     * les suivants. Les jours passés de la série gardent ce qui était noté.
     *
     * @param string $date le jour d'où on modifie
     * @param array<string, mixed> $in
     * @return array{ok:bool, text:string}
     */
    public function update(int $id, string $date, bool $onlyThis, array $in, ?int $userId): array
    {
        $old = $this->find($id, $date);
        if ($old === null) {
            return self::gone();
        }
        $clean = $this->clean($in);
        if (is_string($clean)) {
            return ['ok' => false, 'text' => $clean];
        }
        $this->db->transaction(function () use ($old, $date, $onlyThis, $clean, $userId): void {
            if ($old['rhythm'] !== 'once' && $onlyThis) {
                $this->skip($old['id'], $date);
                $this->insert($clean, $userId);

                return;
            }
            if ($old['rhythm'] === 'once' || $date === self::first($old)) {
                $this->db->run(
                    'UPDATE time_blocks SET title = :title, starts_on = :on, start_time = :a, end_time = :b, rhythm = :r, weekdays = :d, until_date = :u WHERE id = :id',
                    self::columns($clean) + ['id' => $old['id']],
                );
                $this->db->run('DELETE FROM time_block_technicians WHERE block_id = :id', ['id' => $old['id']]);
                $this->people($old['id'], $clean['techs']);

                return;
            }
            $this->stopBefore($old['id'], $date);
            $new = $this->insert($clean, $userId);
            // Un jour déjà retiré plus loin dans la série le reste.
            $this->db->run('INSERT INTO time_block_skips (block_id, skip_date) SELECT :new, skip_date FROM time_block_skips WHERE block_id = :old AND skip_date >= :d', ['new' => $new, 'old' => $old['id'], 'd' => $date]);
        });

        return ['ok' => true, 'text' => 'Créneau modifié.'];
    }

    /**
     * @return array{ok:bool, text:string}
     */
    public function delete(int $id, string $date, bool $onlyThis): array
    {
        $old = $this->find($id, $date);
        if ($old === null) {
            return self::gone();
        }
        if ($old['rhythm'] !== 'once' && $onlyThis) {
            $this->skip($id, $date);

            return ['ok' => true, 'text' => 'Supprimé pour ce ' . explode(' ', DateFmt::long($date, false))[0] . '. Les suivants restent.'];
        }
        if ($old['rhythm'] === 'once' || $date === self::first($old)) {
            $this->db->run('DELETE FROM time_blocks WHERE id = :id', ['id' => $id]);
        } else {
            $this->stopBefore($id, $date);
        }

        return ['ok' => true, 'text' => $old['rhythm'] === 'once' ? 'Créneau supprimé.' : 'Créneaux supprimés.'];
    }

    // ------------------------------------------------------------------
    // Règles
    // ------------------------------------------------------------------

    /**
     * Les jours d'un créneau dans une période.
     *
     * @param array{from:int, to:int, rhythm:string, days:list<int>, starts:string, until:?string} $b
     * @return list<string>
     */
    public static function dates(array $b, string $from, string $to): array
    {
        if ($b['rhythm'] === 'once') {
            return $b['starts'] >= $from && $b['starts'] <= $to ? [$b['starts']] : [];
        }
        $from = max($from, $b['starts']);
        $to = $b['until'] !== null ? min($to, $b['until']) : $to;
        $start = new \DateTimeImmutable($b['starts']);
        $monday = $start->modify('-' . ((int) $start->format('N') - 1) . ' days');
        $every = max(1, (int) substr($b['rhythm'], 1));
        $out = [];
        for ($d = new \DateTimeImmutable($from); $d->format('Y-m-d') <= $to; $d = $d->modify('+1 day')) {
            $on = $b['rhythm'] === 'm1'
                ? $d->format('N') === $start->format('N') && self::nth($d, self::rank($start))
                : in_array((int) $d->format('N'), $b['days'], true) && intdiv((int) $monday->diff($d)->days, 7) % $every === 0;
            if ($on) {
                $out[] = $d->format('Y-m-d');
            }
        }

        return $out;
    }

    /** Le premier, le deuxième… lundi du mois ; 5 : le dernier, tous les mois n'en ont pas cinq. */
    private static function rank(\DateTimeImmutable $d): int
    {
        return (int) ceil((int) $d->format('j') / 7);
    }

    private static function nth(\DateTimeImmutable $d, int $rank): bool
    {
        return $rank === 5 ? (int) $d->format('j') + 7 > (int) $d->format('t') : self::rank($d) === $rank;
    }

    /** @param Occurrence|array<string, mixed> $b */
    private static function first(array $b): string
    {
        // Au plus cinq semaines plus loin, quel que soit le rythme.
        return self::dates($b, $b['starts'], (new \DateTimeImmutable($b['starts']))->modify('+35 days')->format('Y-m-d'))[0] ?? $b['starts'];
    }

    /**
     * Ce qui a été saisi, contrôlé ; ou la phrase qui dit ce qui manque.
     *
     * @param array<string, mixed> $in
     * @return array{title:string, from:int, to:int, techs:list<int>, rhythm:string, days:list<int>, starts:string, until:?string}|string
     */
    private function clean(array $in): array|string
    {
        $asked = array_values(array_unique(array_filter(array_map('intval', (array) ($in['techs'] ?? [])))));
        $techs = $asked === [] ? [] : array_map('intval', array_column(
            $this->db->select('SELECT id FROM technicians WHERE is_active = 1 AND id IN (' . implode(',', $asked) . ')'),
            'id',
        ));
        if ($techs === []) {
            return 'Choisissez pour qui.';
        }
        $title = mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($in['title'] ?? ''))), 0, self::MAX_TITLE);
        if ($title === '') {
            return 'Dites pour quoi faire.';
        }
        $on = (string) ($in['on'] ?? '');
        if (!Leave::isDate($on)) {
            return 'Choisissez une date.';
        }
        $time = '/^([01]\d|2[0-3]):[0-5]\d$/';
        $from = (string) ($in['from'] ?? '');
        $to = (string) ($in['to'] ?? '');
        if (preg_match($time, $from) !== 1 || preg_match($time, $to) !== 1 || $to <= $from) {
            return 'L\'heure de fin doit venir après l\'heure de début.';
        }
        $rhythm = (string) ($in['rhythm'] ?? 'once');
        if (!in_array($rhythm, self::RHYTHMS, true)) {
            return 'Choisissez si le créneau se répète.';
        }
        $days = [];
        if ($rhythm[0] === 'w') {
            $days = array_values(array_unique(array_filter(array_map('intval', (array) ($in['days'] ?? [])), static fn (int $d): bool => $d >= 1 && $d <= 7)));
            sort($days);
            $days = $days !== [] ? $days : [(int) (new \DateTimeImmutable($on))->format('N')];
        }
        $until = $rhythm === 'once' ? '' : (string) ($in['until'] ?? '');
        if ($until !== '' && !Leave::isDate($until)) {
            return 'La date de fin n\'est pas valable.';
        }
        $clean = [
            'title' => $title, 'from' => self::min($from), 'to' => self::min($to), 'techs' => $techs,
            'rhythm' => $rhythm, 'days' => $days, 'starts' => $on, 'until' => $until !== '' ? $until : null,
        ];
        if ($clean['until'] !== null && self::dates($clean, $on, $clean['until']) === []) {
            return 'La date de fin vient avant le premier créneau.';
        }

        return $clean;
    }

    /**
     * @param array<string, mixed> $r
     * @return array{id:int, title:string, from:int, to:int, techs:list<int>, rhythm:string, days:list<int>, starts:string, until:?string}
     */
    private static function block(array $r): array
    {
        return [
            'id' => (int) $r['id'], 'title' => (string) $r['title'],
            'from' => self::min((string) $r['start_time']), 'to' => self::min((string) $r['end_time']),
            'techs' => array_map('intval', array_filter(explode(',', (string) ($r['techs'] ?? '')))),
            'rhythm' => (string) $r['rhythm'],
            'days' => array_map('intval', array_filter(explode(',', (string) $r['weekdays']))),
            'starts' => (string) $r['starts_on'],
            'until' => $r['until_date'] !== null ? (string) $r['until_date'] : null,
        ];
    }

    /** Le créneau, s'il existe encore et tombe bien ce jour-là. @return Occurrence|null */
    private function find(int $id, string $date): ?array
    {
        foreach (Leave::isDate($date) ? $this->occurrences($date, $date) : [] as $o) {
            if ($o['id'] === $id) {
                return $o;
            }
        }

        return null;
    }

    /** @return array{ok:bool, text:string} */
    private static function gone(): array
    {
        return ['ok' => false, 'text' => 'Ce créneau n\'existe plus ou a changé. Rechargez la page.'];
    }

    /** @param array<string, mixed> $clean @return array<string, mixed> */
    private static function columns(array $clean): array
    {
        return [
            'title' => $clean['title'], 'on' => $clean['starts'], 'a' => self::hm($clean['from']) . ':00', 'b' => self::hm($clean['to']) . ':00',
            'r' => $clean['rhythm'], 'd' => implode(',', $clean['days']), 'u' => $clean['until'],
        ];
    }

    /** @param array<string, mixed> $clean */
    private function insert(array $clean, ?int $userId): int
    {
        $c = self::columns($clean);
        $id = (int) $this->db->insert('time_blocks', [
            'title' => $c['title'], 'starts_on' => $c['on'], 'start_time' => $c['a'], 'end_time' => $c['b'],
            'rhythm' => $c['r'], 'weekdays' => $c['d'], 'until_date' => $c['u'], 'created_by' => $userId,
        ]);
        $this->people($id, $clean['techs']);

        return $id;
    }

    /** @param list<int> $techs */
    private function people(int $id, array $techs): void
    {
        foreach ($techs as $t) {
            $this->db->insert('time_block_technicians', ['block_id' => $id, 'technician_id' => $t]);
        }
    }

    private function skip(int $id, string $date): void
    {
        $this->db->run('INSERT IGNORE INTO time_block_skips (block_id, skip_date) VALUES (:id, :d)', ['id' => $id, 'd' => $date]);
    }

    private function stopBefore(int $id, string $date): void
    {
        $this->db->run('UPDATE time_blocks SET until_date = :u WHERE id = :id', ['u' => (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d'), 'id' => $id]);
    }

    /** « Arnaud », « Arnaud et Thibault », « Arnaud, Mathieu et Thibault ». @param list<string> $names */
    public static function names(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . ' et ' . $last;
    }

    /** 510 → « 08:30 ». */
    public static function hm(int $min): string
    {
        return sprintf('%02d:%02d', intdiv($min, 60), $min % 60);
    }

    private static function min(string $time): int
    {
        return (int) substr($time, 0, 2) * 60 + (int) substr($time, 3, 2);
    }
}
