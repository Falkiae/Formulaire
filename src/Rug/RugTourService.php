<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Core\Database;
use Keepnew\Geo\Distance;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\GeoProviderInterface;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Technician\WorkMode;

/**
 * Tournées tapis (retraits et retours à domicile) et créneaux de l'atelier.
 *
 * - Les tournées naissent des règles de la semaine (rug.tour_rules), quelques
 *   semaines à l'avance, et bloquent la plage dans le planning du technicien.
 * - Capacité : départ et retour à l'atelier, trajets réels + N minutes par
 *   arrêt ; un client n'est proposé que si la tournée tient dans la plage
 *   (et dans la camionnette, si une limite est réglée).
 * - Fermée en ligne N jours avant ; l'admin la valide, les clients reçoivent
 *   alors leur demi-heure par SMS. Un changement d'ordre après validation ne
 *   prévient que les clients dont la demi-heure a changé.
 * - Créneaux atelier : proposés seulement si un technicien est à l'atelier
 *   (horaire « atelier » ou « route ou atelier ») pendant tout le créneau.
 */
final class RugTourService
{
    private const FALLBACK_TRAVEL_S = 900;

    /** @var array<string, int> */
    private array $travelCache = [];

    public function __construct(
        private readonly Database $db,
        private readonly RugSettings $settings,
        private readonly GeoProviderInterface $geo,
    ) {
    }

    // --- Tournées ---------------------------------------------------------------

    /** Crée les tournées des prochaines semaines selon les règles. */
    public function ensureTours(?string $today = null): int
    {
        $today ??= $this->today();
        $this->syncWithRules($today);
        $weeks = max(1, min(12, $this->settings->int('rug.weeks_ahead', 4)));
        $rules = $this->settings->tourRules();
        $closed = $this->settings->closedDates();
        $skipped = array_flip($this->skippedTours());
        $n = 0;
        $d = new \DateTimeImmutable($today);
        for ($i = 0; $i <= $weeks * 7; $i++, $d = $d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            if (isset($closed[$date])) {
                continue;
            }
            foreach ($rules as $r) {
                if ((int) $d->format('w') !== $r['day'] || isset($skipped[$date . ' ' . $r['from']])) {
                    continue;
                }
                $n += $this->db->run(
                    'INSERT IGNORE INTO rug_tours (tour_date, window_from, window_to, technician_id) VALUES (:d, :f, :t, :tech)',
                    ['d' => $date, 'f' => $r['from'] . ':00', 't' => $r['to'] . ':00', 'tech' => $this->present($r['technician_id'], $date, $r['from'], $r['to'])],
                )->rowCount();
            }
        }

        return $n;
    }

    /**
     * Aligne les tournées à venir sur les réglages : une tournée sans client
     * qui ne correspond plus à aucune règle (jour ou heure de début changés,
     * jour fermé, au-delà de l'horizon) est supprimée ; si seule l'heure de fin
     * a changé, elle est mise à jour ; si son technicien est en congé, elle
     * attend quelqu'un d'autre (et lui revient si le congé est retiré). Les
     * tournées avec des clients, validées ou exceptionnelles ne sont jamais
     * touchées.
     *
     * @return int tournées supprimées
     */
    public function syncWithRules(?string $today = null): int
    {
        $today ??= $this->today();
        $rules = $this->settings->tourRules();
        $closed = $this->settings->closedDates();
        $horizon = (new \DateTimeImmutable($today))->modify('+' . (max(1, min(12, $this->settings->int('rug.weeks_ahead', 4))) * 7) . ' days')->format('Y-m-d');
        $rows = $this->db->select(
            "SELECT t.id, t.tour_date, t.window_from, t.window_to, t.technician_id,
                    (SELECT COUNT(*) FROM rug_tour_stops s WHERE s.tour_id = t.id AND s.status <> 'cancelled') AS active
               FROM rug_tours t
              WHERE t.tour_date >= :d AND t.status IN ('open', 'closed') AND t.is_extra = 0",
            ['d' => $today],
        );
        $deleted = 0;
        foreach ($rows as $t) {
            if ((int) $t['active'] > 0) {
                continue;
            }
            $rule = $this->ruleFor((string) $t['tour_date'], substr((string) $t['window_from'], 0, 5), $rules);
            if ($rule === null || isset($closed[(string) $t['tour_date']]) || (string) $t['tour_date'] > $horizon) {
                $this->purge((int) $t['id']);
                $deleted++;
                continue;
            }
            $now = $t['technician_id'] !== null ? (int) $t['technician_id'] : null;
            $tech = $this->present($now, (string) $t['tour_date'], $rule['from'], $rule['to'])
                ?? $this->present($rule['technician_id'], (string) $t['tour_date'], $rule['from'], $rule['to']);
            if (substr((string) $t['window_to'], 0, 5) !== $rule['to'] || $tech !== $now) {
                $this->db->run(
                    'UPDATE rug_tours SET window_to = :t, technician_id = :tech WHERE id = :id',
                    ['t' => $rule['to'] . ':00', 'tech' => $tech, 'id' => (int) $t['id']],
                );
            }
        }

        return $deleted;
    }

    /**
     * Ce qui empêche de supprimer une tournée (null = suppression possible).
     *
     * @param array<string, mixed> $tour
     */
    public function deleteBlocker(array $tour): ?string
    {
        if ($tour['status'] === 'done') {
            return 'Une tournée terminée reste dans l\'historique.';
        }
        if ((string) $tour['tour_date'] < $this->today()) {
            return 'Une tournée passée reste dans l\'historique.';
        }
        $finished = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM rug_tour_stops WHERE tour_id = :t AND status IN ('done', 'absent')",
            ['t' => (int) $tour['id']],
        );

