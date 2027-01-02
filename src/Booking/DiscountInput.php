<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Core\Exception\ValidationException;
use Keepnew\Support\Money;

/**
 * Remise saisie par le bureau : « 10 », « 12,50 € » ou « 15 % », toujours en
 * prix client (TVA comprise). Même lecture à la création et sur la fiche.
 */
final class DiscountInput
{
    /** Ce qui empêche de lire la saisie, ou null. Vide ou zéro : pas de remise. */
    public static function problem(string $value, string $unit): ?string
    {
        $n = self::hundredths($value);

        return match (true) {
            $n === null => 'Indiquez la remise en chiffres, par exemple 10 ou 12,50.',
            $unit === 'percent' && $n > 10000 => 'Une remise ne peut pas dépasser 100 %.',
            default => null,
        };
    }

    /**
     * Montant TVAC de la remise sur `$baseTvac`, en centimes.
     *
     * @throws ValidationException saisie illisible ou remise plus grande que le montant
     */
    public static function tvac(string $value, string $unit, int $baseTvac): int
    {
        $problem = self::problem($value, $unit);
        $n = (int) self::hundredths($value);
        if ($problem === null && $unit !== 'percent' && $n > $baseTvac) {
            $problem = 'La remise (' . Money::format($n) . ') dépasse le montant des prestations (' . Money::format($baseTvac) . ').';
        }
        if ($problem !== null) {
            throw new ValidationException(['discount' => $problem], $problem);
        }

        return $unit === 'percent' ? Money::percentOf($baseTvac, $n) : $n;
    }

    /** « 12,50 » → 1250 (centimes, ou centièmes de pour cent) ; null si illisible. */
    private static function hundredths(string $value): ?int
    {
        $s = str_replace(',', '.', (string) preg_replace('/[\s\x{00A0}\x{202F}€%]/u', '', $value));
        if ($s === '') {
            return 0;
        }

        return preg_match('/^\d{1,6}(\.\d{1,2})?$/', $s) === 1 ? (int) round((float) $s * 100) : null;
    }
}
