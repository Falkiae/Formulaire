<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Catalog\CartPricingService;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\LineResolver;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Coupon\CouponService;
use Keepnew\Pricing\PriceCalculator;
use Keepnew\Rug\RugPricing;
use Keepnew\Rug\RugSettings;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;
use Keepnew\Support\SchemaStatus;

/**
 * Panier persistant côté serveur (table `carts`), à token anonyme.
 *
 * Les prix/durées sont FIGÉS à l'ajout (snapshot), mais le devis affiché est
 * TOUJOURS recalculé par CartPricingService à partir du catalogue (source de
 * vérité). Un écart éventuel est ainsi détectable à la soumission finale.
 */
final class CartService
{
    /** Repli si le réglage `cart.expiry_days` est absent de la base. */
    private const EXPIRY_DAYS_DEFAULT = 7;

    public function __construct(
        private readonly Database $db,
        private readonly CatalogRepository $catalog,
        private readonly LineResolver $resolver,
        private readonly PriceCalculator $calculator,
        private readonly CartPricingService $pricing,
    ) {
        $this->utilities = new Utilities($db);
    }

    private readonly Utilities $utilities;

    /**
     * Durée de vie d'un panier, réglable depuis /admin/reglages. Le réglage
     * `cart.expiry_days` existait en base sans qu'aucun code ne le lise.
     */
    private function expiryDays(): int
    {
        $v = $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'cart.expiry_days'");

        return max(1, min(90, (int) ($v ?? self::EXPIRY_DAYS_DEFAULT)));
    }

    /** Crée un panier vide et renvoie son token. */
    public function create(): string
    {
        $token = bin2hex(random_bytes(20)); // 40 caractères
        $expires = Clock::nowUtc()->modify('+' . $this->expiryDays() . ' days')->format('Y-m-d H:i:s');

        $this->db->insert('carts', [
            'token' => $token,
            'status' => 'active',
            'expires_at' => $expires,
        ]);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrFail(string $token): array
    {
        $cart = $this->db->selectOne(
            "SELECT * FROM carts WHERE token = :t AND status = 'active'
               AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())",
            ['t' => $token],
        );
        if ($cart === null) {
            throw new NotFoundException('Panier introuvable ou expiré.');
        }

        return $cart;
    }

    /**
     * Ajoute une prestation au panier (prix/durée figés au moment de l'ajout).
     *
     * @param list<int> $extraIds
     */
    public function addItem(string $token, int $serviceId, string $mode, ?int $variantId, array $extraIds, int $quantity): int
    {
        $cart = $this->getOrFail($token);
        $service = $this->catalog->findService($serviceId);
        if ($service === null) {
            throw new NotFoundException('Prestation inconnue.');
        }
        if ((string) ($service['kind'] ?? 'standard') === 'rug') {
            throw new \InvalidArgumentException('Indiquez les dimensions de vos tapis.');
        }
        $this->assertSameMode((int) $cart['id'], $mode, $serviceId);

        // Résolution + calcul → snapshot de prix/durée et libellé.
        $input = $this->resolver->resolve($serviceId, $mode, $variantId, $extraIds, $quantity);
        $line = $this->calculator->calculateLine($input);

        $variantLabel = null;
        if ($variantId !== null) {
            $variant = $this->catalog->findVariant($variantId);
            $variantLabel = $variant['label'] ?? null;
        }

        return $this->db->transaction(function (Database $db) use ($cart, $serviceId, $mode, $variantId, $extraIds, $quantity, $line, $service, $variantLabel): int {
            $nextOrder = (int) $db->scalar('SELECT COALESCE(MAX(sort_order), -1) + 1 FROM cart_items WHERE cart_id = :c', ['c' => (int) $cart['id']]);

            $itemId = $db->insert('cart_items', [
                'cart_id' => (int) $cart['id'],
                'service_id' => $serviceId,
                'variant_id' => $variantId,
                'mode' => $mode,
                'quantity' => $quantity,
                'unit_price_cents' => $line->unitPriceCents,
                'unit_duration_min' => $line->unitDurationMin,
                'label_snapshot' => $service['name'] . ($variantLabel !== null ? ' — ' . $variantLabel : ''),
                'config_snapshot' => json_encode([
                    'mode' => $mode,
                    'variant' => $variantLabel,
                ], JSON_UNESCAPED_UNICODE),
                'sort_order' => $nextOrder,
            ]);

            // Extras figés.
            $available = [];
            foreach ($this->catalog->serviceExtras($serviceId) as $se) {
                $available[(int) $se['extra_id']] = $se;
            }
            foreach ($extraIds as $extraId) {
                if (isset($available[$extraId])) {
                    $se = $available[$extraId];
                    $db->insert('cart_item_extras', [
                        'cart_item_id' => $itemId,
                        'extra_id' => $extraId,
                        'unit_price_cents' => (int) $se['eff_price_cents'],
                        'unit_duration_min' => (int) $se['eff_duration_min'],
                        'label_snapshot' => $se['label'],
                    ]);
                }
            }

            $this->touch($db, (int) $cart['id']);

            return $itemId;
        });
    }

