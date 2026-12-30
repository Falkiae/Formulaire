<?php

declare(strict_types=1);

namespace Keepnew\Pricing;

use Keepnew\Support\Money;

/**
 * Moteur de tarification du PANIER (multi-lignes).
 *
 * Pur (aucun accès base). Il agrège les lignes calculées par PriceCalculator et
 * applique, dans un ordre explicite :
 *   1. Calcul de chaque ligne (base + variante + extras + modificateurs).
 *   2. Remise cumul : −X % à partir de la Nᵉ prestation À LA MÊME ADRESSE.
 *      Les prestations sont comptées à l'unité (quantité incluse) et regroupées
 *      par `address_key` (ex. « onsite:<adresse> » vs « workshop:<atelier> »).
 *   3. Décote de cumul sur la DURÉE (deux prestations au même endroit prennent
 *      moins de temps total : le setup n'est fait qu'une fois).
 *   4. Coupon (fixe ou pourcentage), sur le sous-total après remise cumul.
 *   5. Supplément déplacement (hors zone), taxable.
 *   6. Total TVAC = somme des prix TVAC affichés (Money::totalsFromTvacLines),
 *      TVA et base nette déduites.
 *
 * Toutes les remises réduisent la base taxable AVANT TVA.
 */
final class CartPricer
{
    public function __construct(private readonly PriceCalculator $calculator)
    {
    }

    /**
     * @param list<array{input: array<string, mixed>, address_key?: string}> $lines
     * @param array{type:string, value:int, min_order_cents?:int}|null $coupon
     */
    public function price(
        array $lines,
        PricingRules $rules,
        ?array $coupon = null,
        int $travelSurchargeCents = 0,
    ): CartQuote {
        // 1. Calcul de chaque ligne + collecte des prestations unitaires.
        $lineQuotes = [];
        $units = []; // ['address_key' => ..., 'price' => unit, 'duration' => unit]
        $linesSubtotal = 0;
        $rawDuration = 0;
        $mainParts = [];

        foreach ($lines as $line) {
            $addressKey = $line['address_key'] ?? 'default';
            $quote = $this->calculator->calculateLine($line['input']);
            $lineQuotes[] = ['line' => $quote, 'address_key' => $addressKey];
            $linesSubtotal += $quote->linePriceCents;
            $rawDuration += $quote->lineDurationMin;
            // « deferred » : ligne réglée plus tard (tapis, payés au retour au
            // prix mesuré). Elle compte pour la remise des prestations
            // suivantes, mais pas dans ce qui est dû au passage.
            $deferred = !empty($line['deferred']);
            if (!$deferred) {
                $mainParts[] = $quote->linePriceCents;
            }
            $categoryId = isset($line['category_id']) ? (int) $line['category_id'] : null;

            for ($i = 0; $i < $quote->quantity; $i++) {
                $units[] = [
                    'address_key' => $addressKey,
                    'price' => $quote->unitPriceCents,
                    'duration' => $quote->unitDurationMin,
                    'deferred' => $deferred,
                    'category_id' => $categoryId,
                    'cumul' => 0,
                    'coupon' => 0,
                ];
            }
        }

        // 2 & 3. Remise cumul (prix) et décote de cumul (durée), par groupe d'adresse.
        [$cumulDiscount, $durationDiscount] = $this->computeCumul($units, $rules);

        // 4. Coupon, sur le sous-total après remise cumul (ou sur les seules
        // lignes des catégories du code quand il est limité à certains services).
        $afterCumul = $linesSubtotal - $cumulDiscount;
        $couponDiscount = $this->computeCoupon($coupon, $afterCumul, $units, $rules->vatRateBp);

        // Part réglée plus tard (tapis) : prix, remise cumul et part du coupon.
        $deferredParts = ['subtotal' => 0, 'cumul' => 0, 'coupon' => 0];
        foreach ($units as $u) {
            if ($u['deferred']) {
                $deferredParts['subtotal'] += $u['price'];
                $deferredParts['cumul'] += $u['cumul'];
                $deferredParts['coupon'] += $u['coupon'];
            }
        }

        // 5 & 6. Total TVAC = somme de ce que le client voit (prix TVAC de
        // chaque ligne, remises, déplacement) ; base nette et TVA en découlent.
        $parts = array_map(static fn (array $l): int => $l['line']->linePriceCents, $lineQuotes);
        $parts[] = -$cumulDiscount;
        $parts[] = -$couponDiscount;
        $parts[] = max(0, $travelSurchargeCents);
        $totals = Money::totalsFromTvacLines($parts, $rules->vatRateBp);
        $netHtva = $totals['net'];
        $vat = $totals['vat'];

        $totalDuration = max(0, $rawDuration - $durationDiscount);

        // Deux lieux : chacun donne sa propre réservation. Le total affiché est
        // la somme des deux, au centime près.
        $byPlace = [];
        $places = array_values(array_unique(array_map(static fn (array $l): string => (string) $l['address_key'], $lineQuotes)));
        if (count($places) > 1) {
            $netHtva = $vat = 0;
            foreach ($places as $n => $place) {
                $byPlace[$place] = $this->placeQuote($place, $lines, $lineQuotes, $units, $n === 0 ? max(0, $travelSurchargeCents) : 0, $rules);
                $netHtva += $byPlace[$place]->netHtvaCents;
                $vat += $byPlace[$place]->vatCents;
            }
        }

        $due = $deferredParts['subtotal'] > 0 ? $this->dueNow($mainParts, $linesSubtotal, $cumulDiscount, $couponDiscount, $deferredParts, $travelSurchargeCents, $rules->vatRateBp) : null;
        if ($due !== null && $byPlace !== []) {
            foreach (array_keys($due) as $k) {
                $due[$k] = array_sum(array_map(static fn (CartQuote $q): int => $q->dueNow()[$k], $byPlace));
            }
        }

        return new CartQuote(
            lines: $lineQuotes,
            linesSubtotalCents: $linesSubtotal,
            cumulDiscountCents: $cumulDiscount,
            couponDiscountCents: $couponDiscount,
            travelSurchargeCents: max(0, $travelSurchargeCents),
            netHtvaCents: $netHtva,
            vatRateBp: $rules->vatRateBp,
            vatCents: $vat,
            totalTvacCents: $netHtva + $vat,
            totalActiveDurationMin: $totalDuration,
            deferredSubtotalCents: $deferredParts['subtotal'],
            deferredCumulCents: $deferredParts['cumul'],
            deferredCouponCents: $deferredParts['coupon'],
            dueNow: $due,
            byPlace: $byPlace,
        );
    }

