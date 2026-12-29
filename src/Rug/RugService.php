<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Core\Database;
use Keepnew\Coupon\CouponService;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Request\RequestService;
use Keepnew\Support\Clock;
use Keepnew\Support\ImageUpload;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Commandes de tapis, de la demande au retour payé.
 *
 * Étapes d'un tapis : à collecter → à l'atelier (collecté, mesuré, numéroté)
 * → chez le partenaire (lot du lundi) → contrôle → prêt à rendre → rendu.
 * Le prix suit les mesures réelles : l'ancien prix reste dans l'historique et
 * le client reçoit le nouveau par e-mail. Au retour payé, une commande
 * terminée et son brouillon de facture sont créés (Finances, Accountable).
 */
final class RugService
{
    public const STATUSES = [
        'to_collect' => 'À collecter',
        'taken' => 'Emporté',
        'atelier' => 'À l\'atelier',
        'partner' => 'Chez le partenaire',
        'control' => 'Contrôle',
        'ready' => 'Prêt à rendre',
        'returned' => 'Rendu',
        'cancelled' => 'Annulé',
    ];

    public const METHODS = ['cash' => 'Cash', 'qr' => 'QR code', 'transfer' => 'Virement', 'invoice' => 'Sur facture'];

    /** @var (callable(string, int): void)|null */
    private $notify = null;