    /**
     * Un panier ne mélange pas domicile et atelier : une commande donne lieu à
     * UN rendez-vous. Le tunnel fait choisir le lieu à la première étape ;
     * cette vérification ferme la porte côté serveur.
     *
     * Une exception : un véhicule passé à l'atelier faute d'eau ou
     * d'électricité, alors que le reste se fait à domicile. Le client choisit
     * alors un rendez-vous pour chaque lieu et la commande donne deux
     * réservations.
     */
    private function assertSameMode(int $cartId, string $mode, ?int $serviceId = null): void
    {
        $lines = $this->db->select(
            'SELECT ci.service_id, ci.mode, s.booking_mode' . (SchemaStatus::hasColumn($this->db, 'services', 'kind') ? ', s.kind' : ", 'standard' AS kind") . '
               FROM cart_items ci JOIN services s ON s.id = ci.service_id WHERE ci.cart_id = :c',
            ['c' => $cartId],
        );
        if ($lines === [] || !in_array(true, array_map(static fn (array $l): bool => $l['mode'] !== $mode, $lines), true)) {
            return;
        }
        if ($serviceId !== null) {
            $lines[] = ['service_id' => $serviceId, 'mode' => $mode, 'kind' => 'standard',
                'booking_mode' => (string) $this->db->scalar('SELECT booking_mode FROM services WHERE id = :id', ['id' => $serviceId])];
        } else {
            $lines[] = ['service_id' => 0, 'mode' => $mode, 'kind' => 'rug', 'booking_mode' => 'instant'];
        }
        $refusal = $this->twoPlacesRefusal($lines);
        if ($refusal !== null) {
            throw new HttpException(422, $refusal);
        }
    }

    /**
     * Pourquoi ces lignes ne peuvent pas partager une commande (null = elles
     * le peuvent, ou elles se font toutes au même endroit).
     *
     * @param list<array<string, mixed>> $lines service_id, mode, kind, booking_mode
     */
    private function twoPlacesRefusal(array $lines): ?string
    {
        $workshop = array_filter($lines, static fn (array $l): bool => $l['mode'] === 'workshop');
        $onsite = array_filter($lines, static fn (array $l): bool => $l['mode'] === 'onsite');
        if ($workshop === [] || $onsite === []) {
            return null;
        }
        if (array_filter($onsite, static fn (array $l): bool => $l['kind'] !== 'rug') === []) {
            return 'Les tapis ne se combinent pas avec une prestation à l\'atelier. Terminez cette commande, puis passez-en une seconde.';
        }
        $vehicles = array_filter($workshop, fn (array $l): bool => $this->utilities->serviceNeeds((int) $l['service_id']));
        $quote = array_filter($lines, static fn (array $l): bool => $l['booking_mode'] === 'request');
        if (count($vehicles) !== count($workshop) || $quote !== []) {
            return 'Une même commande ne peut pas mélanger une prestation à domicile et une prestation en atelier. '
                . 'Terminez cette commande, puis passez-en une seconde pour l\'autre formule.';
        }

        return null;
    }

