<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Support\Money;

/**
 * Prix d'un nettoyage de tapis (montants TVAC, centimes), identique au
 * simulateur du site : tarif au m² par tranches successives (les premiers m²
 * au premier tarif, les suivants au deuxième…), arrondi à l'euro, minimum par
 * tapis, minimum par commande, remise si le client dépose ET reprend à
 * l'atelier.
 */
final class RugPricing
{
    /** @param list<array{to:?float, rate:int}> $tiers */
    public function __construct(
        private readonly array $tiers,
        private readonly int $minRugCents,
        private readonly int $minOrderCents,
        private readonly int $atelierDiscountCents,
    ) {
    }

    public static function m2(int $lengthCm, int $widthCm): float
    {
        return max(0, $lengthCm) * max(0, $widthCm) / 10000;
    }

    public function rugPrice(int $lengthCm, int $widthCm): int
    {
        $m2 = self::m2($lengthCm, $widthCm);
        if ($m2 <= 0) {
            return 0;
        }
        $total = 0.0;
        $from = 0.0;
        foreach ($this->tiers as $t) {
            if ($m2 <= $from) {
                break;
            }
            $to = $t['to'] ?? INF;
            $total += (min($m2, $to) - $from) * $t['rate'];
            $from = $to;
        }
        $euros = (int) round($total / 100);

        return max($euros * 100, $this->minRugCents);
    }

    /**
     * Prix d'une commande.
     *
     * Ordre : prix de chaque tapis → remise « prestations suivantes » (−X % sur
     * chaque tapis à partir du 2ᵉ, le plus cher restant plein tarif ; sur tous
     * les tapis quand ils accompagnent une autre prestation) → minimum de
     * commande (pas pour des tapis emportés pendant un rendez-vous : aucun
     * déplacement en plus) → remise atelier → code promo.
     *
     * @param list<array{0:int, 1:int}> $sizes [longueur, largeur] en cm
     * @param array{type:string, value:int}|null $coupon pourcentage (pb) ou montant fixe TVAC
     * @return array{lines:list<int>, sum:int, multi:int, minimum:int, discount:int, coupon:int, total:int, m2:float}
     */
    public function order(array $sizes, string $mode, int $multiBp = 0, bool $skipFirst = true, ?array $coupon = null, bool $orderMinimum = true): array
    {
        $lines = [];
        $sum = 0;
        $m2 = 0.0;
        foreach ($sizes as [$l, $w]) {
            $p = $this->rugPrice((int) $l, (int) $w);
            $lines[] = $p;
            $sum += $p;
            $m2 += self::m2((int) $l, (int) $w);
        }
        $multi = 0;
        if ($multiBp > 0 && $lines !== []) {
            $full = $skipFirst ? array_search(max($lines), $lines, true) : null;
            foreach ($lines as $i => $p) {
                if ($i !== $full) {
                    $multi += Money::percentOf($p, $multiBp);
                }
            }
        }
        $afterMulti = $sum - $multi;
        $minimum = $orderMinimum && $afterMulti > 0 && $afterMulti < $this->minOrderCents ? $this->minOrderCents - $afterMulti : 0;
        $gross = $afterMulti + $minimum;
        $discount = $mode === 'atelier' && $gross > 0 ? min($this->atelierDiscountCents, $gross) : 0;
        $base = $gross - $discount;
        $couponCents = 0;
        if ($coupon !== null && $base > 0) {
            $couponCents = ($coupon['type'] ?? '') === 'percent'
                ? Money::percentOf($base, (int) $coupon['value'])
                : (int) $coupon['value'];
            $couponCents = max(0, min($couponCents, $base));
        }

        return [
            'lines' => $lines, 'sum' => $sum, 'multi' => $multi, 'minimum' => $minimum, 'discount' => $discount,
            'coupon' => $couponCents, 'total' => $base - $couponCents, 'm2' => round($m2, 2),
        ];
    }

    /** @return list<array{to:?float, rate:int}> */
    public function tiers(): array
    {
        return $this->tiers;
    }

    public function minRugCents(): int
    {
        return $this->minRugCents;
    }

    public function minOrderCents(): int
    {
        return $this->minOrderCents;
    }

    public function atelierDiscountCents(): int
    {
        return $this->atelierDiscountCents;
    }
}