    /**
     * Devis d'un seul lieu, à partir des remises déjà réparties par unité.
     *
     * @param list<array<string, mixed>> $lines
     * @param list<array{line:LineQuote, address_key:string}> $lineQuotes
     * @param list<array<string, mixed>> $units
     */
    private function placeQuote(string $place, array $lines, array $lineQuotes, array $units, int $travel, PricingRules $rules): CartQuote
    {
        $own = [];
        $all = [];
        $main = [];
        foreach ($lineQuotes as $i => $l) {
            if ((string) $l['address_key'] !== $place) {
                continue;
            }
            $own[] = $l;
            $all[] = $l['line']->linePriceCents;
            if (empty($lines[$i]['deferred'])) {
                $main[] = $l['line']->linePriceCents;
            }
        }
        $cumul = $coupon = $duration = 0;
        $deferred = ['subtotal' => 0, 'cumul' => 0, 'coupon' => 0];
        foreach ($units as $u) {
            if ((string) $u['address_key'] !== $place) {
                continue;
            }
            $cumul += $u['cumul'];
            $coupon += $u['coupon'];
            $duration += $u['duration'] - ($u['cumul_duration'] ?? 0);
            if ($u['deferred']) {
                $deferred['subtotal'] += $u['price'];
                $deferred['cumul'] += $u['cumul'];
                $deferred['coupon'] += $u['coupon'];
            }
        }
        $subtotal = array_sum($all);
        $t = Money::totalsFromTvacLines([...$all, -$cumul, -$coupon, $travel], $rules->vatRateBp);

        return new CartQuote(
            lines: $own,
            linesSubtotalCents: $subtotal,
            cumulDiscountCents: $cumul,
            couponDiscountCents: $coupon,
            travelSurchargeCents: $travel,
            netHtvaCents: $t['net'],
            vatRateBp: $rules->vatRateBp,
            vatCents: $t['vat'],
            totalTvacCents: $t['total'],
            totalActiveDurationMin: max(0, $duration),
            deferredSubtotalCents: $deferred['subtotal'],
            deferredCumulCents: $deferred['cumul'],
            deferredCouponCents: $deferred['coupon'],
            dueNow: $deferred['subtotal'] > 0 ? $this->dueNow($main, $subtotal, $cumul, $coupon, $deferred, $travel, $rules->vatRateBp) : null,
        );
    }

