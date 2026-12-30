<?php

declare(strict_types=1);

namespace Keepnew\Public;

use Keepnew\Booking\BookingService;
use Keepnew\Core\Csrf;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\View;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SlotSuggestions;

/**
 * Créneau proposé dans l'e-mail « choisissez votre date » :
 * GET  /rdv/{jeton}/choisir?debut=AAAA-MM-JJTHH:MM affiche « Confirmer ce rendez-vous » ;
 * POST /rdv/{jeton}/choisir le réserve.
 *
 * Le GET ne réserve jamais rien : les messageries ouvrent parfois les liens
 * d'un e-mail toutes seules (antivirus, aperçus).
 */
final class SlotChoiceController
{
    public function __construct(
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly BookingService $bookings,
        private readonly SlotSuggestions $suggestions,
        private readonly NotificationService $notifications,
    ) {
    }

    public function show(Request $request): Response
    {
        $token = (string) $request->attribute('token');
        $link = $this->linkView($token);
        if ($link === null) {
            return $this->view->render('public/choose-slot', ['state' => 'missing'], 404);
        }
        if (!$link['needs_slot']) {
            return Response::redirect('/rdv/' . $token . '?msg=' . rawurlencode('Votre rendez-vous a déjà une date.') . '&msgtype=ok');
        }
        // Véhicule à domicile : la question eau et électricité passe avant.
        if ($link['ask_utilities']) {
            return Response::redirect($this->notifications->scheduleUrl($token));
        }
        $start = $request->string('debut');
        $slot = $this->suggestions->find((int) $link['job_id'], $start);

        return $this->view->render('public/choose-slot', [
            'state' => $slot !== null ? 'confirm' : 'taken',
            'token' => $token,
            'start' => $start,
            'label' => $slot !== null ? $this->suggestions->label($slot) : '',
            'link' => $link,
            'csrf' => $this->csrf->field(),
            'other_url' => $this->notifications->scheduleUrl($token),
        ]);
    }

    public function choose(Request $request): Response
    {
        $token = (string) $request->attribute('token');
        $link = $this->linkView($token);
        if ($link === null) {
            throw new NotFoundException('Réservation introuvable.');
        }
        if (!$link['needs_slot']) {
            return Response::redirect('/rdv/' . $token . '?msg=' . rawurlencode('Votre rendez-vous a déjà une date.') . '&msgtype=ok');
        }
        if ($link['ask_utilities']) {
            return Response::redirect($this->notifications->scheduleUrl($token));
        }
        $start = $request->string('debut');
        $slot = $this->suggestions->find((int) $link['job_id'], $start);
        if ($slot === null) {
            return Response::redirect('/rdv/' . $token . '/choisir?debut=' . rawurlencode($start));
        }
        try {
            $this->bookings->schedule($token, [
                (string) $link['mode'] => [
                    'technician_id' => $slot->technicianId,
                    'bay_id' => $slot->bayId,
                    'start_utc' => $slot->start->format('Y-m-d H:i:s'),
                ],
            ]);
        } catch (HttpException) {
            return Response::redirect('/rdv/' . $token . '/choisir?debut=' . rawurlencode($start));
        }

        return Response::redirect('/rdv/' . $token . '?msg=' . rawurlencode('C\'est noté : votre rendez-vous est confirmé. Vous recevez la confirmation par e-mail.') . '&msgtype=ok');
    }

    /** @return array<string, mixed>|null */
    private function linkView(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        try {
            return $this->bookings->linkView($token);
        } catch (NotFoundException) {
            return null;
        }
    }
}