    // --- Eau et électricité ------------------------------------------------------------

    /** « Oui » : le client fournit l'eau et l'électricité (une fois par commande). */
    public function confirmUtilities(string $token): void
    {
        $cart = $this->getOrFail($token);
        if (Utilities::enabled($this->db)) {
            $this->db->run('UPDATE carts SET utilities_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $cart['id']]);
        }
    }

    /**
     * « Non » : les véhicules du panier passent à l'atelier, à son tarif. Ce
     * que l'atelier ne propose pas est retiré.
     */
    public function vehiclesToWorkshop(string $token): void
    {
        $cart = $this->getOrFail($token);
        $this->db->transaction(function (Database $db) use ($cart, $token): void {
            foreach ($this->lines($token) as $l) {
                if ($l['mode'] !== 'onsite' || isset($l['rug_sizes']) || !$this->utilities->serviceNeeds((int) $l['service_id'])) {
                    continue;
                }
                if ($this->catalog->serviceMode((int) $l['service_id'], 'workshop') === null) {
                    $db->run('DELETE FROM cart_items WHERE id = :id', ['id' => (int) $l['cart_item_id']]);
                    continue;
                }
                $line = $this->calculator->calculateLine($this->resolver->resolve((int) $l['service_id'], 'workshop', $l['variant_id'], $l['extra_ids'], (int) $l['quantity']));
                $db->run(
                    "UPDATE cart_items SET mode = 'workshop', unit_price_cents = :p, unit_duration_min = :d WHERE id = :id",
                    ['p' => $line->unitPriceCents, 'd' => $line->unitDurationMin, 'id' => (int) $l['cart_item_id']],
                );
            }
            if (Utilities::enabled($db)) {
                $db->run('UPDATE carts SET utilities_at = NULL WHERE id = :id', ['id' => (int) $cart['id']]);
            }
            $this->touch($db, (int) $cart['id']);
            $refusal = $this->mixRefusal($token);
            if ($refusal !== null) {
                throw new HttpException(422, $refusal);
            }
        });
    }

    /**
     * Ce que coûtent les véhicules du panier chez le client et à l'atelier
     * (TVAC), ou null si l'atelier ne les propose pas tous.
     *
     * @param list<array<string, mixed>> $lines
     * @return array{label:string, now_cents:int, then_cents:int}|null
     */
    private function workshopOffer(array $lines, int $vatBp): ?array
    {
        $names = [];
        $sum = ['onsite' => 0, 'workshop' => 0];
        foreach ($lines as $l) {
            if ($l['mode'] !== 'onsite' || isset($l['rug_sizes']) || !$this->utilities->serviceNeeds((int) $l['service_id'])) {
                continue;
            }
            if ($this->catalog->serviceMode((int) $l['service_id'], 'workshop') === null) {
                return null;
            }
            foreach (array_keys($sum) as $mode) {
                $line = $this->calculator->calculateLine($this->resolver->resolve((int) $l['service_id'], $mode, $l['variant_id'], $l['extra_ids'], (int) $l['quantity']));
                $sum[$mode] += Money::addVat($line->unitPriceCents * (int) $l['quantity'], $vatBp);
            }
            $names[(string) ($l['variant_id'] !== null
                ? $this->db->scalar('SELECT label FROM service_variants WHERE id = :id', ['id' => (int) $l['variant_id']])
                : $this->db->scalar('SELECT name FROM services WHERE id = :id', ['id' => (int) $l['service_id']]))] = true;
        }

        return $names === [] ? null : ['label' => implode(' + ', array_keys($names)), 'now_cents' => $sum['onsite'], 'then_cents' => $sum['workshop']];
    }

    /** Raison qui empêche de réserver ce panier tel quel, ou null. */
    public function mixRefusal(string $token): ?string
    {
        $cart = $this->getOrFail($token);

        return $this->twoPlacesRefusal($this->db->select(
            'SELECT ci.service_id, ci.mode, s.booking_mode' . (SchemaStatus::hasColumn($this->db, 'services', 'kind') ? ', s.kind' : ", 'standard' AS kind") . '
               FROM cart_items ci JOIN services s ON s.id = ci.service_id WHERE ci.cart_id = :c',
            ['c' => (int) $cart['id']],
        ));
    }

    public function updateItemQuantity(string $token, int $itemId, int $quantity): void
    {
        $cart = $this->getOrFail($token);
        $this->db->run(
            'UPDATE cart_items SET quantity = :q WHERE id = :id AND cart_id = :c',
            ['q' => max(1, $quantity), 'id' => $itemId, 'c' => (int) $cart['id']],
        );
        $this->touch($this->db, (int) $cart['id']);
    }

    public function removeItem(string $token, int $itemId): void
    {
        $cart = $this->getOrFail($token);
        $this->db->run('DELETE FROM cart_items WHERE id = :id AND cart_id = :c', ['id' => $itemId, 'c' => (int) $cart['id']]);
        $this->touch($this->db, (int) $cart['id']);
    }

    /**
     * Applique (ou retire) un code promo. Renvoie la raison du refus à montrer
     * au client, ou null si le code est appliqué.
     */
    public function setCoupon(string $token, ?string $code): ?string
    {
        $cart = $this->getOrFail($token);
        if ($code === null || trim($code) === '') {
            $this->db->run('UPDATE carts SET coupon_id = NULL WHERE id = :id', ['id' => (int) $cart['id']]);

            return null;
        }
        $coupons = new CouponService($this->db);
        $coupon = $coupons->findByCode($code);
        $reason = $coupons->refusal($coupon, 'form', $cart['email'] ?? null, $this->categoryIds((int) $cart['id']));
        if ($reason === null && $coupon !== null) {
            $lines = $this->lines($token);
            if ($lines !== []) {
                $quote = $this->pricing->price($lines);
                $reason = $coupons->minimumRefusal($coupon, Money::addVat($quote->linesSubtotalCents - $quote->cumulDiscountCents, $quote->vatRateBp));
            }
        }
        if ($reason !== null) {
            return $reason;
        }
        $this->db->run('UPDATE carts SET coupon_id = :cp WHERE id = :id', ['cp' => (int) $coupon['id'], 'id' => (int) $cart['id']]);

        return null;
    }

    /** Remise « prestations suivantes » (points de base), 0 si elle ne démarre pas à la 2ᵉ. */
    private function multiBp(): int
    {
        $bp = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'discount.multi_item_percent_bp'") ?? 1000);
        $min = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'discount.multi_item_min_items'") ?? 2);

        return $min <= 2 ? max(0, $bp) : 0;
    }

    /** @return list<int> catégories des prestations du panier */
    private function categoryIds(int $cartId): array
    {
        return array_map('intval', array_column($this->db->select(
            'SELECT DISTINCT s.category_id FROM cart_items ci JOIN services s ON s.id = ci.service_id WHERE ci.cart_id = :c AND s.category_id IS NOT NULL',
            ['c' => $cartId],
        ), 'category_id'));
    }

    // --- Tapis ----------------------------------------------------------------------

    /** Ligne « tapis » du panier (une seule, qui regroupe tous les tapis). */
    private function rugItem(int $cartId): ?array
    {
        if (!SchemaStatus::hasColumn($this->db, 'services', 'kind')) {
            return null;
        }

        return $this->db->selectOne(
            "SELECT ci.* FROM cart_items ci JOIN services s ON s.id = ci.service_id WHERE ci.cart_id = :c AND s.kind = 'rug' LIMIT 1",
            ['c' => $cartId],
        );
    }

    /** @return list<array{0:int, 1:int}> */
    public static function rugSizes(?string $configSnapshot): array
    {
        $cfg = json_decode((string) $configSnapshot, true);

        return array_values(array_map(
            static fn ($r): array => [(int) ($r[0] ?? 0), (int) ($r[1] ?? 0)],
            is_array($cfg) && is_array($cfg['rugs'] ?? null) ? $cfg['rugs'] : [],
        ));
    }

    /**
     * Ajoute des tapis (dimensions en cm) ou remplace ceux du panier
     * ($replace). Ils sont emportés pendant le passage à domicile, ou confiés
     * seuls (tournée ou dépôt à l'atelier) : jamais avec une prestation à
     * l'atelier.
     *
     * @param list<array<int|string, mixed>> $rugs [[longueur, largeur], …] ou [['length'=>…, 'width'=>…], …]
     */
    public function setRugs(string $token, array $rugs, bool $replace = false): int
    {
        $cart = $this->getOrFail($token);
        $service = SchemaStatus::hasColumn($this->db, 'services', 'kind')
            ? $this->db->selectOne("SELECT * FROM services WHERE kind = 'rug' AND is_active = 1 ORDER BY id LIMIT 1")
            : null;
        if ($service === null) {
            throw new NotFoundException('Le nettoyage de tapis n\'est pas disponible en ligne.');
        }
        $sizes = [];
        foreach ($rugs as $r) {
            $r = (array) $r;
            $l = (int) ($r['length'] ?? $r[0] ?? 0);
            $w = (int) ($r['width'] ?? $r[1] ?? 0);
            if ($l === 0 && $w === 0) {
                continue;
            }
            if ($l < 20 || $w < 20 || $l > 2000 || $w > 2000) {
                throw new \InvalidArgumentException('Indiquez la longueur et la largeur de chaque tapis, en cm (entre 20 et 2000).');
            }
            $sizes[] = [max($l, $w), min($l, $w)];
        }
        $existing = $this->rugItem((int) $cart['id']);
        if (!$replace && $existing !== null) {
            $sizes = [...self::rugSizes($existing['config_snapshot']), ...$sizes];
        }
        if ($sizes === []) {
            if ($existing !== null) {
                $this->removeItem($token, (int) $existing['id']);
            }
            throw new \InvalidArgumentException('Ajoutez au moins un tapis.');
        }
        if ($existing === null) {
            $this->assertSameMode((int) $cart['id'], 'onsite');
        }
        $pricing = (new RugSettings($this->db))->pricing();
        $sum = 0;
        $m2 = 0.0;
        foreach ($sizes as [$l, $w]) {
            $sum += $pricing->rugPrice($l, $w);
            $m2 += RugPricing::m2($l, $w);
        }
        $label = count($sizes) . ' tapis · ' . str_replace('.', ',', (string) round($m2, 1)) . ' m²';
        $config = json_encode(['mode' => 'onsite', 'rugs' => $sizes], JSON_UNESCAPED_UNICODE);

        return (int) $this->db->transaction(function (Database $db) use ($cart, $service, $existing, $sum, $label, $config): int {
            if ($existing !== null) {
                $db->run(
                    'UPDATE cart_items SET quantity = 1, unit_price_cents = :p, label_snapshot = :l, config_snapshot = :c WHERE id = :id',
                    ['p' => $sum, 'l' => $label, 'c' => $config, 'id' => (int) $existing['id']],
                );
                $id = (int) $existing['id'];
            } else {
                $id = $db->insert('cart_items', [
                    'cart_id' => (int) $cart['id'],
                    'service_id' => (int) $service['id'],
                    'mode' => 'onsite',
                    'quantity' => 1,
                    'unit_price_cents' => $sum,
                    'unit_duration_min' => 0,
                    'label_snapshot' => $label,
                    'config_snapshot' => $config,
                    'sort_order' => 1000,
                ]);
            }
            $this->touch($db, (int) $cart['id']);

            return $id;
        });
    }

    /**
     * Lignes du panier au format attendu par le moteur de prix / disponibilité.
     *
     * @return list<array<string, mixed>>
     */
    public function lines(string $token): array
    {
        $cart = $this->getOrFail($token);
        $items = $this->db->select('SELECT * FROM cart_items WHERE cart_id = :c ORDER BY sort_order', ['c' => (int) $cart['id']]);
        $lines = [];
        foreach ($items as $item) {
            $rugSizes = str_contains((string) $item['config_snapshot'], '"rugs"') ? self::rugSizes($item['config_snapshot']) : [];
            if ($rugSizes !== []) {
                $lines[] = [
                    'cart_item_id' => (int) $item['id'],
                    'service_id' => (int) $item['service_id'],
                    'mode' => $item['mode'],
                    'rug_sizes' => $rugSizes,
                    'quantity' => 1,
                    'address_key' => $item['mode'],
                ];
                continue;
            }
            $extraIds = array_map(
                static fn (array $r): int => (int) $r['extra_id'],
                $this->db->select('SELECT extra_id FROM cart_item_extras WHERE cart_item_id = :i', ['i' => (int) $item['id']]),
            );
            $lines[] = [
                'cart_item_id' => (int) $item['id'],
                'service_id' => (int) $item['service_id'],
                'mode' => $item['mode'],
                'variant_id' => $item['variant_id'] !== null ? (int) $item['variant_id'] : null,
                'extra_ids' => $extraIds,
                'quantity' => (int) $item['quantity'],
                'address_key' => $item['mode'], // regroupement cumul par mode
            ];
        }

        return $lines;
    }

    /**
     * Instantané complet du panier : lignes affichables + devis recalculé.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $token): array
    {
        $cart = $this->getOrFail($token);
        $lines = $this->lines($token);

        $couponCode = null;
        if ($cart['coupon_id'] !== null) {
            $couponCode = $this->db->scalar('SELECT code FROM coupons WHERE id = :id', ['id' => (int) $cart['coupon_id']]);
        }

        $items = $this->db->select(
            'SELECT ci.*, s.booking_mode FROM cart_items ci
             LEFT JOIN services s ON s.id = ci.service_id
             WHERE ci.cart_id = :c ORDER BY ci.sort_order',
            ['c' => (int) $cart['id']],
        );
        $displayItems = [];
        $requiresQuote = false;
        foreach ($items as $item) {
            $extras = $this->db->select('SELECT label_snapshot, unit_price_cents FROM cart_item_extras WHERE cart_item_id = :i', ['i' => (int) $item['id']]);
            $displayItems[] = [
                'id' => (int) $item['id'],
                'label' => $item['label_snapshot'],
                'mode' => $item['mode'],
                'quantity' => (int) $item['quantity'],
                'unit_price_cents' => (int) $item['unit_price_cents'],
                'unit_duration_min' => (int) $item['unit_duration_min'],
                'extras' => array_map(static fn (array $e): array => ['label' => $e['label_snapshot'], 'price_cents' => (int) $e['unit_price_cents']], $extras),
                'service_id' => (int) $item['service_id'],
                'booking_mode' => (string) ($item['booking_mode'] ?? 'instant'),
                // Véhicule qui demande l'eau et l'électricité chez le client.
                'vehicle' => $vehicle = $this->utilities->serviceNeeds((int) $item['service_id']),
                'needs_utilities' => $vehicle && $item['mode'] === 'onsite',
            ];
            $sizes = str_contains((string) $item['config_snapshot'], '"rugs"') ? self::rugSizes($item['config_snapshot']) : [];
            if ($sizes !== []) {
                $rugPricing ??= (new RugSettings($this->db))->pricing();
                $last = array_key_last($displayItems);
                $displayItems[$last]['kind'] = 'rug';
                $displayItems[$last]['rugs'] = array_map(static fn (array $sz): array => [
                    'length' => $sz[0], 'width' => $sz[1], 'm2' => round(RugPricing::m2($sz[0], $sz[1]), 2), 'price_cents' => $rugPricing->rugPrice($sz[0], $sz[1]),
                ], $sizes);
                $rugSizesAll = $sizes;
            }
            if (($item['booking_mode'] ?? 'instant') === 'request') {
                $requiresQuote = true;
            }
        }

        $quote = $lines !== [] ? $this->pricing->price($lines, $couponCode !== null ? (string) $couponCode : null) : null;
        $pricing = $quote !== null ? $this->pricing->format($quote) : null;

        // Tapis : estimation (payés au retour, au prix mesuré). Seuls dans le
        // panier, le client choisit ensuite une tournée ou le dépôt à
        // l'atelier (−20 €) ; le minimum de commande s'applique alors.
        $rugsBlock = null;
        if (isset($rugSizesAll, $rugPricing)) {
            $alone = count($displayItems) === 1;
            $multiBp = $this->multiBp();
            $couponParams = null;
            if ($cart['coupon_id'] !== null && $quote !== null && $quote->couponDiscountCents > 0) {
                $c = $this->db->selectOne('SELECT discount_type, discount_value FROM coupons WHERE id = :id', ['id' => (int) $cart['coupon_id']]);
                if ($c !== null) {
                    $couponParams = (string) $c['discount_type'] === 'percent'
                        ? ['type' => 'percent', 'value' => (int) $c['discount_value']]
                        : ['type' => 'fixed', 'value' => Money::discountTvac($quote->deferredCouponCents, $quote->vatRateBp)];
                }
            }
            $home = $rugPricing->order($rugSizesAll, 'home', $multiBp, $alone, $couponParams, $alone);
            $rugsBlock = [
                'count' => count($rugSizesAll),
                'alone' => $alone,
                'estimate_cents' => $home['total'],
                'multi_cents' => $home['multi'],
                'minimum_cents' => $home['minimum'],
                'coupon_cents' => $home['coupon'],
                'atelier_estimate_cents' => $alone ? $rugPricing->order($rugSizesAll, 'atelier', $multiBp, true, $couponParams, true)['total'] : null,
                'atelier_discount_cents' => $rugPricing->atelierDiscountCents(),
                'visit_extra_min' => (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'rug.visit_extra_min'") ?? 10),
            ];
        }

        $needsUtilities = $this->utilities->linesNeed($lines);

        return [
            'token' => $token,
            'item_count' => count($displayItems),
            'items' => $displayItems,
            // Une seule prestation sur devis suffit à faire de la commande une
            // DEMANDE : un seul créneau est choisi par commande, et on ne peut
            // pas réserver ferme une date pour un travail dont le prix et la
            // durée restent à confirmer.
            'requires_quote' => $requiresQuote,
            'coupon_code' => $couponCode,
            'pricing' => $pricing,
            'rugs' => $rugsBlock,
            'multi_percent' => $this->multiBp() / 100,
            // Véhicule à domicile : l'eau et l'électricité doivent être
            // confirmées avant de choisir une date.
            'needs_utilities' => $needsUtilities,
            'utilities_ok' => ($cart['utilities_at'] ?? null) !== null,
            'workshop_offer' => $needsUtilities && ($cart['utilities_at'] ?? null) === null && $quote !== null ? $this->workshopOffer($lines, $quote->vatRateBp) : null,
            // Domicile et atelier dans la même commande : un rendez-vous par lieu.
            'two_places' => count(array_unique(array_column($lines, 'mode'))) > 1,
            'blocked' => $this->mixRefusal($token),
        ];
    }

    /**
     * Coordonnées saisies à l'étape « Coordonnées », avant la fin de la
     * réservation : elles permettent UNE relance si le client s'arrête là
     * (NotificationService::remindAbandonedCarts()). Chaque saisie repousse
     * le délai de relance : on ne relance pas quelqu'un en train de taper.
     *
     * @return bool false si l'adresse e-mail n'est pas valide ou le prénom contient un lien (rien n'est enregistré)
     */
    public function captureContact(string $token, string $email, string $firstName, string $phone, string $postal): bool
    {
        $email = mb_strtolower(trim($email));
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 190) {
            return false;
        }
        // Un lien dans le prénom serait repris dans l'e-mail de relance.
        if (\Keepnew\Security\AbuseGuard::hasLink($firstName)) {
            return false;
        }
        $cart = $this->getOrFail($token);
        $postal = preg_match('/^\d{4}$/', trim($postal)) === 1 ? trim($postal) : null;
        $this->db->run(
            'UPDATE carts SET email = :e, first_name = :f, phone = :p, postal_code = COALESCE(:pc, postal_code),
                    contact_captured_at = UTC_TIMESTAMP()
              WHERE id = :id',
            [
                'e' => $email,
                'f' => mb_substr(trim($firstName), 0, 100) ?: null,
                'p' => mb_substr(trim($phone), 0, 40) ?: null,
                'pc' => $postal,
                'id' => (int) $cart['id'],
            ],
        );
        $this->touch($this->db, (int) $cart['id']);

        return true;
    }

