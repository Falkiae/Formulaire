<?php

declare(strict_types=1);

namespace Keepnew\Coupon;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Codes promo : vérification (dates, quota, par client, canal, services),
 * utilisations (comptées à la réservation, libérées à l'annulation), écran
 * d'administration et suivi.
 *
 * Montants : TVAC, comme les prix du catalogue (ce que voit le client). Un
 * pourcentage est stocké en points de base (10 % = 1000).
 */
final class CouponService
{
    public function __construct(private readonly Database $db)
    {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'coupons', 'channel');
    }

    public static function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', trim($code)));
    }

    // --- Lecture ----------------------------------------------------------------

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        $c = $this->db->selectOne('SELECT * FROM coupons WHERE id = :id', ['id' => $id]);

        return $c === null ? null : $c + ['category_ids' => $this->categoryIds($id)];
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        $code = self::normalize($code);
        if ($code === '') {
            return null;
        }
        $c = $this->db->selectOne('SELECT * FROM coupons WHERE code = :c', ['c' => $code]);

        return $c === null ? null : $c + ['category_ids' => $this->categoryIds((int) $c['id'])];
    }

    /** @return list<int> */
    public function categoryIds(int $couponId): array
    {
        if (!self::enabled($this->db)) {
            return [];
        }

        return array_map('intval', array_column(
            $this->db->select('SELECT category_id FROM coupon_categories WHERE coupon_id = :c ORDER BY category_id', ['c' => $couponId]),
            'category_id',
        ));
    }

    /**
     * Catégories proposées pour limiter un code (celles qui ont au moins un
     * service actif), dans l'ordre du catalogue.
     *
     * @return list<array{id:int, name:string}>
     */
    public function categories(): array
    {
        return array_map(
            static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']],
            $this->db->select(
                'SELECT c.id, c.name FROM service_categories c
                  WHERE c.is_visible = 1 AND EXISTS (SELECT 1 FROM services s WHERE s.category_id = c.id AND s.is_active = 1)
                  ORDER BY c.sort_order, c.name',
            ),
        );
    }

    /**
     * Le code au format du moteur de prix (CartPricer).
     *
     * @param array<string, mixed> $coupon
     * @return array{id:int, type:string, value:int, min_order_cents:int, category_ids:list<int>}
     */
    public function forPricing(array $coupon): array
    {
        return [
            'id' => (int) $coupon['id'],
            'type' => (string) $coupon['discount_type'],
            'value' => (int) $coupon['discount_value'],
            'min_order_cents' => (int) $coupon['min_order_cents'],
            'category_ids' => array_map('intval', (array) ($coupon['category_ids'] ?? $this->categoryIds((int) $coupon['id']))),
        ];
    }

    // --- Vérification -----------------------------------------------------------

    /**
     * Raison pour laquelle le code ne peut pas être utilisé, ou null s'il est bon.
     * Les messages sont ceux que voit le client (formulaire) ou l'équipe (admin).
     *
     * @param array<string, mixed>|null $coupon
     * @param list<int>|null $cartCategoryIds catégories présentes dans le panier (null = ne pas vérifier)
     */
    public function refusal(?array $coupon, string $channel = 'form', ?string $email = null, ?array $cartCategoryIds = null, ?int $ignoreBookingId = null, ?int $ignoreRugOrderId = null): ?string
    {
        if ($coupon === null || (int) $coupon['is_active'] !== 1) {
            return 'Ce code n\'existe pas ou n\'est plus actif.';
        }
        if ($channel === 'form' && ($coupon['channel'] ?? 'all') === 'admin') {
            return 'Ce code n\'existe pas ou n\'est plus actif.';
        }
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        if ($coupon['starts_at'] !== null && (string) $coupon['starts_at'] > $now) {
            return 'Ce code n\'est valable qu\'à partir du ' . $this->day((string) $coupon['starts_at']) . '.';
        }
        if ($coupon['ends_at'] !== null && (string) $coupon['ends_at'] < $now) {
            return 'Ce code a expiré le ' . $this->day((string) $coupon['ends_at']) . '.';
        }
        $id = (int) $coupon['id'];
        if ($coupon['max_redemptions'] !== null && $this->usedCount($id, null, $ignoreBookingId, $ignoreRugOrderId) >= (int) $coupon['max_redemptions']) {
            return 'Ce code a déjà été utilisé le nombre de fois prévu.';
        }
        $email = $email !== null ? strtolower(trim($email)) : '';
        if ($email !== '' && $coupon['per_customer_limit'] !== null
            && $this->usedCount($id, $email, $ignoreBookingId, $ignoreRugOrderId) >= (int) $coupon['per_customer_limit']) {
            return (int) $coupon['per_customer_limit'] === 1
                ? 'Vous avez déjà utilisé ce code.'
                : 'Vous avez déjà utilisé ce code ' . (int) $coupon['per_customer_limit'] . ' fois.';
        }
        $categories = array_map('intval', (array) ($coupon['category_ids'] ?? []));
        if ($categories !== [] && $cartCategoryIds !== null && array_intersect($categories, $cartCategoryIds) === []) {
            return 'Ce code n\'est valable que pour ' . $this->categoryLabel($categories) . '.';
        }

        return null;
    }

    /** Raison liée au montant : commande minimum non atteinte (montants TVAC). */
    public function minimumRefusal(array $coupon, int $orderTvacCents): ?string
    {
        $min = (int) $coupon['min_order_cents'];

        return $min > 0 && $orderTvacCents < $min
            ? 'Ce code s\'applique dès ' . Money::format($min) . ' de commande.'
            : null;
    }

    private function usedCount(int $couponId, ?string $email, ?int $ignoreBookingId, ?int $ignoreRugOrderId): int
    {
        if (!self::enabled($this->db)) {
            return 0;
        }
        $sql = 'SELECT COUNT(*) FROM coupon_redemptions WHERE coupon_id = :c AND released_at IS NULL';
        $params = ['c' => $couponId];
        if ($email !== null) {
            $sql .= ' AND email = :e';
            $params['e'] = $email;
        }
        if ($ignoreBookingId !== null) {
            $sql .= ' AND (booking_id IS NULL OR booking_id <> :b)';
            $params['b'] = $ignoreBookingId;
        }
        if ($ignoreRugOrderId !== null) {
            $sql .= ' AND (rug_order_id IS NULL OR rug_order_id <> :r)';
            $params['r'] = $ignoreRugOrderId;
        }

        return (int) $this->db->scalar($sql, $params);
    }

    /** « les tapis », « les canapés et les matelas »… */
    public function categoryLabel(array $categoryIds): string
    {
        if ($categoryIds === []) {
            return 'tous les services';
        }
        $in = implode(',', array_map('intval', $categoryIds));
        $names = array_map(
            static fn (array $r): string => 'les ' . mb_strtolower((string) $r['name']),
            $this->db->select("SELECT name FROM service_categories WHERE id IN ({$in}) ORDER BY sort_order, name"),
        );
        if (count($names) <= 1) {
            return $names[0] ?? 'certains services';
        }
        $last = array_pop($names);

        return implode(', ', $names) . ' et ' . $last;
    }

    private function day(string $utc): string
    {
        return DateFmt::long(Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d'), false);
    }

    // --- Utilisations -------------------------------------------------------------

    /**
     * Enregistre une utilisation (réservation confirmée ou commande de tapis).
     * Une seule utilisation par réservation : un nouvel appel la remplace.
     */
    public function redeem(int $couponId, ?int $bookingId, ?int $rugOrderId, ?int $customerId, ?string $email, int $discountTvacCents, string $source = 'form', bool $forced = false, ?int $userId = null): void
    {
        if (!self::enabled($this->db)) {
            return;
        }
        $email = $email !== null && trim($email) !== '' ? strtolower(trim($email)) : null;
        $newCustomer = 0;
        if ($customerId !== null) {
            $before = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM bookings WHERE customer_id = :c AND status <> 'cancelled'"
                . ($bookingId !== null ? ' AND id <> :b' : ''),
                ['c' => $customerId] + ($bookingId !== null ? ['b' => $bookingId] : []),
            );
            $newCustomer = $before === 0 ? 1 : 0;
        }
        $this->db->transaction(function (Database $db) use ($couponId, $bookingId, $rugOrderId, $customerId, $email, $discountTvacCents, $source, $forced, $userId, $newCustomer): void {
            if ($bookingId !== null) {
                $db->run('UPDATE coupon_redemptions SET released_at = :n WHERE booking_id = :b AND released_at IS NULL', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'b' => $bookingId]);
            } elseif ($rugOrderId !== null) {
                $db->run('UPDATE coupon_redemptions SET released_at = :n WHERE rug_order_id = :r AND booking_id IS NULL AND released_at IS NULL', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'r' => $rugOrderId]);
            }
            $db->insert('coupon_redemptions', [
                'coupon_id' => $couponId,
                'booking_id' => $bookingId,
                'rug_order_id' => $rugOrderId,
                'customer_id' => $customerId,
                'email' => $email,
                'discount_cents' => max(0, $discountTvacCents),
                'source' => $source === 'admin' ? 'admin' : 'form',
                'forced' => $forced ? 1 : 0,
                'new_customer' => $newCustomer,
                'user_id' => $userId,
            ]);
        });
        $this->refreshCounts();
    }

    /** Annulation d'une réservation : son utilisation ne compte plus. */
    public function releaseForBooking(int $bookingId): void
    {
        if (!self::enabled($this->db)) {
            return;
        }
        $this->db->run('UPDATE coupon_redemptions SET released_at = :n WHERE booking_id = :b AND released_at IS NULL', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'b' => $bookingId]);
        $this->refreshCounts();
    }

    public function releaseForRugOrder(int $rugOrderId): void
    {
        if (!self::enabled($this->db)) {
            return;
        }
        $this->db->run('UPDATE coupon_redemptions SET released_at = :n WHERE rug_order_id = :r AND booking_id IS NULL AND released_at IS NULL', ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'r' => $rugOrderId]);
        $this->refreshCounts();
    }

    /** Met à jour la remise d'une utilisation (tapis remesurés). */
    public function updateDiscount(?int $bookingId, ?int $rugOrderId, int $discountTvacCents): void
    {
        if (!self::enabled($this->db) || ($bookingId === null && $rugOrderId === null)) {
            return;
        }
        if ($bookingId !== null) {
            $this->db->run('UPDATE coupon_redemptions SET discount_cents = :d WHERE booking_id = :b AND released_at IS NULL', ['d' => max(0, $discountTvacCents), 'b' => $bookingId]);
        } else {
            $this->db->run('UPDATE coupon_redemptions SET discount_cents = :d WHERE rug_order_id = :r AND booking_id IS NULL AND released_at IS NULL', ['d' => max(0, $discountTvacCents), 'r' => $rugOrderId]);
        }
    }

    /** Recompte les utilisations de chaque code. */
    public function refreshCounts(): void
    {
        $this->db->run('UPDATE coupons c SET redeemed_count = (SELECT COUNT(*) FROM coupon_redemptions r WHERE r.coupon_id = c.id AND r.released_at IS NULL)');
    }

    // --- Administration -----------------------------------------------------------

    /**
     * Liste : codes avec utilisations, CA généré (payé) et statut.
     *
     * @return list<array<string, mixed>>
     */
    public function list(string $filter = 'active'): array
    {
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $where = match ($filter) {
            'ended' => "WHERE (c.is_active = 0 OR (c.ends_at IS NOT NULL AND c.ends_at < :now) OR (c.max_redemptions IS NOT NULL AND c.redeemed_count >= c.max_redemptions))",
            'all' => 'WHERE :now = :now',
            default => "WHERE c.is_active = 1 AND (c.ends_at IS NULL OR c.ends_at >= :now) AND (c.max_redemptions IS NULL OR c.redeemed_count < c.max_redemptions)",
        };
        $rows = $this->db->select("SELECT c.* FROM coupons c {$where} ORDER BY c.is_active DESC, c.created_at DESC", ['now' => $now]);
        $winback = (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'winback.coupon_code'") ?? '');
        foreach ($rows as &$r) {
            $r['category_ids'] = $this->categoryIds((int) $r['id']);
            $r['scope_label'] = $r['category_ids'] === [] ? 'Tous les services' : ucfirst(str_replace('les ', '', $this->categoryLabel($r['category_ids'])));
            $r['revenue_cents'] = $this->revenue((int) $r['id']);
            $r['status'] = $this->status($r, $now);
            $r['winback'] = $winback !== '' && strcasecmp($winback, (string) $r['code']) === 0;
        }
        unset($r);

        return $rows;
    }

    /** active | ended | scheduled | inactive */
    public function status(array $c, ?string $now = null): string
    {
        $now ??= Clock::nowUtc()->format('Y-m-d H:i:s');
        if ((int) $c['is_active'] !== 1) {
            return 'inactive';
        }
        if (($c['ends_at'] !== null && (string) $c['ends_at'] < $now)
            || ($c['max_redemptions'] !== null && (int) $c['redeemed_count'] >= (int) $c['max_redemptions'])) {
            return 'ended';
        }
        if ($c['starts_at'] !== null && (string) $c['starts_at'] > $now) {
            return 'scheduled';
        }

        return 'active';
    }

    /** Remise affichée : « −10 % » ou « −15 € ». */
    public static function discountLabel(array $c): string
    {
        return (string) $c['discount_type'] === 'percent'
            ? '−' . rtrim(rtrim(number_format(((int) $c['discount_value']) / 100, 2, ',', ''), '0'), ',') . ' %'
            : '−' . Money::format((int) $c['discount_value']);
    }

    /**
     * Crée ou modifie un code.
     *
     * $in : code, label, discount_type, value (« 10 » ou « 15,50 »), min_order (€),
     * scope (all|categories), category_ids[], starts_on, ends_on (AAAA-MM-JJ),
     * max_redemptions, per_customer_limit, channel (all|admin), is_active.
     */
    public function save(?int $id, array $in): int
    {
        $errors = [];
        $code = self::normalize((string) ($in['code'] ?? ''));
        if ($code === '' || preg_match('/^[A-Z0-9_-]{3,40}$/', $code) !== 1) {
            $errors['code'] = 'Le code : 3 à 40 lettres ou chiffres, sans espace (ex. RETOUR10).';
        } elseif ($this->db->scalar('SELECT id FROM coupons WHERE code = :c AND id <> :id', ['c' => $code, 'id' => (int) $id]) !== null) {
            $errors['code'] = 'Ce code existe déjà.';
        }
        $type = ($in['discount_type'] ?? 'percent') === 'fixed' ? 'fixed' : 'percent';
        $raw = (float) str_replace([',', ' ', '€', '%'], ['.', '', '', ''], (string) ($in['value'] ?? ''));
        $value = $type === 'percent' ? (int) round($raw * 100) : (int) round($raw * 100);
        if ($value <= 0 || ($type === 'percent' && $value > 10000)) {
            $errors['value'] = $type === 'percent' ? 'Indiquez une remise entre 1 et 100 %.' : 'Indiquez le montant de la remise.';
        }
        $min = (int) round((float) str_replace([',', ' ', '€'], ['.', '', ''], (string) ($in['min_order'] ?? '0')) * 100);
        $starts = $this->dateOrNull((string) ($in['starts_on'] ?? ''), false);
        $ends = $this->dateOrNull((string) ($in['ends_on'] ?? ''), true);
        if (($in['starts_on'] ?? '') !== '' && $starts === null) {
            $errors['starts_on'] = 'Date de début invalide.';
        }
        if (($in['ends_on'] ?? '') !== '' && $ends === null) {
            $errors['ends_on'] = 'Date de fin invalide.';
        }
        if ($starts !== null && $ends !== null && $ends < $starts) {
            $errors['ends_on'] = 'La fin doit suivre le début.';
        }
        $maxTotal = trim((string) ($in['max_redemptions'] ?? '')) === '' ? null : max(1, (int) $in['max_redemptions']);
        $perCustomer = trim((string) ($in['per_customer_limit'] ?? '')) === '' ? null : max(1, (int) $in['per_customer_limit']);
        $categoryIds = ($in['scope'] ?? 'all') === 'categories'
            ? array_values(array_unique(array_filter(array_map('intval', (array) ($in['category_ids'] ?? [])))))
            : [];
        if (($in['scope'] ?? 'all') === 'categories' && $categoryIds === []) {
            $errors['category_ids'] = 'Choisissez au moins un service, ou « Tous les services ».';
        }
        if ($errors !== []) {
            throw new ValidationException($errors, (string) reset($errors));
        }

        $row = [
            'code' => $code,
            'label' => mb_substr(trim((string) ($in['label'] ?? '')), 0, 190) ?: null,
            'discount_type' => $type,
            'discount_value' => $value,
            'min_order_cents' => max(0, $min),
            'max_redemptions' => $maxTotal,
            'per_customer_limit' => $perCustomer,
            'starts_at' => $starts,
            'ends_at' => $ends,
            'is_active' => !empty($in['is_active']) ? 1 : 0,
            'channel' => ($in['channel'] ?? 'all') === 'admin' ? 'admin' : 'all',
        ];

        return (int) $this->db->transaction(function (Database $db) use ($id, $row, $categoryIds): int {
            if ($id !== null) {
                if ($db->scalar('SELECT id FROM coupons WHERE id = :id', ['id' => $id]) === null) {
                    throw new NotFoundException('Code introuvable.');
                }
                $sets = implode(', ', array_map(static fn (string $k): string => "`{$k}` = :{$k}", array_keys($row)));
                $db->run("UPDATE coupons SET {$sets} WHERE id = :id", $row + ['id' => $id]);
            } else {
                $id = $db->insert('coupons', $row);
            }
            $db->run('DELETE FROM coupon_categories WHERE coupon_id = :c', ['c' => $id]);
            foreach ($categoryIds as $cat) {
                $db->insert('coupon_categories', ['coupon_id' => $id, 'category_id' => $cat]);
            }

            return $id;
        });
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->run('UPDATE coupons SET is_active = :a WHERE id = :id', ['a' => $active ? 1 : 0, 'id' => $id]);
    }

    /** Début (00:00) ou fin (23:59:59) d'une date locale, en UTC. */
    private function dateOrNull(string $ymd, bool $endOfDay): ?string
    {
        $ymd = trim($ymd);
        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', $ymd, $m) === 1) {
            $ymd = $m[3] . '-' . $m[2] . '-' . $m[1];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $ymd) !== 1 || !checkdate((int) substr($ymd, 5, 2), (int) substr($ymd, 8, 2), (int) substr($ymd, 0, 4))) {
            return null;
        }

        return Clock::fromDisplay($ymd . ($endOfDay ? ' 23:59:59' : ' 00:00:00'))->format('Y-m-d H:i:s');
    }

    /** Date locale AAAA-MM-JJ d'une borne UTC (pour le formulaire). */
    public static function localDate(?string $utc): string
    {
        return $utc === null || $utc === '' ? '' : Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d');
    }

    /**
     * Chiffres du code : utilisations, CA généré (payé), remises accordées,
     * nouveaux clients.
     *
     * @return array{uses:int, revenue:int, discounts:int, new_customers:int}
     */
    public function stats(int $id): array
    {
        $r = $this->db->selectOne(
            'SELECT COUNT(*) AS uses, COALESCE(SUM(discount_cents), 0) AS discounts, COALESCE(SUM(new_customer), 0) AS newc
               FROM coupon_redemptions WHERE coupon_id = :c AND released_at IS NULL',
            ['c' => $id],
        ) ?? [];

        return [
            'uses' => (int) ($r['uses'] ?? 0),
            'revenue' => $this->revenue($id),
            'discounts' => (int) ($r['discounts'] ?? 0),
            'new_customers' => (int) ($r['newc'] ?? 0),
        ];
    }

    /** CA généré : montants PAYÉS des réservations et commandes de tapis du code. */
    private function revenue(int $couponId): int
    {
        if (!self::enabled($this->db)) {
            return 0;
        }
        $bookings = (int) $this->db->scalar(
            "SELECT COALESCE(SUM(b.total_cents), 0) FROM coupon_redemptions r JOIN bookings b ON b.id = r.booking_id
              WHERE r.coupon_id = :c AND r.released_at IS NULL AND b.payment_status = 'paid'",
            ['c' => $couponId],
        );
        $rugs = (int) $this->db->scalar(
            "SELECT COALESCE(SUM(o.total_cents + o.fee_cents), 0) FROM rug_orders o
              WHERE o.coupon_id = :c AND o.status = 'returned'
                AND EXISTS (SELECT 1 FROM coupon_redemptions r WHERE r.coupon_id = :c2 AND r.released_at IS NULL
                             AND (r.rug_order_id = o.id OR r.booking_id = o.visit_booking_id))",
            ['c' => $couponId, 'c2' => $couponId],
        );

        return $bookings + $rugs;
    }

    /**
     * Réservations et commandes de tapis qui ont utilisé le code.
     *
     * @return list<array<string, mixed>>
     */
    public function uses(int $id): array
    {
        if (!self::enabled($this->db)) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT r.*, b.reference, b.total_cents AS booking_total, b.payment_status, b.status AS booking_status,
                    TRIM(CONCAT(COALESCE(c.first_name, ''), ' ', COALESCE(c.last_name, ''))) AS customer, c.company_name,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.booking_id = r.booking_id) AS items,
                    o.id AS rug_id, o.total_cents AS rug_total, o.status AS rug_status,
                    (SELECT COUNT(*) FROM rugs rr WHERE rr.order_id = o.id AND rr.status <> 'cancelled') AS rug_count,
                    TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name
               FROM coupon_redemptions r
               LEFT JOIN bookings b ON b.id = r.booking_id
               LEFT JOIN rug_orders o ON o.id = COALESCE(r.rug_order_id, (SELECT ro.id FROM rug_orders ro WHERE ro.visit_booking_id = r.booking_id LIMIT 1))
               LEFT JOIN customers c ON c.id = r.customer_id
               LEFT JOIN users u ON u.id = r.user_id
              WHERE r.coupon_id = :c AND r.released_at IS NULL
              ORDER BY r.created_at DESC",
            ['c' => $id],
        );
        foreach ($rows as &$r) {
            $parts = [];
            if (($r['items'] ?? '') !== '') {
                $parts[] = (string) $r['items'];
            }
            if ((int) ($r['rug_count'] ?? 0) > 0) {
                $parts[] = (int) $r['rug_count'] . ' tapis';
            }
            $r['label'] = implode(' + ', $parts) ?: '—';
            $paid = 0;
            if ($r['booking_id'] !== null && ($r['payment_status'] ?? '') === 'paid') {
                $paid += (int) $r['booking_total'];
            }
            if ($r['rug_id'] !== null && ($r['rug_status'] ?? '') === 'returned') {
                $paid += (int) $r['rug_total'];
            }
            $r['paid_cents'] = $paid;
            $r['pending'] = $paid === 0;
        }
        unset($r);

        return $rows;
    }

    public function csv(int $id): string
    {
        $c = $this->find($id);
        if ($c === null) {
            throw new NotFoundException('Code introuvable.');
        }
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Code', 'Réservé le', 'Client', 'Référence', 'Prestations', 'Payé (€)', 'Remise du code (€)', 'Origine', 'Nouveau client'], ';');
        foreach ($this->uses($id) as $u) {
            fputcsv($out, [
                (string) $c['code'],
                Clock::format(new \DateTimeImmutable((string) $u['created_at'], new \DateTimeZone('UTC')), 'd/m/Y'),
                trim((string) ($u['company_name'] ?: $u['customer'])),
                (string) ($u['reference'] ?? ''),
                (string) $u['label'],
                number_format(((int) $u['paid_cents']) / 100, 2, ',', ''),
                number_format(((int) $u['discount_cents']) / 100, 2, ',', ''),
                $u['source'] === 'admin' ? ((int) $u['forced'] === 1 ? 'Admin (forcé)' : 'Admin') : 'Formulaire',
                (int) $u['new_customer'] === 1 ? 'Oui' : 'Non',
            ], ';');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }
}
