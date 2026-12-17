<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

use Keepnew\Support\Money;
use PHPUnit\Framework\TestCase;

/**
 * Le total TVAC d'une commande est la somme des prix TVAC que le client voit,
 * pas la TVA recalculée sur le HTVA cumulé (qui donnait 345,01 € pour
 * 150 € + 2 × 90 € + 15 €).
 */
final class MoneyTotalsTest extends TestCase
{
    public function testTotalIsTheSumOfDisplayedPrices(): void
    {
        // Canapé 150 € (12397 HT), 2 matelas à 90 € (2 × 7438 HT), coussin 15 € (1240 HT).
        $t = Money::totalsFromTvacLines([12397, 14876, 1240], 2100);

        self::assertSame(34500, $t['total']);
        self::assertSame(28512, $t['net']);
        self::assertSame(5988, $t['vat']);
        self::assertSame(-1, $t['rounding'], 'Un centime HTVA porté par la ligne « Arrondi TVA ».');
        self::assertSame(Money::vat($t['net'], 2100), $t['vat'], 'TVA = HTVA × 21 % quand ce total existe.');
    }

    public function testDiscountAndTravelAreSummedTvacToo(): void
    {
        $t = Money::totalsFromTvacLines([7438, 7438, -744, 826], 2100);

        self::assertSame(9000 + 9000 - 900 + 999, $t['total']);
        self::assertSame($t['total'], $t['net'] + $t['vat']);
    }

    public function testEveryTotalStaysExactAndVatWithinOneCent(): void
    {
        for ($target = 1; $target <= 50000; $target += 7) {
            $net = Money::netForTvac($target, 2100);
            $vat = $target - $net;
            self::assertLessThanOrEqual(1, abs($vat - Money::vat($net, 2100)), 'TVAC ' . $target);
        }
    }

    public function testSingleCatalogueLineIsUnchanged(): void
    {
        $t = Money::totalsFromTvacLines([7438], 2100);

        self::assertSame(9000, $t['total']);
        self::assertSame(7438, $t['net']);
        self::assertSame(0, $t['rounding']);
    }
}
