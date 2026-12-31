<?php

declare(strict_types=1);

namespace Keepnew\Customer;

use Keepnew\Core\Database;
use Keepnew\Launch\Welcome;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Vue « carnet de clients » : liste filtrable (à venir, fidèles, sans
 * prestation depuis un an), chiffres de la fiche, doublons et fusion.
 *
 * Les chiffres se lisent sur les prestations réellement faites :
 *   - « Prestations » = rendez-vous terminés ;
 *   - « Total dépensé » = commandes terminées (TVAC).
 */
final class CustomerDirectory
{
    /** Tables qui portent le client dans customer_id : une table oubliée ici se retrouve sans fiche après une fusion. */
    private const OWNED = [
        'bookings', 'booking_series', 'subscriptions', 'rug_orders', 'invoices', 'coupon_redemptions',
        'addresses', 'customer_notes', 'consents', 'carts', 'short_links', 'brevo_sync_queue',
    ];

    public const FILTERS = [
        'tous' => 'Tous',
        'a-venir' => 'RDV à venir',
        'fideles' => 'Fidèles (3 prestations et +)',
        'dormants' => 'Sans prestation depuis 1 an',
    ];

    public const SORTS = [
        'derniere' => 'Dernière prestation',
        'prochain' => 'Prochain RDV',
        'depense' => 'Total dépensé',
        'nom' => 'Nom',
        'recents' => 'Ajoutés récemment',
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Statistiques par client, en table dérivée (une ligne par client).
     */
    private function statsJoin(): string
    {
        return "LEFT JOIN (
                    SELECT b.customer_id,
                           COUNT(CASE WHEN j.status = 'completed' THEN 1 END) AS done_count,
                           MAX(CASE WHEN j.status = 'completed' THEN j.scheduled_start END) AS last_done,
                           MIN(CASE WHEN j.status IN ('scheduled','en_route','in_progress') AND j.scheduled_start >= :now THEN j.scheduled_start END) AS next_start
                      FROM jobs j JOIN bookings b ON b.id = j.booking_id
                     GROUP BY b.customer_id
                ) js ON js.customer_id = c.id
                LEFT JOIN (
                    SELECT customer_id, SUM(CASE WHEN status = 'completed' THEN total_cents ELSE 0 END) AS spent_cents
                      FROM bookings GROUP BY customer_id
                ) bs ON bs.customer_id = c.id";
    }