    /** Durée de conservation des coordonnées d'un panier (RGPD). */
    public const CONTACT_RETENTION_DAYS = 7;

    /**
     * Efface les coordonnées laissées dans les paniers (e-mail, prénom,
     * téléphone) une fois qu'elles ne servent plus : 7 jours après la relance,
     * ou 7 jours après leur saisie si aucune relance n'est partie. C'est aussi
     * la durée de vie du lien de reprise. Une personne qui a réservé est
     * devenue cliente : ses coordonnées vivent dans sa fiche, la copie du
     * panier part de la même façon.
     *
     * Efface aussi l'adresse e-mail du journal des relances et les événements
     * Brevo restés en file pour un prospect.
     *
     * @return int nombre de paniers effacés
     */
    public function forgetStaleContacts(?\DateTimeImmutable $now = null): int
    {
        $now ??= Clock::nowUtc();
        $cutoff = $now->modify('-' . self::CONTACT_RETENTION_DAYS . ' days')->format('Y-m-d H:i:s');
        $ids = array_map('intval', array_column($this->db->select(
            'SELECT id FROM carts
              WHERE (email IS NOT NULL OR first_name IS NOT NULL OR phone IS NOT NULL)
                AND COALESCE(reminded_at, contact_captured_at, updated_at) < :cutoff
              LIMIT 500',
            ['cutoff' => $cutoff],
        ), 'id'));
        if ($ids === []) {
            return 0;
        }
        $in = implode(',', $ids);
        $this->db->run("UPDATE carts SET email = NULL, first_name = NULL, phone = NULL WHERE id IN ({$in})");
        $this->db->run(
            "UPDATE notifications_log SET recipient = 'effacé (RGPD)'
              WHERE cart_id IN ({$in}) AND booking_id IS NULL",
        );
        $this->db->run("DELETE FROM brevo_sync_queue WHERE kind = 'event' AND customer_id IS NULL");

        return count($ids);
    }

    /**
     * Ce qu'il faut au tunnel pour reprendre un panier depuis le lien de la
     * relance : le contenu, le code postal et les coordonnées déjà saisies.
     *
     * @return array<string, mixed>
     */
    public function resume(string $token): array
    {
        $cart = $this->getOrFail($token);

        return [
            'cart' => $this->snapshot($token),
            'postal_code' => $cart['postal_code'],
            'contact' => [
                'first_name' => (string) ($cart['first_name'] ?? ''),
                'email' => (string) ($cart['email'] ?? ''),
                'phone' => (string) ($cart['phone'] ?? ''),
            ],
        ];
    }

    /**
     * Activité sur le panier : la durée de vie (`cart.expiry_days`) repart de
     * maintenant. Un panier n'expire donc qu'après N jours sans y toucher.
     */
    private function touch(Database $db, int $cartId): void
    {
        $db->run(
            'UPDATE carts SET updated_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP() + INTERVAL :d DAY WHERE id = :id',
            ['id' => $cartId, 'd' => $this->expiryDays()],
        );
    }
}