    /**
     * Calcule la remise cumul (prix) et la décote de cumul (durée).
     *
     * Les prestations sont regroupées par adresse. Dans un groupe d'au moins
     * `multiItemMinItems` prestations, chaque prestation à partir de la
     * `multiItemAppliesFromItem`ᵉ est remisée.
     *
     * @param list<array{address_key:string, price:int, duration:int}> $units
     * @return array{0:int, 1:int} [remise prix, décote durée]
     */
    /**
     * Ce qui est dû au passage quand une partie se règle plus tard (tapis).
     *
     * @param list<int> $mainParts prix des lignes réglées au passage
     * @param array{subtotal:int, cumul:int, coupon:int} $deferred
     * @return array{subtotal:int, discount:int, coupon:int, vat:int, total:int}
     */
    private function dueNow(array $mainParts, int $linesSubtotal, int $cumul, int $coupon, array $deferred, int $travel, int $vatBp): array
    {
        $subtotal = $linesSubtotal - $deferred['subtotal'];
        $couponNow = $coupon - $deferred['coupon'];
        $discount = $cumul - $deferred['cumul'] + $couponNow;
        if ($mainParts === []) {
            return ['subtotal' => 0, 'discount' => 0, 'coupon' => 0, 'vat' => 0, 'total' => 0];
        }
        $t = Money::totalsFromTvacLines([...$mainParts, -$discount, max(0, $travel)], $vatBp);

        return ['subtotal' => $subtotal, 'discount' => $discount, 'coupon' => $couponNow, 'vat' => $t['vat'], 'total' => $t['total']];
    }

    private function computeCumul(array &$units, PricingRules $rules): array
    {
        // Regroupe en préservant l'ordre d'apparition (par index d'unité).
        $groups = [];
        foreach ($units as $idx => $unit) {
            $groups[$unit['address_key']][] = $idx;
        }

        $priceDiscount = 0;
        $durationDiscount = 0;

        foreach ($groups as $groupUnits) {
            if (count($groupUnits) < $rules->multiItemMinItems) {
                continue;
            }

            foreach ($groupUnits as $index => $idx) {
                // La 1ʳᵉ prestation (index 0) reste plein tarif ; on remise à
                // partir de la position configurée (appliesFromItem, base 1).
                if ($index + 1 < $rules->multiItemAppliesFromItem) {
                    continue;
                }
                $d = Money::percentOf($units[$idx]['price'], $rules->multiItemPercentBp);
                $units[$idx]['cumul'] = $d;
                $priceDiscount += $d;
                $units[$idx]['cumul_duration'] = Money::percentOf($units[$idx]['duration'], $rules->durationCumulPercentBp);
                $durationDiscount += $units[$idx]['cumul_duration'];
            }
        }

        return [$priceDiscount, $durationDiscount];
    }

    /**
     * @param array{type:string, value:int, min_order_cents?:int}|null $coupon
     */
    private function computeCoupon(?array $coupon, int $orderBase, array &$units = [], int $vatBp = 0): int
    {
        if ($coupon === null || $orderBase <= 0) {
            return 0;
        }
        // Commande minimum (saisie TVAC) : sur toute la commande, après
        // remise cumul ; la base est HTVA, on la compare donc TVAC.
        if (Money::addVat($orderBase, $vatBp) < ($coupon['min_order_cents'] ?? 0)) {
            return 0;
        }

        // Code limité à certaines catégories : seules leurs lignes comptent.
        $categories = array_map('intval', (array) ($coupon['category_ids'] ?? []));
        $eligible = [];
        $base = 0;
        foreach ($units as $idx => $u) {
            if ($categories === [] || in_array((int) ($u['category_id'] ?? 0), $categories, true)) {
                $net = max(0, $u['price'] - $u['cumul']);
                $eligible[$idx] = $net;
                $base += $net;
            }
        }
        if ($units === []) {
            $base = $orderBase;
        }
        if ($base <= 0) {
            return 0;
        }

        $discount = match ($coupon['type']) {
            'percent' => Money::percentOf($base, $coupon['value']),
            // Montant fixe saisi TVAC (« −20 € ») : les prix ici sont HTVA.
            'fixed' => Money::removeVat((int) $coupon['value'], $vatBp),
            default => 0,
        };

        // Le coupon ne peut pas dépasser la base.
        $discount = max(0, min($discount, $base));

        // Répartition sur les lignes concernées (au prorata, le reste sur la
        // dernière) : sert à séparer la part des tapis, payés au retour.
        $left = $discount;
        $keys = array_keys($eligible);
        foreach ($keys as $n => $idx) {
            $share = $n === count($keys) - 1 ? $left : intdiv($discount * $eligible[$idx], $base);
            $units[$idx]['coupon'] = $share;
            $left -= $share;
        }

        return $discount;
    }
}
