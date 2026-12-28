<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Vue « Prestations » : toutes les interventions, par onglet (à venir, à
 * clôturer, à planifier, terminées, annulées) et par recherche libre sur le
 * client, l'adresse, le téléphone, la prestation ou la référence.
 */
final class JobSearch
{
    /** Onglets, dans l'ordre d'affichage. */
    public const TABS = [
        'a-venir' => 'À venir',
        'a-planifier' => 'À planifier',
        'attente' => 'En attente du client',
        'a-cloturer' => 'À clôturer',
        'terminees' => 'Terminées',
        'annulees' => 'Annulées',
        'toutes' => 'Toutes',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * @param array{technician_id?:int, mode?:string} $filters
     * @return array{rows:list<array<string,mixed>>, total:int, counts:array<string,int>, days:array<string,array{count:int,total_cents:int}>}
     */
    public function search(string $tab, string $q, int $page, int $perPage, array $filters = []): array
    {
        $tab = isset(self::TABS[$tab]) ? $tab : 'a-venir';
        [$searchSql, $params] = $this->searchClause($q);
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $params['now'] = $now;
        $techId = (int) ($filters['technician_id'] ?? 0);
        if ($techId > 0) {
            $searchSql .= ' AND j.technician_id = :tech';
            $params['tech'] = $techId;
        }
        $mode = (string) ($filters['mode'] ?? '');
        if (in_array($mode, ['onsite', 'workshop'], true)) {
            $searchSql .= ' AND j.mode = :mode';
            $params['mode'] = $mode;
        }

        $from = 'FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             JOIN customers c ON c.id = b.customer_id
             LEFT JOIN addresses a ON a.id = j.address_id
             LEFT JOIN locations l ON l.id = j.location_id
             LEFT JOIN technicians t ON t.id = j.technician_id
             WHERE ' . $searchSql;

        // Compteurs de chaque onglet pour la même recherche : on voit tout de
        // suite qu'un client a « 2 terminées, 1 à venir ».
        $countSql = [];
        foreach (array_keys(self::TABS) as $key) {
            $countSql[] = 'COALESCE(SUM(CASE WHEN ' . $this->tabCondition($key) . " THEN 1 ELSE 0 END), 0) AS `{$key}`";
        }
        $counts = array_map('intval', $this->db->selectOne('SELECT ' . implode(', ', $countSql) . ' ' . $from, $params) ?? []);

        $perPage = max(10, min(200, $perPage));
        $offset = max(0, ($page - 1) * $perPage);

        $rows = $this->db->select(
            "SELECT j.id, j.status, j.mode, j.scheduled_start, j.scheduled_end, j.arrival_to, j.created_at,
                    j.active_duration_min, j.technician_id,
                    " . (\Keepnew\Support\SchemaStatus::hasColumn($this->db, 'bookings', 'series_id') ? 'b.series_id' : 'NULL AS series_id') . ",
                    b.id AS booking_id, b.reference, b.status AS booking_status, b.total_cents, b.link_sent_at,
                    c.id AS customer_id, c.type AS customer_type, c.first_name, c.last_name, c.company_name, c.email, c.phone,
                    a.street, a.number, a.box, a.postal_code, a.city,
                    l.name AS location_name,
                    t.first_name AS tech_first_name, t.last_name AS tech_last_name,
                    (SELECT GROUP_CONCAT(
                                COALESCE(bi.label_snapshot, CONCAT(s.name, IF(v.label IS NULL, '', CONCAT(' — ', v.label))))
                                ORDER BY bi.id SEPARATOR ' · ')
                       FROM booking_items bi
                       LEFT JOIN services s ON s.id = bi.service_id
                       LEFT JOIN service_variants v ON v.id = bi.variant_id
                      WHERE bi.job_id = j.id OR (bi.job_id IS NULL AND bi.booking_id = b.id AND bi.mode = j.mode)
                    ) AS services_label,
                    EXISTS (SELECT 1 FROM booking_items bi2 JOIN services s2 ON s2.id = bi2.service_id
                             WHERE bi2.booking_id = b.id AND s2.booking_mode = 'request') AS is_quote
             {$from} AND " . $this->tabCondition($tab) . '
             ORDER BY ' . $this->tabOrder($tab) . "
             LIMIT {$perPage} OFFSET {$offset}",
            $params,
        );

        return [
            'rows' => $rows,
            'total' => $counts[$tab] ?? 0,
            'counts' => $counts,
            'days' => $this->daySummaries($rows, $from, $params, $tab),
        ];
    }

    /**
     * Nombre de prestations et montant de chaque jour présent sur la page,
     * calculés sur tout le jour (pas seulement la partie affichée) : l'en-tête
     * « Demain · 17 prestations · 2 260 € » reste juste avec la pagination.
     *
     * @param list<array<string,mixed>> $rows
     * @param array<string,mixed> $params
     * @return array<string,array{count:int,total_cents:int}>
     */
    private function daySummaries(array $rows, string $from, array $params, string $tab): array
    {
        $days = [];
        foreach ($rows as $r) {
            if ($r['scheduled_start'] !== null) {
                $days[Clock::toDisplay(new \DateTimeImmutable($r['scheduled_start'] . ' UTC'))->format('Y-m-d')] = true;
            }
        }
        $out = [];
        $tz = new \DateTimeZone('Europe/Brussels');
        foreach (array_keys($days) as $d) {
            $start = (new \DateTimeImmutable($d . ' 00:00', $tz))->setTimezone(new \DateTimeZone('UTC'));
            $end = (new \DateTimeImmutable($d . ' 00:00', $tz))->modify('+1 day')->setTimezone(new \DateTimeZone('UTC'));
            $row = $this->db->selectOne(
                'SELECT COUNT(*) AS n, COALESCE(SUM(b.total_cents), 0) AS t ' . $from . ' AND ' . $this->tabCondition($tab)
                . ' AND j.scheduled_start >= :dayStart AND j.scheduled_start < :dayEnd',
                $params + ['dayStart' => $start->format('Y-m-d H:i:s'), 'dayEnd' => $end->format('Y-m-d H:i:s')],
            );
            $out[$d] = ['count' => (int) ($row['n'] ?? 0), 'total_cents' => (int) ($row['t'] ?? 0)];
        }

        return $out;
    }

    private function tabCondition(string $tab): string
    {
        return match ($tab) {
            // À venir : planifiées dans le futur, ou déjà en route / en cours.
            'a-venir' => "(j.status IN ('en_route','in_progress') OR (j.status = 'scheduled' AND j.scheduled_start >= :now))",
            // Planifiées dont l'heure est passée sans avoir été clôturées :
            // la liste de ce qu'il reste à marquer terminé (ou absent).
            'a-cloturer' => "(j.status = 'scheduled' AND j.scheduled_start < :now)",
            // À planifier : personne n'a encore proposé de date au client.
            'a-planifier' => "(j.status = 'unscheduled' AND b.status NOT IN ('cancelled','draft') AND b.link_sent_at IS NULL)",
            // Lien envoyé : c'est au client de choisir sa date.
            'attente' => "(j.status = 'unscheduled' AND b.status NOT IN ('cancelled','draft') AND b.link_sent_at IS NOT NULL)",
            'terminees' => "j.status = 'completed'",
            'annulees' => "j.status IN ('cancelled','no_show')",
            default => '1 = 1',
        };
    }

    private function tabOrder(string $tab): string
    {
        return match ($tab) {
            'a-venir' => 'j.scheduled_start IS NULL, j.scheduled_start ASC, j.id ASC',
            // La demande la plus ancienne attend depuis le plus longtemps.
            'a-planifier', 'attente' => 'j.created_at ASC, j.id ASC',
            default => 'COALESCE(j.scheduled_start, j.created_at) DESC, j.id DESC',
        };
    }

    /**
     * Chaque mot doit se retrouver quelque part (« dubois liège » trouve
     * M. Dubois à Liège). Les chiffres d'un mot sont aussi cherchés dans le
     * téléphone, sans tenir compte des espaces, points, barres ni de
     * l'indicatif : « 0470 12 34 56 » trouve « +32 470/12.34.56 ».
     *
     * @return array{0:string, 1:array<string,string>}
     */
    private function searchClause(string $q): array
    {
        $words = preg_split('/\s+/u', trim($q), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // Un numéro tapé avec des espaces (« 0470 12 34 56 ») est d'abord
        // cherché comme un seul numéro.
        $allDigits = preg_replace('/\D+/', '', $q) ?? '';
        if ($words !== [] && strlen($allDigits) >= 6 && preg_match('/^[\d\s.\/+()-]+$/', trim($q)) === 1) {
            $words = [trim($q)];
        }

        $phoneSql = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE(c.phone, ''), ' ', ''), '.', ''), '/', ''), '-', ''), '+', ''), '(', ''), ')', '')";
        $clauses = ['1 = 1'];
        $params = [];
        foreach (array_slice($words, 0, 6) as $i => $word) {
            $k = 'w' . $i;
            $params[$k] = '%' . addcslashes($word, '%_\\') . '%';
            $or = [
                "c.first_name LIKE :{$k}", "c.last_name LIKE :{$k}", "c.company_name LIKE :{$k}",
                "CONCAT_WS(' ', c.first_name, c.last_name) LIKE :{$k}",
                "c.email LIKE :{$k}", "c.phone LIKE :{$k}",
                "a.street LIKE :{$k}", "a.postal_code LIKE :{$k}", "a.city LIKE :{$k}",
                "CONCAT_WS(' ', a.street, a.number) LIKE :{$k}",
                "b.reference LIKE :{$k}", "l.name LIKE :{$k}",
                // La prestation elle-même : « terrasse », « SUV », « 4 à 5 places ».
                "EXISTS (SELECT 1 FROM booking_items si
                          LEFT JOIN services ss ON ss.id = si.service_id
                          LEFT JOIN service_variants sv ON sv.id = si.variant_id
                         WHERE si.booking_id = b.id
                           AND (si.label_snapshot LIKE :{$k} OR ss.name LIKE :{$k} OR sv.label LIKE :{$k}))",
            ];
            $digits = self::phoneDigits($word);
            if (strlen($digits) >= 4) {
                $params[$k . 'd'] = '%' . $digits . '%';
                $or[] = "{$phoneSql} LIKE :{$k}d";
            }
            $clauses[] = '(' . implode(' OR ', $or) . ')';
        }

        return [implode(' AND ', $clauses), $params];
    }

    /** « 0470 12.34.56 », « +32 470… », « 0032 470… » → « 470123456 ». */
    public static function phoneDigits(string $s): string
    {
        $d = preg_replace('/\D+/', '', $s) ?? '';
        if (str_starts_with($d, '00')) {
            $d = substr($d, 2);
        }
        if (str_starts_with($d, '32') && strlen($d) >= 10) {
            $d = substr($d, 2);
        }

        return ltrim($d, '0');
    }
}
