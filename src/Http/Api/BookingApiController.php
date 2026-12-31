<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\CartService;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Form\FormRepository;
use Keepnew\Form\FormValidator;
use Keepnew\Funnel\FunnelRecorder;
use Keepnew\Notification\NotificationService;
use Keepnew\Security\AbuseGuard;
use Keepnew\Tracking\TrackingService;

/**
 * API réservation — confirmation de commande (sans paiement) et gestion via
 * token signé (consultation, annulation, choix de créneau différé).
 */
final class BookingApiController
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly CartService $cart,
        private readonly FormRepository $forms,
        private readonly FormValidator $validator,
        private readonly NotificationService $notifications,
        private readonly TrackingService $tracking,
        private readonly AbuseGuard $guard,
        private readonly ?FunnelRecorder $funnel = null,
    ) {
    }

    /**
     * POST /api/bookings — crée une réservation depuis un panier.
     *
     * Corps : { token, customer:{...}, address:{...}, slots:{onsite?, workshop?},
     *           answers?:{}, consent_terms:true, hp?:"" }
     */
    public function create(Request $request): Response
    {
        // Honeypot anti-spam : un champ caché « hp » rempli => robot.
        if ($request->string('hp') !== '') {
            return Response::json(['error' => 'Requête rejetée.'], 400);
        }
        if (!$request->bool('consent_terms')) {
            throw new HttpException(422, 'Les conditions générales doivent être acceptées.');
        }

        // Anti-abus : robot trop rapide, puis plafonds sur 24 h (adresse IP,
        // e-mail ou téléphone). Vérifié avant toute écriture.
        // Appareils et e-mails de test (Réglages → Réservation) : pas de plafond.
        $customerIn = $request->array('customer');
        $emailIn = is_scalar($customerIn['email'] ?? null) ? (string) $customerIn['email'] : '';
        if (!$this->guard->isTester($request->ip(), $emailIn)) {
            $this->guard->assertNotTooFast($request->string('token'));
            $this->guard->assertBookingAllowed(
                $request->ip(),
                $emailIn,
                is_scalar($customerIn['phone'] ?? null) ? (string) $customerIn['phone'] : '',
            );
        }

        // Panier « tapis seuls » : pas de rendez-vous, une commande de tapis
        // (enlèvement sur une tournée ou dépôt à l'atelier).
        $handover = $request->array('rug_handover');
        if ($handover !== []) {
            $rug = $this->bookings->createRugOrderFromCart(
                $request->string('token'),
                $request->array('customer'),
                $request->array('address'),
                $handover,
            );
            $this->guard->recordBooking($request->ip());
            $this->funnel?->rugOrdered($request->string('visit'), (int) $rug['total_cents']);

            return Response::json([
                'rug_order' => true,
                'rug_order_id' => $rug['rug_order_id'],
                'total_cents' => $rug['total_cents'],
                'manage_path' => '/tapis/' . $rug['manage_token'],
            ], 201);
        }

        // Revalidation serveur des réponses au formulaire (jamais de confiance au front),
        // filtrée aux prestations du panier : elle doit exiger exactement ce que le
        // client a vu, ni plus (champ non pertinent) ni moins.
        $answers = $request->array('answers');
        $cartToken = $request->string('token');
        $cartLines = $this->cart->lines($cartToken);
        $serviceIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['service_id'],
            $cartLines,
        )));
        // Même règle que le tunnel : une question « domicile seulement » ne
        // s'applique qu'à une commande qui comporte du domicile.
        $hasOnsite = array_filter($cartLines, static fn (array $l): bool => $l['mode'] === 'onsite') !== [];
        $form = $serviceIds === [] ? $this->forms->publishedForm() : $this->forms->publishedFormForServices($serviceIds);
        if ($form !== null) {
            $errors = $this->validator->validate($answers, $form['fields'], $form['conditions'], $hasOnsite);
            if ($errors !== []) {
                return Response::json(['error' => 'Formulaire incomplet.', 'fields' => $errors], 422);
            }
        }

        $slots = $this->normaliseSlots($request->array('slots'));
        $result = $this->bookings->createFromCart(
            $request->string('token'),
            $request->array('customer'),
            $request->array('address'),
            $slots,
            $request->array('answers'),
        );
        $this->guard->recordBooking($request->ip());

        // Sans créneau (demande de rappel émise depuis le tunnel faute de
        // disponibilité), il n'y a rien à confirmer ni à rappeler : on accuse
        // réception. Programmer des rappels sur un rendez-vous inexistant
        // enverrait des SMS sans date.
        // On se fie à ce que le service a fait, pas aux créneaux reçus : pour
        // une prestation sur devis, un créneau éventuellement envoyé est
        // ignoré, et confirmer ou programmer des rappels annoncerait un
        // rendez-vous qui n'existe pas.
        $scheduled = (bool) ($result['scheduled'] ?? $slots !== []);
        // Une commande à deux lieux donne deux réservations : chacune a son
        // accord aux conditions, sa confirmation et ses rappels.
        $ids = array_column($result['bookings'], 'booking_id');
        $this->funnel?->booked($request->string('visit'), $ids, (bool) ($result['is_quote'] ?? false));
        foreach ($ids as $id) {
            $this->bookings->recordConsentAndOrigin(
                $id,
                $request->array('source'),
                $request->ip(),
                $request->header('user-agent'),
            );
        }

        // Les rappels ne sont pas « déclenchés » : ils sont calculés à partir
        // du planning réel (et recalculés s'il bouge) — voir
        // NotificationService::reconcileReminders().
        foreach ($ids as $id) {
            $this->notifications->trigger($scheduled ? 'booking_confirmed' : 'booking_created', $id);
            if ($scheduled) {
                $this->notifications->reconcileReminders($id);
            }
        }

        // Conversion serveur (Meta CAPI), dédupliquée via l'event_id du pixel.
        $eventId = $request->string('event_id') ?: ('kn-' . $result['booking_id']);
        $this->tracking->purchaseFromBooking(
            $result['booking_id'],
            $eventId,
            $request->ip(),
            $request->header('user-agent'),
            (bool) ($result['is_quote'] ?? false),
            array_slice($ids, 1),
        );

        return Response::json($result + ['event_id' => $eventId, 'scheduled' => $scheduled], 201);
    }

    /**
     * GET /api/bookings/{token} — consultation via token de gestion.
     */
    public function show(Request $request): Response
    {
        return Response::json($this->bookings->view((string) $request->attribute('token')));
    }

    /**
     * POST /api/bookings/{token}/schedule — choix de créneau (prestation sans date).
     */
    public function schedule(Request $request): Response
    {
        $this->bookings->schedule((string) $request->attribute('token'), $this->normaliseSlots($request->array('slots')));

        return Response::json($this->bookings->view((string) $request->attribute('token')));
    }

    /**
     * POST /api/bookings/{token}/cancel — annulation.
     */
    public function cancel(Request $request): Response
    {
        $token = (string) $request->attribute('token');
        // La notification est déclenchée par BookingService lui-même, pour
        // couvrir aussi l'annulation depuis le back-office et depuis la page
        // client /rdv/{token}.
        $this->bookings->cancel($token);

        return Response::json($this->bookings->view($token));
    }

    /**
     * Normalise la structure des créneaux reçue en JSON.
     *
     * @param array<string, mixed> $slots
     * @return array<string, array<string, mixed>>
     */
    private function normaliseSlots(array $slots): array
    {
        $out = [];
        foreach (['onsite', 'workshop'] as $mode) {
            if (!isset($slots[$mode]) || !is_array($slots[$mode])) {
                continue;
            }
            $slot = $slots[$mode];
            if (empty($slot['start_utc']) || empty($slot['technician_id'])) {
                continue;
            }
            // Normalise l'horodatage (ISO8601 accepté) en DATETIME MySQL UTC.
            try {
                $start = (new \DateTimeImmutable((string) $slot['start_utc']))
                    ->setTimezone(new \DateTimeZone('UTC'))
                    ->format('Y-m-d H:i:s');
            } catch (\Exception) {
                continue;
            }
            $out[$mode] = [
                'start_utc' => $start,
                'technician_id' => (int) $slot['technician_id'],
                'bay_id' => isset($slot['bay_id']) ? (int) $slot['bay_id'] : null,
            ];
        }

        return $out;
    }
}
