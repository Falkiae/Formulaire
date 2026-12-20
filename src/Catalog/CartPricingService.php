<?php

declare(strict_types=1);

namespace Keepnew\Catalog;

use Keepnew\Core\Database;
use Keepnew\Coupon\CouponService;
use Keepnew\Pricing\CartPricer;
use Keepnew\Pricing\CartQuote;
use Keepnew\Pricing\PricingRules;
use Keepnew\Rug\RugSettings;
use Keepnew\Support\Money;

/**
 * Tarification d'un panier depuis la base : charge les règles (settings /
 * duration_rules), résout chaque ligne (LineResolver) et applique le moteur
 * CartPricer, coupon compris. Point d'entrée métier du prix du panier.
 */
final class CartPricingService
{
    public function __construct(
        private readonly Database $db,
        private readonly LineResolver $resolver,
        private readonly CartPricer $pricer,
    ) {
    }

    /**
     * Calcule le devis d'un panier.
     *
     * Chaque ligne : ['service_id','mode','variant_id'?,'extra_ids'?,'quantity'?,'address_key'?].
     * L'`address_key` regroupe les prestations pour la remise cumul ; par défaut
     * on regroupe par mode (onsite / workshop), ce qui correspond à « à la même
     * adresse » (le client a une adresse, l'atelier en a une autre).
     *
     * @param list<array<string, mixed>> $lines
     */
    public function price(array $lines, ?string $couponCode = null, int $travelSurchargeCents = 0): CartQuote
    {
        $rules = $this->loadRules();

        $resolved = [];
        $rugLines = [];
        foreach ($lines as $line) {
            $mode = (string) ($line['mode'] ?? 'onsite');
            // Tapis : un prix par tapis selon ses dimensions (tarif du
            // simulateur), réglé au retour. Placés après les autres
            // prestations : la prestation du passage reste plein tarif.
            if (isset($line['rug_sizes'])) {
                $pricing = (new RugSettings($this->db))->pricing();
                $categoryId = $this->categoryId((int) $line['service_id']);
                $sizes = array_map(static fn (array $sz): array => [(int) $sz[0], (int) $sz[1]], (array) $line['rug_sizes']);
                usort($sizes, fn (array $a, array $b): int => $pricing->rugPrice($b[0], $b[1]) <=> $pricing->rugPrice($a[0], $a[1]));
                foreach ($sizes as [$l, $w]) {
                    $rugLines[] = [
                        'input' => [
                            // Le tarif tapis est TVAC ; le calcul du panier est HTVA.
                            'base_price_cents' => Money::removeVat($pricing->rugPrice($l, $w), $rules->vatRateBp),
                            'base_duration_min' => 0,
                            'base_label' => 'Tapis ' . $l . ' × ' . $w . ' cm',
                            'occupancy_duration_min' => 0,
                            'extras' => [],
                            'quantity' => 1,
                        ],
                        'address_key' => (string) ($line['address_key'] ?? $mode),
                        'deferred' => true,
                        'category_id' => $categoryId,
                    ];
                }
                continue;
            }
            $input = $this->resolver->resolve(
                (int) $line['service_id'],
                $mode,
                isset($line['variant_id']) && (int) $line['variant_id'] > 0 ? (int) $line['variant_id'] : null,
                array_map('intval', (array) ($line['extra_ids'] ?? [])),
                max(1, (int) ($line['quantity'] ?? 1)),
            );
            $resolved[] = [
                'input' => $input,
                'address_key' => (string) ($line['address_key'] ?? $mode),
                'category_id' => $this->categoryId((int) $line['service_id']),
            ];
        }
        $resolved = [...$resolved, ...$rugLines];

        $coupon = $couponCode !== null && $couponCode !== '' ? $this->loadCoupon($couponCode) : null;

        return $this->pricer->price($resolved, $rules, $coupon, $travelSurchargeCents);
    }

    /** @var array<int, int|null> */
    private array $categories = [];

    private function categoryId(int $serviceId): ?int
    {
        if (!array_key_exists($serviceId, $this->categories)) {
            $v = $this->db->scalar('SELECT category_id FROM services WHERE id = :id', ['id' => $serviceId]);
            $this->categories[$serviceId] = $v !== null ? (int) $v : null;
        }

        return $this->categories[$serviceId];
    }

    /**
     * Charge les règles de tarification depuis la configuration (jamais en dur).
     */
    private function loadRules(): PricingRules
    {
        $settings = [];
        foreach ($this->db->select("SELECT `key`, `value` FROM settings WHERE `group` IN ('pricing','finance')") as $row) {
            $settings[$row['key']] = $row['value'];
        }

        // Décote de durée : lue depuis duration_rules (type cumul_discount actif).
        $durationCumulBp = (int) ($this->db->scalar(
            "SELECT calc_value FROM duration_rules
             WHERE rule_type = 'cumul_discount' AND calc_type = 'percent' AND is_active = 1
             ORDER BY priority LIMIT 1",
        ) ?? 0);

        return new PricingRules(
            multiItemPercentBp: (int) ($settings['discount.multi_item_percent_bp'] ?? 1000),
            multiItemMinItems: (int) ($settings['discount.multi_item_min_items'] ?? 2),
            multiItemAppliesFromItem: 2,
            durationCumulPercentBp: $durationCumulBp,
            vatRateBp: (int) ($settings['finance.vat_rate_bp'] ?? 2100),
        );
    }

    /**
     * Charge un coupon valable (actif, dans sa fenêtre, quota non épuisé). Le
     * canal et la limite par client sont vérifiés à l'application du code et à
     * la réservation (CouponService::refusal).
     *
     * @return array{id:int, type:string, value:int, min_order_cents:int, category_ids:list<int>}|null
     */
    private function loadCoupon(string $code): ?array
    {
        $coupons = new CouponService($this->db);
        $coupon = $coupons->findByCode($code);
        if ($coupon === null || $coupons->refusal($coupon, 'admin') !== null) {
            return null;
        }

        return $coupons->forPricing($coupon);
    }

    /**
     * Habille un CartQuote pour l'affichage (montants formatés).
     *
     * @return array<string, mixed>
     */
    public function format(CartQuote $quote): array
    {
        $data = $quote->toArray();
        $data['lines_subtotal_formatted'] = Money::format($quote->linesSubtotalCents);
        $data['cumul_discount_formatted'] = Money::format($quote->cumulDiscountCents);
        $data['coupon_discount_formatted'] = Money::format($quote->couponDiscountCents);
        $data['travel_surcharge_formatted'] = Money::format($quote->travelSurchargeCents);
        $data['net_htva_formatted'] = Money::format($quote->netHtvaCents);
        $data['vat_formatted'] = Money::format($quote->vatCents);
        $data['total_tvac_formatted'] = Money::format($quote->totalTvacCents);

        return $data;
    }
}