        return $finished > 0 ? 'Des passages de cette tournée sont déjà faits.' : null;
    }

    /**
     * Supprime une tournée (ses clients prévus doivent avoir été retirés avant).
     * Une tournée créée par les réglages est mémorisée pour ne pas revenir.
     */
    public function delete(int $tourId): void
    {
        $t = $this->find($tourId);
        if ($t === null) {
            return;
        }
        if ((int) $t['is_extra'] === 0 && $this->ruleFor((string) $t['tour_date'], substr((string) $t['window_from'], 0, 5), $this->settings->tourRules()) !== null) {
            $today = $this->today();
            $keep = array_filter($this->skippedTours(), static fn (string $k): bool => substr($k, 0, 10) >= $today);
            $keep[] = $t['tour_date'] . ' ' . substr((string) $t['window_from'], 0, 5);
            $this->settings->save(['rug.skipped_tours' => json_encode(array_values(array_unique($keep)))]);
        }
        $this->purge($tourId);
    }

    /** @param array<string, mixed> $tour La tournée correspond-elle encore aux réglages ? */
    public function matchesRules(array $tour): bool
    {
        return (int) $tour['is_extra'] === 1
            || ($this->ruleFor((string) $tour['tour_date'], substr((string) $tour['window_from'], 0, 5), $this->settings->tourRules()) !== null
                && !isset($this->settings->closedDates()[(string) $tour['tour_date']]));
    }

    /** @return list<string> « AAAA-MM-JJ HH:MM » des tournées supprimées à la main */
    public function skippedTours(): array
    {
        $d = json_decode($this->settings->string('rug.skipped_tours', '[]'), true);

        return is_array($d) ? array_values(array_filter($d, static fn ($k): bool => is_string($k) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $k) === 1)) : [];
    }

    /**
     * @param list<array{day:int, from:string, to:string, technician_id:?int}> $rules
     * @return array{day:int, from:string, to:string, technician_id:?int}|null
     */
    private function ruleFor(string $date, string $from, array $rules): ?array
    {
        $w = (int) (new \DateTimeImmutable($date))->format('w');
        foreach ($rules as $r) {
            if ($r['day'] === $w && $r['from'] === $from) {
                return $r;
            }
        }

        return null;
    }

    private function purge(int $tourId): void
    {
        $this->db->run("DELETE FROM rug_tour_stops WHERE tour_id = :t AND status = 'cancelled'", ['t' => $tourId]);
        $this->db->run(
            "DELETE FROM rug_tours WHERE id = :t AND NOT EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.tour_id = :t2)",
            ['t' => $tourId, 't2' => $tourId],
        );
    }

    /**
     * Ce que le site peut proposer en ce moment, avec les raisons d'un vide :
     * utilisé par l'API (« Tester la liaison » du site) et par Tapis → Réglages.
     *
     * @return array{tour_rules:int, open_tours:int, next_tour:?string, closed_soon:int,
     *               drop_rules:int, drop_slots:int, drop_uncovered:int, next_drop:?string,
     *               atelier_located:bool, zone:string, warnings:list<string>}
     */
    public function siteStatus(): array
    {
        $this->ensureTours();
        $this->closeDue();
        $today = $this->today();
        $open = $this->db->select(
            "SELECT tour_date, window_from, window_to FROM rug_tours WHERE status = 'open' AND tour_date > :d ORDER BY tour_date, window_from",
            ['d' => $today],
        );
        $closedSoon = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM rug_tours WHERE status = 'closed' AND tour_date > :d",
            ['d' => $today],
        );
        $tourRules = $this->settings->tourRules();
        $dropRules = array_values(array_filter($this->settings->atelierRules(), static fn (array $r): bool => $r['kind'] === 'dropoff'));
        $drops = $this->atelierSlots('dropoff', null, 200, false);
        $covered = array_values(array_filter($drops, static fn (array $d): bool => $d['covered']));
        $located = $this->atelierPoint()->hasCoordinates();
        $close = max(0, $this->settings->int('rug.close_days', 2));
        $weeks = max(1, min(12, $this->settings->int('rug.weeks_ahead', 4)));

        $w = [];
        if ($tourRules === []) {
            $w[] = 'Aucun jour de tournée réglé : le site ne propose aucun enlèvement à domicile.';
        } elseif ($open === []) {
            $w[] = 'Aucune tournée ouverte à la réservation dans les ' . $weeks . ' prochaines semaines (la réservation en ligne ferme ' . $close . ' jour' . ($close > 1 ? 's' : '') . ' avant). Vérifiez les jours de tournée et les fermetures.';
        }
        foreach ($open as $t) {
            if (self::windowMinutes($t) < 60) {
                $w[] = 'Des tournées durent moins d\'une heure : avec les trajets depuis l\'atelier, peu d\'adresses y tiennent.';
                break;
            }
        }
        if ($this->atelier() === null) {
            $w[] = 'Aucun atelier actif (Réglages → Lieux) : les trajets sont estimés à 15 min entre chaque arrêt.';
        } elseif (!$located) {
            $w[] = 'L\'adresse de l\'atelier n\'est pas localisée (Réglages → Lieux) : les trajets sont estimés à 15 min entre chaque arrêt.';
        }
        if ($dropRules === []) {
            $w[] = 'Aucun créneau de dépôt à l\'atelier réglé : l\'option « dépôt à l\'atelier » n\'a aucune date sur le site.';
        } elseif ($covered === []) {
            $w[] = 'Personne n\'est prévu à l\'atelier pendant les créneaux de dépôt : le site n\'en propose aucun. Ajoutez un horaire « Atelier » à un technicien (Équipe → horaires) qui couvre tout le créneau.';
        } elseif (count($covered) < count($drops)) {
            $n = count($drops) - count($covered);
            $w[] = $n . ' créneau' . ($n > 1 ? 'x' : '') . ' de dépôt sans présence à l\'atelier ne ' . ($n > 1 ? 'sont' : 'est') . ' pas proposé' . ($n > 1 ? 's' : '') . ' (voir Tapis → Tournées, « Présence à l\'atelier »).';
        }

        return [
            'tour_rules' => count($tourRules),
            'open_tours' => count($open),
            'next_tour' => $open !== [] ? self::whenLabel((string) $open[0]['tour_date'], (string) $open[0]['window_from'], (string) $open[0]['window_to']) : null,
            'closed_soon' => $closedSoon,
            'drop_rules' => count($dropRules),
            'drop_slots' => count($covered),
            'drop_uncovered' => count($drops) - count($covered),
            'next_drop' => $covered !== [] ? $covered[0]['label'] : null,
            'atelier_located' => $located,
            'zone' => $this->settings->string('rug.zone', ''),
            'warnings' => $w,
        ];
    }

    /** Tournées encore ouvertes à la réservation en ligne. */
    public function openTourCount(): int
    {
        return (int) $this->db->scalar("SELECT COUNT(*) FROM rug_tours WHERE status = 'open' AND tour_date > :d", ['d' => $this->today()]);
    }

    /** Ferme à la réservation en ligne les tournées trop proches. */
    public function closeDue(?string $today = null): int
    {
        $limit = (new \DateTimeImmutable($today ?? $this->today()))->modify('+' . max(0, $this->settings->int('rug.close_days', 2)) . ' days')->format('Y-m-d');

        return $this->db->run("UPDATE rug_tours SET status = 'closed' WHERE status = 'open' AND tour_date <= :d", ['d' => $limit])->rowCount();
    }

    /** @return array<string, mixed>|null */
    public function find(int $tourId): ?array
    {
        return $this->db->selectOne(
            "SELECT t.*, CONCAT(te.first_name, ' ', te.last_name) AS tech_name, te.first_name AS tech_first
               FROM rug_tours t LEFT JOIN technicians te ON te.id = t.technician_id WHERE t.id = :id",
            ['id' => $tourId],
        );
    }

    /** @return list<array<string, mixed>> */
    public function upcoming(?string $from = null, int $days = 35): array
    {
        $from ??= $this->today();
        $to = (new \DateTimeImmutable($from))->modify('+' . $days . ' days')->format('Y-m-d');

        return $this->db->select(
            "SELECT t.*, CONCAT(te.first_name, ' ', te.last_name) AS tech_name,
                    SUM(s.kind = 'pickup' AND s.status <> 'cancelled') AS pickups,
                    SUM(s.kind = 'return' AND s.status <> 'cancelled') AS returns
               FROM rug_tours t
               LEFT JOIN technicians te ON te.id = t.technician_id
               LEFT JOIN rug_tour_stops s ON s.tour_id = t.id
              WHERE t.tour_date BETWEEN :f AND :t
              GROUP BY t.id ORDER BY t.tour_date, t.window_from",
            ['f' => $from, 't' => $to],
        );
    }

    /**
     * Arrêts d'une tournée, dans l'ordre, avec client et adresse.
     *
     * @return list<array<string, mixed>>
     */
    public function stops(int $tourId, bool $withCancelled = false): array
    {
        return $this->db->select(
            "SELECT s.*, o.customer_id, o.total_cents, o.fee_cents, o.mode, o.manage_token,
                    c.first_name, c.last_name, c.company_name, c.phone, c.email,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng,
                    (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id AND r.status <> 'cancelled') AS rugs,
                    (SELECT COALESCE(SUM(COALESCE(r.length_cm, r.announced_length_cm) * COALESCE(r.width_cm, r.announced_width_cm)), 0) / 10000
                       FROM rugs r WHERE r.order_id = o.id AND r.status <> 'cancelled') AS m2
               FROM rug_tour_stops s
               JOIN rug_orders o ON o.id = s.order_id
               JOIN customers c ON c.id = o.customer_id
               LEFT JOIN addresses a ON a.id = o.address_id
              WHERE s.tour_id = :t" . ($withCancelled ? '' : " AND s.status <> 'cancelled'") . '
              ORDER BY s.position, s.id',
            ['t' => $tourId],
        );
    }

    /** Minutes de la plage d'une tournée. */
    public static function windowMinutes(array $tour): int
    {
        [$fh, $fm] = array_map('intval', explode(':', substr((string) $tour['window_from'], 0, 5)));
        [$th, $tm] = array_map('intval', explode(':', substr((string) $tour['window_to'], 0, 5)));

        return ($th * 60 + $tm) - ($fh * 60 + $fm);
    }

    /**
     * Le client tient-il dans la tournée ? (trajets réels + temps par arrêt, et
     * limites de la camionnette si elles sont réglées)
     */
    public function fits(int $tourId, GeoPoint $point, int $rugs, float $m2, string $kind = 'pickup'): bool
    {
        $tour = $this->find($tourId);
        if ($tour === null) {
            return false;
        }
        $stops = $this->stops($tourId);
        $points = array_map(fn (array $s): GeoPoint => $this->pointOf($s), $stops);
        $points[] = $point;
        $plan = $this->plan($points);
        if ($plan['minutes'] > self::windowMinutes($tour)) {
            return false;
        }

        return $this->fitsVan($stops, $rugs, $m2, $kind);
    }

    /**
     * Camionnette : au départ, les tapis à rendre ; en route, on ajoute ceux
     * qu'on retire. Le pire moment est la fin de tournée (tous les retraits
     * chargés, retours faits) ou le départ (tous les retours chargés).
     *
     * @param list<array<string, mixed>> $stops
     */
    private function fitsVan(array $stops, int $rugs, float $m2, string $kind): bool
    {
        $maxRugs = $this->settings->optionalFloat('rug.van_max_rugs');
        $maxM2 = $this->settings->optionalFloat('rug.van_max_m2');
        if ($maxRugs === null && $maxM2 === null) {
            return true;
        }
        $load = ['pickup' => [0, 0.0], 'return' => [0, 0.0]];
        foreach ($stops as $s) {
            $k = $s['kind'] === 'return' ? 'return' : 'pickup';
            $load[$k][0] += (int) $s['rugs'];
            $load[$k][1] += (float) $s['m2'];
        }
        $k = $kind === 'return' ? 'return' : 'pickup';
        $load[$k][0] += $rugs;
        $load[$k][1] += $m2;
        foreach ($load as [$n, $area]) {
            if (($maxRugs !== null && $n > $maxRugs) || ($maxM2 !== null && $area > $maxM2 + 0.001)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Tournées encore ouvertes qui peuvent accueillir ce client.
     *
     * @return list<array{tour_id:int, date:string, from:string, to:string, label:string}>
     */
    public function openSlots(GeoPoint $point, int $rugs, float $m2, string $kind = 'pickup', ?string $after = null, int $limit = 8): array
    {
        $this->ensureTours();
        $this->closeDue();
        $out = [];
        $rows = $this->db->select(
            "SELECT id, tour_date, window_from, window_to FROM rug_tours
              WHERE status = 'open' AND tour_date > :d ORDER BY tour_date, window_from",
            ['d' => $after ?? $this->today()],
        );
        foreach ($rows as $t) {
            if ($this->fits((int) $t['id'], $point, $rugs, $m2, $kind)) {
                $out[] = [
                    'tour_id' => (int) $t['id'],
                    'date' => (string) $t['tour_date'],
                    'from' => substr((string) $t['window_from'], 0, 5),
                    'to' => substr((string) $t['window_to'], 0, 5),
                    'label' => self::whenLabel((string) $t['tour_date'], (string) $t['window_from'], (string) $t['window_to']),
                ];
                if (count($out) >= $limit) {
                    break;
                }
            }
        }

        return $out;
    }

    /**
     * Ajoute un client à une tournée (retrait ou retour).
     */
    public function addStop(int $tourId, int $orderId, string $kind): int
    {
        $kind = $kind === 'return' ? 'return' : 'pickup';
        $this->db->run(
            "UPDATE rug_tour_stops SET status = 'cancelled' WHERE order_id = :o AND kind = :k AND status = 'planned'",
            ['o' => $orderId, 'k' => $kind],
        );
        $pos = (int) $this->db->scalar('SELECT COALESCE(MAX(position), 0) + 1 FROM rug_tour_stops WHERE tour_id = :t', ['t' => $tourId]);
        $id = $this->db->insert('rug_tour_stops', ['tour_id' => $tourId, 'order_id' => $orderId, 'kind' => $kind, 'position' => $pos]);
        $this->optimize($tourId, false);

        return $id;
    }

    /**
     * Meilleur ordre (plus proche voisin puis 2-opt), positions et heures.
     * Tournée déjà validée : seuls les clients dont la demi-heure change sont
     * prévenus, si $notify.
     *
     * @return list<int> arrêts dont la demi-heure a changé (tournée validée)
     */
    public function optimize(int $tourId, bool $notify = true): array
    {
        $stops = $this->stops($tourId);
        $points = array_map(fn (array $s): GeoPoint => $this->pointOf($s), $stops);
        $plan = $this->plan($points);
        $ordered = [];
        foreach ($plan['order'] as $i) {
            $ordered[] = (int) $stops[$i]['id'];
        }

        return $this->applyOrder($tourId, $ordered, $notify);
    }

    /**
     * Ordre choisi à la main (glisser-déposer).
     *
     * @param list<int> $stopIds
     * @return list<int>
     */
    public function reorder(int $tourId, array $stopIds, bool $notify = true): array
    {
        $known = array_map(static fn (array $s): int => (int) $s['id'], $this->stops($tourId));
        $ordered = array_values(array_filter(array_map('intval', $stopIds), static fn (int $id): bool => in_array($id, $known, true)));
        foreach ($known as $id) {
            if (!in_array($id, $ordered, true)) {
                $ordered[] = $id;
            }
        }

        return $this->applyOrder($tourId, $ordered, $notify);
    }

    /**
     * @param list<int> $ordered
     * @return list<int>
     */
    private function applyOrder(int $tourId, array $ordered, bool $notify): array
    {
        $tour = $this->find($tourId);
        if ($tour === null) {
            return [];
        }
        $byId = [];
        foreach ($this->stops($tourId) as $s) {
            $byId[(int) $s['id']] = $s;
        }
        [$h, $m] = array_map('intval', explode(':', substr((string) $tour['window_from'], 0, 5)));
        $clock = $h * 60 + $m;
        $prev = $this->atelierPoint();
        $stopMin = max(0, $this->settings->int('rug.stop_minutes', 10));
        foreach ($ordered as $pos => $id) {
            $p = $this->pointOf($byId[$id]);
            $clock += (int) ceil($this->travel($prev, $p) / 60);
            $this->db->run(
                'UPDATE rug_tour_stops SET position = :p, eta = :e WHERE id = :id',
                ['p' => $pos + 1, 'e' => sprintf('%02d:%02d:00', intdiv($clock, 60) % 24, $clock % 60), 'id' => $id],
            );
            $clock += $stopMin;
            $prev = $p;
        }
        if ($tour['status'] === 'validated' && $notify) {
            return $this->changedSlots($tourId);
        }

        return [];
    }

    /**
     * Arrêts validés dont la demi-heure n'est plus celle envoyée par SMS.
     *
     * @return list<int>
     */
    public function changedSlots(int $tourId): array
    {
        $out = [];
        foreach ($this->stops($tourId) as $s) {
            if ($s['status'] === 'planned' && $s['eta'] !== null && $s['notified_slot'] !== self::halfHour((string) $s['eta'])) {
                $out[] = (int) $s['id'];
            }
        }

        return $out;
    }

    /**
     * Itinéraire : ordre des points, minutes totales (atelier → … → atelier,
     * temps d'arrêt compris) et kilomètres estimés.
     *
     * @param list<GeoPoint> $points
     * @return array{order:list<int>, minutes:int, drive_min:int, km:float}
     */
    public function plan(array $points): array
    {
        $n = count($points);
        $base = $this->atelierPoint();
        if ($n === 0) {
            return ['order' => [], 'minutes' => 0, 'drive_min' => 0, 'km' => 0.0];
        }
        $all = array_merge([$base], $points); // 0 = atelier
        $cost = fn (int $a, int $b): int => $this->travel($all[$a], $all[$b]);

        // Plus proche voisin depuis l'atelier.
        $route = [];
        $left = range(1, $n);
        $cur = 0;
        while ($left !== []) {
            $best = null;
            foreach ($left as $k => $j) {
                $c = $cost($cur, $j);
                if ($best === null || $c < $best[0]) {
                    $best = [$c, $k, $j];
                }
            }
            $route[] = $best[2];
            $cur = $best[2];
            unset($left[$best[1]]);
        }
        // 2-opt sur le circuit atelier → … → atelier.
        $length = function (array $r) use ($cost): int {
            $t = 0;
            $prev = 0;
            foreach ($r as $j) {
                $t += $cost($prev, $j);
                $prev = $j;
            }

            return $t + $cost($prev, 0);
        };
        $bestLen = $length($route);
        for ($improved = true, $guard = 0; $improved && $guard < 50; $guard++) {
            $improved = false;
            for ($i = 0; $i < $n - 1; $i++) {
                for ($k = $i + 1; $k < $n; $k++) {
                    $candidate = array_merge(array_slice($route, 0, $i), array_reverse(array_slice($route, $i, $k - $i + 1)), array_slice($route, $k + 1));
                    $len = $length($candidate);
                    if ($len < $bestLen) {
                        $route = $candidate;
                        $bestLen = $len;
                        $improved = true;
                    }
                }
            }
        }
        $km = 0.0;
        $prev = 0;
        foreach (array_merge($route, [0]) as $j) {
            $a = $all[$prev];
            $b = $all[$j];
            if ($a->hasCoordinates() && $b->hasCoordinates()) {
                $km += Distance::haversineKm((float) $a->lat, (float) $a->lng, (float) $b->lat, (float) $b->lng) * 1.3;
            }
            $prev = $j;
        }
        $drive = (int) ceil($bestLen / 60);

        return [
            'order' => array_map(static fn (int $j): int => $j - 1, $route),
            'minutes' => $drive + $n * max(0, $this->settings->int('rug.stop_minutes', 10)),
            'drive_min' => $drive,
            'km' => round($km, 1),
        ];
    }

    /**
     * Résumé d'une tournée pour l'admin et l'app : minutes utilisées, km,
     * tapis à bord.
     *
     * @return array{minutes:int, drive_min:int, stop_min:int, back_min:int, km:float, window:int, rugs_out:int, rugs_in:int, end:string}
     */
    public function summary(int $tourId): array
    {
        $tour = $this->find($tourId) ?? [];
        $stops = $this->stops($tourId);
        $points = array_map(fn (array $s): GeoPoint => $this->pointOf($s), $stops);
        // Ordre actuel (pas l'optimum) : c'est celui que suivra le technicien.
        $total = 0;
        $prev = $this->atelierPoint();
        $km = 0.0;
        foreach ($points as $p) {
            $total += $this->travel($prev, $p);
            $km += $this->km($prev, $p);
            $prev = $p;
        }
        $back = $points !== [] ? $this->travel($prev, $this->atelierPoint()) : 0;
        $km += $points !== [] ? $this->km($prev, $this->atelierPoint()) : 0;
        $stopMin = count($stops) * max(0, $this->settings->int('rug.stop_minutes', 10));
        $drive = (int) ceil(($total + $back) / 60);
        $rugsIn = 0;
        $rugsOut = 0;
        foreach ($stops as $s) {
            if ($s['kind'] === 'pickup') {
                $rugsIn += (int) $s['rugs'];
            } else {
                $rugsOut += (int) $s['rugs'];
            }
        }
        $minutes = $drive + $stopMin;
        $endMin = 0;
        if ($tour !== []) {
            [$h, $m] = array_map('intval', explode(':', substr((string) $tour['window_from'], 0, 5)));
            $endMin = $h * 60 + $m + $minutes;
        }

        return [
            'minutes' => $minutes,
            'drive_min' => $drive,
            'stop_min' => $stopMin,
            'back_min' => (int) ceil($back / 60),
            'km' => round($km, 1),
            'window' => $tour !== [] ? self::windowMinutes($tour) : 0,
            'rugs_out' => $rugsOut,
            'rugs_in' => $rugsIn,
            'end' => sprintf('%02d:%02d', intdiv($endMin, 60) % 24, $endMin % 60),
        ];
    }

    /** Valide la tournée : renvoie les arrêts à prévenir (tous ceux pas encore prévenus à la bonne heure). */
    public function validate(int $tourId, ?int $userId): array
    {
        $this->db->run(
            "UPDATE rug_tours SET status = 'validated', validated_at = :now, validated_by = :u WHERE id = :id AND status IN ('open', 'closed', 'validated')",
            ['now' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'u' => $userId, 'id' => $tourId],
        );

        return $this->changedSlots($tourId);
    }

    public function markNotified(int $stopId): void
    {
        $eta = $this->db->scalar('SELECT eta FROM rug_tour_stops WHERE id = :id', ['id' => $stopId]);
        $this->db->run(
            'UPDATE rug_tour_stops SET notified_slot = :s, notified_at = :n WHERE id = :id',
            ['s' => $eta !== null ? self::halfHour((string) $eta) : null, 'n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => $stopId],
        );
    }

    /**
     * Qui fait la tournée. Refusé si la personne est en congé ce jour-là.
     *
     * @throws \InvalidArgumentException
     */
    public function setTechnician(int $tourId, ?int $techId): void
    {
        $tour = $this->db->selectOne('SELECT tour_date, window_from, window_to FROM rug_tours WHERE id = :id', ['id' => $tourId]);
        if ($tour !== null) {
            $this->refuseLeave($techId, (string) $tour['tour_date'], (string) $tour['window_from'], (string) $tour['window_to']);
        }
        $this->db->run('UPDATE rug_tours SET technician_id = :t WHERE id = :id', ['t' => $techId, 'id' => $tourId]);
    }

    /**
     * La personne est-elle en congé pendant cette plage (heure belge) ?
     *
     * @return array{name:string, until:string, date:string}|null
     */
    public function onLeave(?int $techId, string $date, string $from, string $to): ?array
    {
        return $techId === null ? null : (new Leave($this->db))->blocking(
            $techId,
            Clock::fromDisplay($date . ' ' . substr($from, 0, 5) . ':00')->format('Y-m-d H:i:s'),
            Clock::fromDisplay($date . ' ' . substr($to, 0, 5) . ':00')->format('Y-m-d H:i:s'),
        );
    }

    private function present(?int $techId, string $date, string $from, string $to): ?int
    {
        return $this->onLeave($techId, $date, $from, $to) === null ? $techId : null;
    }

    private function refuseLeave(?int $techId, string $date, string $from, string $to): void
    {
        $off = $this->onLeave($techId, $date, $from, $to);
        if ($off !== null) {
            throw new \InvalidArgumentException(Leave::sentence($off) . ' : choisissez quelqu\'un d\'autre pour cette tournée.');
        }
    }

    /** Ouvre ou ferme une tournée à la réservation en ligne. */
    public function setOpen(int $tourId, bool $open): void
    {
        $this->db->run(
            "UPDATE rug_tours SET status = :s WHERE id = :id AND status IN ('open', 'closed')",
            ['s' => $open ? 'open' : 'closed', 'id' => $tourId],
        );
    }

    public function markDoneIfFinished(int $tourId): void
    {
        $left = (int) $this->db->scalar("SELECT COUNT(*) FROM rug_tour_stops WHERE tour_id = :t AND status = 'planned'", ['t' => $tourId]);
        if ($left === 0) {
            $this->db->run("UPDATE rug_tours SET status = 'done' WHERE id = :t AND status IN ('validated', 'closed')", ['t' => $tourId]);
        }
    }

    /** Tournée exceptionnelle (un jour hors règles). */
    public function addExtra(string $date, string $from, string $to, ?int $techId): int
    {
        $f = RugSettings::hhmm($from);
        $t = RugSettings::hhmm($to);
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1 || $f === null || $t === null || $t <= $f) {
            throw new \InvalidArgumentException('Date ou heures invalides.');
        }
        $existing = $this->db->scalar('SELECT id FROM rug_tours WHERE tour_date = :d AND window_from = :f', ['d' => $date, 'f' => $f . ':00']);
        if ($existing !== null) {
            return (int) $existing;
        }
        $this->refuseLeave($techId, $date, $f, $t);

        return $this->db->insert('rug_tours', ['tour_date' => $date, 'window_from' => $f . ':00', 'window_to' => $t . ':00', 'technician_id' => $techId, 'is_extra' => 1]);
    }

    /** Tournées d'un technicien pour un jour (app technicien). */
    public function forTechnician(int $techId, string $date): array
    {
        return $this->db->select(
            "SELECT * FROM rug_tours WHERE tour_date = :d AND (technician_id = :t OR technician_id IS NULL) AND status IN ('validated', 'closed', 'done', 'open') ORDER BY window_from",
            ['d' => $date, 't' => $techId],
        );
    }

    // --- Atelier ----------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function atelier(): ?array
    {
        return $this->db->selectOne('SELECT * FROM locations WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1');
    }

    /**
     * Prochains créneaux de l'atelier pour le client (dépôt ou retrait), si
     * quelqu'un est présent pendant tout le créneau.
     *
     * @return list<array{date:string, from:string, to:string, label:string, covered:bool}>
     */
    public function atelierSlots(string $kind, ?string $after = null, int $limit = 6, bool $onlyCovered = true): array
    {
        $kind = $kind === 'pickup' ? 'pickup' : 'dropoff';
        $after ??= $this->today();
        $closed = $this->settings->closedDates();
        $rules = array_values(array_filter($this->settings->atelierRules(), static fn (array $r): bool => $r['kind'] === $kind));
        $out = [];
        $weeks = max(1, min(12, $this->settings->int('rug.weeks_ahead', 4)));
        $d = (new \DateTimeImmutable($after))->modify('+1 day');
        for ($i = 0; $i < $weeks * 7 && count($out) < $limit; $i++, $d = $d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            if (isset($closed[$date])) {
                continue;
            }
            foreach ($rules as $r) {
                if ((int) $d->format('w') !== $r['day']) {
                    continue;
                }
                $covered = $this->presence($date, $r['from'], $r['to']) !== [];
                if ($onlyCovered && !$covered) {
                    continue;
                }
                $out[] = ['date' => $date, 'from' => $r['from'], 'to' => $r['to'], 'label' => self::whenLabel($date, $r['from'], $r['to']), 'covered' => $covered];
            }
        }

        return $out;
    }

    /**
     * Techniciens présents à l'atelier pendant tout le créneau.
     *
     * @return list<array{id:int, name:string}>
     */
    public function presence(string $date, string $from, string $to): array
    {
        $weekday = (int) (new \DateTimeImmutable($date))->format('w');
        $rows = $this->db->select(
            "SELECT a.*, t.first_name, t.last_name FROM technician_availability a
               JOIN technicians t ON t.id = a.technician_id AND t.is_active = 1
              WHERE a.weekday = :w",
            ['w' => $weekday],
        );
        $from5 = substr($from, 0, 5);
        $to5 = substr($to, 0, 5);
        $startUtc = Clock::fromDisplay($date . ' ' . $from5 . ':00')->format('Y-m-d H:i:s');
        $endUtc = Clock::fromDisplay($date . ' ' . $to5 . ':00')->format('Y-m-d H:i:s');
        $out = [];
        foreach ($rows as $r) {
            if (!WorkMode::serves(WorkMode::of($r), 'workshop') || !WorkMode::validOn($r, $date)) {
                continue;
            }
            if (substr((string) $r['start_time'], 0, 5) > $from5 || substr((string) $r['end_time'], 0, 5) < $to5) {
                continue;
            }
            $off = $this->db->scalar(
                'SELECT id FROM technician_time_off WHERE technician_id = :t AND starts_at < :e AND ends_at > :s LIMIT 1',
                ['t' => (int) $r['technician_id'], 's' => $startUtc, 'e' => $endUtc],
            );
            if ($off !== null) {
                continue;
            }
            $out[(int) $r['technician_id']] = ['id' => (int) $r['technician_id'], 'name' => trim($r['first_name'] . ' ' . $r['last_name'])];
        }

        return array_values($out);
    }

    /**
     * Créneaux atelier des prochaines semaines, avec présence et clients
     * attendus (écran Tournées, alerte de l'Accueil).
     *
     * @return list<array<string, mixed>>
     */
    public function presenceReport(int $days = 21): array
    {
        $out = [];
        $closed = $this->settings->closedDates();
        $rules = $this->settings->atelierRules();
        $d = new \DateTimeImmutable($this->today());
        for ($i = 0; $i <= $days; $i++, $d = $d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            foreach ($rules as $r) {
                if ((int) $d->format('w') !== $r['day']) {
                    continue;
                }
                $col = $r['kind'] === 'pickup' ? 'return' : 'dropoff';
                $expected = (int) $this->db->scalar(
                    "SELECT COUNT(*) FROM rug_orders WHERE mode = 'atelier' AND status = 'open' AND {$col}_on = :d AND {$col}_from = :f",
                    ['d' => $date, 'f' => $r['from'] . ':00'],
                );
                $who = $this->presence($date, $r['from'], $r['to']);
                $out[] = [
                    'date' => $date, 'kind' => $r['kind'], 'from' => $r['from'], 'to' => $r['to'],
                    'label' => self::whenLabel($date, $r['from'], $r['to']),
                    'closed' => isset($closed[$date]),
                    'who' => $who,
                    'expected' => $expected,
                    'partial' => $who === [] ? $this->partialPresence($date, $r['from'], $r['to']) : [],
                ];
            }
        }

        return $out;
    }

    /**
     * Créneaux atelier (dépôt ou retrait de tapis) entre deux dates, pour
     * l'agenda : qui est présent pendant tout le créneau et quels clients
     * sont attendus. Les jours fermés sont omis.
     *
     * @return list<array{date:string, kind:string, from:string, to:string, who:list<array{id:int, name:string}>, expected:list<string>}>
     */
    public function atelierAgenda(string $fromDate, string $toDate): array
    {
        $rules = $this->settings->atelierRules();
        if ($rules === []) {
            return [];
        }
        $closed = $this->settings->closedDates();
        $out = [];
        $end = new \DateTimeImmutable($toDate);
        for ($d = new \DateTimeImmutable($fromDate); $d <= $end; $d = $d->modify('+1 day')) {
            $date = $d->format('Y-m-d');
            if (isset($closed[$date])) {
                continue;
            }
            foreach ($rules as $r) {
                if ((int) $d->format('w') !== $r['day']) {
                    continue;
                }
                $col = $r['kind'] === 'pickup' ? 'return' : 'dropoff';
                $names = $this->db->select(
                    "SELECT c.first_name, c.last_name, c.company_name FROM rug_orders o JOIN customers c ON c.id = o.customer_id
                      WHERE o.mode = 'atelier' AND o.status = 'open' AND o.{$col}_on = :d AND o.{$col}_from = :f ORDER BY o.id",
                    ['d' => $date, 'f' => $r['from'] . ':00'],
                );
                $out[] = [
                    'date' => $date, 'kind' => $r['kind'], 'from' => $r['from'], 'to' => $r['to'],
                    'who' => $this->presence($date, $r['from'], $r['to']),
                    'expected' => array_map(
                        static fn (array $c): string => trim((string) ($c['company_name'] ?? '')) !== ''
                            ? (string) $c['company_name']
                            : trim($c['first_name'] . ' ' . mb_substr((string) $c['last_name'], 0, 1) . '.'),
                        $names,
                    ),
                ];
            }
        }

        return $out;
    }

    /**
     * Techniciens à l'atelier une partie du créneau seulement (pour proposer
     * « Prolonger X »).
     *
     * @return list<string>
     */
    private function partialPresence(string $date, string $from, string $to): array
    {
        $weekday = (int) (new \DateTimeImmutable($date))->format('w');
        $names = [];
        foreach ($this->db->select(
            'SELECT a.*, t.first_name FROM technician_availability a JOIN technicians t ON t.id = a.technician_id AND t.is_active = 1 WHERE a.weekday = :w',
            ['w' => $weekday],
        ) as $r) {
            if (WorkMode::serves(WorkMode::of($r), 'workshop') && WorkMode::validOn($r, $date)
                && substr((string) $r['start_time'], 0, 5) < $to && substr((string) $r['end_time'], 0, 5) > $from) {
                $names[] = (string) $r['first_name'];
            }
        }

        return array_values(array_unique($names));
    }

    /** Créneau atelier attendu par un client mais sans personne pour l'accueillir. */
    public function uncoveredExpected(int $days = 14): array
    {
        return array_values(array_filter(
            $this->presenceReport($days),
            static fn (array $r): bool => $r['expected'] > 0 && $r['who'] === [] && !$r['closed'],
        ));
    }

    // --- Outils -----------------------------------------------------------------

    public function atelierPoint(): GeoPoint
    {
        $a = $this->atelier();

        return new GeoPoint(
            isset($a['lat']) && $a['lat'] !== null ? (float) $a['lat'] : null,
            isset($a['lng']) && $a['lng'] !== null ? (float) $a['lng'] : null,
            isset($a['postal_code']) ? (string) $a['postal_code'] : null,
        );
    }

    /** @param array<string, mixed> $row ligne avec lat, lng, postal_code */
    public function pointOf(array $row): GeoPoint
    {
        return new GeoPoint(
            isset($row['lat']) && $row['lat'] !== null ? (float) $row['lat'] : null,
            isset($row['lng']) && $row['lng'] !== null ? (float) $row['lng'] : null,
            isset($row['postal_code']) && $row['postal_code'] !== null ? (string) $row['postal_code'] : null,
        );
    }

    private function travel(GeoPoint $a, GeoPoint $b): int
    {
        $key = implode('|', [$a->lat, $a->lng, $a->postal, $b->lat, $b->lng, $b->postal]);
        if (!isset($this->travelCache[$key])) {
            $same = $a->hasCoordinates() && $b->hasCoordinates() && abs((float) $a->lat - (float) $b->lat) < 1e-6 && abs((float) $a->lng - (float) $b->lng) < 1e-6;
            try {
                $s = $same ? 0 : $this->geo->travelSeconds($a, $b);
            } catch (\Throwable) {
                $s = null;
            }
            $this->travelCache[$key] = $s ?? self::FALLBACK_TRAVEL_S;
        }

        return $this->travelCache[$key];
    }

    private function km(GeoPoint $a, GeoPoint $b): float
    {
        return $a->hasCoordinates() && $b->hasCoordinates()
            ? Distance::haversineKm((float) $a->lat, (float) $a->lng, (float) $b->lat, (float) $b->lng) * 1.3
            : 0.0;
    }

    private function today(): string
    {
        return Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
    }

    /** « 09:42 » → « 09:30 » */
    public static function halfHour(string $time): string
    {
        [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)));

        return sprintf('%02d:%02d', $h, $m < 30 ? 0 : 30);
    }

    /** « 09:30 » → « entre 9h30 et 10h » */
    public static function halfHourLabel(string $slot): string
    {
        [$h, $m] = array_map('intval', explode(':', $slot));
        $end = $h * 60 + $m + 30;

        return 'entre ' . self::hm($h, $m) . ' et ' . self::hm(intdiv($end, 60), $end % 60);
    }

    public static function hm(int $h, int $m): string
    {
        return $h . 'h' . ($m > 0 ? sprintf('%02d', $m) : '');
    }

    /** « Mardi 12 mai, 9h – 12h30 » */
    public static function whenLabel(string $date, string $from, string $to): string
    {
        $f = array_map('intval', explode(':', substr($from, 0, 5)));
        $t = array_map('intval', explode(':', substr($to, 0, 5)));

        return self::dayLabel($date) . ', ' . self::hm($f[0], $f[1]) . ' – ' . self::hm($t[0], $t[1]);
    }

    /** « Mardi 12 mai » */
    public static function dayLabel(string $date, bool $short = false): string
    {
        $d = new \DateTimeImmutable($date);
        $days = $short ? ['dim.', 'lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.'] : ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
        $months = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        if ($short) {
            return $days[(int) $d->format('w')] . ' ' . $d->format('d/m');
        }

        return ucfirst($days[(int) $d->format('w')]) . ' ' . (int) $d->format('j') . ' ' . $months[(int) $d->format('n') - 1];
    }
}
