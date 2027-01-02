<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Manipulation des montants — TOUJOURS en centimes d'euro (entiers).
 *
 * Règle d'or du projet : jamais de float pour de l'argent. Les taux (TVA,
 * remises) sont exprimés en POINTS DE BASE (bp) : 2100 = 21,00 %.
 *
 * Cette classe ne stocke rien : ce sont des fonctions pures et arrondies de
 * façon déterministe (arrondi « half up » sur l'entier de centimes).
 */
final class Money
{
    /**
     * Calcule le montant de TVA (en centimes) pour un montant HTVA donné.
     *
     * @param int $amountCents Montant hors TVA, en centimes.
     * @param int $rateBp      Taux en points de base (2100 = 21 %).
     */
    public static function vat(int $amountCents, int $rateBp): int
    {
        return self::roundHalfUp($amountCents * $rateBp, 10000);
    }

    /**
     * Ajoute la TVA à un montant HTVA et renvoie le TVAC (en centimes).
     */
    public static function addVat(int $amountCents, int $rateBp): int
    {
        return $amountCents + self::vat($amountCents, $rateBp);
    }

    /**
     * Retire la TVA d'un montant TVAC et renvoie le HT (en centimes).
     */
    public static function removeVat(int $amountCentsTvac, int $rateBp): int
    {
        return self::roundHalfUp($amountCentsTvac * 10000, 10000 + $rateBp);
    }

    /**
     * TVAC d'une remise stockée HTVA.
     *
     * Le TVAC avance par pas de 1,21 centime : 10 € de remise, ramenés hors TVA
     * puis remis TVA comprise, donnaient 9,99 €. Deux montants TVAC peuvent
     * donc correspondre au même HTVA ; quand l'un des deux est un multiple de
     * 5 centimes, c'est lui qui a été accordé (personne n'offre 9,99 €).
     */
    public static function discountTvac(int $discountHt, int $rateBp): int
    {
        $tvac = self::addVat($discountHt, $rateBp);
        foreach ([1, -1] as $d) {
            if (($tvac + $d) % 5 === 0 && self::removeVat($tvac + $d, $rateBp) === $discountHt) {
                return $tvac + $d;
            }
        }

        return $tvac;
    }

    /** TVAC d'une ligne : prix ou, si le montant est négatif, remise. */
    public static function lineTvac(int $ht, int $rateBp): int
    {
        return $ht < 0 ? -self::discountTvac(-$ht, $rateBp) : self::addVat($ht, $rateBp);
    }

    /**
     * Totaux d'une commande dont les prix sont affichés TVA comprise.
     *
     * Le catalogue est stocké HTVA, mais le client voit des prix TVAC (90 €,
     * 150 €…) : le total doit tomber sur la SOMME de ces prix, pas sur une TVA
     * recalculée sur le HTVA cumulé (qui donnait 345,01 € pour 150 + 180 + 15).
     *
     * Le total est la somme des montants TVAC de chaque ligne (une remise se
     * passe en montant négatif). On retient le HTVA dont la TVA (HTVA × taux,
     * arrondi) retombe exactement sur ce total. Environ un total sur six n'en
     * a pas (le TVAC avance par pas de 1,21 centime) : le total reste celui
     * affiché et la TVA s'écarte alors d'un centime du calcul HTVA × taux.
     * Quand le HTVA retenu diffère de la somme des lignes, l'écart
     * (`rounding`, un ou deux centimes) est porté par une ligne « Arrondi TVA ».
     *
     * @param list<int> $linesHt montants HTVA des lignes (négatif = remise)
     * @return array{net:int, vat:int, total:int, rounding:int}
     */
    public static function totalsFromTvacLines(array $linesHt, int $rateBp): array
    {
        $target = 0;
        foreach ($linesHt as $ht) {
            $target += self::lineTvac((int) $ht, $rateBp);
        }
        $target = max(0, $target);
        $net = self::netForTvac($target, $rateBp);

        return ['net' => $net, 'vat' => $target - $net, 'total' => $target, 'rounding' => $net - max(0, array_sum($linesHt))];
    }

    /**
     * Totaux d'une commande : lignes, remise et déplacement HTVA. Une remise
     * égale aux prestations les offre vraiment (aucun centime d'arrondi).
     *
     * @param list<int> $linesHt
     * @return array{net:int, vat:int, total:int, rounding:int}
     */
    public static function orderTotals(array $linesHt, int $discountHt, int $travelHt, int $rateBp): array
    {
        return $discountHt > 0 && $discountHt >= array_sum($linesHt)
            ? self::totalsFromTvacLines([$travelHt], $rateBp)
            : self::totalsFromTvacLines([...$linesHt, -$discountHt, $travelHt], $rateBp);
    }

    /**
     * HTVA dont le TVAC (HTVA + TVA arrondie) vaut exactement $tvacCents ;
     * s'il n'existe pas, le TVAC ramené hors TVA (la TVA est alors le reste).
     */
    public static function netForTvac(int $tvacCents, int $rateBp): int
    {
        if ($tvacCents <= 0) {
            return 0;
        }
        $start = self::removeVat($tvacCents, $rateBp);
        foreach ([0, -1, 1, -2, 2] as $d) {
            if ($start + $d >= 0 && self::addVat($start + $d, $rateBp) === $tvacCents) {
                return $start + $d;
            }
        }

        return $start;
    }

    /**
     * Applique un pourcentage (en points de base) à un montant.
     * Ex. remise de 10 % sur 11900 → percentOf(11900, 1000) = 1190.
     */
    public static function percentOf(int $amountCents, int $percentBp): int
    {
        return self::roundHalfUp($amountCents * $percentBp, 10000);
    }

    /**
     * Formate un montant en centimes pour l'affichage (locale fr-BE).
     * Ex. 14399 → "143,99 €".
     */
    public static function format(int $cents, string $currency = 'EUR'): string
    {
        // ext-intl est requise par le projet ; NumberFormatter gère la locale BE.
        $formatter = new \NumberFormatter('fr_BE', \NumberFormatter::CURRENCY);

        return $formatter->formatCurrency($cents / 100, $currency);
    }

    /**
     * Arrondi « half up » d'une division entière : round(numerator / denominator).
     * Reste en arithmétique entière pour éviter toute imprécision flottante.
     */
    private static function roundHalfUp(int $numerator, int $denominator): int
    {
        $sign = ($numerator < 0) ? -1 : 1;
        $numerator = abs($numerator);

        return $sign * intdiv($numerator + intdiv($denominator, 2), $denominator);
    }
}
