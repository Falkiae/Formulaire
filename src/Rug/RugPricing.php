<?php

declare(strict_types=1);

namespace Keepnew\Rug;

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
     * @param list<array{0:int, 1:int}> $sizes [longueur, largeur] en cm
     * @return array{lines:list<int>, sum:int, minimum:int, discount:int, total:int, m2:float}
     */
    public function order(array $sizes, string $mode): array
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
        $minimum = $sum > 0 && $sum < $this->minOrderCents ? $this->minOrderCents - $sum : 0;
        $gross = $sum + $minimum;
        $discount = $mode === 'atelier' && $gross > 0 ? min($this->atelierDiscountCents, $gross) : 0;

        return ['lines' => $lines, 'sum' => $sum, 'minimum' => $minimum, 'discount' => $discount, 'total' => $gross - $discount, 'm2' => round($m2, 2)];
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
