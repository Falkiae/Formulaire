<?php

declare(strict_types=1);

namespace Keepnew\Geo;

/**
 * Abstraction du calcul de temps de trajet.
 *
 * Implémentations : matrice par codes postaux, puis estimation haversine. Aucun
 * appel extérieur. (Les kilomètres payés passent par Keepnew\Travel.)
 *
 * Renvoie le temps de trajet en SECONDES, ou null si le fournisseur ne peut pas
 * répondre pour ce couple de points (le chaînage passe alors au suivant).
 */
interface GeoProviderInterface
{
    public function travelSeconds(GeoPoint $from, GeoPoint $to): ?int;

    /** Identifiant court du fournisseur (pour le cache et les logs). */
    public function name(): string;
}
