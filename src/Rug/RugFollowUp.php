<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;
use Keepnew\Tech\Ui;

/**
 * Suivi des tapis au bureau : ce qui est à faire (une ligne par action), puis
 * où en est chaque client (à recevoir, à l'atelier, chez le partenaire, à
 * rendre). Ne modifie rien : les actions restent dans RugService.
 */
final class RugFollowUp
{
    public const STEPS = [
        'recevoir' => 'À recevoir',
        'atelier' => 'À l\'atelier',
        'partenaire' => 'Chez le partenaire',
        'rendre' => 'À rendre',
    ];
    public const STEP_OF = [
        'to_collect' => 'recevoir', 'taken' => 'atelier', 'atelier' => 'atelier',
        'partner' => 'partenaire', 'control' => 'rendre', 'ready' => 'rendre',
    ];
    public const GROUPS = ['today' => 'Aujourd\'hui', 'tomorrow' => 'Demain', 'fix' => 'À régler'];

    private string $today;
    private string $tomorrow;
    /** @var array<int, array<string, mixed>>|null */
    private ?array $open = null;

    public function __construct(
        private readonly Database $db,
        private readonly RugTourService $tours,
        private readonly RugSettings $settings,
    ) {
        $this->setToday(RugWords::today());
    }

    public function setToday(string $date): void
    {
        $this->today = $date;
        $this->tomorrow = (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d');
        $this->open = null;
    }

    public function today(): string
    {
        return $this->today;
    }

    // --- Commandes ----------------------------------------------------------------

    /**
     * Commandes ouvertes, avec leurs tapis et leurs passages prévus.
     *
     * @return array<int, array<string, mixed>>
     */
    public function orders(): array
    {
        return $this->open ??= $this->load("o.status = 'open'");
    }

    /** @return array<string, mixed>|null */
    public function order(int $id): ?array
    {
        return $this->load('o.id = :id', ['id' => $id])[$id] ?? null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    private function load(string $where, array $params = [], string $tail = 'ORDER BY o.id'): array
    {
        $visit = SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id');
        $rows = $this->db->select(
            'SELECT o.id, o.customer_id, o.mode, o.status, o.dropoff_on, o.dropoff_from, o.dropoff_to, o.return_on, o.return_from, o.return_to,
                    o.total_cents + o.fee_cents AS due, o.absent_status, o.absent_at, o.ready_notified_at, o.return_reminded_at, o.returned_at,
                    o.booking_id, c.first_name, c.last_name, c.company_name, c.phone, c.type AS customer_type, a.city'
            . ($visit ? ", o.visit_booking_id, o.not_taken_reason, o.not_taken_at, vb.status AS visit_status,
                    (SELECT MIN(vj.scheduled_start) FROM jobs vj WHERE vj.booking_id = o.visit_booking_id AND vj.status <> 'cancelled') AS visit_start,
                    (SELECT MIN(vj1.id) FROM jobs vj1 WHERE vj1.booking_id = o.visit_booking_id AND vj1.status <> 'cancelled') AS visit_job,
                    (SELECT vt.first_name FROM jobs vj2 JOIN technicians vt ON vt.id = vj2.technician_id
                      WHERE vj2.booking_id = o.visit_booking_id AND vj2.status <> 'cancelled' ORDER BY vj2.id LIMIT 1) AS visit_tech"
                : ', NULL AS visit_booking_id, NULL AS not_taken_reason, NULL AS not_taken_at, NULL AS visit_status, NULL AS visit_start, NULL AS visit_job, NULL AS visit_tech')
            . ' FROM rug_orders o
                JOIN customers c ON c.id = o.customer_id
                LEFT JOIN addresses a ON a.id = o.address_id'
            . ($visit ? ' LEFT JOIN bookings vb ON vb.id = o.visit_booking_id' : '')
            . ' WHERE ' . $where . ' ' . $tail,
            $params,
        );
        $out = [];
        foreach ($rows as $o) {
            $o['id'] = (int) $o['id'];
            $o['name'] = RugService::customerName($o);
            $o['phone'] = trim((string) ($o['phone'] ?? ''));
            $o['home'] = $o['mode'] === 'home';
            $o['due'] = (int) $o['due'];
            $o += ['rugs' => [], 'pickup' => null, 'return' => null, 'recall' => false];
            $out[$o['id']] = $o;
        }
        if ($out === []) {
            return [];
        }
        $in = implode(',', array_keys($out));
        foreach ($this->db->select(
            "SELECT r.*, t.first_name AS van, l.departure_date, l.expected_return
               FROM rugs r LEFT JOIN rug_lots l ON l.id = r.lot_id
               LEFT JOIN technicians t ON t.id = " . ($visit ? 'r.taken_by' : 'NULL') . "
              WHERE r.order_id IN ({$in}) AND r.status <> 'cancelled' ORDER BY r.position, r.id",
        ) as $r) {
            $out[(int) $r['order_id']]['rugs'][] = $r;
        }
        foreach ($this->db->select(
            "SELECT s.*, t.tour_date, t.window_from, t.window_to, t.status AS tour_status, te.first_name AS tech
               FROM rug_tour_stops s JOIN rug_tours t ON t.id = s.tour_id LEFT JOIN technicians te ON te.id = t.technician_id
              WHERE s.order_id IN ({$in}) ORDER BY s.id",
        ) as $s) {
            $o = &$out[(int) $s['order_id']];
            if ($s['status'] === 'planned') {
                $o[$s['kind']] = $s;
            } elseif ($s['kind'] === 'return' && ($s['status'] === 'absent' || ($s['status'] === 'cancelled' && $s['done_at'] === null))) {
                // Absent au retour, ou retiré d'une tournée par le bureau : le
                // client ne choisira pas tout seul une deuxième fois.
                $o['recall'] = true;
            }
            unset($o);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $o
     * @param list<string> $statuses
     * @return list<array<string, mixed>>
     */
    public static function in(array $o, array $statuses): array
    {
        return array_values(array_filter($o['rugs'], static fn (array $r): bool => in_array($r['status'], $statuses, true)));
    }

    /** @param array<string, mixed> $r */
    private static function hasProblem(array $r): bool
    {
        return trim((string) ($r['anomaly'] ?? '')) !== '';
    }

    /**
     * Problèmes ouverts d'une commande (sur des tapis que nous avons).
     *
     * @param array<string, mixed> $o
     * @return list<array<string, mixed>>
     */
    public static function problems(array $o): array
    {
        return array_values(array_filter(self::in($o, ['taken', 'atelier', 'partner', 'control', 'ready']), self::hasProblem(...)));
    }

    /** Tous les tapis sont-ils prêts, sans problème ouvert ? @param array<string, mixed> $o */
    public static function allReady(array $o): bool
    {
        return $o['rugs'] !== [] && count(self::in($o, ['ready'])) === count($o['rugs']);
    }

    /**
     * Date du passage à l'atelier (aller ou retour), ou null.
     *
     * @param array<string, mixed> $o
     */
    private static function slot(array $o, string $leg): ?array
    {
        return $o[$leg . '_on'] === null ? null
            : ['on' => (string) $o[$leg . '_on'], 'from' => (string) $o[$leg . '_from'], 'to' => (string) $o[$leg . '_to']];
    }

    /** Tapis pas encore reçus, liés à un rendez-vous qui doit encore avoir lieu. @param array<string, mixed> $o */
    private static function waitsVisit(array $o): bool
    {
        return !empty($o['visit_booking_id']) && $o['pickup'] === null && $o['dropoff_on'] === null
            && $o['not_taken_at'] === null && $o['visit_status'] !== 'completed';
    }

    /** Faut-il appeler le client pour fixer quand on lui rend ses tapis ? @param array<string, mixed> $o */
    private function mustCallForReturn(array $o): bool
    {
        if (!self::allReady($o) || $o['return'] !== null || $o['return_on'] !== null || $o['absent_status'] === 'pending') {
            return false;
        }
        $limit = Clock::nowUtc()->modify('-' . max(1, $this->settings->int('rug.return_reminder_days', 3)) . ' days')->format('Y-m-d H:i:s');

        return $o['recall'] || ($o['return_reminded_at'] !== null && $o['return_reminded_at'] <= $limit);
    }

    // --- Partenaire ---------------------------------------------------------------

    /** Prochain jour de passage du partenaire à partir de cette date (incluse). */
    public function passageOn(string $from): string
    {
        $d = new \DateTimeImmutable($from);
        $day = max(0, min(6, $this->settings->int('rug.partner_day', 1)));

        return $d->modify('+' . ((($day - (int) $d->format('w')) + 7) % 7) . ' days')->format('Y-m-d');
    }

    /**
     * Passage où ces tapis reviennent : le jour de passage le plus proche de
     * la date attendue (des tapis encodés un jour trop tard ne sont pas
     * repoussés d'une semaine).
     */
    public function backOn(?string $expected): ?string
    {
        return $expected === null ? null
            : $this->passageOn((new \DateTimeImmutable($expected))->modify('-3 days')->format('Y-m-d'));
    }

    /**
     * Le passage du partenaire : ce qu'il emporte, ce qu'il rapporte.
     *
     * @return array{date:string, is_today:bool, next:string, out:list<array<string,mixed>>, van:list<array<string,mixed>>,
     *               back:list<array<string,mixed>>, later:list<array<string,mixed>>, control:list<array<string,mixed>>, late:list<array<string,mixed>>}
     */
    public function passage(): array
    {
        $date = $this->passageOn($this->today);
        $p = [
            'date' => $date, 'is_today' => $date === $this->today,
            'next' => (new \DateTimeImmutable($date))->modify('+7 days')->format('Y-m-d'),
            'out' => [], 'van' => [], 'back' => [], 'later' => [], 'control' => [], 'late' => [],
        ];
        foreach ($this->orders() as $o) {
            foreach ($o['rugs'] as $r) {
                $r['client'] = $o['name'];
                switch ($r['status']) {
                    case 'atelier':
                        $p['out'][] = $r;
                        break;
                    case 'taken':
                        $p['van'][] = $r;
                        break;
                    case 'control':
                        if (!self::hasProblem($r)) {
                            $p['control'][] = $r;
                        }
                        break;
                    case 'partner':
                        $r['back_on'] = $this->backOn($r['expected_return'] !== null ? (string) $r['expected_return'] : null);
                        $p[$r['back_on'] === null || $r['back_on'] <= $date ? 'back' : 'later'][] = $r;
                        if ($r['back_on'] !== null && $r['back_on'] < $this->today) {
                            $p['late'][] = $r;
                        }
                }
            }
        }
        $byNumber = static fn (array $a, array $b): int => strcmp((string) $a['number'], (string) $b['number']);
        foreach (['out', 'back', 'later', 'control'] as $k) {
            usort($p[$k], $byNumber);
        }

        return $p;
    }

    // --- À faire ------------------------------------------------------------------

    /**
     * Une ligne par action. `go` dit comment agir : link (page), sheet (fiche
     * à droite), ask (fenêtre) ou post (enregistré tout de suite).
     *
     * @return list<array{group:string, icon:string, title:string, sub:string, phone:string, label:string, go:string, href:string, order:?int}>
     */
    public function tasks(): array
    {
        $t = [];
        $add = static function (string $group, string $icon, string $title, string $sub, string $label, string $go, string $href, ?int $order = null, string $phone = '') use (&$t): void {
            $t[] = compact('group', 'icon', 'title', 'sub', 'phone', 'label', 'go', 'href', 'order');
        };
        $orders = $this->orders();
        $sheet = static fn (int $id, string $what = ''): string => '/admin/tapis/commande/' . $id . ($what !== '' ? '/' . $what : '');
        $groupOf = fn (string $date): string => $date <= $this->today ? 'today' : ($date === $this->tomorrow ? 'tomorrow' : 'fix');

        // 1. Le partenaire, le jour de son passage.
        $p = $this->passage();
        if ($p['is_today'] && ($p['out'] !== [] || $p['back'] !== [])) {
            $sub = $p['out'] === [] ? 'Il rapporte ' . count($p['back']) . ' tapis'
                : 'Il emporte ' . count($p['out']) . ' tapis' . ($p['back'] !== [] ? ' et en rapporte ' . count($p['back']) : '');
            $add('today', 'exchange', 'Le partenaire passe', $sub, 'Ouvrir le passage', 'link', '/admin/tapis/partenaire');
        }

        // 2. Clients attendus à l'atelier aujourd'hui, dans l'ordre des heures.
        $visits = [];
        foreach ($orders as $id => $o) {
            if ($o['home']) {
                continue;
            }
            $in = self::slot($o, 'dropoff');
            $n = count(self::in($o, ['to_collect']));
            if ($n > 0 && $in !== null && $in['on'] === $this->today) {
                $visits[$in['from'] . $id] = [$o['name'] . ' apporte ' . $n . ' tapis', 'À l\'atelier, ' . RugWords::between($in['from'], $in['to']), 'Client arrivé', $sheet($id, 'arrivee'), $id];
            }
            $out = self::slot($o, 'return');
            if (self::allReady($o) && $out !== null && $out['on'] === $this->today) {
                $visits[$out['from'] . $id] = [$o['name'] . ' vient chercher ' . count($o['rugs']) . ' tapis', 'À l\'atelier, ' . RugWords::between($out['from'], $out['to']) . ' · ' . Ui::eur($o['due']) . ' à encaisser', 'Rendre et encaisser', $sheet($id, 'rendre'), $id];
            }
        }
        ksort($visits);
        foreach ($visits as [$title, $sub, $label, $href, $id]) {
            $add('today', 'shop', $title, $sub, $label, 'ask', $href, $id);
        }

        // 3. Tournées : à valider, heures changées à envoyer, pas terminées.
        foreach ($this->tourTasks() as $x) {
            $add($groupOf($x['date']), 'van', $x['title'], $x['sub'], $x['label'], 'link', '/admin/tapis/tournee/' . $x['id']);
        }

        // 4. Tapis restés trop longtemps dans une camionnette.
        $hours = max(1, $this->settings->int('rug.taken_alert_hours', 24));
        $limit = Clock::nowUtc()->modify('-' . $hours . ' hours')->format('Y-m-d H:i:s');
        foreach ($orders as $id => $o) {
            $van = array_values(array_filter(self::in($o, ['taken']), static fn (array $r): bool => $r['taken_at'] !== null && $r['taken_at'] <= $limit));
            if ($van !== []) {
                $add('today', 'van', $o['name'] . ' : ' . (count($van) > 1 ? count($van) . ' ' : '') . 'tapis à déposer à l\'atelier', self::vanLine($van, $this->today), 'Déposé à l\'atelier', 'post', $sheet($id, 'deposer'), $id);
            }
        }

        // 5. Client attendu à l'atelier, mais personne pour l'accueillir.
        foreach ($this->nobodyThere() as $x) {
            $add($groupOf($x['on']), 'alert', 'Personne à l\'atelier ' . RugWords::soon($x['on'], $this->today),
                RugWords::count($x['clients'], 'client attendu', 'clients attendus') . ' ' . RugWords::between($x['from'], $x['to']), 'Voir les horaires', 'link', '/admin/techniciens');
        }

        // 6. Clients à appeler, absents, problèmes.
        foreach ($orders as $id => $o) {
            $n = count(self::in($o, ['to_collect']));
            $city = trim((string) ($o['city'] ?? ''));
            if ($o['absent_status'] === 'pending') {
                $add('fix', 'alert', $o['name'] . ' : client absent', ($o['absent_at'] !== null ? ucfirst(RugWords::date(RugWords::dayOf((string) $o['absent_at']), $this->today)) . ' · ' : '')
                    . ($n > 0 ? 'on venait chercher ' . $n . ' tapis' : 'on rapportait ' . count($o['rugs']) . ' tapis'), 'Facturer ou non', 'sheet', $sheet($id), $id);
            } elseif ($n > 0 && !self::waitsVisit($o)) {
                $in = self::slot($o, 'dropoff');
                if ($o['home'] && $o['pickup'] === null) {
                    $sub = $o['not_taken_at'] !== null
                        ? $n . ' tapis pas emporté' . ($n > 1 ? 's' : '') . (trim((string) $o['not_taken_reason']) !== '' ? ' : « ' . trim((string) $o['not_taken_reason']) . ' »' : '')
                        : $n . ' tapis à aller chercher' . self::at($city);
                    $add('fix', 'phone', 'Appeler ' . $o['name'], $sub, 'Choisir une date', 'ask', $sheet($id, 'date'), $id, $o['phone']);
                } elseif (!$o['home'] && ($in === null || $in['on'] < $this->today)) {
                    $add('fix', 'phone', 'Appeler ' . $o['name'], $in === null
                        ? $n . ' tapis à apporter à l\'atelier, sans date'
                        : 'Client pas venu ' . RugWords::date($in['on'], $this->today) . ' avec ' . $n . ' tapis', 'Choisir une date', 'ask', $sheet($id, 'date'), $id, $o['phone']);
                }
            }
            $bad = self::problems($o);
            if ($bad !== []) {
                $text = mb_strimwidth(trim((string) $bad[0]['anomaly']), 0, 70, '…');
                $add('fix', 'alert', $o['name'] . ' : ' . (count($bad) > 1 ? count($bad) . ' tapis avec un problème' : mb_strtolower(mb_substr($text, 0, 1)) . mb_substr($text, 1)),
                    self::where($bad), 'Régler le problème', 'sheet', $sheet($id), $id);
            }
            $out = $o['home'] ? null : self::slot($o, 'return');
            if (self::allReady($o) && $bad === [] && $out !== null && $out['on'] < $this->today) {
                $add('fix', 'phone', 'Appeler ' . $o['name'], 'Client pas venu ' . RugWords::date($out['on'], $this->today) . ' chercher ' . count($o['rugs']) . ' tapis', 'Choisir une date', 'ask', $sheet($id, 'date'), $id, $o['phone']);
            } elseif ($this->mustCallForReturn($o)) {
                $add('fix', 'phone', 'Appeler ' . $o['name'], count($o['rugs']) . ' tapis ' . ($o['home'] ? 'à rapporter' . self::at($city) : 'prêt' . (count($o['rugs']) > 1 ? 's' : '') . ' à l\'atelier, sans date'), 'Choisir une date', 'ask', $sheet($id, 'date'), $id, $o['phone']);
            }
        }

        // 7. Tapis revenus mais pas contrôlés, ou pas revenus du tout.
        if ($p['control'] !== []) {
            $add('fix', 'check-circle', 'Contrôler ' . count($p['control']) . ' tapis', 'Revenu' . (count($p['control']) > 1 ? 's' : '') . ' du partenaire', 'Contrôler', 'link', '/admin/tapis/partenaire#controle');
        }
        if (!$p['is_today'] && $p['late'] !== []) {
            $add('fix', 'exchange', count($p['late']) . ' tapis pas revenu' . (count($p['late']) > 1 ? 's' : '') . ' du partenaire', 'Attendu' . (count($p['late']) > 1 ? 's' : '') . ' ' . RugWords::date((string) min(array_column($p['late'], 'back_on')), $this->today), 'Ouvrir le passage', 'link', '/admin/tapis/partenaire');
        }

        $rank = array_flip(array_keys(self::GROUPS));
        usort($t, static fn (array $a, array $b): int => $rank[$a['group']] <=> $rank[$b['group']]);

        return $t;
    }

    /** Pastille du menu : exactement le nombre de lignes de « À faire ». */
    public function count(): int
    {
        return RugService::enabled($this->db) ? count($this->tasks()) : 0;
    }

    private static function at(string $city): string
    {
        return $city !== '' ? ' à ' . $city : '';
    }

    /** « Dans la camionnette de Mathieu depuis samedi » @param list<array<string, mixed>> $van */
    private static function vanLine(array $van, string $today): string
    {
        $who = trim((string) ($van[0]['van'] ?? ''));

        return ($who !== '' ? 'Dans la camionnette de ' . $who : 'Dans une camionnette')
            . ($van[0]['taken_at'] !== null ? ' ' . RugWords::since((string) $van[0]['taken_at'], $today) : '');
    }

    /** « 1 tapis revenu du partenaire » @param list<array<string, mixed>> $rugs */
    private static function where(array $rugs): string
    {
        $n = count($rugs);
        $s = $n > 1 ? 's' : '';

        return $n . ' tapis ' . match ($rugs[0]['status']) {
            'control' => 'revenu' . $s . ' du partenaire',
            'partner' => 'chez le partenaire',
            'ready' => 'prêt' . $s . ' à rendre',
            'taken' => 'dans la camionnette',
            default => 'à l\'atelier',
        };
    }

    /**
     * Tournées qui demandent une action.
     *
     * @return list<array{id:int, date:string, title:string, sub:string, label:string}>
     */
    private function tourTasks(): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT t.*, te.first_name AS tech, COUNT(s.id) AS stops,
                    SUM(s.eta IS NOT NULL AND (s.notified_slot IS NULL OR s.notified_slot <> CONCAT(LPAD(HOUR(s.eta), 2, '0'), IF(MINUTE(s.eta) < 30, ':00', ':30')))) AS changed
               FROM rug_tours t
               JOIN rug_tour_stops s ON s.tour_id = t.id AND s.status = 'planned'
               LEFT JOIN technicians te ON te.id = t.technician_id
              WHERE t.status IN ('closed', 'validated')
              GROUP BY t.id, te.first_name ORDER BY t.tour_date, t.window_from",
        ) as $t) {
            $date = (string) $t['tour_date'];
            $n = (int) $t['stops'];
            $who = trim((string) ($t['tech'] ?? '')) ?: 'Technicien à choisir';
            $of = 'Tournée de ' . RugWords::date($date, $this->today);
            $near = in_array($date, [$this->today, $this->tomorrow], true);
            if ($date < $this->today) {
                $out[] = ['id' => (int) $t['id'], 'date' => '9999', 'title' => $of . ' pas terminée', 'sub' => $who . ', ' . RugWords::count($n, 'client') . ' sans réponse', 'label' => 'Voir la tournée'];
            } elseif ($t['status'] === 'closed') {
                $out[] = ['id' => (int) $t['id'], 'date' => $date, 'title' => ($near ? 'Tournée' : $of) . ' à valider', 'sub' => $who . ', ' . RugWords::span((string) $t['window_from'], (string) $t['window_to']) . ', ' . RugWords::count($n, 'client'), 'label' => 'Voir et valider'];
            } elseif ((int) $t['changed'] > 0) {
                $out[] = ['id' => (int) $t['id'], 'date' => $date, 'title' => 'Nouvelles heures à envoyer', 'sub' => ($near ? 'Tournée de ' . $who : $of) . ', ' . RugWords::count((int) $t['changed'], 'client') . ' à prévenir', 'label' => 'Voir et prévenir'];
            }
        }

        return $out;
    }

    /**
     * Créneaux de l'atelier où un client est attendu sans personne pour
     * l'accueillir, dans les 14 jours.
     *
     * @return list<array{on:string, from:string, to:string, clients:int}>
     */
    private function nobodyThere(): array
    {
        $until = (new \DateTimeImmutable($this->today))->modify('+14 days')->format('Y-m-d');
        $closed = $this->settings->closedDates();
        $out = [];
        foreach ($this->expected() as $x) {
            if ($x['on'] <= $until && (isset($closed[$x['on']]) || $this->tours->presence($x['on'], $x['from'], $x['to']) === [])) {
                $out[] = ['on' => $x['on'], 'from' => $x['from'], 'to' => $x['to'], 'clients' => count($x['clients'])];
            }
        }

        return $out;
    }

    /**
     * Clients attendus à l'atelier, par créneau, à partir d'aujourd'hui.
     *
     * @return array<string, array{on:string, from:string, to:string, clients:list<array<string, mixed>>}>
     */
    public function expected(): array
    {
        $out = [];
        foreach ($this->orders() as $o) {
            if ($o['home']) {
                continue;
            }
            foreach (['dropoff' => count(self::in($o, ['to_collect'])) > 0, 'return' => count(self::in($o, ['to_collect'])) === 0] as $leg => $waiting) {
                $s = $waiting ? self::slot($o, $leg) : null;
                if ($s === null || $s['on'] < $this->today) {
                    continue;
                }
                $key = $s['on'] . ' ' . substr($s['from'], 0, 5);
                $out[$key] ??= $s + ['clients' => []];
                $out[$key]['clients'][] = ['order' => $o, 'leg' => $leg];
            }
        }
        ksort($out);

        return $out;
    }

    // --- Où en est chaque client ----------------------------------------------------

    /** @return array<string, int> nombre de tapis par étape */
    public function counts(): array
    {
        $n = array_fill_keys(array_keys(self::STEPS), 0);
        foreach ($this->orders() as $o) {
            foreach ($o['rugs'] as $r) {
                $step = self::STEP_OF[$r['status']] ?? null;
                if ($step !== null) {
                    $n[$step]++;
                }
            }
        }

        return $n;
    }

    /**
     * Lignes d'une étape : un client par ligne, ce qui demande une action
     * d'abord, puis par date.
     *
     * @return list<array<string, mixed>>
     */
    public function rows(string $step): array
    {
        $rows = [];
        foreach ($this->orders() as $o) {
            $row = $this->row($o, $step);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        usort($rows, static fn (array $a, array $b): int => [!$a['alert'], $a['sort'], $a['id']] <=> [!$b['alert'], $b['sort'], $b['id']]);

        return $rows;
    }

    /**
     * @param array<string, mixed> $o
     * @return array<string, mixed>|null
     */
    private function row(array $o, string $step): ?array
    {
        $rugs = array_values(array_filter($o['rugs'], static fn (array $r): bool => (self::STEP_OF[$r['status']] ?? '') === $step));
        if ($rugs === []) {
            return null;
        }
        $w = match ($step) {
            'recevoir' => $this->whenIn($o),
            'atelier' => $this->whenAtelier($rugs),
            'partenaire' => $this->whenPartner($rugs),
            default => $this->whenOut($o, $rugs),
        };

        return $w + [
            'id' => $o['id'], 'name' => $o['name'], 'city' => trim((string) ($o['city'] ?? '')), 'phone' => $o['phone'],
            'count' => count($rugs), 'numbers' => RugWords::numbers(array_column($rugs, 'number')), 'due' => $o['due'],
            'step' => $step, 'icon' => '', 'how' => '', 'alert' => false, 'sort' => '9999', 'main' => '', 'sub' => '', 'left' => '',
        ];
    }

    /** @return array<string, mixed> */
    private static function toCall(string $phone): array
    {
        return ['alert' => true, 'main' => 'Date à choisir : appeler', 'sub' => $phone, 'sort' => '1'];
    }

    /**
     * Passage prévu : tournée ou créneau à l'atelier.
     *
     * @param array<string, mixed> $o
     * @return array<string, mixed>|null
     */
    private function planned(array $o, string $leg): ?array
    {
        $stop = $o['home'] ? $o[$leg === 'dropoff' ? 'pickup' : 'return'] : null;
        if ($stop !== null) {
            $date = (string) $stop['tour_date'];
            $eta = $stop['eta'] !== null ? 'vers ' . RugWords::clock((string) $stop['eta']) : RugWords::between((string) $stop['window_from'], (string) $stop['window_to']);

            return ['alert' => $date < $this->today, 'sort' => $date . $stop['eta'],
                'main' => $date < $this->today ? ucfirst(RugWords::date($date, $this->today)) . ' : pas encodé' : RugWords::day($date, $this->today),
                'sub' => $eta . (trim((string) $stop['tech']) !== '' ? ', ' . $stop['tech'] : '')];
        }
        $s = $o['home'] ? null : self::slot($o, $leg);
        if ($s === null) {
            return null;
        }
        $late = $s['on'] < $this->today;

        return ['alert' => $late, 'sort' => $s['on'] . $s['from'],
            'main' => $late ? 'Client pas venu ' . RugWords::date($s['on'], $this->today) : RugWords::day($s['on'], $this->today),
            'sub' => $late ? $o['phone'] : RugWords::between($s['from'], $s['to'])];
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function whenIn(array $o): array
    {
        if (self::waitsVisit($o)) {
            $how = ['icon' => 'calendar', 'how' => 'Pendant le rendez-vous'];
            if ($o['visit_start'] === null) {
                return $how + ['main' => 'Rendez-vous à planifier', 'sort' => '9998'];
            }
            $at = Clock::toDisplay(new \DateTimeImmutable($o['visit_start'] . ' UTC'));
            $late = $at->format('Y-m-d') < $this->today;

            return $how + ['main' => RugWords::day($at->format('Y-m-d'), $this->today), 'sort' => $at->format('Y-m-dH:i'),
                'sub' => $late ? 'rendez-vous pas terminé' : 'vers ' . RugWords::clock($at->format('H:i')) . (trim((string) $o['visit_tech']) !== '' ? ', ' . $o['visit_tech'] : '')];
        }
        $how = $o['home'] ? ['icon' => 'van', 'how' => 'On va les chercher'] : ['icon' => 'shop', 'how' => 'Le client les apporte'];
        if ($o['absent_status'] === 'pending') {
            return $how + ['alert' => true, 'main' => 'Client absent : à décider', 'sort' => '0'];
        }

        return $how + ($this->planned($o, 'dropoff') ?? self::toCall($o['phone']));
    }

    /** @param list<array<string, mixed>> $rugs @return array<string, mixed> */
    private function whenAtelier(array $rugs): array
    {
        $van = array_values(array_filter($rugs, static fn (array $r): bool => $r['status'] === 'taken'));
        $since = min(array_map(static fn (array $r): string => (string) ($r['collected_at'] ?? $r['created_at']), $rugs));
        $bad = array_filter($rugs, self::hasProblem(...)) !== [];
        $leave = $this->passageOn($this->today);
        $out = $van !== []
            ? ['icon' => 'van', 'how' => trim((string) $van[0]['van']) !== '' ? 'Dans la camionnette de ' . $van[0]['van'] : 'Dans une camionnette']
            : ['icon' => 'shop', 'how' => 'À l\'atelier'];

        return $out + ['since' => ucfirst(RugWords::date(RugWords::dayOf($since), $this->today)), 'sort' => $since, 'alert' => $bad || $van !== [],
            'main' => $bad ? 'Problème à régler' : ($van !== [] ? 'À déposer à l\'atelier' : RugWords::day($leave, $this->today)),
            'sub' => $bad || $van !== [] ? '' : 'le partenaire passe'];
    }

    /** @param list<array<string, mixed>> $rugs @return array<string, mixed> */
    private function whenPartner(array $rugs): array
    {
        $left = min(array_map(static fn (array $r): string => (string) ($r['departure_date'] ?? substr((string) $r['updated_at'], 0, 10)), $rugs));
        $back = array_filter(array_map(fn (array $r): ?string => $this->backOn($r['expected_return'] !== null ? (string) $r['expected_return'] : null), $rugs));
        $date = $back !== [] ? max($back) : null;
        $late = $date !== null && $date < $this->today;

        return ['left' => ucfirst(RugWords::date($left, $this->today)), 'alert' => $late, 'sort' => $date ?? '9998',
            'main' => $date === null ? 'Date inconnue' : ($late ? 'Attendus ' . RugWords::date($date, $this->today) : RugWords::day($date, $this->today)),
            'sub' => $late ? 'pas encore revenus' : ''];
    }

    /**
     * @param array<string, mixed> $o
     * @param list<array<string, mixed>> $rugs
     * @return array<string, mixed>
     */
    private function whenOut(array $o, array $rugs): array
    {
        $how = $o['home'] ? ['icon' => 'van', 'how' => 'On les rapporte'] : ['icon' => 'shop', 'how' => 'Le client vient'];
        if (array_filter($rugs, self::hasProblem(...)) !== []) {
            return $how + ['alert' => true, 'main' => 'Problème à régler', 'sub' => '', 'sort' => '0'];
        }
        if (array_filter($rugs, static fn (array $r): bool => $r['status'] === 'control') !== []) {
            return $how + ['alert' => true, 'main' => 'À contrôler', 'sub' => 'revenu' . (count($rugs) > 1 ? 's' : '') . ' du partenaire', 'sort' => '0'];
        }
        $wait = count($o['rugs']) - count($rugs);
        if ($wait > 0) {
            return $how + ['main' => 'Attend ses autres tapis', 'sub' => $wait . ' pas encore prêt' . ($wait > 1 ? 's' : ''), 'sort' => '9998'];
        }
        if ($o['absent_status'] === 'pending') {
            return $how + ['alert' => true, 'main' => 'Client absent : à décider', 'sort' => '0'];
        }
        $plan = $this->planned($o, 'return');
        if ($plan !== null) {
            return $how + $plan;
        }
        if ($this->mustCallForReturn($o)) {
            return $how + self::toCall($o['phone']);
        }

        return $how + ['main' => 'Le client choisit la date', 'sort' => '9997',
            'sub' => $o['ready_notified_at'] !== null ? 'message envoyé ' . RugWords::soonPast(RugWords::dayOf((string) $o['ready_notified_at']), $this->today) : ''];
    }

    /**
     * Recherche dans toutes les étapes, et parmi les tapis rendus.
     *
     * @return list<array<string, mixed>>
     */
    public function search(string $q): array
    {
        $digits = (string) preg_replace('/\D/', '', $q);
        $like = '%' . addcslashes($q, '%_\\') . '%';
        $params = ['q' => $like];
        $phone = '';
        if (strlen($digits) >= 5) {
            // 0470 12 34 56, +32470123456 et 0470/12.34.56 sont le même numéro.
            $phone = " OR REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '.', ''), '/', ''), '-', '') LIKE :p";
            $params['p'] = '%' . ltrim((string) preg_replace('/^(0032|32)/', '', $digits), '0') . '%';
        }
        $orders = $this->load(
            "o.status <> 'cancelled' AND (CONCAT_WS(' ', c.first_name, c.last_name) LIKE :q OR CONCAT_WS(' ', c.last_name, c.first_name) LIKE :q
              OR c.company_name LIKE :q OR a.city LIKE :q{$phone}
              OR EXISTS (SELECT 1 FROM rugs n WHERE n.order_id = o.id AND n.number LIKE :q))",
            $params,
            "ORDER BY o.status = 'returned', o.id DESC LIMIT 60",
        );
        $out = [];
        foreach ($orders as $o) {
            $step = self::stepOf($o);
            if ($step === null) {
                $out[] = $this->doneRow($o);
                continue;
            }
            $row = $this->row($o, $step);
            if ($row !== null) {
                $out[] = ['count' => count($o['rugs']), 'numbers' => RugWords::numbers(array_column($o['rugs'], 'number'))] + $row;
            }
        }

        return $out;
    }

    /**
     * Étape d'une commande : celle de son tapis le moins avancé.
     *
     * @param array<string, mixed> $o
     */
    public static function stepOf(array $o): ?string
    {
        if ($o['status'] !== 'open') {
            return null;
        }
        $order = array_keys(self::STEP_OF);
        $at = array_filter(array_map(static fn (array $r): int|false => array_search($r['status'], $order, true), $o['rugs']), 'is_int');

        return $at === [] ? 'recevoir' : self::STEP_OF[$order[min($at)]];
    }

    /** @return list<array<string, mixed>> tapis rendus, les plus récents d'abord */
    public function returned(int $limit = 100): array
    {
        return array_map($this->doneRow(...), array_values($this->load("o.status = 'returned'", [], 'ORDER BY o.returned_at DESC, o.id DESC LIMIT ' . $limit)));
    }

    /** @param array<string, mixed> $o @return array<string, mixed> */
    private function doneRow(array $o): array
    {
        return [
            'id' => $o['id'], 'name' => $o['name'], 'city' => trim((string) ($o['city'] ?? '')), 'phone' => $o['phone'],
            'count' => count($o['rugs']), 'numbers' => RugWords::numbers(array_column($o['rugs'], 'number')), 'due' => $o['due'],
            'step' => 'rendus', 'icon' => $o['home'] ? 'van' : 'shop', 'how' => $o['home'] ? 'Rapportés chez le client' : 'Repris à l\'atelier',
            'alert' => false, 'main' => $o['returned_at'] !== null ? ucfirst(RugWords::date(RugWords::dayOf((string) $o['returned_at']), $this->today, true)) : '', 'sub' => '', 'left' => '', 'sort' => '',
        ];
    }
}
