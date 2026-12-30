<?php

declare(strict_types=1);

namespace Keepnew\Pricing;

/**
 * Devis complet d'un panier : lignes détaillées + totaux agrégés.
 *
 * Montants en centimes. La base taxable nette (net_htva) = sous-total des lignes
 * − remise cumul − coupon + supplément déplacement. La TVA s'applique dessus.
 */
final readonly class CartQuote
{
    /**
     * @param list<array{line:LineQuote, address_key:string}> $lines
     */
    public function __construct(
        public array $lines,
        public int $linesSubtotalCents,
        public int $cumulDiscountCents,
        public int $couponDiscountCents,
        public int $travelSurchargeCents,
        public int $netHtvaCents,
        public int $vatRateBp,
        public int $vatCents,
        public int $totalTvacCents,
        public int $totalActiveDurationMin,
        // Part réglée plus tard (tapis, payés au retour au prix mesuré), TVAC.
        public int $deferredSubtotalCents = 0,
        public int $deferredCumulCents = 0,
        public int $deferredCouponCents = 0,
        private ?array $dueNow = null,
        /** @var array<string, self> un devis par lieu, quand la commande en a deux */
        private array $byPlace = [],
    ) {
    }

    /**
     * Part d'un lieu (domicile, atelier) d'une commande à deux lieux : ses
     * lignes, sa remise, sa part du code promo. Les parts retombent
     * exactement sur le total affiché. Un seul lieu : le devis entier.
     */
    public function place(string $addressKey): self
    {
        return $this->byPlace[$addressKey] ?? $this;
    }

    public function totalDiscountCents(): int
    {
        return $this->cumulDiscountCents + $this->couponDiscountCents;
    }

    public function hasDeferred(): bool
    {
        return $this->deferredSubtotalCents > 0;
    }

    /** Estimation TVAC de la part réglée plus tard (tapis). */
    public function deferredTvacCents(): int
    {
        if (!$this->hasDeferred()) {
            return 0;
        }

        return \Keepnew\Support\Money::totalsFromTvacLines(
            [$this->deferredSubtotalCents, -$this->deferredCumulCents, -$this->deferredCouponCents],
            $this->vatRateBp,
        )['total'];
    }

    /**
     * Ce qui est dû au passage (sans les tapis) : sous-total, remise, part du
     * code promo, TVA et total, au format des colonnes de `bookings`.
     *
     * @return array{subtotal:int, discount:int, coupon:int, vat:int, total:int}
     */
    public function dueNow(): array
    {
        return $this->dueNow ?? [
            'subtotal' => $this->linesSubtotalCents,
            'discount' => $this->totalDiscountCents(),
            'coupon' => $this->couponDiscountCents,
            'vat' => $this->vatCents,
            'total' => $this->totalTvacCents,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'lines' => array_map(
                static fn (array $l): array => ['address_key' => $l['address_key']] + $l['line']->toArray(),
                $this->lines,
            ),
            'lines_subtotal_cents' => $this->linesSubtotalCents,
            'cumul_discount_cents' => $this->cumulDiscountCents,
            'coupon_discount_cents' => $this->couponDiscountCents,
            'total_discount_cents' => $this->totalDiscountCents(),
            'travel_surcharge_cents' => $this->travelSurchargeCents,
            'net_htva_cents' => $this->netHtvaCents,
            'vat_rate_bp' => $this->vatRateBp,
            'vat_cents' => $this->vatCents,
            'total_tvac_cents' => $this->totalTvacCents,
            'total_active_duration_min' => $this->totalActiveDurationMin,
            'deferred_tvac_cents' => $this->deferredTvacCents(),
            'due_now_tvac_cents' => $this->dueNow()['total'],
            // Remise « prestations suivantes » sur ce qui est payé au passage (sans les tapis).
            'due_now_cumul_cents' => $this->cumulDiscountCents - $this->deferredCumulCents,
            // Commande à deux lieux : le total de chacun.
            'places' => array_map(static fn (self $q): int => $q->totalTvacCents, $this->byPlace),
        ];
    }
}
