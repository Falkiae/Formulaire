<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Availability\AvailabilityService;
use Keepnew\Availability\TimeSlot;
use Keepnew\Booking\BookingService;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Support\Clock;
use Keepnew\Support\MonthWindow;

/**
 * Lien « choisissez votre rendez-vous » (?kn_rdv=<jeton> sur la page du
 * formulaire) : le client ouvre une prestation préparée par l'équipe et n'a
 * plus qu'à choisir son créneau.
 *
 * Le créneau envoyé par le navigateur n'est jamais pris tel quel : le serveur
 * recalcule les créneaux réellement libres de ce jour et ne retient que l'un
 * d'eux (comme la page « Gérer mon rendez-vous »).
 */
final class BookingLinkApiController
{
    public function __construct(
        private readonly BookingService $bookings,
        private readonly RescheduleAvailabilityService $slots,
        private readonly AvailabilityService $availability,
    ) {
    }

    /**
     * GET /api/bookings/{token}/link
     */
    public function show(Request $request): Response
    {
        return Response::json($this->bookings->linkView($this->token($request)))
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /api/bookings/{token}/link/availability — { month: AAAA-MM }
     * Même forme de réponse que /api/availability : { window, onsite|workshop: { status, slots } }.
     */
    public function availability(Request $request): Response
    {
        $view = $this->bookings->linkView($this->token($request));
        if (!$view['needs_slot'] || $view['job_id'] === null) {
            return Response::json(['error' => 'Aucune date à choisir.'], 409);
        }

        $month = $request->string('month');
        $now = Clock::nowUtc();
        if (!MonthWindow::isValidKey($month)) {
            $month = MonthWindow::firstMonth($now);
        }
        $resolved = MonthWindow::resolve($month, $now, $this->availability->horizonDays());
        $slots = $this->slots->clientSlots((int) $view['job_id'], $resolved['from'], $resolved['to']);

        return Response::json([
            'window' => $resolved['window'],
            (string) $view['mode'] => [
                'status' => 'ok',
                'slots' => array_map(static fn (TimeSlot $s): array => $s->toArray(), $slots),
            ],
        ])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /api/bookings/{token}/link/choose — { start_utc }
     */
    public function choose(Request $request): Response
    {
        $token = $this->token($request);
        $view = $this->bookings->linkView($token);
        if (!$view['needs_slot'] || $view['job_id'] === null) {
            throw new HttpException(409, 'Votre rendez-vous a déjà une date.');
        }

        try {
            $wanted = new \DateTimeImmutable($request->string('start_utc'));
        } catch (\Exception) {
            throw new HttpException(422, 'Créneau invalide.');
        }
        $wanted = $wanted->setTimezone(new \DateTimeZone('UTC'));

        // Recalcul des créneaux libres de CE jour (heure belge).
        $day = Clock::toDisplay($wanted);
        $from = Clock::fromDisplay($day->format('Y-m-d') . ' 00:00:00');
        $to = Clock::fromDisplay($day->format('Y-m-d') . ' 23:59:59');
        $match = null;
        foreach ($this->slots->clientSlots((int) $view['job_id'], $from, $to) as $slot) {
            if ($slot->start->getTimestamp() === $wanted->getTimestamp()) {
                $match = $slot;
                break;
            }
        }
        if ($match === null) {
            throw new HttpException(409, 'Ce créneau vient d\'être réservé. Choisissez-en un autre.');
        }

        $this->bookings->schedule($token, [
            (string) $view['mode'] => [
                'technician_id' => $match->technicianId,
                'bay_id' => $match->bayId,
                'start_utc' => $match->start->format('Y-m-d H:i:s'),
            ],
        ]);

        return Response::json($this->bookings->linkView($token));
    }

    private function token(Request $request): string
    {
        $token = (string) $request->attribute('token');
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            throw new HttpException(404, 'Lien introuvable.');
        }

        return $token;
    }
}
