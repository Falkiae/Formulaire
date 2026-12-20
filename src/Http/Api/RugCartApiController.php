<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Booking\CartService;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;

/**
 * Formulaire de réservation, panier « tapis seuls » : passages de tournée
 * proches de l'adresse ou créneaux de dépôt à l'atelier.
 */
final class RugCartApiController
{
    public function __construct(
        private readonly CartService $cart,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
        private readonly RugSettings $settings,
        private readonly ?NominatimGeocoder $geocoder = null,
    ) {
    }

    /**
     * GET /api/cart/{token}/rug-slots?mode=home|atelier&street&number&postal_code&city
     */
    public function slots(Request $request): Response
    {
        if (!$this->rugs->isEnabled()) {
            return Response::json(['error' => 'Les demandes de tapis ne sont pas encore ouvertes.'], 503);
        }
        $token = (string) $request->attribute('token');
        $snapshot = $this->cart->snapshot($token);
        $sizes = [];
        foreach ((array) ($snapshot['items'] ?? []) as $item) {
            foreach ((array) ($item['rugs'] ?? []) as $r) {
                $sizes[] = [(int) $r['length'], (int) $r['width']];
            }
        }
        if ($sizes === []) {
            return Response::json(['error' => 'Ajoutez d\'abord vos tapis.'], 422);
        }
        $mode = $request->string('mode') === 'atelier' ? 'atelier' : 'home';
        $quote = $this->rugs->pricing()->order($sizes, $mode, $this->rugs->multiBp(), true);
        $out = ['mode' => $mode, 'estimate_cents' => (int) $quote['total'], 'discount_cents' => (int) $quote['discount'], 'slots' => []];

        if ($mode === 'atelier') {
            foreach ($this->tours->atelierSlots('dropoff', null, 8) as $s) {
                $out['slots'][] = ['date' => $s['date'], 'from' => $s['from'], 'to' => $s['to'], 'label' => $s['label']];
            }
            if ($out['slots'] === []) {
                $out['reason'] = 'Aucun créneau de dépôt pour le moment : appelez-nous.';
            }

            return Response::json($out);
        }

        $postal = trim($request->string('postal_code'));
        if ($postal === '') {
            $out['reason'] = 'Indiquez votre adresse pour voir les passages.';

            return Response::json($out);
        }
        if (!$this->settings->inZone($postal)) {
            $out['reason'] = 'Nous ne passons pas encore chez vous : le dépôt à l\'atelier reste possible.';

            return Response::json($out);
        }
        $coords = null;
        if ($this->geocoder !== null && trim($request->string('street')) !== '') {
            try {
                $coords = $this->geocoder->geocode($request->string('street'), $request->string('number'), $postal, $request->string('city'));
            } catch (\Throwable) {
                $coords = null;
            }
        }
        $point = new GeoPoint($coords['lat'] ?? null, $coords['lng'] ?? null, $postal);
        foreach ($this->tours->openSlots($point, count($sizes), (float) $quote['m2'], 'pickup', null, 8) as $t) {
            $out['slots'][] = ['tour_id' => $t['tour_id'], 'date' => $t['date'], 'from' => $t['from'], 'to' => $t['to'], 'label' => $t['label']];
        }
        if ($out['slots'] === []) {
            $out['reason'] = 'Plus de passage disponible près de chez vous pour le moment : le dépôt à l\'atelier reste possible.';
        }

        return Response::json($out);
    }
}