    public function __construct(
        private readonly Database $db,
        private readonly RugSettings $settings,
        private readonly RugTourService $tours,
        private readonly RequestService $requests,
        private readonly ?ImageUpload $uploads = null,
        private readonly ?NominatimGeocoder $geocoder = null,
    ) {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'rug_orders', 'id');
    }

    private ?\Keepnew\Push\OfficeNews $news = null;

    /** Prévient le bureau des commandes passées en ligne. */
    public function setNews(\Keepnew\Push\OfficeNews $news): void
    {
        $this->news = $news;
    }

    /** Branche l'envoi des messages (NotificationService::triggerEntity('rug', …)). */
    public function onNotify(callable $notify): void
    {
        $this->notify = $notify;
    }

    private function notify(string $eventKey, int $orderId): void
    {
        if ($this->notify !== null) {
            ($this->notify)($eventKey, $orderId);
        }
    }

    public function pricing(): RugPricing
    {
        return $this->settings->pricing();
    }

    // --- Lecture ----------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function find(int $orderId): ?array
    {
        return $this->db->selectOne(
            'SELECT o.*, c.first_name, c.last_name, c.company_name, c.email, c.phone, c.type AS customer_type,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng
               FROM rug_orders o
               JOIN customers c ON c.id = o.customer_id
               LEFT JOIN addresses a ON a.id = o.address_id
              WHERE o.id = :id',
            ['id' => $orderId],
        );
    }

    public function findByToken(string $token): ?array
    {
        if (preg_match('/^[a-f0-9]{48}$/', $token) !== 1) {
            return null;
        }
        $id = $this->db->scalar('SELECT id FROM rug_orders WHERE manage_token = :t', ['t' => $token]);

        return $id !== null ? $this->find((int) $id) : null;
    }

    /** @return list<array<string, mixed>> */
    public function rugs(int $orderId, bool $withCancelled = false): array
    {
        return $this->db->select(
            'SELECT * FROM rugs WHERE order_id = :o' . ($withCancelled ? '' : " AND status <> 'cancelled'") . ' ORDER BY position, id',
            ['o' => $orderId],
        );
    }

    /** @return array<string, mixed>|null */
    public function rug(int $rugId): ?array
    {
        return $this->db->selectOne('SELECT * FROM rugs WHERE id = :id', ['id' => $rugId]);
    }

    /** @return list<array<string, mixed>> */
    public function photos(int $rugId): array
    {
        return $this->db->select('SELECT * FROM rug_photos WHERE rug_id = :r ORDER BY id', ['r' => $rugId]);
    }

    public function photo(int $photoId): ?array
    {
        return $this->db->selectOne('SELECT * FROM rug_photos WHERE id = :id', ['id' => $photoId]);
    }

    /** @return list<array<string, mixed>> */
    public function events(int $orderId, ?int $rugId = null): array
    {
        return $this->db->select(
            "SELECT e.*, u.first_name AS user_name, t.first_name AS tech_name, r.number AS rug_number
               FROM rug_events e
               LEFT JOIN users u ON u.id = e.user_id
               LEFT JOIN technicians t ON t.id = e.technician_id
               LEFT JOIN rugs r ON r.id = e.rug_id
              WHERE e.order_id = :o" . ($rugId !== null ? ' AND (e.rug_id = :r OR e.rug_id IS NULL)' : '') . '
              ORDER BY e.id DESC',
            $rugId !== null ? ['o' => $orderId, 'r' => $rugId] : ['o' => $orderId],
        );
    }

    /** Arrêt prévu (retrait ou retour) d'une commande. */
    public function stop(int $orderId, string $kind): ?array
    {
        return $this->db->selectOne(
            "SELECT s.*, t.tour_date, t.window_from, t.window_to, t.status AS tour_status, t.technician_id
               FROM rug_tour_stops s JOIN rug_tours t ON t.id = s.tour_id
              WHERE s.order_id = :o AND s.kind = :k AND s.status <> 'cancelled'
              ORDER BY s.id DESC LIMIT 1",
            ['o' => $orderId, 'k' => $kind],
        );
    }

    /**
     * Tapis à rapporter dont le retour n'a pas de date : tous prêts, aucun
     * passage prévu. Un client absent attend d'abord la décision du bureau
     * (frais) ; les dépôts à l'atelier viennent se faire rendre à l'atelier.
     *
     * @return list<array<string, mixed>>
     */
    public static function readyWithoutDate(Database $db, ?int $orderId = null): array
    {
        return $db->select(
            "SELECT o.id, o.ready_notified_at, o.total_cents + o.fee_cents AS due_cents,
                    c.first_name, c.last_name, c.company_name, c.phone,
                    a.street, a.number, a.postal_code, a.city, a.lat, a.lng, a.access_notes,
                    (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id AND r.status = 'ready') AS rugs
               FROM rug_orders o
               JOIN customers c ON c.id = o.customer_id
               LEFT JOIN addresses a ON a.id = o.address_id
              WHERE o.status = 'open' AND o.mode = 'home' AND COALESCE(o.absent_status, '') <> 'pending'
                AND EXISTS (SELECT 1 FROM rugs r WHERE r.order_id = o.id AND r.status = 'ready')
                AND NOT EXISTS (SELECT 1 FROM rugs r WHERE r.order_id = o.id AND r.status NOT IN ('ready', 'returned', 'cancelled'))
                AND NOT EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.order_id = o.id AND s.kind = 'return' AND s.status = 'planned')"
                . ($orderId !== null ? ' AND o.id = :o' : '') . ' ORDER BY o.ready_notified_at IS NULL, o.ready_notified_at, o.id',
            $orderId !== null ? ['o' => $orderId] : [],
        );
    }

    /**
     * Arrêt encore prévu, dans une tournée d'un jour à venir.
     *
     * @param array<string, mixed> $stop
     */
    public static function isEarly(array $stop, ?string $today = null): bool
    {
        return $stop['status'] === 'planned'
            && (string) $stop['tour_date'] > ($today ?? Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'));
    }

    /**
     * Arrêt fait avant le jour de sa tournée, dont il est sorti.
     *
     * @param array<string, mixed> $stop
     */
    public static function wasEarly(array $stop): bool
    {
        return $stop['status'] === 'cancelled' && $stop['done_at'] !== null;
    }

    /**
     * Pris ou rendu avant le jour de la tournée : le client en sort (plus de
     * SMS de passage, sa place se libère). done_at garde la trace. Dans une
     * tournée validée, les heures déjà envoyées aux autres ne bougent pas.
     *
     * @param array<string, mixed> $stop
     */
    private function leaveTourEarly(array $stop, string $now, ?int $userId, ?int $techId): void
    {
        $this->db->run("UPDATE rug_tour_stops SET status = 'cancelled', done_at = :n WHERE id = :id", ['n' => $now, 'id' => (int) $stop['id']]);
        if ($stop['tour_status'] !== 'validated') {
            $this->tours->optimize((int) $stop['tour_id'], false);
        }
        $return = $stop['kind'] === 'return';
        $this->addEvent(
            (int) $stop['order_id'],
            null,
            $return ? 'return_early' : 'pickup_early',
            ($return ? 'Rendu' : 'Pris') . ' en avance : la tournée était prévue le ' . lcfirst(RugTourService::dayLabel((string) $stop['tour_date'])),
            $userId,
            $techId,
        );
    }

    public function addEvent(int $orderId, ?int $rugId, string $kind, string $note, ?int $userId = null, ?int $techId = null): void
    {
        $this->db->insert('rug_events', [
            'order_id' => $orderId, 'rug_id' => $rugId, 'kind' => $kind,
            'note' => mb_substr($note, 0, 500), 'user_id' => $userId, 'technician_id' => $techId,
        ]);
    }

    /**
     * Le kanban du suivi : commandes à collecter, puis tapis par étape.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function board(string $q = ''): array
    {
        $cols = ['to_collect' => [], 'taken' => [], 'atelier' => [], 'partner' => [], 'control' => [], 'ready' => [], 'returned' => []];
        $where = '';
        $params = [];
        if ($q !== '') {
            $where = ' AND (r.number LIKE :q OR c.last_name LIKE :q OR c.first_name LIKE :q OR c.company_name LIKE :q OR c.phone LIKE :q OR a.city LIKE :q)';
            $params['q'] = '%' . $q . '%';
        }
        $visitCols = '';
        $visitJoin = '';
        if ($this->hasCouponColumns()) {
            $visitCols = ", o.visit_booking_id, o.not_taken_reason, o.not_taken_at, vb.status AS visit_status,
                    (SELECT MIN(vj.scheduled_start) FROM jobs vj WHERE vj.booking_id = o.visit_booking_id AND vj.status <> 'cancelled') AS visit_start,
                    (SELECT TRIM(CONCAT(vt.first_name, ' ', vt.last_name)) FROM jobs vj2 JOIN technicians vt ON vt.id = vj2.technician_id
                      WHERE vj2.booking_id = o.visit_booking_id AND vj2.status <> 'cancelled' ORDER BY vj2.id LIMIT 1) AS visit_tech,
                    (SELECT TRIM(CONCAT(tt.first_name, ' ', tt.last_name)) FROM technicians tt WHERE tt.id = r.taken_by) AS taken_by_name";
            $visitJoin = "\n               LEFT JOIN bookings vb ON vb.id = o.visit_booking_id";
        }
        $rows = $this->db->select(
            "SELECT r.*, o.mode, o.customer_id, o.dropoff_on, o.dropoff_from, o.return_on, o.return_from, o.ready_notified_at,
                    o.return_reminded_at, o.absent_status, o.total_cents AS order_total,
                    c.first_name, c.last_name, c.company_name, a.city, l.expected_return{$visitCols}
               FROM rugs r
               JOIN rug_orders o ON o.id = r.order_id
               JOIN customers c ON c.id = o.customer_id
               LEFT JOIN addresses a ON a.id = o.address_id
               LEFT JOIN rug_lots l ON l.id = r.lot_id{$visitJoin}
              WHERE r.status <> 'cancelled' AND o.status <> 'cancelled'
                AND (r.status <> 'returned' OR r.returned_at >= :since){$where}
              ORDER BY COALESCE(o.dropoff_on, DATE(o.created_at)), o.id, r.position",
            $params + ['since' => Clock::nowUtc()->modify('-14 days')->format('Y-m-d H:i:s')],
        );
        $seenOrder = [];
        foreach ($rows as $r) {
            if ($r['status'] === 'to_collect') {
                // Une carte par commande à collecter.
                $oid = (int) $r['order_id'];
                if (isset($seenOrder[$oid])) {
                    $cols['to_collect'][$seenOrder[$oid]]['count']++;
                    continue;
                }
                $seenOrder[$oid] = count($cols['to_collect']);
                $cols['to_collect'][] = $r + ['count' => 1];
                continue;
            }
            $cols[$r['status']][] = $r;
        }

        return $cols;
    }

    /**
     * Alertes du suivi (et de l'Accueil).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    public function alerts(): array
    {
        $days = max(1, $this->settings->int('rug.return_reminder_days', 3));
        $limit = Clock::nowUtc()->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        $customer = "TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, ''))) AS customer, c.company_name, c.phone";
        $notVisit = $this->hasCouponColumns() ? ' AND o.visit_booking_id IS NULL' : '';

        return [
            'tours' => $this->db->select(
                "SELECT t.*, (SELECT COUNT(*) FROM rug_tour_stops s WHERE s.tour_id = t.id AND s.status = 'planned') AS stops
                   FROM rug_tours t WHERE t.status = 'closed'
                    AND EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.tour_id = t.id AND s.status = 'planned')
                  ORDER BY t.tour_date",
            ),
            'absent' => $this->db->select(
                "SELECT o.id, o.absent_at, {$customer} FROM rug_orders o JOIN customers c ON c.id = o.customer_id
                  WHERE o.absent_status = 'pending' ORDER BY o.absent_at",
            ),
            'anomalies' => $this->db->select(
                "SELECT r.id, r.number, r.anomaly, r.order_id, {$customer} FROM rugs r
                   JOIN rug_orders o ON o.id = r.order_id JOIN customers c ON c.id = o.customer_id
                  WHERE r.anomaly IS NOT NULL AND r.anomaly <> '' AND r.status IN ('control', 'ready')",
            ),
            'to_call' => $this->db->select(
                "SELECT o.id, o.mode, o.ready_notified_at, o.return_reminded_at, {$customer},
                        IF(o.ready_notified_at IS NOT NULL, 'return', 'pickup') AS reason
                   FROM rug_orders o JOIN customers c ON c.id = o.customer_id
                  WHERE o.status = 'open' AND (
                        (o.ready_notified_at IS NOT NULL AND o.return_on IS NULL AND o.return_reminded_at IS NOT NULL AND o.return_reminded_at <= :lim)
                     OR (o.mode = 'home' AND o.dropoff_on IS NULL{$notVisit}
                         AND EXISTS (SELECT 1 FROM rugs r WHERE r.order_id = o.id AND r.status = 'to_collect'))
                  ) ORDER BY o.id",
                ['lim' => $limit],
            ),
            'presence' => $this->tours->uncoveredExpected(14),
        ] + $this->visitAlerts($customer);
    }

    /**
     * Tapis emportés pendant un rendez-vous et pas encore déposés après X h ;
     * tapis pas emportés (signalé, ou rendez-vous terminé sans rien noter).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function visitAlerts(string $customer): array
    {
        if (!$this->hasCouponColumns()) {
            return ['taken_late' => [], 'not_taken' => []];
        }
        $hours = max(1, $this->settings->int('rug.taken_alert_hours', 24));

        return [
            'taken_late' => $this->db->select(
                "SELECT r.taken_by, MIN(r.taken_at) AS taken_at, COUNT(*) AS count, GROUP_CONCAT(r.number ORDER BY r.number SEPARATOR ', ') AS numbers,
                        TRIM(CONCAT(t.first_name, ' ', t.last_name)) AS technician
                   FROM rugs r LEFT JOIN technicians t ON t.id = r.taken_by
                  WHERE r.status = 'taken' AND r.taken_at <= :lim
                  GROUP BY r.taken_by, t.first_name, t.last_name ORDER BY MIN(r.taken_at)",
                ['lim' => Clock::nowUtc()->modify('-' . $hours . ' hours')->format('Y-m-d H:i:s')],
            ),
            'not_taken' => $this->db->select(
                "SELECT o.id, o.not_taken_reason, o.not_taken_at, o.visit_booking_id, {$customer},
                        (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id AND r.status = 'to_collect') AS count
                   FROM rug_orders o JOIN customers c ON c.id = o.customer_id
                   JOIN bookings b ON b.id = o.visit_booking_id
                  WHERE o.status = 'open' AND o.dropoff_on IS NULL
                    AND (o.not_taken_at IS NOT NULL OR b.status = 'completed')
                    AND EXISTS (SELECT 1 FROM rugs r WHERE r.order_id = o.id AND r.status = 'to_collect')
                    AND NOT EXISTS (SELECT 1 FROM rug_tour_stops s WHERE s.order_id = o.id AND s.kind = 'pickup' AND s.status = 'planned')
                  ORDER BY COALESCE(o.not_taken_at, o.id)",
            ),
        ];
    }

    public function alertCount(): int
    {
        $a = $this->alerts();

        return count($a['tours']) + count($a['absent']) + count($a['anomalies']) + count($a['to_call']) + count($a['presence'])
            + count($a['taken_late']) + count($a['not_taken']);
    }

    // --- Création ----------------------------------------------------------------

    /**
     * Nouvelle commande (site, téléphone ou admin).
     *
     * $in : customer{first_name,last_name,email,phone,company_name}, customer_id,
     *       address{street,number,postal_code,city}, mode home|atelier,
     *       rugs[[length,width,note]], tour_id (home), slot{date,from,to} (atelier),
     *       notes, source, source_page. $force : l'admin passe outre la capacité.
     *       visit_booking_id : tapis emportés pendant ce rendez-vous à domicile
     *       (pas de tournée, pas d'e-mail séparé : la confirmation du RDV suffit).
     *       multi_skip_first : 0 quand une autre prestation passe en premier
     *       (tous les tapis ont la remise). coupon{id,type,value,email} : code promo.
     */
    public function create(array $in, ?int $userId = null, bool $force = false): int
    {
        $mode = ($in['mode'] ?? 'home') === 'atelier' ? 'atelier' : 'home';
        $errors = [];
        $sizes = [];
        $rugsIn = [];
        foreach ((array) ($in['rugs'] ?? []) as $r) {
            $l = (int) ($r['length'] ?? $r[0] ?? 0);
            $w = (int) ($r['width'] ?? $r[1] ?? 0);
            if ($l === 0 && $w === 0) {
                continue;
            }
            if ($l < 20 || $w < 20 || $l > 2000 || $w > 2000) {
                $errors['rugs'] = 'Indiquez les dimensions de chaque tapis en cm (entre 20 et 2000).';
                continue;
            }
            [$l, $w] = [max($l, $w), min($l, $w)];
            $sizes[] = [$l, $w];
            $rugsIn[] = ['l' => $l, 'w' => $w, 'note' => mb_substr(trim((string) ($r['note'] ?? $r[2] ?? '')), 0, 500)];
        }
        if ($rugsIn === [] && !isset($errors['rugs'])) {
            $errors['rugs'] = 'Ajoutez au moins un tapis.';
        }
        $customerId = (int) ($in['customer_id'] ?? 0);
        $c = array_map(static fn ($v): string => trim((string) $v), (array) ($in['customer'] ?? []));
        if ($customerId <= 0) {
            if (($c['first_name'] ?? '') === '' && ($c['last_name'] ?? '') === '') {
                $errors['customer.last_name'] = 'Indiquez le nom du client.';
            }
            if (($c['phone'] ?? '') === '' && ($c['email'] ?? '') === '') {
                $errors['customer.phone'] = 'Indiquez un téléphone ou un e-mail.';
            }
            if (($c['email'] ?? '') !== '' && filter_var($c['email'], FILTER_VALIDATE_EMAIL) === false) {
                $errors['customer.email'] = 'Cette adresse e-mail semble incorrecte.';
            }
        } elseif ($this->db->scalar('SELECT id FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => $customerId]) === null) {
            $errors['customer'] = 'Client introuvable.';
        }
        $addr = array_map(static fn ($v): string => trim((string) $v), (array) ($in['address'] ?? []));
        $addressId = (int) ($in['address_id'] ?? 0) ?: null;
        if ($mode === 'home' && $addressId === null) {
            foreach (['street' => 'la rue', 'postal_code' => 'le code postal', 'city' => 'la localité'] as $k => $label) {
                if (($addr[$k] ?? '') === '') {
                    $errors['address.' . $k] = 'Indiquez ' . $label . '.';
                }
            }
            if (($addr['postal_code'] ?? '') !== '' && !$force && !$this->settings->inZone($addr['postal_code'])) {
                $errors['address.postal_code'] = 'Nous ne passons pas encore à cette adresse : le dépôt à l\'atelier reste possible.';
            }
        }
        $tourId = (int) ($in['tour_id'] ?? 0) ?: null;
        $slot = (array) ($in['slot'] ?? []);
        if ($mode === 'atelier' && ($slot['date'] ?? '') !== '') {
            $from = RugSettings::hhmm($slot['from'] ?? '');
            $to = RugSettings::hhmm($slot['to'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $slot['date']) !== 1 || $from === null || $to === null) {
                $errors['slot'] = 'Créneau de dépôt invalide.';
            } elseif (!$force && !$this->isAtelierSlot('dropoff', (string) $slot['date'], $from)) {
                $errors['slot'] = 'Ce créneau de dépôt n\'est plus disponible.';
            }
            $slot = ['date' => (string) $slot['date'], 'from' => $from, 'to' => $to];
        } else {
            $slot = [];
        }
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        $visitId = (int) ($in['visit_booking_id'] ?? 0) ?: null;
        $params = [
            'mode' => $mode,
            'multi_bp' => $this->hasCouponColumns() ? $this->multiBp() : 0,
            'multi_skip_first' => array_key_exists('multi_skip_first', $in) ? ((int) $in['multi_skip_first'] === 0 ? 0 : 1) : 1,
            'coupon_type' => null,
            'coupon_value' => 0,
            'visit_booking_id' => $visitId,
        ];
        $coupon = (array) ($in['coupon'] ?? []);
        if ($this->hasCouponColumns() && (int) ($coupon['id'] ?? 0) > 0) {
            $params['coupon_type'] = (string) $coupon['type'];
            $params['coupon_value'] = (int) $coupon['value'];
        }
        $quote = $this->quoteFor($params, $sizes);

        $orderId = (int) $this->db->transaction(function (Database $db) use ($in, $mode, $customerId, $c, $addr, $addressId, $rugsIn, $quote, $slot, $userId, $params, $coupon, $visitId): int {
            if ($customerId <= 0) {
                $customerId = $this->requests->findOrCreateCustomer($db, $c);
            }
            if ($mode === 'home' && $addressId === null) {
                $addressId = $this->requests->findOrCreateAddress($db, $customerId, $addr);
                $this->geocode($addressId);
            } elseif ($addressId !== null) {
                $addressId = (int) ($db->scalar('SELECT id FROM addresses WHERE id = :a AND customer_id = :c', ['a' => $addressId, 'c' => $customerId]) ?: 0) ?: null;
            }
            $source = in_array($in['source'] ?? 'site', ['site', 'phone', 'admin'], true) ? (string) ($in['source'] ?? 'site') : 'site';
            $id = $db->insert('rug_orders', [
                'customer_id' => $customerId,
                'address_id' => $mode === 'home' ? $addressId : null,
                'mode' => $mode,
                'dropoff_on' => $slot['date'] ?? null,
                'dropoff_from' => isset($slot['from']) ? $slot['from'] . ':00' : null,
                'dropoff_to' => isset($slot['to']) ? $slot['to'] . ':00' : null,
                'announced_cents' => $quote['total'],
                'total_cents' => $quote['total'],
                'discount_cents' => $quote['discount'],
            ] + ($this->hasCouponColumns() ? [
                'multi_bp' => $params['multi_bp'],
                'multi_skip_first' => $params['multi_skip_first'],
                'multi_discount_cents' => $quote['multi'],
                'coupon_id' => $params['coupon_type'] !== null ? (int) $coupon['id'] : null,
                'coupon_type' => $params['coupon_type'],
                'coupon_value' => $params['coupon_value'],
                'coupon_discount_cents' => $quote['coupon'],
                'visit_booking_id' => $visitId,
            ] : []) + [
                'notes' => trim((string) ($in['notes'] ?? '')) ?: null,
                'source' => $source,
                'source_page' => mb_substr(trim((string) ($in['source_page'] ?? '')), 0, 255) ?: null,
                'manage_token' => bin2hex(random_bytes(24)),
                'created_by' => $userId,
            ]);
            foreach ($rugsIn as $i => $r) {
                $db->insert('rugs', [
                    'order_id' => $id,
                    'position' => $i + 1,
                    'announced_length_cm' => $r['l'],
                    'announced_width_cm' => $r['w'],
                    'client_note' => $r['note'] !== '' ? $r['note'] : null,
                    'announced_cents' => $quote['lines'][$i],
                    'price_cents' => $quote['lines'][$i],
                ]);
            }
            $label = count($rugsIn) . ' tapis · ' . Money::format($quote['total'])
                . ($visitId !== null ? ' · emportés pendant le rendez-vous' : ($mode === 'atelier' ? ' · dépôt à l\'atelier' : ' · enlèvement à domicile'));
            if ($quote['multi'] > 0) {
                $label .= ' · remise prestations suivantes ' . Money::format($quote['multi']);
            }
            if ($quote['coupon'] > 0) {
                $label .= ' · code promo ' . Money::format($quote['coupon']);
            }
            $this->addEvent($id, null, 'received', ($visitId !== null ? 'Réservés avec le rendez-vous : ' : ($source === 'site' ? 'Demande reçue depuis le site : ' : 'Demande notée : ')) . $label, $userId);

            return $id;
        });

        if ($params['coupon_type'] !== null && $visitId === null) {
            $email = (string) ($coupon['email'] ?? ($c['email'] ?? ''));
            $cid = (int) $this->db->scalar('SELECT customer_id FROM rug_orders WHERE id = :id', ['id' => $orderId]);
            (new CouponService($this->db))->redeem((int) $coupon['id'], null, $orderId, $cid, $email, $quote['coupon'], (string) ($coupon['source'] ?? 'form'), false, $userId);
        }
        if ($visitId !== null) {
            return $orderId;
        }
        if ($mode === 'home' && $tourId !== null) {
            $this->schedulePickup($orderId, $tourId, $userId, $force);
        }
        $this->notify('rug_received', $orderId);
        if ($userId === null) {
            $this->news?->rugsOrdered($orderId);
        }

        return $orderId;
    }

    private function geocode(int $addressId): void
    {
        if ($this->geocoder === null) {
            return;
        }
        $a = $this->db->selectOne('SELECT * FROM addresses WHERE id = :id', ['id' => $addressId]);
        if ($a === null || $a['lat'] !== null) {
            return;
        }
        try {
            $coords = $this->geocoder->geocode((string) $a['street'], (string) ($a['number'] ?? ''), (string) $a['postal_code'], (string) $a['city']);
        } catch (\Throwable) {
            $coords = null;
        }
        if ($coords !== null) {
            $this->db->run('UPDATE addresses SET lat = :la, lng = :ln WHERE id = :id', ['la' => $coords['lat'], 'ln' => $coords['lng'], 'id' => $addressId]);
        }
    }

    public function isAtelierSlot(string $kind, string $date, string $from): bool
    {
        foreach ($this->tours->atelierSlots($kind, null, 60) as $s) {
            if ($s['date'] === $date && $s['from'] === substr($from, 0, 5)) {
                return true;
            }
        }

        return false;
    }

    /** Point et charge d'une commande (pour la capacité des tournées). */
    public function loadOf(int $orderId): array
    {
        $o = $this->find($orderId);
        $rugs = $this->rugs($orderId);
        $m2 = 0.0;
        foreach ($rugs as $r) {
            $m2 += RugPricing::m2((int) ($r['length_cm'] ?? $r['announced_length_cm']), (int) ($r['width_cm'] ?? $r['announced_width_cm']));
        }

        return [
            'point' => $o !== null ? $this->tours->pointOf($o) : new GeoPoint(),
            'rugs' => count($rugs),
            'm2' => $m2,
        ];
    }

    /** Place le retrait dans une tournée. */
    public function schedulePickup(int $orderId, int $tourId, ?int $userId, bool $force = false): void
    {
        $this->scheduleTour($orderId, $tourId, 'pickup', $userId, $force);
    }

    /** Place le retour dans une tournée. */
    public function scheduleReturn(int $orderId, int $tourId, ?int $userId, bool $force = false): void
    {
        $this->scheduleTour($orderId, $tourId, 'return', $userId, $force);
    }

    private function scheduleTour(int $orderId, int $tourId, string $kind, ?int $userId, bool $force): void
    {
        $tour = $this->tours->find($tourId);
        $order = $this->find($orderId);
        if ($tour === null || $order === null) {
            throw new NotFoundException('Tournée ou commande introuvable.');
        }
        if ($order['mode'] !== 'home') {
            throw new ValidationException(['tour' => 'Dépôt à l\'atelier : pas de tournée.'], 'Cette commande est en dépôt à l\'atelier : pas de tournée.');
        }
        if ($order['status'] !== 'open') {
            throw new ValidationException(['tour' => 'Commande close.'], 'Cette commande est annulée ou déjà rendue.');
        }
        if ($kind === 'pickup' && (int) $this->db->scalar("SELECT COUNT(*) FROM rugs WHERE order_id = :o AND status = 'to_collect'", ['o' => $orderId]) === 0) {
            throw new ValidationException(['tour' => 'Rien à enlever.'], 'Tous les tapis de cette commande sont déjà pris en charge : pas d\'enlèvement à prévoir.');
        }
        if ($tour['status'] === 'done' || ($tour['tour_date'] < Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'))) {
            throw new ValidationException(['tour' => 'Tournée passée.'], 'Cette tournée est passée ou terminée : choisissez-en une autre.');
        }
        if (!$force) {
            $load = $this->loadOf($orderId);
            if ($tour['status'] !== 'open' || !$this->tours->fits($tourId, $load['point'], $load['rugs'], $load['m2'], $kind)) {
                throw new ValidationException(['tour' => 'Cette tournée est complète.'], 'Cette tournée est complète ou fermée : choisissez-en une autre.');
            }
        }
        $stopId = $this->tours->addStop($tourId, $orderId, $kind);
        $col = $kind === 'return' ? 'return' : 'dropoff';
        $this->db->run(
            "UPDATE rug_orders SET {$col}_on = :d, {$col}_from = :f, {$col}_to = :t WHERE id = :id",
            ['d' => $tour['tour_date'], 'f' => $tour['window_from'], 't' => $tour['window_to'], 'id' => $orderId],
        );
        $this->addEvent(
            $orderId,
            null,
            $kind === 'return' ? 'return_planned' : 'pickup_planned',
            ($kind === 'return' ? 'Retour prévu : ' : 'Enlèvement prévu : ') . RugTourService::whenLabel((string) $tour['tour_date'], (string) $tour['window_from'], (string) $tour['window_to']),
            $userId,
        );
        // Tournée déjà validée : le client reçoit son heure tout de suite.
        if ($tour['status'] === 'validated') {
            $this->notifyStop($stopId);
        }
    }

    /** Retire un client d'une tournée (il sera à rappeler). */
    public function removeStop(int $stopId, ?int $userId): void
    {
        $s = $this->db->selectOne('SELECT * FROM rug_tour_stops WHERE id = :id', ['id' => $stopId]);
        if ($s === null || $s['status'] === 'cancelled') {
            return;
        }
        if ($s['status'] !== 'planned') {
            throw new ValidationException(['stop' => 'Arrêt terminé.'], 'Cet arrêt est déjà fait : il ne peut plus être retiré.');
        }
        $this->db->run("UPDATE rug_tour_stops SET status = 'cancelled' WHERE id = :id", ['id' => $stopId]);
        $col = $s['kind'] === 'return' ? 'return' : 'dropoff';
        $this->db->run("UPDATE rug_orders SET {$col}_on = NULL, {$col}_from = NULL, {$col}_to = NULL WHERE id = :id", ['id' => (int) $s['order_id']]);
        $this->addEvent((int) $s['order_id'], null, 'stop_removed', ($s['kind'] === 'return' ? 'Retiré de la tournée de retour' : 'Retiré de la tournée d\'enlèvement') . ' : à rappeler', $userId);
        $this->tours->optimize((int) $s['tour_id'], false);
    }

    /**
     * Supprime une tournée : ses clients prévus sont retirés (ils passent dans
     * « à rappeler »), puis la tournée disparaît.
     *
     * @return int clients retirés
     */
    public function deleteTour(int $tourId, ?int $userId): int
    {
        $tour = $this->tours->find($tourId);
        if ($tour === null) {
            return 0;
        }
        $blocker = $this->tours->deleteBlocker($tour);
        if ($blocker !== null) {
            throw new \RuntimeException($blocker);
        }
        $ids = array_map('intval', array_column($this->db->select(
            "SELECT id FROM rug_tour_stops WHERE tour_id = :t AND status = 'planned'",
            ['t' => $tourId],
        ), 'id'));
        foreach ($ids as $stopId) {
            $this->removeStop($stopId, $userId);
        }
        $this->tours->delete($tourId);

        return count($ids);
    }

    /** SMS de la demi-heure de passage d'un arrêt. */
    public function notifyStop(int $stopId): void
    {
        $s = $this->db->selectOne('SELECT order_id, kind FROM rug_tour_stops WHERE id = :id', ['id' => $stopId]);
        if ($s === null) {
            return;
        }
        $this->tours->markNotified($stopId);
        $this->notify($s['kind'] === 'return' ? 'rug_return_time' : 'rug_pickup_time', (int) $s['order_id']);
    }

    /** Valide une tournée et prévient les clients (SMS avec leur demi-heure). */
    public function validateTour(int $tourId, ?int $userId): int
    {
        $ids = $this->tours->validate($tourId, $userId);
        foreach ($ids as $stopId) {
            $this->notifyStop($stopId);
        }

        return count($ids);
    }

    /**
     * Après un changement d'ordre d'une tournée validée : prévient ceux dont
     * la demi-heure a changé.
     *
     * @param list<int> $changed
     */
    public function notifyChanged(array $changed): int
    {
        foreach ($changed as $stopId) {
            $this->notifyStop($stopId);
        }

        return count($changed);
    }

    // --- Collecte -----------------------------------------------------------------

    /**
     * Tapis collectés (à domicile) ou reçus à l'atelier : numéro, mesures,
     * matière, défauts, photos. Le prix suit les mesures ; l'ancien reste dans
     * l'historique et le client reçoit le nouveau.
     *
     * $rugs : [rug_id => [length, width, material, defects, absent(bool)]],
     * $extra : nouveaux tapis donnés sur place [[length, width, material, defects]].
     * $photos : [rug_id => list<tmp_path>] (et 'new0', 'new1'… pour les nouveaux).
     *
     * @return array{numbers: list<string>, old_total:int, new_total:int}
     */
    public function collect(int $orderId, array $rugs, array $extra = [], array $photos = [], ?int $userId = null, ?int $techId = null, bool $duringVisit = false): array
    {
        $order = $this->find($orderId);
        if ($order === null) {
            throw new NotFoundException('Commande introuvable.');
        }
        if ($order['status'] !== 'open') {
            throw new ValidationException(['order' => 'Commande close.'], $order['status'] === 'cancelled'
                ? 'Cette commande a été annulée : ne prenez pas les tapis.'
                : 'Cette commande est déjà terminée.');
        }
        $existing = [];
        foreach ($this->rugs($orderId) as $r) {
            $existing[(int) $r['id']] = $r;
        }
        $errors = [];
        $updates = [];
        foreach ($existing as $id => $r) {
            if ($r['status'] !== 'to_collect') {
                continue;
            }
            $in = (array) ($rugs[$id] ?? []);
            if (!empty($in['absent'])) {
                $updates[$id] = ['cancel' => true];
                continue;
            }
            $l = (int) ($in['length'] ?? 0) ?: (int) $r['announced_length_cm'];
            $w = (int) ($in['width'] ?? 0) ?: (int) $r['announced_width_cm'];
            if ($l < 20 || $w < 20 || $l > 2000 || $w > 2000) {
                $errors['rug' . $id] = 'Mesures invalides pour le tapis n° ' . (int) $r['position'] . '.';
                continue;
            }
            $updates[$id] = ['l' => max($l, $w), 'w' => min($l, $w), 'material' => mb_substr(trim((string) ($in['material'] ?? '')), 0, 60), 'defects' => mb_substr(trim((string) ($in['defects'] ?? '')), 0, 500)];
        }
        $newRugs = [];
        foreach ($extra as $k => $in) {
            $l = (int) ($in['length'] ?? 0);
            $w = (int) ($in['width'] ?? 0);
            if ($l === 0 && $w === 0) {
                continue;
            }
            if ($l < 20 || $w < 20 || $l > 2000 || $w > 2000) {
                $errors['extra'] = 'Mesures invalides pour le tapis ajouté.';
                continue;
            }
            $newRugs[$k] = ['l' => max($l, $w), 'w' => min($l, $w), 'material' => mb_substr(trim((string) ($in['material'] ?? '')), 0, 60), 'defects' => mb_substr(trim((string) ($in['defects'] ?? '')), 0, 500)];
        }
        $kept = array_filter($updates, static fn (array $u): bool => empty($u['cancel']));
        $already = array_filter($existing, static fn (array $r): bool => $r['status'] !== 'to_collect');
        $stop = $this->stop($orderId, 'pickup');
        $early = $stop !== null && self::isEarly($stop);
        if ($kept === [] && $newRugs === [] && $already === []) {
            $errors['rugs'] = $early
                ? 'Aucun tapis emporté : l\'enlèvement reste prévu dans la tournée.'
                : 'Aucun tapis collecté : utilisez « Client absent » si personne n\'était là.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        $pricing = $this->pricing();
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $oldTotal = (int) $order['total_cents'];
        $numbers = [];
        // Pris par un technicien (tournée ou rendez-vous à domicile) : les
        // tapis restent dans sa camionnette (« Emporté ») jusqu'à ce qu'il
        // les dépose à l'atelier. Reçus au bureau (dépôt du client) : ils
        // sont directement à l'atelier.
        $visit = $duringVisit && !empty($order['visit_booking_id']);
        $inVan = $techId !== null && $this->hasCouponColumns();
        $status = $inVan ? 'taken' : 'atelier';
        $takenBy = $inVan ? $techId : null;
        $how = $visit ? 'Emporté pendant le rendez-vous : ' : ($inVan ? ($early ? 'Emporté en avance : ' : 'Emporté (tournée) : ') : 'Reçu à l\'atelier : ');
        $this->db->transaction(function (Database $db) use ($orderId, $existing, $updates, $newRugs, $pricing, $now, $userId, $techId, $photos, &$numbers, $status, $takenBy, $inVan, $how): void {
            foreach ($updates as $id => $u) {
                if (!empty($u['cancel'])) {
                    $db->run("UPDATE rugs SET status = 'cancelled' WHERE id = :id", ['id' => $id]);
                    $this->addEvent($orderId, $id, 'cancelled', 'Tapis n° ' . (int) $existing[$id]['position'] . ' pas confié', $userId, $techId);
                    continue;
                }
                $number = $existing[$id]['number'] ?: $this->nextNumber($db);
                $price = $pricing->rugPrice($u['l'], $u['w']);
                $db->run(
                    "UPDATE rugs SET number = :n, length_cm = :l, width_cm = :w, material = :m, defects = :d, price_cents = :p,
                            status = :st, collected_at = :now" . ($inVan ? ', taken_at = :now2, taken_by = :tb' : '') . ' WHERE id = :id',
                    ['n' => $number, 'l' => $u['l'], 'w' => $u['w'], 'm' => $u['material'] ?: null, 'd' => $u['defects'] ?: null, 'p' => $price, 'now' => $now, 'st' => $status, 'id' => $id]
                        + ($inVan ? ['now2' => $now, 'tb' => $takenBy] : []),
                );
                $numbers[] = $number;
                $note = $number . ' · ' . $u['l'] . ' × ' . $u['w'] . ' cm';
                if ((int) $existing[$id]['announced_length_cm'] !== $u['l'] || (int) $existing[$id]['announced_width_cm'] !== $u['w']) {
                    $note .= ' (annoncé ' . (int) $existing[$id]['announced_length_cm'] . ' × ' . (int) $existing[$id]['announced_width_cm'] . ' cm, ' . Money::format((int) $existing[$id]['announced_cents']) . ' → ' . Money::format($price) . ')';
                }
                $this->addEvent($orderId, $id, 'collected', $how . $note, $userId, $techId);
                foreach ((array) ($photos[$id] ?? []) as $tmp) {
                    $this->attachPhoto($id, (string) $tmp, 'pickup');
                }
            }
            $pos = (int) $db->scalar('SELECT COALESCE(MAX(position), 0) FROM rugs WHERE order_id = :o', ['o' => $orderId]);
            foreach ($newRugs as $k => $u) {
                $number = $this->nextNumber($db);
                $price = $pricing->rugPrice($u['l'], $u['w']);
                $rid = $db->insert('rugs', [
                    'order_id' => $orderId, 'number' => $number, 'position' => ++$pos,
                    'length_cm' => $u['l'], 'width_cm' => $u['w'], 'material' => $u['material'] ?: null, 'defects' => $u['defects'] ?: null,
                    'announced_cents' => 0, 'price_cents' => $price, 'status' => $status, 'collected_at' => $now,
                ] + ($inVan ? ['taken_at' => $now, 'taken_by' => $takenBy] : []));
                $numbers[] = $number;
                $this->addEvent($orderId, $rid, 'collected', 'Tapis ajouté sur place : ' . $number . ' · ' . $u['l'] . ' × ' . $u['w'] . ' cm · ' . Money::format($price), $userId, $techId);
                foreach ((array) ($photos['new' . $k] ?? []) as $tmp) {
                    $this->attachPhoto($rid, (string) $tmp, 'pickup');
                }
            }
        });
        $newTotal = $this->recomputeTotal($orderId);
        if ($newTotal !== $oldTotal) {
            $this->addEvent($orderId, null, 'price_changed', 'Prix revu selon les mesures réelles : ' . Money::format($oldTotal) . ' → ' . Money::format($newTotal) . ' (prix annoncé : ' . Money::format((int) $order['announced_cents']) . ')', $userId, $techId);
        }
        if ($early) {
            $this->leaveTourEarly($stop, $now, $userId, $techId);
        } elseif ($stop !== null && $stop['status'] === 'planned') {
            $this->db->run("UPDATE rug_tour_stops SET status = 'done', done_at = :n WHERE id = :id", ['n' => $now, 'id' => (int) $stop['id']]);
            $this->tours->markDoneIfFinished((int) $stop['tour_id']);
        }
        $this->db->run("UPDATE rug_orders SET absent_status = IF(absent_status = 'pending', 'waived', absent_status) WHERE id = :id AND absent_status = 'pending'", ['id' => $orderId]);
        if ($visit && $this->hasCouponColumns()) {
            $this->db->run('UPDATE rug_orders SET not_taken_reason = NULL, not_taken_at = NULL WHERE id = :id', ['id' => $orderId]);
        }
        $this->notify('rug_collected', $orderId);

        return ['numbers' => $numbers, 'old_total' => $oldTotal, 'new_total' => $newTotal];
    }

    /**
     * Prix d'une commande avec ses paramètres enregistrés : remise
     * « prestations suivantes » et code promo (figés à la commande), minimum
     * (pas pour des tapis emportés pendant un rendez-vous).
     *
     * @param list<array{0:int, 1:int}> $sizes
     */
    private function quoteFor(array $order, array $sizes): array
    {
        $coupon = null;
        if (($order['coupon_type'] ?? null) !== null && (int) ($order['coupon_value'] ?? 0) > 0) {
            $coupon = ['type' => (string) $order['coupon_type'], 'value' => (int) $order['coupon_value']];
        }

        return $this->pricing()->order(
            $sizes,
            (string) ($order['mode'] ?? 'home'),
            (int) ($order['multi_bp'] ?? 0),
            (int) ($order['multi_skip_first'] ?? 1) === 1,
            $coupon,
            empty($order['visit_booking_id']),
        );
    }

    /** Remise « prestations suivantes » des tapis (points de base), selon les réglages. */
    public function isEnabled(): bool
    {
        return self::enabled($this->db);
    }

    public function multiBp(): int
    {
        if (!$this->hasCouponColumns()) {
            return 0;
        }
        $bp = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'discount.multi_item_percent_bp'") ?? 1000);
        $min = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'discount.multi_item_min_items'") ?? 2);

        return $min <= 2 ? max(0, $bp) : 0;
    }

    /** Recalcule le total de la commande (prix des tapis, minimum, remise). */
    public function recomputeTotal(int $orderId): int
    {
        $order = $this->find($orderId);
        if ($order === null) {
            return 0;
        }
        $sizes = [];
        foreach ($this->rugs($orderId) as $r) {
            $sizes[] = [(int) ($r['length_cm'] ?? $r['announced_length_cm']), (int) ($r['width_cm'] ?? $r['announced_width_cm'])];
        }
        $q = $this->quoteFor($order, $sizes);
        $this->db->run('UPDATE rug_orders SET total_cents = :t, discount_cents = :d' . ($this->hasCouponColumns() ? ', multi_discount_cents = :m, coupon_discount_cents = :c' : '') . ' WHERE id = :id',
            ['t' => $q['total'], 'd' => $q['discount'], 'id' => $orderId] + ($this->hasCouponColumns() ? ['m' => $q['multi'], 'c' => $q['coupon']] : []));
        if ($q['coupon'] > 0 || !empty($order['coupon_id'])) {
            (new CouponService($this->db))->updateDiscount(null, $orderId, $q['coupon']);
        }

        return $q['total'];
    }

    /** Détail du prix de la commande (lignes par tapis, minimum, remise, frais). */
    public function priceDetail(int $orderId): array
    {
        $order = $this->find($orderId);
        $rugs = $this->rugs($orderId);
        $sizes = [];
        foreach ($rugs as $r) {
            $sizes[] = [(int) ($r['length_cm'] ?? $r['announced_length_cm']), (int) ($r['width_cm'] ?? $r['announced_width_cm'])];
        }
        $q = $this->quoteFor($order ?? [], $sizes);
        $fee = (int) ($order['fee_cents'] ?? 0);

        return $q + ['fee' => $fee, 'due' => $q['total'] + $fee];
    }

    private ?bool $couponColumns = null;

    private function hasCouponColumns(): bool
    {
        return $this->couponColumns ??= SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id');
    }

    private function nextNumber(Database $db): string
    {
        $prefix = 'T-' . Clock::toDisplay(Clock::nowUtc())->format('y') . '-';
        $last = (string) ($db->scalar('SELECT MAX(number) FROM rugs WHERE number LIKE :p', ['p' => $prefix . '%']) ?? '');
        $n = $last !== '' ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix . sprintf('%04d', $n);
    }

    public function attachPhoto(int $rugId, string $tmpPath, string $stage): bool
    {
        if ($this->uploads === null || !is_file($tmpPath)) {
            return false;
        }
        try {
            $path = $this->uploads->store([
                'name' => basename($tmpPath), 'type' => '', 'tmp_name' => $tmpPath,
                'error' => UPLOAD_ERR_OK, 'size' => (int) filesize($tmpPath),
            ], 'rugs');
        } catch (\RuntimeException) {
            return false;
        }
        $stage = in_array($stage, ['pickup', 'control', 'return', 'other'], true) ? $stage : 'other';
        $this->db->insert('rug_photos', ['rug_id' => $rugId, 'stage' => $stage, 'path' => $path]);

        return true;
    }

    /** Corrige les mesures, la matière ou les défauts d'un tapis (bureau). */
    public function updateRug(int $rugId, int $length, int $width, string $material, string $defects, ?int $userId): void
    {
        $r = $this->rug($rugId);
        if ($r === null) {
            throw new NotFoundException('Tapis introuvable.');
        }
        if ($length < 20 || $width < 20 || $length > 2000 || $width > 2000) {
            throw new ValidationException(['length' => 'Mesures invalides.'], 'Mesures invalides (entre 20 et 2000 cm).');
        }
        [$l, $w] = [max($length, $width), min($length, $width)];
        $price = $this->pricing()->rugPrice($l, $w);
        $this->db->run(
            'UPDATE rugs SET length_cm = :l, width_cm = :w, material = :m, defects = :d, price_cents = :p WHERE id = :id',
            ['l' => $l, 'w' => $w, 'm' => trim($material) ?: null, 'd' => trim($defects) ?: null, 'p' => $price, 'id' => $rugId],
        );
        $orderId = (int) $r['order_id'];
        $old = (int) $this->db->scalar('SELECT total_cents FROM rug_orders WHERE id = :id', ['id' => $orderId]);
        $new = $this->recomputeTotal($orderId);
        $note = 'Fiche corrigée : ' . $l . ' × ' . $w . ' cm';
        if ($old !== $new) {
            $note .= ' · total ' . Money::format($old) . ' → ' . Money::format($new);
        }
        $this->addEvent($orderId, $rugId, 'edited', $note, $userId);
    }

    // --- Atelier, partenaire, contrôle -----------------------------------------

    /**
     * Remet des tapis au partenaire : un lot (départ aujourd'hui, retour
     * attendu N jours plus tard).
     *
     * @param list<int> $rugIds
     */
    public function sendToPartner(array $rugIds, ?int $userId, string $note = ''): int
    {
        $ids = array_values(array_unique(array_map('intval', $rugIds)));
        if ($ids === []) {
            throw new ValidationException(['rugs' => 'Cochez au moins un tapis.'], 'Cochez au moins un tapis.');
        }
        $today = Clock::toDisplay(Clock::nowUtc());

        return (int) $this->db->transaction(function (Database $db) use ($ids, $userId, $today, $note): int {
            $lot = $db->insert('rug_lots', [
                'departure_date' => $today->format('Y-m-d'),
                'expected_return' => $today->modify('+' . max(1, $this->settings->int('rug.partner_days', 7)) . ' days')->format('Y-m-d'),
                'note' => trim($note) ?: null,
                'created_by' => $userId,
            ]);
            $n = 0;
            foreach ($ids as $id) {
                $r = $db->selectOne("SELECT id, order_id, number FROM rugs WHERE id = :id AND status = 'atelier'", ['id' => $id]);
                if ($r === null) {
                    continue;
                }
                $db->run("UPDATE rugs SET status = 'partner', lot_id = :l WHERE id = :id", ['l' => $lot, 'id' => $id]);
                $this->addEvent((int) $r['order_id'], $id, 'partner', 'Remis au partenaire (lot n° ' . $lot . ')', $userId);
                $n++;
            }
            if ($n === 0) {
                throw new ValidationException(['rugs' => 'Aucun tapis à l\'atelier dans la sélection.'], 'Aucun tapis à l\'atelier dans la sélection.');
            }

            return $lot;
        });
    }

    /**
     * Retour du partenaire : les tapis cochés passent au contrôle.
     *
     * @param list<int> $rugIds
     */
    public function lotReturn(int $lotId, array $rugIds, ?int $userId): int
    {
        $n = 0;
        foreach (array_unique(array_map('intval', $rugIds)) as $id) {
            $r = $this->db->selectOne("SELECT id, order_id FROM rugs WHERE id = :id AND lot_id = :l AND status = 'partner'", ['id' => $id, 'l' => $lotId]);
            if ($r === null) {
                continue;
            }
            $this->db->run("UPDATE rugs SET status = 'control' WHERE id = :id", ['id' => $id]);
            $this->addEvent((int) $r['order_id'], $id, 'back', 'Revenu du partenaire : à contrôler', $userId);
            $n++;
        }
        $left = (int) $this->db->scalar("SELECT COUNT(*) FROM rugs WHERE lot_id = :l AND status = 'partner'", ['l' => $lotId]);
        if ($left === 0) {
            $this->db->run("UPDATE rug_lots SET status = 'returned', returned_at = :n WHERE id = :l", ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'l' => $lotId]);
        }

        return $n;
    }

    public function setLotInvoice(int $lotId, ?int $cents, string $note = ''): void
    {
        $this->db->run(
            'UPDATE rug_lots SET partner_invoice_cents = :c, note = COALESCE(NULLIF(:n, \'\'), note) WHERE id = :id',
            ['c' => $cents !== null && $cents > 0 ? $cents : null, 'n' => trim($note), 'id' => $lotId],
        );
    }

    /**
     * Lots du partenaire avec m², facturé au client, coût et marge (HTVA).
     *
     * @return list<array<string, mixed>>
     */
    public function lots(int $limit = 20): array
    {
        $rows = $this->db->select('SELECT * FROM rug_lots ORDER BY departure_date DESC, id DESC LIMIT ' . max(1, $limit));
        $rate = $this->settings->partnerNetPerM2Cents();
        foreach ($rows as &$l) {
            $rugs = $this->db->select('SELECT r.*, o.discount_cents FROM rugs r JOIN rug_orders o ON o.id = r.order_id WHERE r.lot_id = :l ORDER BY r.number', ['l' => (int) $l['id']]);
            $m2 = 0.0;
            $billed = 0;
            foreach ($rugs as $r) {
                $m2 += RugPricing::m2((int) $r['length_cm'], (int) $r['width_cm']);
                $billed += (int) $r['price_cents'];
            }
            $l['rugs'] = $rugs;
            $l['m2'] = round($m2, 2);
            $l['billed_net'] = Money::removeVat($billed, 2100);
            $l['cost_estimated'] = (int) round($m2 * $rate);
            $l['cost'] = $l['partner_invoice_cents'] !== null ? (int) $l['partner_invoice_cents'] : $l['cost_estimated'];
            $l['margin'] = $l['billed_net'] - $l['cost'];
            $l['in_partner'] = count(array_filter($rugs, static fn (array $r): bool => $r['status'] === 'partner'));
        }

        return $rows;
    }

    /** @return list<array<string, mixed>> tapis à l'atelier, prêts à partir */
    public function atAtelier(): array
    {
        return $this->db->select(
            "SELECT r.*, c.first_name, c.last_name, c.company_name FROM rugs r
               JOIN rug_orders o ON o.id = r.order_id JOIN customers c ON c.id = o.customer_id
              WHERE r.status = 'atelier' AND o.status = 'open' ORDER BY r.collected_at, r.number",
        );
    }

    /** Contrôle OK : le tapis est prêt. Tous prêts → le client choisit son retour. */
    public function controlOk(int $rugId, ?int $userId, array $photos = []): void
    {
        $r = $this->rug($rugId);
        if ($r === null || !in_array($r['status'], ['control', 'atelier', 'partner'], true)) {
            throw new ValidationException(['rug' => 'Ce tapis n\'est pas au contrôle.'], 'Ce tapis n\'est pas au contrôle.');
        }
        if (trim((string) $r['anomaly']) !== '') {
            throw new ValidationException(['rug' => 'Anomalie ouverte.'], 'Réglez d\'abord l\'anomalie signalée sur ce tapis.');
        }
        $this->db->run("UPDATE rugs SET status = 'ready' WHERE id = :id", ['id' => $rugId]);
        foreach ($photos as $tmp) {
            $this->attachPhoto($rugId, (string) $tmp, 'control');
        }
        $this->addEvent((int) $r['order_id'], $rugId, 'ready', 'Contrôle OK : prêt à rendre', $userId);
        $this->readyCheck((int) $r['order_id']);
    }

    /** Tous les tapis prêts et aucun retour fixé : le client est prévenu (une fois). */
    public function readyCheck(int $orderId): bool
    {
        $o = $this->find($orderId);
        if ($o === null || $o['ready_notified_at'] !== null || $o['status'] !== 'open') {
            return false;
        }
        $notReady = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM rugs WHERE order_id = :o AND status NOT IN ('ready', 'cancelled', 'returned')",
            ['o' => $orderId],
        );
        $anomaly = (int) $this->db->scalar("SELECT COUNT(*) FROM rugs WHERE order_id = :o AND anomaly IS NOT NULL AND anomaly <> '' AND status <> 'cancelled'", ['o' => $orderId]);
        if ($notReady > 0 || $anomaly > 0 || $this->rugs($orderId) === []) {
            return false;
        }
        $this->db->run('UPDATE rug_orders SET ready_notified_at = :n WHERE id = :id', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => $orderId]);
        $this->addEvent($orderId, null, 'ready_notified', 'Tous les tapis sont prêts : le client choisit son retour', null);
        $this->notify('rug_ready', $orderId);

        return true;
    }

    public function setAnomaly(int $rugId, string $text, ?int $userId): void
    {
        $r = $this->rug($rugId);
        if ($r === null) {
            throw new NotFoundException('Tapis introuvable.');
        }
        $text = mb_substr(trim($text), 0, 500);
        $this->db->run('UPDATE rugs SET anomaly = :a WHERE id = :id', ['a' => $text !== '' ? $text : null, 'id' => $rugId]);
        $this->addEvent((int) $r['order_id'], $rugId, $text !== '' ? 'anomaly' : 'anomaly_closed', $text !== '' ? 'Anomalie : ' . $text : 'Anomalie réglée', $userId);
        if ($text === '' && $r['status'] === 'ready') {
            $this->readyCheck((int) $r['order_id']);
        }
    }

    /** Remet un tapis à une étape (correction d'une erreur de clic). */
    public function setStatus(int $rugId, string $status, ?int $userId): void
    {
        $r = $this->rug($rugId);
        if ($r === null || !isset(self::STATUSES[$status]) || $status === 'returned') {
            throw new ValidationException(['status' => 'Étape invalide.'], 'Étape invalide.');
        }
        $this->db->run('UPDATE rugs SET status = :s WHERE id = :id', ['s' => $status, 'id' => $rugId]);
        $this->addEvent((int) $r['order_id'], $rugId, 'status', 'Étape corrigée : ' . self::STATUSES[$status], $userId);
        if ($status === 'ready') {
            $this->readyCheck((int) $r['order_id']);
        }
    }

    // --- Retour ---------------------------------------------------------------------

    /**
     * Le client choisit son retour : une tournée (à domicile) ou un créneau
     * de retrait à l'atelier.
     */
    public function chooseReturn(int $orderId, ?int $tourId, ?array $slot, ?int $userId = null, bool $force = false): void
    {
        $o = $this->find($orderId);
        if ($o === null || $o['status'] !== 'open') {
            throw new NotFoundException('Commande introuvable.');
        }
        if ($o['mode'] === 'home') {
            if ($tourId === null) {
                throw new ValidationException(['tour' => 'Choisissez une date.'], 'Choisissez une date de retour.');
            }
            $this->scheduleReturn($orderId, $tourId, $userId, $force);

            return;
        }
        $from = RugSettings::hhmm($slot['from'] ?? '');
        $date = (string) ($slot['date'] ?? '');
        if ($from === null || ($force === false && !$this->isAtelierSlot('pickup', $date, $from))) {
            throw new ValidationException(['slot' => 'Créneau indisponible.'], 'Ce créneau n\'est plus disponible : choisissez-en un autre.');
        }
        $to = RugSettings::hhmm($slot['to'] ?? '') ?? $from;
        $this->db->run(
            'UPDATE rug_orders SET return_on = :d, return_from = :f, return_to = :t WHERE id = :id',
            ['d' => $date, 'f' => $from . ':00', 't' => $to . ':00', 'id' => $orderId],
        );
        $this->addEvent($orderId, null, 'return_planned', 'Retrait à l\'atelier : ' . RugTourService::whenLabel($date, $from, $to), $userId);
    }

    /**
     * Tapis rendus : commande terminée + brouillon de facture. L'appelant
     * enchaîne avec InvoiceDispatcher::settle() (ticket envoyé, ou facture à
     * valider au bureau).
     *
     * $received : paiement déjà reçu ? (null = QR code et cash oui, virement
     * et « sur facture » non). $cashHolder : l'ouvrier qui a le cash.
     *
     * @return int|null commande (bookings.id) créée pour la facture
     */
    public function completeReturn(int $orderId, string $method, ?int $userId, ?int $techId = null, array $photos = [], ?bool $received = null, ?int $cashHolder = null): ?int
    {
        $o = $this->find($orderId);
        if ($o === null || $o['status'] !== 'open') {
            throw new NotFoundException('Commande introuvable ou déjà rendue.');
        }
        if (!isset(self::METHODS[$method])) {
            throw new ValidationException(['method' => 'Choisissez comment le client a payé.'], 'Choisissez comment le client a payé.');
        }
        $rugs = $this->rugs($orderId);
        $notReady = array_values(array_filter($rugs, static fn (array $r): bool => !in_array($r['status'], ['ready', 'returned', 'cancelled'], true)));
        if ($notReady !== [] || array_filter($rugs, static fn (array $r): bool => $r['status'] !== 'cancelled') === []) {
            $list = implode(', ', array_map(static fn (array $r): string => ($r['number'] ?: 'n° ' . (int) $r['position']) . ' (' . (self::STATUSES[$r['status']] ?? $r['status']) . ')', $notReady));
            throw new ValidationException(['rugs' => 'Tapis pas prêts.'], $notReady === []
                ? 'Aucun tapis à rendre dans cette commande.'
                : 'Tous les tapis ne sont pas prêts : ' . $list . '. Passez-les au contrôle d\'abord.');
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        foreach ($rugs as $r) {
            foreach ((array) ($photos[(int) $r['id']] ?? []) as $tmp) {
                $this->attachPhoto((int) $r['id'], (string) $tmp, 'return');
            }
        }
        $this->db->run("UPDATE rugs SET status = 'returned', returned_at = :n WHERE order_id = :o AND status <> 'cancelled'", ['n' => $now, 'o' => $orderId]);
        $this->db->run("UPDATE rug_orders SET status = 'returned', returned_at = :n WHERE id = :id", ['n' => $now, 'id' => $orderId]);
        $stop = $this->stop($orderId, 'return');
        $detail = $this->priceDetail($orderId);
        if ($stop !== null && $stop['status'] === 'planned') {
            $early = self::isEarly($stop);
            $this->db->run(
                "UPDATE rug_tour_stops SET status = 'done', done_at = :n, payment_method = :m, amount_cents = :a WHERE id = :id",
                ['n' => $now, 'm' => $method, 'a' => $detail['due'], 'id' => (int) $stop['id']],
            );
            if ($early) {
                $this->leaveTourEarly($stop, $now, $userId, $techId);
            } else {
                $this->tours->markDoneIfFinished((int) $stop['tour_id']);
            }
        }
        $this->addEvent($orderId, null, 'returned', 'Rendus · ' . Money::format($detail['due']) . ' · ' . self::METHODS[$method], $userId, $techId);
        $bookingId = $this->bill($orderId, $method, $userId, $techId ?? ($stop !== null && $stop['technician_id'] !== null ? (int) $stop['technician_id'] : null), $received, $cashHolder ?? $techId);

        return $bookingId;
    }

    /**
     * Commande « terminée » (Finances, journal, statistiques) et brouillon de
     * facture : une ligne par tapis, le minimum, la remise atelier et les
     * frais d'absence facturés.
     */
    public function bill(int $orderId, string $method, ?int $userId, ?int $techId, ?bool $received = null, ?int $cashHolder = null): ?int
    {
        $o = $this->find($orderId);
        if ($o === null) {
            return null;
        }
        if (!empty($o['booking_id'])) {
            return (int) $o['booking_id'];
        }
        $rate = 2100;
        $lines = [];
        foreach ($this->rugs($orderId) as $r) {
            $l = (int) ($r['length_cm'] ?? $r['announced_length_cm']);
            $w = (int) ($r['width_cm'] ?? $r['announced_width_cm']);
            $label = 'Nettoyage de tapis' . ($r['number'] ? ' ' . $r['number'] : '') . ' · ' . $l . ' × ' . $w . ' cm (' . str_replace('.', ',', (string) round(RugPricing::m2($l, $w), 2)) . ' m²)';
            $lines[] = [$label, (int) $r['price_cents']];
        }
        $d = $this->priceDetail($orderId);
        if ($d['minimum'] > 0) {
            $lines[] = ['Forfait minimum de commande (enlèvement et retour)', $d['minimum']];
        }
        if ($d['discount'] > 0) {
            $lines[] = ['Remise dépôt et retrait à l\'atelier', -$d['discount']];
        }
        if ((int) $o['fee_cents'] > 0) {
            $lines[] = ['Frais de déplacement (client absent)', (int) $o['fee_cents']];
        }
        $nets = array_map(static fn (array $l): int => Money::netForTvac(abs($l[1]), $rate) * ($l[1] < 0 ? -1 : 1), $lines);
        // Le total TVAC fait foi (celui affiché au client) ; la facture ajoute
        // au besoin une ligne « Arrondi TVA » d'un ou deux centimes.
        $target = max(0, (int) $d['due']);
        $net = Money::netForTvac($target, $rate);
        $totals = ['net' => $net, 'vat' => $target - $net, 'total' => $target];
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $paidNow = $received ?? in_array($method, ['qr', 'cash'], true);
        $mode = $o['mode'] === 'atelier' ? 'workshop' : 'onsite';
        $location = $mode === 'workshop' ? $this->tours->atelier() : null;

        $bookingId = (int) $this->db->transaction(function (Database $db) use ($o, $orderId, $lines, $nets, $totals, $now, $paidNow, $method, $mode, $location, $userId, $techId, $rate, $cashHolder): int {
            $terms = $db->scalar('SELECT id FROM terms_versions WHERE is_current = 1 LIMIT 1');
            $positive = array_sum(array_filter($nets, static fn (int $n): bool => $n > 0));
            $discount = -array_sum(array_filter($nets, static fn (int $n): bool => $n < 0));
            $bookingId = $db->insert('bookings', [
                'reference' => 'TMP-' . bin2hex(random_bytes(6)),
                'customer_id' => (int) $o['customer_id'],
                'address_id' => $o['address_id'] !== null ? (int) $o['address_id'] : null,
                'booking_mode' => 'request',
                'status' => 'completed',
                'payment_status' => $totals['total'] > 0 ? ($paidNow ? 'paid' : 'pending') : 'not_required',
                'subtotal_cents' => $positive,
                'discount_cents' => $discount,
                'vat_cents' => $totals['vat'],
                'total_cents' => $totals['total'],
                'vat_rate_bp' => $rate,
                'terms_version_id' => $terms !== null ? (int) $terms : null,
                'manage_token' => bin2hex(random_bytes(24)),
                'notes' => 'Tapis · commande n° ' . $orderId,
            ]);
            $db->run('UPDATE bookings SET reference = :r WHERE id = :id', ['r' => sprintf('KN-%d-%06d', (int) Clock::nowUtc()->format('Y'), $bookingId), 'id' => $bookingId]);
            $jobId = $db->insert('jobs', [
                'booking_id' => $bookingId,
                'mode' => $mode,
                'location_id' => $location !== null ? (int) $location['id'] : null,
                'technician_id' => $techId,
                'address_id' => $mode === 'onsite' && $o['address_id'] !== null ? (int) $o['address_id'] : null,
                'scheduled_start' => $now,
                'scheduled_end' => $now,
                'status' => 'completed',
            ]);
            foreach ($lines as $i => [$label, $tvac]) {
                if ($nets[$i] < 0) {
                    continue; // remise : portée par discount_cents
                }
                $db->insert('booking_items', [
                    'booking_id' => $bookingId, 'job_id' => $jobId, 'service_id' => null, 'mode' => $mode,
                    'quantity' => 1, 'unit_price_cents' => $nets[$i], 'line_total_cents' => $nets[$i],
                    'label_snapshot' => mb_substr($label, 0, 255),
                ]);
            }
            if ($totals['total'] > 0) {
                $db->insert('payments', [
                    'booking_id' => $bookingId, 'gateway' => 'null', 'method' => $method,
                    'amount_cents' => $totals['total'], 'status' => $paidNow ? 'paid' : 'pending',
                    'paid_at' => $paidNow ? $now : null, 'collected_by' => $userId,
                ] + \Keepnew\Cash\CashService::holderColumn($db, $method, $cashHolder));
            }
            $db->insert('booking_status_history', [
                'booking_id' => $bookingId, 'job_id' => $jobId, 'new_status' => 'completed',
                'changed_by' => $userId, 'note' => 'Tapis rendus (commande tapis n° ' . $orderId . ')',
            ]);
            $db->run('UPDATE rug_orders SET booking_id = :b WHERE id = :id', ['b' => $bookingId, 'id' => $orderId]);

            return $bookingId;
        });
        if ($totals['total'] > 0) {
            (new InvoiceService($this->db))->draftFromBooking($bookingId);
        }

        return $bookingId;
    }

    /** Personne au retrait ou au retour : à décider au bureau (frais ou pas). */
    public function markAbsent(int $stopId, ?int $userId, ?int $techId = null, string $reason = ''): void
    {
        $s = $this->db->selectOne('SELECT * FROM rug_tour_stops WHERE id = :id', ['id' => $stopId]);
        if ($s === null) {
            throw new NotFoundException('Arrêt introuvable.');
        }
        if ($s['status'] !== 'planned') {
            throw new ValidationException(['stop' => 'Arrêt terminé.'], 'Cet arrêt est déjà terminé ou a été retiré de la tournée.');
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $this->db->run("UPDATE rug_tour_stops SET status = 'absent', done_at = :n WHERE id = :id", ['n' => $now, 'id' => $stopId]);
        $col = $s['kind'] === 'return' ? 'return' : 'dropoff';
        $this->db->run(
            "UPDATE rug_orders SET absent_status = 'pending', absent_at = :n, {$col}_on = NULL, {$col}_from = NULL, {$col}_to = NULL WHERE id = :id",
            ['n' => $now, 'id' => (int) $s['order_id']],
        );
        $this->addEvent((int) $s['order_id'], null, 'absent', ($s['kind'] === 'return' ? 'Client absent au retour' : 'Client absent à l\'enlèvement') . ($reason !== '' ? ' (' . mb_substr($reason, 0, 120) . ')' : '') . ' : frais à décider, à rappeler', $userId, $techId);
        $this->tours->markDoneIfFinished((int) $s['tour_id']);
    }

    /** Décision du bureau après une absence : facturer les frais ou non. */
    public function decideAbsence(int $orderId, bool $bill, ?int $userId): void
    {
        $fee = $bill ? max(0, $this->settings->int('rug.absent_fee_cents', 2500)) : 0;
        $this->db->run(
            "UPDATE rug_orders SET absent_status = :s, fee_cents = fee_cents + :f WHERE id = :id AND absent_status = 'pending'",
            ['s' => $bill ? 'billed' : 'waived', 'f' => $fee, 'id' => $orderId],
        );
        $this->addEvent($orderId, null, 'absent_decision', $bill ? 'Frais de déplacement facturés : ' . Money::format($fee) . ' (ajoutés au retour)' : 'Absence : frais non facturés', $userId);
    }

    public function cancel(int $orderId, string $reason, ?int $userId): void
    {
        $held = $this->db->select(
            "SELECT number, status FROM rugs WHERE order_id = :o AND status IN ('taken', 'atelier', 'partner', 'control', 'ready') ORDER BY position",
            ['o' => $orderId],
        );
        if ($held !== []) {
            throw new ValidationException(['order' => 'Tapis déjà pris.'], 'Impossible d\'annuler : ' . count($held) . ' tapis déjà pris en charge ('
                . implode(', ', array_map(static fn (array $r): string => $r['number'] . ' · ' . (self::STATUSES[$r['status']] ?? $r['status']), $held))
                . '). Rendez-les au client d\'abord.');
        }
        $this->db->run("UPDATE rug_orders SET status = 'cancelled' WHERE id = :id AND status = 'open'", ['id' => $orderId]);
        $this->db->run("UPDATE rugs SET status = 'cancelled' WHERE order_id = :id AND status = 'to_collect'", ['id' => $orderId]);
        foreach ($this->db->select("SELECT id, tour_id FROM rug_tour_stops WHERE order_id = :o AND status = 'planned'", ['o' => $orderId]) as $s) {
            $this->db->run("UPDATE rug_tour_stops SET status = 'cancelled' WHERE id = :id", ['id' => (int) $s['id']]);
            $this->tours->optimize((int) $s['tour_id'], false);
        }
        $this->addEvent($orderId, null, 'cancelled', 'Commande annulée' . (trim($reason) !== '' ? ' : ' . trim($reason) : ''), $userId);
        if ($this->hasCouponColumns()) {
            (new CouponService($this->db))->releaseForRugOrder($orderId);
        }
    }

    /**
     * Rendez-vous annulé : les tapis qui devaient partir avec lui sont annulés
     * aussi (tant qu'aucun n'a été emporté).
     */
    public function cancelForVisit(int $bookingId, ?int $userId = null): void
    {
        if (!$this->hasCouponColumns()) {
            return;
        }
        $orders = $this->db->select(
            "SELECT o.id FROM rug_orders o
              WHERE o.visit_booking_id = :b AND o.status = 'open'
                AND NOT EXISTS (SELECT 1 FROM rugs r WHERE r.order_id = o.id AND r.status NOT IN ('to_collect','cancelled'))",
            ['b' => $bookingId],
        );
        foreach ($orders as $o) {
            $this->cancel((int) $o['id'], 'rendez-vous annulé', $userId);
        }
    }

    /** Commande de tapis liée à un rendez-vous (emportés pendant le passage). */
    public function forVisit(int $bookingId): ?array
    {
        if (!$this->hasCouponColumns()) {
            return null;
        }
        $o = $this->db->selectOne("SELECT * FROM rug_orders WHERE visit_booking_id = :b AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", ['b' => $bookingId]);
        if ($o === null) {
            return null;
        }
        $o['rugs'] = array_values(array_filter($this->rugs((int) $o['id']), static fn (array $r): bool => $r['status'] !== 'cancelled'));

        return $o;
    }

    /** Raisons proposées au technicien quand il n'emporte pas les tapis. */
    public const NOT_TAKEN_REASONS = ['Pas de place', 'Tapis pas prêt', 'Le client a changé d\'avis', 'Autre'];

    /**
     * « Pas emporté » pendant le rendez-vous : la commande reste « À collecter »
     * et remonte dans les alertes, pour la placer dans une tournée.
     */
    public function notTaken(int $orderId, string $reason, string $detail = '', ?int $userId = null, ?int $techId = null): void
    {
        $reason = in_array($reason, self::NOT_TAKEN_REASONS, true) ? $reason : 'Autre';
        $detail = mb_substr(trim($detail), 0, 80);
        $label = $reason === 'Autre' && $detail !== '' ? $detail : $reason . ($detail !== '' ? ' · ' . $detail : '');
        $this->db->run(
            "UPDATE rug_orders SET not_taken_reason = :r, not_taken_at = :n WHERE id = :id AND status = 'open'",
            ['r' => mb_substr($label, 0, 120), 'n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => $orderId],
        );
        $this->addEvent($orderId, null, 'not_taken', 'Pas emporté lors du rendez-vous : « ' . $label . ' ». À placer dans une tournée.', $userId, $techId);
    }

    /**
     * Tapis dans la camionnette d'un technicien (emportés, pas encore déposés).
     *
     * @return list<array<string, mixed>>
     */
    public function takenBy(int $techId): array
    {
        if (!$this->hasCouponColumns()) {
            return [];
        }

        return $this->db->select(
            "SELECT r.*, c.first_name, c.last_name, c.company_name
               FROM rugs r JOIN rug_orders o ON o.id = r.order_id JOIN customers c ON c.id = o.customer_id
              WHERE r.status = 'taken' AND r.taken_by = :t ORDER BY r.taken_at, r.id",
            ['t' => $techId],
        );
    }

    /**
     * « J'ai déposé » : les tapis emportés passent « À l'atelier ».
     *
     * @param list<int> $rugIds
     */
    public function deposit(array $rugIds, ?int $userId = null, ?int $techId = null, bool $admin = false): int
    {
        $count = 0;
        $who = '';
        if ($techId !== null) {
            $t = $this->db->selectOne('SELECT first_name, last_name FROM technicians WHERE id = :id', ['id' => $techId]);
            $who = $t !== null ? trim($t['first_name'] . ' ' . $t['last_name']) : '';
        }
        foreach (array_unique(array_map('intval', $rugIds)) as $rid) {
            $r = $this->rug($rid);
            if ($r === null || $r['status'] !== 'taken' || (!$admin && $techId !== null && (int) $r['taken_by'] !== $techId)) {
                continue;
            }
            $this->db->run("UPDATE rugs SET status = 'atelier' WHERE id = :id AND status = 'taken'", ['id' => $rid]);
            $this->addEvent((int) $r['order_id'], $rid, 'deposited', 'Déposé à l\'atelier' . ($who !== '' ? ' par ' . $who : '') . ' : ' . $r['number'], $userId, $techId);
            $count++;
        }

        return $count;
    }

    public function setNote(int $orderId, string $note): void
    {
        $this->db->run('UPDATE rug_orders SET notes = :n WHERE id = :id', ['n' => trim($note) ?: null, 'id' => $orderId]);
    }

    // --- Cron ---------------------------------------------------------------------

    /** Relance du choix de retour, N jours après « prêts ». */
    public function remindReturnDue(): int
    {
        $days = max(1, $this->settings->int('rug.return_reminder_days', 3));
        $limit = Clock::nowUtc()->modify('-' . $days . ' days')->format('Y-m-d H:i:s');
        $n = 0;
        foreach ($this->db->select(
            "SELECT id FROM rug_orders WHERE status = 'open' AND ready_notified_at IS NOT NULL AND ready_notified_at <= :l
                AND ready_notified_at >= :since AND return_on IS NULL AND return_reminded_at IS NULL",
            ['l' => $limit, 'since' => \Keepnew\Notification\SendingPause::sentNotBefore($this->db, $days . ' days')],
        ) as $row) {
            $this->db->run('UPDATE rug_orders SET return_reminded_at = :n WHERE id = :id', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => (int) $row['id']]);
            $this->notify('rug_return_reminder', (int) $row['id']);
            $n++;
        }

        return $n;
    }

    public static function customerName(array $o): string
    {
        $n = trim((string) ($o['first_name'] ?? '') . ' ' . (string) ($o['last_name'] ?? ''));

        return $n !== '' ? $n : (string) ($o['company_name'] ?? '');
    }

    public static function place(array $o): string
    {
        if (($o['mode'] ?? '') === 'atelier') {
            return 'Dépôt à l\'atelier';
        }

        return trim(trim(($o['street'] ?? '') . ' ' . ($o['number'] ?? '')) . ', ' . trim(($o['postal_code'] ?? '') . ' ' . ($o['city'] ?? '')), ', ');
    }

    public static function size(array $r): string
    {
        $l = (int) ($r['length_cm'] ?? $r['announced_length_cm'] ?? 0);
        $w = (int) ($r['width_cm'] ?? $r['announced_width_cm'] ?? 0);

        return $l . ' × ' . $w . ' cm · ' . str_replace('.', ',', (string) round(RugPricing::m2($l, $w), 2)) . ' m²';
    }
}