    /**
     * @return array{0:string, 1:array<string,mixed>}
     */
    private function where(string $q, string $filter): array
    {
        $where = ['c.anonymized_at IS NULL'];
        $params = ['now' => Clock::nowUtc()->format('Y-m-d H:i:s')];

        $q = trim($q);
        if ($q !== '') {
            $or = ["c.email LIKE :q", "c.first_name LIKE :q", "c.last_name LIKE :q", "c.company_name LIKE :q",
                "CONCAT_WS(' ', c.first_name, c.last_name) LIKE :q", "CONCAT_WS(' ', c.last_name, c.first_name) LIKE :q",
                "EXISTS (SELECT 1 FROM addresses a WHERE a.customer_id = c.id AND (a.city LIKE :q OR a.postal_code LIKE :q OR a.street LIKE :q))"];
            $params['q'] = '%' . $q . '%';
            // Téléphone : on compare les chiffres seuls, sans le 0 ni le +32 de tête.
            $digits = (string) preg_replace('/\D/', '', $q);
            if (strlen($digits) >= 4) {
                $digits = (string) preg_replace('/^(32|0)/', '', $digits);
                $or[] = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '.', ''), '/', ''), '-', ''), '+', '') LIKE :qd";
                $params['qd'] = '%' . $digits . '%';
            }
            $where[] = '(' . implode(' OR ', $or) . ')';
        }

        $yearAgo = Clock::nowUtc()->modify('-1 year')->format('Y-m-d H:i:s');
        switch ($filter) {
            case 'a-venir':
                $where[] = 'js.next_start IS NOT NULL';
                break;
            case 'fideles':
                $where[] = 'js.done_count >= 3';
                break;
            case 'dormants':
                $where[] = 'js.last_done IS NOT NULL AND js.last_done < :yearago AND js.next_start IS NULL';
                $params['yearago'] = $yearAgo;
                break;
        }

        return ['WHERE ' . implode(' AND ', $where), $params];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    public function page(string $q, string $filter, string $sort, int $page, int $perPage): array
    {
        [$where, $params] = $this->where($q, $filter);
        $join = $this->statsJoin();
        $total = (int) $this->db->scalar("SELECT COUNT(*) FROM customers c {$join} {$where}", $params);

        $order = match ($sort) {
            'prochain' => 'js.next_start IS NULL, js.next_start ASC, c.id DESC',
            'depense' => 'COALESCE(bs.spent_cents, 0) DESC, c.id DESC',
            'nom' => "COALESCE(NULLIF(c.last_name, ''), c.company_name) ASC, c.first_name ASC",
            'recents' => 'c.id DESC',
            default => 'GREATEST(COALESCE(js.next_start, \'1970-01-01\'), COALESCE(js.last_done, \'1970-01-01\')) DESC, c.id DESC',
        };
        $perPage = max(10, min(200, $perPage));
        $offset = max(0, ($page - 1) * $perPage);

        $rows = $this->db->select(
            "SELECT c.id, c.type, c.first_name, c.last_name, c.company_name, c.email, c.phone, c.created_at,
                    COALESCE(js.done_count, 0) AS done_count, js.last_done, js.next_start,
                    COALESCE(bs.spent_cents, 0) AS spent_cents
               FROM customers c {$join} {$where}
              ORDER BY {$order}
              LIMIT {$perPage} OFFSET {$offset}",
            $params,
        );

        // Commune et dernière prestation : seulement pour les lignes affichées.
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        if ($ids !== []) {
            $in = implode(',', $ids);
            $cities = [];
            foreach ($this->db->select("SELECT customer_id, city FROM addresses WHERE customer_id IN ({$in}) ORDER BY id") as $a) {
                $cities[(int) $a['customer_id']] = $a['city']; // la plus récente gagne
            }
            $last = [];
            foreach ($this->db->select(
                "SELECT b.customer_id, j.scheduled_start, j.id,
                        (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
                   FROM jobs j JOIN bookings b ON b.id = j.booking_id
                  WHERE b.customer_id IN ({$in}) AND j.status = 'completed'
                  ORDER BY j.scheduled_start",
            ) as $j) {
                $last[(int) $j['customer_id']] = $j['services'];
            }
            foreach ($rows as &$r) {
                $r['city'] = $cities[(int) $r['id']] ?? null;
                $r['last_services'] = $last[(int) $r['id']] ?? null;
            }
            unset($r);
        }

        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Nombre de clients par filtre (pour les onglets) et nouveaux du mois.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $out = [];
        $join = $this->statsJoin();
        foreach (array_keys(self::FILTERS) as $f) {
            [$where, $params] = $this->where('', $f);
            $out[$f] = (int) $this->db->scalar("SELECT COUNT(*) FROM customers c {$join} {$where}", $params);
        }
        $monthStart = (new \DateTimeImmutable('first day of this month 00:00', new \DateTimeZone('Europe/Brussels')))
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $out['new_month'] = (int) $this->db->scalar(
            'SELECT COUNT(*) FROM customers WHERE anonymized_at IS NULL AND created_at >= :m',
            ['m' => $monthStart],
        );

        return $out;
    }

    /**
     * Chiffres et historique de la fiche client.
     *
     * @return array{done:int, spent_cents:int, last_done:?string, next_start:?string, jobs:list<array<string,mixed>>, messages:list<array<string,mixed>>, origin:?string}
     */
    public function profile(int $customerId): array
    {
        $jobs = $this->db->select(
            "SELECT j.id, j.status, j.mode, j.scheduled_start, b.id AS booking_id, b.reference, b.status AS booking_status,
                    b.total_cents, b.created_at AS booking_created_at,
                    t.first_name AS tech_first, t.last_name AS tech_last,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services,
                    (SELECT COUNT(*) FROM jobs j2 WHERE j2.booking_id = b.id) AS jobs_in_booking
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               LEFT JOIN technicians t ON t.id = j.technician_id
              WHERE b.customer_id = :c AND b.status <> 'draft'
              ORDER BY j.scheduled_start IS NULL DESC, j.scheduled_start DESC, j.id DESC",
            ['c' => $customerId],
        );

        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $done = 0;
        $last = null;
        $next = null;
        foreach ($jobs as $j) {
            if ($j['status'] === 'completed') {
                $done++;
                if ($j['scheduled_start'] !== null && ($last === null || $j['scheduled_start'] > $last)) {
                    $last = $j['scheduled_start'];
                }
            }
            if (in_array($j['status'], ['scheduled', 'en_route', 'in_progress'], true) && $j['scheduled_start'] !== null && $j['scheduled_start'] >= $now
                && ($next === null || $j['scheduled_start'] < $next)) {
                $next = $j['scheduled_start'];
            }
        }

        // E-mail de bienvenue : rattaché au client, pas à un rendez-vous.
        $own = SchemaStatus::hasColumn($this->db, 'notifications_log', 'customer_id');
        $messages = $this->db->select(
            "SELECT l.event_key, l.channel, l.status, l.delivery_status, COALESCE(l.sent_at, l.created_at) AS at, e.label
               FROM notifications_log l
               LEFT JOIN bookings b ON b.id = l.booking_id
               LEFT JOIN notification_events e ON e.event_key = l.event_key
              WHERE (b.customer_id = :c" . ($own ? ' OR l.customer_id = :c2' : '') . ") AND l.status IN ('sent','failed')
              ORDER BY at DESC LIMIT 8",
            ['c' => $customerId] + ($own ? ['c2' => $customerId] : []),
        );

        $source = $this->db->scalar(
            "SELECT source FROM bookings WHERE customer_id = :c AND source IS NOT NULL ORDER BY id ASC LIMIT 1",
            ['c' => $customerId],
        );

        return [
            'done' => $done,
            'spent_cents' => (int) $this->db->scalar(
                "SELECT COALESCE(SUM(total_cents), 0) FROM bookings WHERE customer_id = :c AND status = 'completed'",
                ['c' => $customerId],
            ),
            'last_done' => $last,
            'next_start' => $next,
            'jobs' => $jobs,
            'messages' => $messages,
            'origin' => self::originLabel(is_string($source) ? $source : null),
        ];
    }

    /**
     * « Google », « Facebook », « une campagne e-mail »… depuis l'origine
     * enregistrée à la réservation (UTM ou site référent).
     */
    public static function originLabel(?string $source): ?string
    {
        if ($source === null || $source === '') {
            return null;
        }
        $data = json_decode($source, true);
        $raw = is_array($data)
            ? strtolower((string) ($data['utm_source'] ?? $data['referrer'] ?? $data['ref'] ?? ''))
            : strtolower($source);
        if ($raw === '') {
            return null;
        }
        foreach (['google' => 'Google', 'facebook' => 'Facebook', 'fb' => 'Facebook', 'instagram' => 'Instagram', 'ig' => 'Instagram',
            'brevo' => 'un e-mail', 'newsletter' => 'un e-mail', 'mail' => 'un e-mail', 'bing' => 'Bing', 'tiktok' => 'TikTok', 'linkedin' => 'LinkedIn'] as $needle => $label) {
            if (str_contains($raw, $needle)) {
                return $label;
            }
        }
        $host = parse_url(str_contains($raw, '://') ? $raw : 'https://' . $raw, PHP_URL_HOST);

        return is_string($host) && $host !== '' ? preg_replace('/^www\./', '', $host) : null;
    }

    // --- Doublons ---------------------------------------------------------------

    public static function phoneKey(?string $phone): ?string
    {
        $d = (string) preg_replace('/\D/', '', (string) $phone);
        if (strlen($d) < 8) {
            return null;
        }

        return substr($d, -9); // 0470 12 34 56 = +32 470 12 34 56
    }

    /** « Laisser séparées » est possible (migration 040 importée). */
    public function canKeepApart(): bool
    {
        return SchemaStatus::hasColumn($this->db, 'customer_distinct', 'customer_a_id');
    }

    /**
     * Fiches laissées séparées, deux par deux.
     *
     * @return array<string, true> « plus petit id-plus grand id »
     */
    private function apart(): array
    {
        $out = [];
        if ($this->canKeepApart()) {
            foreach ($this->db->select('SELECT customer_a_id AS a, customer_b_id AS b FROM customer_distinct') as $r) {
                $out[$r['a'] . '-' . $r['b']] = true;
            }
        }

        return $out;
    }

    private static function pair(int $x, int $y): string
    {
        return min($x, $y) . '-' . max($x, $y);
    }

    /**
     * Groupes de fiches qui partagent un e-mail ou un téléphone.
     *
     * Deux fiches laissées séparées ne se relient plus. Une nouvelle fiche avec
     * le même contact les ramène : « apart » dit alors, pour chacune, desquelles
     * elle avait été séparée.
     *
     * @param bool $kept true : les fiches laissées séparées, au lieu des doublons
     * @return list<array{reason:string, customers:list<array<string,mixed>>}>
     */
    public function duplicates(bool $kept = false): array
    {
        $rows = $this->db->select(
            "SELECT c.id, c.first_name, c.last_name, c.company_name, c.email, c.phone, c.created_at,
                    (SELECT COUNT(*) FROM bookings b WHERE b.customer_id = c.id AND b.status <> 'draft') AS bookings,
                    (SELECT COALESCE(SUM(total_cents), 0) FROM bookings b WHERE b.customer_id = c.id AND b.status = 'completed') AS spent_cents,
                    (SELECT MAX(b.created_at) FROM bookings b WHERE b.customer_id = c.id) AS last_booking
               FROM customers c
              WHERE c.anonymized_at IS NULL
                AND c.email NOT LIKE '%@demo.invalid' -- données de démonstration : numéros fictifs partagés
              ORDER BY c.id",
        );

        // Union-find : deux fiches liées par l'e-mail OU le téléphone vont ensemble.
        $parent = [];
        $find = static function (int $x) use (&$parent, &$find): int {
            return $parent[$x] === $x ? $x : ($parent[$x] = $find($parent[$x]));
        };
        $apart = $this->apart();
        $byKey = [];
        $why = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $parent[$id] = $id;
            $email = mb_strtolower(trim((string) $r['email']));
            if ($email !== '') {
                $byKey['e:' . $email][] = $id;
            }
            $pk = self::phoneKey($r['phone']);
            if ($pk !== null) {
                $byKey['p:' . $pk][] = $id;
            }
        }
        foreach ($byKey as $key => $ids) {
            $what = str_starts_with($key, 'e:') ? 'e-mail' : 'téléphone';
            foreach ($ids as $i => $id) {
                foreach (array_slice($ids, $i + 1) as $other) {
                    if (isset($apart[self::pair($id, $other)]) !== $kept) {
                        continue;
                    }
                    $why[$id][$what] = $why[$other][$what] = true;
                    $parent[$find($other)] = $find($id);
                }
            }
        }

        $groups = [];
        $byId = array_column($rows, null, 'id');
        foreach ($why as $id => $_) {
            $groups[$find($id)][] = $byId[$id];
        }
        $out = [];
        foreach ($groups as $members) {
            $reasons = [];
            foreach ($members as $m) {
                $reasons += $why[(int) $m['id']];
            }
            // La fiche la plus fournie d'abord : c'est elle qu'on propose de garder.
            usort($members, static fn (array $a, array $b): int => [(int) $b['bookings'], (int) $b['spent_cents'], -(int) $a['id']] <=> [(int) $a['bookings'], (int) $a['spent_cents'], -(int) $b['id']]);
            foreach ($members as $n => $m) {
                $members[$n]['apart'] = array_values(array_filter(
                    array_map('intval', array_column($members, 'id')),
                    static fn (int $id): bool => isset($apart[self::pair($id, (int) $m['id'])]),
                ));
            }
            $out[] = ['reason' => 'même ' . implode(' et même ', array_keys($reasons)), 'customers' => $members];
        }

        return $out;
    }

    public function duplicateCount(): int
    {
        return count($this->duplicates());
    }

    /**
     * Laisse ces fiches séparées : elles ne sont plus signalées entre elles.
     * Rien d'autre ne change sur les fiches.
     *
     * @param list<int> $ids
     * @return int fiches concernées (0 : il n'y en avait pas deux)
     */
    public function keepApart(array $ids, ?int $userId): int
    {
        $in = implode(',', array_map('intval', $ids));
        $n = $in === '' ? 0 : (int) $this->db->scalar("SELECT COUNT(*) FROM customers WHERE anonymized_at IS NULL AND id IN ({$in})");
        if ($n < 2) {
            return 0;
        }
        $this->db->run(
            "INSERT IGNORE INTO customer_distinct (customer_a_id, customer_b_id, created_by)
             SELECT a.id, b.id, :u FROM customers a JOIN customers b ON b.id > a.id
              WHERE a.id IN ({$in}) AND b.id IN ({$in}) AND a.anonymized_at IS NULL AND b.anonymized_at IS NULL",
            ['u' => $userId],
        );

        return $n;
    }

    private static function separate(Database $db, int $x, int $y, ?int $userId): void
    {
        $db->run(
            'INSERT IGNORE INTO customer_distinct (customer_a_id, customer_b_id, created_by) VALUES (:a, :b, :u)',
            ['a' => min($x, $y), 'b' => max($x, $y), 'u' => $userId],
        );
    }

    /**
     * Signale à nouveau ces fiches comme doublons.
     *
     * @param list<int> $ids
     */
    public function flagAgain(array $ids): void
    {
        $in = implode(',', array_map('intval', $ids));
        if ($in !== '') {
            $this->db->run("DELETE FROM customer_distinct WHERE customer_a_id IN ({$in}) AND customer_b_id IN ({$in})");
        }
    }

    /**
     * Fusionne $others dans $keepId : tout ce qui pointait vers les doublons
     * passe sur la fiche gardée (self::OWNED), ses champs vides sont complétés,
     * puis les doublons sont supprimés. Une note retrace la fusion.
     *
     * @param list<int> $others
     */
    public function merge(int $keepId, array $others, ?int $userId): int
    {
        $others = array_values(array_unique(array_filter($others, static fn (int $id): bool => $id > 0 && $id !== $keepId)));
        if ($others === []) {
            return 0;
        }

        return $this->db->transaction(function (Database $db) use ($keepId, $others, $userId): int {
            $keep = $db->selectOne('SELECT * FROM customers WHERE id = :id AND anonymized_at IS NULL FOR UPDATE', ['id' => $keepId]);
            if ($keep === null) {
                throw new \RuntimeException('Fiche à garder introuvable.');
            }
            $merged = 0;
            foreach ($others as $otherId) {
                $other = $db->selectOne('SELECT * FROM customers WHERE id = :id AND anonymized_at IS NULL FOR UPDATE', ['id' => $otherId]);
                if ($other === null) {
                    continue;
                }
                foreach (self::OWNED as $table) {
                    $db->run("UPDATE {$table} SET customer_id = :k WHERE customer_id = :o", ['k' => $keepId, 'o' => $otherId]);
                }
                // « Devis accepté le … » se lit dans updated_at : changer de fiche n'y touche pas.
                $db->run('UPDATE requests SET customer_id = :k, updated_at = updated_at WHERE customer_id = :o', ['k' => $keepId, 'o' => $otherId]);
                $db->run('INSERT IGNORE INTO brevo_rebook_signals (customer_id, category_id, last_service_on, signaled_at)
                          SELECT :k, category_id, last_service_on, signaled_at FROM brevo_rebook_signals WHERE customer_id = :o',
                    ['k' => $keepId, 'o' => $otherId]);
                $db->run('DELETE FROM brevo_rebook_signals WHERE customer_id = :o', ['o' => $otherId]);
                // Même relance déjà notée sur les deux fiches : une seule suffit.
                $db->run('UPDATE IGNORE customer_followups SET customer_id = :k WHERE customer_id = :o', ['k' => $keepId, 'o' => $otherId]);
                $db->run('DELETE FROM customer_followups WHERE customer_id = :o', ['o' => $otherId]);
                // E-mail de bienvenue : reçu par l'une des deux fiches, il compte pour la fiche gardée.
                if (Welcome::enabled($db)) {
                    $db->run('UPDATE notifications_log SET customer_id = :k WHERE customer_id = :o', ['k' => $keepId, 'o' => $otherId]);
                    $db->run("DELETE FROM launch_recipients WHERE customer_id = :k AND status IN ('skipped', 'failed')", ['k' => $keepId]);
                    $db->run('UPDATE IGNORE launch_recipients SET customer_id = :k WHERE customer_id = :o', ['k' => $keepId, 'o' => $otherId]);
                    $db->run('DELETE FROM launch_recipients WHERE customer_id = :o', ['o' => $otherId]);
                    $db->run('UPDATE customers SET past_client = 1 WHERE id = :k AND :p = 1', ['k' => $keepId, 'p' => (int) $other['past_client']]);
                }

                // « Laisser séparées » suit : la fiche gardée reste séparée des mêmes.
                if ($this->canKeepApart()) {
                    foreach ($db->select('SELECT customer_a_id AS a, customer_b_id AS b, created_by FROM customer_distinct WHERE customer_a_id = :a OR customer_b_id = :b', ['a' => $otherId, 'b' => $otherId]) as $r) {
                        $third = (int) ((int) $r['a'] === $otherId ? $r['b'] : $r['a']);
                        if ($third !== $keepId) {
                            self::separate($db, $keepId, $third, $r['created_by'] !== null ? (int) $r['created_by'] : null);
                        }
                    }
                }

                // Complète les champs vides de la fiche gardée.
                $fill = [];
                foreach (['first_name', 'last_name', 'company_name', 'vat_number', 'billing_email', 'billing_address_id', 'phone', 'segment'] as $f) {
                    if (trim((string) ($keep[$f] ?? '')) === '' && trim((string) ($other[$f] ?? '')) !== '') {
                        $fill[$f] = $other[$f];
                        $keep[$f] = $other[$f];
                    }
                }
                if ($other['unsubscribed_at'] !== null && $keep['unsubscribed_at'] === null) {
                    $fill['unsubscribed_at'] = $other['unsubscribed_at']; // un désabonnement n'est jamais perdu
                    $keep['unsubscribed_at'] = $other['unsubscribed_at'];
                }
                if ($other['type'] === 'b2b' && $keep['type'] !== 'b2b') {
                    $fill['type'] = 'b2b';
                    $keep['type'] = 'b2b';
                }
                if ($fill !== []) {
                    $set = implode(', ', array_map(static fn (string $k): string => "{$k} = :{$k}", array_keys($fill)));
                    $db->run("UPDATE customers SET {$set} WHERE id = :id", $fill + ['id' => $keepId]);
                }

                $label = trim(($other['first_name'] ?? '') . ' ' . ($other['last_name'] ?? '')) ?: (string) $other['company_name'];
                $db->insert('customer_notes', [
                    'customer_id' => $keepId,
                    'author_id' => $userId,
                    'body' => sprintf('Fiche fusionnée : %s (%s%s), ancienne fiche n° %d.', $label, $other['email'], $other['phone'] ? ', ' . $other['phone'] : '', $otherId),
                ]);
                $db->insert('audit_log', [
                    'user_id' => $userId, 'action' => 'customer.merge', 'entity_type' => 'customer', 'entity_id' => $keepId,
                    'old_values' => json_encode(['merged_customer' => $other], JSON_UNESCAPED_UNICODE),
                ]);
                $db->run('DELETE FROM customers WHERE id = :id', ['id' => $otherId]);
                $merged++;
            }

            return $merged;
        });
    }
}
