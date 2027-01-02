<?php

declare(strict_types=1);

namespace Keepnew\Public;

use Keepnew\Admin\RescheduleAvailabilityService;
use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\Utilities;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\View;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;
use Keepnew\Support\Clock;

/**
 * Page de gestion client (« mes-rdv »), accessible sans compte via le
 * manage_token unique de chaque réservation (déjà généré à la création,
 * jusqu'ici jamais consommé). Portée volontairement restreinte : consulter,
 * changer la date/heure d'un rendez-vous déjà planifié (réutilise le même
 * moteur que la replanification admin, RescheduleAvailabilityService), et
 * annuler toute la réservation (BookingService::cancel(), déjà existant) —
 * uniquement avant le délai configuré (`booking.self_service_deadline_hours`,
 * réglages admin). Le technicien est choisi automatiquement, comme dans le
 * tunnel public — jamais choisi par le client.
 */
final class ManageBookingController
{
    public function __construct(
        private readonly View $view,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly BookingService $bookings,
        private readonly RescheduleAvailabilityService $availability,
        private readonly NotificationService $notifications,
        private readonly BookingEditService $edits,
        private readonly Utilities $utilities,
    ) {
    }

    /**
     * GET /rdv/{token}
     */
    public function show(Request $request): Response
    {
        $token = $this->token($request);
        $page = $this->page($token);
        if ($page === null) {
            return $this->view->render('public/manage-booking', ['page' => null] + $this->contact(), 404);
        }

        // Retour d'un déplacement : « Ancienne date » barrée.
        $before = $request->string('avant');
        $moved = $request->string('deplace') === '1' && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $before) === 1;

        return $this->view->render('public/manage-booking', [
            'token' => $token,
            'csrf' => $this->csrf->field(),
            'page' => $page,
            'moved_from' => $moved ? $this->dayAndHour(Clock::fromDisplay(str_replace('T', ' ', $before) . ':00')) : null,
            'msg' => $request->string('msg'),
            'msg_type' => $request->string('msgtype') === 'ok' ? 'ok' : 'error',
            'utilities_no' => $request->string('eau') === 'non',
        ] + $this->contact());
    }

    /**
     * POST /rdv/{token}/eau — véhicule à domicile, avant la première date :
     * « Oui » ouvre le calendrier ; « atelier » y passe la prestation.
     */
    public function utilities(Request $request): Response
    {
        $token = $this->token($request);
        try {
            $bookingId = (int) $this->bookings->findByManageToken($token)['id'];
        } catch (NotFoundException) {
            return Response::redirect('/rdv/' . $token);
        }
        if (!$this->bookings->linkView($token)['ask_utilities']) {
            return Response::redirect('/rdv/' . $token);
        }
        if ($request->string('reponse') === 'atelier') {
            try {
                $this->edits->moveUndatedToWorkshop($bookingId);
            } catch (HttpException $e) {
                return $this->redirectWithFlash($token, $e->getMessage());
            }

            return $this->redirectWithFlash($token, 'C\'est noté : votre véhicule vient à l\'atelier. Choisissez votre date.', 'ok');
        }
        $this->utilities->confirm($bookingId, 'client');

        return $this->redirectWithFlash($token, 'Parfait. Il reste à choisir votre date.', 'ok');
    }

    /**
     * Rendez-vous récurrents : les autres dates à venir de la même série,
     * chacune avec sa page.
     *
     * @param array<string, mixed> $booking
     * @return list<array{label:string, hour:string, url:string}>
     */
    private function otherDates(array $booking): array
    {
        if (empty($booking['series_id'])) {
            return [];
        }

        return array_map(static function (array $r): array {
            $d = Clock::toDisplay(new \DateTimeImmutable((string) $r['scheduled_start'], new \DateTimeZone('UTC')));

            return [
                'label' => \Keepnew\Booking\SeriesService::ucfirst(\Keepnew\Support\DateFmt::long($d->format('Y-m-d'))),
                'hour' => \Keepnew\Booking\SeriesService::hour($d->format('H:i')),
                'url' => '/rdv/' . $r['manage_token'],
            ];
        }, $this->db->select(
            "SELECT b.manage_token, j.scheduled_start FROM bookings b JOIN jobs j ON j.booking_id = b.id
              WHERE b.series_id = :s AND b.id <> :b AND b.status IN ('pending','confirmed') AND j.status = 'scheduled' AND j.scheduled_start > :now
              ORDER BY j.scheduled_start LIMIT 24",
            ['s' => (int) $booking['series_id'], 'b' => (int) $booking['id'], 'now' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        ));
    }

    /**
     * Tout ce que la page affiche : prénom, rendez-vous, lieu, prestations TVAC, conseils.
     *
     * @return array<string, mixed>|null
     */
    private function page(string $token): ?array
    {
        try {
            $booking = $this->bookings->findByManageToken($token);
        } catch (NotFoundException) {
            return null;
        }
        $bookingId = (int) $booking['id'];
        $customer = $this->db->selectOne(
            'SELECT first_name, last_name, company_name FROM customers WHERE id = :id',
            ['id' => (int) $booking['customer_id']],
        ) ?? [];
        $job = $this->db->selectOne(
            "SELECT j.id, j.mode, j.status, j.scheduled_start, j.arrival_from, j.arrival_to,
                    a.street, a.number, a.box, a.postal_code, a.city,
                    l.name AS location_name, l.address_line AS location_street, l.postal_code AS location_postal,
                    l.city AS location_city, l.lat AS location_lat, l.lng AS location_lng
               FROM jobs j
               LEFT JOIN addresses a ON a.id = j.address_id
               LEFT JOIN locations l ON l.id = j.location_id
              WHERE j.booking_id = :b
              ORDER BY j.status = 'cancelled', j.id LIMIT 1",
            ['b' => $bookingId],
        );

        $vatBp = (int) $booking['vat_rate_bp'];
        $items = $this->db->select(
            'SELECT service_id, mode, label_snapshot, quantity, line_total_cents FROM booking_items WHERE booking_id = :b ORDER BY id',
            ['b' => $bookingId],
        );
        // Passage d'un abonnement prépayé : lien vers l'espace abonnement.
        $portalUrl = '';
        if (!empty($booking['subscription_id'])) {
            $subToken = $this->db->scalar('SELECT manage_token FROM subscriptions WHERE id = :id', ['id' => (int) $booking['subscription_id']]);
            $portalUrl = $subToken !== null ? '/abonnement/' . $subToken : '';
        }
        $lines = [];
        foreach ($items as $it) {
            $label = (string) $it['label_snapshot'];
            if ((int) $it['quantity'] > 1) {
                $label .= ' ×' . (int) $it['quantity'];
            }
            $lines[] = [$label, Money::addVat((int) $it['line_total_cents'], $vatBp)];
        }
        if ((int) $booking['travel_surcharge_cents'] > 0) {
            $lines[] = ['Déplacement', Money::addVat((int) $booking['travel_surcharge_cents'], $vatBp)];
        }
        if ((int) $booking['discount_cents'] > 0) {
            // Déduite du total : la colonne s'additionne au centime près.
            $lines[] = ['Remise', min(0, (int) $booking['total_cents'] - array_sum(array_column($lines, 1)))];
        }

        $status = (string) $booking['status'];
        $workshop = ($job['mode'] ?? '') === 'workshop';
        $start = ($job['scheduled_start'] ?? null) !== null ? new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')) : null;
        $awaiting = $job !== null && $job['status'] === 'unscheduled' && !in_array($status, ['cancelled', 'completed'], true);

        $name = trim(((string) ($customer['first_name'] ?? '')) . ' ' . ((string) ($customer['last_name'] ?? '')));
        if ($workshop) {
            $placeTitle = trim((string) ($job['location_name'] ?? '')) ?: 'Atelier Keepnew';
            $placeLine = trim(((string) ($job['location_street'] ?? '')) . ', ' . trim(((string) ($job['location_postal'] ?? '')) . ' ' . ((string) ($job['location_city'] ?? ''))), ', ');
            $destination = ($job['location_lat'] ?? null) !== null
                ? $job['location_lat'] . ',' . $job['location_lng']
                : $placeLine;
            $mapUrl = $placeLine !== '' ? 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($destination) : '';
        } else {
            $placeTitle = 'Chez vous' . ($name !== '' ? ' · ' . $name : '');
            $street = trim(((string) ($job['street'] ?? '')) . ' ' . ((string) ($job['number'] ?? '')));
            if (($job['box'] ?? '') !== '' && $job['box'] !== null) {
                $street .= ' bte ' . $job['box'];
            }
            $placeLine = trim($street . ', ' . trim(((string) ($job['postal_code'] ?? '')) . ' ' . ((string) ($job['city'] ?? ''))), ', ');
            $mapUrl = '';
        }

        $rebookUrl = '';
        if (in_array($status, ['cancelled', 'completed'], true)) {
            try {
                $links = $this->notifications->links();
                $rebookUrl = $links->url($links->code('rebook', $bookingId, (int) $booking['customer_id']));
            } catch (\Throwable) {
                $rebookUrl = '';
            }
        }

        // Véhicule à domicile, sans date : la question eau et électricité d'abord.
        $question = null;
        if ($awaiting && $this->utilities->waiting($bookingId)) {
            $question = $this->utilities->texts() + ['offer' => $this->edits->workshopOffer($bookingId)];
        }

        return [
            'reference' => (string) $booking['reference'],
            'utilities' => $question,
            'status' => $status,
            'first_name' => trim((string) ($customer['first_name'] ?? '')),
            'job_id' => $job !== null ? (int) $job['id'] : null,
            'workshop' => $workshop,
            'awaiting' => $awaiting,
            'can_change' => !in_array($status, ['cancelled', 'completed', 'in_progress', 'no_show'], true)
                && $job !== null && in_array($job['status'], ['unscheduled', 'scheduled'], true)
                && $this->bookings->withinSelfServiceWindow($token),
            'day' => $start !== null ? $this->dayTitle($start) : '',
            'hours' => $start !== null ? $this->hoursText($start, $job, $workshop, !empty($booking['subscription_id'])) : '',
            'current' => $start !== null ? $this->dayAndHour($start) : '',
            'current_date' => $start !== null ? Clock::format($start, 'Y-m-d') : '',
            'current_month' => $start !== null ? Clock::format($start, 'Y-m') : '',
            'place_title' => $placeTitle,
            'place_line' => $placeLine,
            'map_url' => $mapUrl,
            'lines' => $lines,
            'total_cents' => (int) $booking['total_cents'],
            'pay_note' => $workshop ? 'À régler à la reprise : cash, QR code ou virement.' : 'À régler après l\'intervention : cash, QR code ou virement.',
            'tips' => in_array($status, ['pending', 'confirmed'], true) ? $this->notifications->prepTips($items) : [],
            'calendar_url' => $start !== null && $status === 'confirmed' ? '/rdv/' . $token . '/agenda' : '',
            'rebook_url' => $portalUrl !== '' || !empty($booking['series_id']) ? '' : $rebookUrl,
            'subscription_url' => $portalUrl,
            'other_dates' => $this->otherDates($booking),
        ];
    }

    /** « Mardi 22 décembre », « Demain, mercredi 23 décembre », « Aujourd'hui, … ». */
    private function dayTitle(\DateTimeImmutable $start): string
    {
        $local = Clock::toDisplay($start);
        $today = Clock::toDisplay(Clock::nowUtc());
        $long = DateFmt::long($local, $local->format('Y') !== $today->format('Y'));
        $days = (int) $today->setTime(0, 0)->diff($local->setTime(0, 0))->format('%r%a');

        return match ($days) {
            0 => 'Aujourd\'hui, ' . $long,
            1 => 'Demain, ' . $long,
            default => mb_strtoupper(mb_substr($long, 0, 1)) . mb_substr($long, 1),
        };
    }

    /** @param array<string, mixed> $job */
    private function hoursText(\DateTimeImmutable $start, array $job, bool $workshop, bool $window = false): string
    {
        if ($workshop) {
            return 'Dépôt à ' . self::hour(Clock::toDisplay($start)) . ' à l\'atelier';
        }
        // À domicile : l'heure choisie ; un SMS prévient du départ du
        // technicien. Les passages d'abonnement gardent leur plage d'arrivée.
        if (!$window) {
            return 'Arrivée du technicien à ' . self::hour(Clock::toDisplay($start)) . '. Vous recevrez un SMS quand il partira chez vous.';
        }
        $from = ($job['arrival_from'] ?? null) !== null ? new \DateTimeImmutable((string) $job['arrival_from'], new \DateTimeZone('UTC')) : $start;
        $to = ($job['arrival_to'] ?? null) !== null ? new \DateTimeImmutable((string) $job['arrival_to'], new \DateTimeZone('UTC')) : $from->modify('+120 minutes');

        return 'Arrivée du technicien entre ' . self::hour(Clock::toDisplay($from)) . ' et ' . self::hour(Clock::toDisplay($to));
    }

    /** « mardi 22 décembre, 8 h 30 » */
    private function dayAndHour(\DateTimeImmutable $utc): string
    {
        $local = Clock::toDisplay($utc);

        return DateFmt::long($local, $local->format('Y') !== Clock::toDisplay(Clock::nowUtc())->format('Y')) . ', ' . self::hour($local);
    }

    private static function hour(\DateTimeImmutable $local): string
    {
        $m = (int) $local->format('i');

        return (int) $local->format('G') . ' h' . ($m > 0 ? ' ' . sprintf('%02d', $m) : '');
    }

    /**
     * GET /rdv/{token}/creneaux/mois?job_id=X&month=YYYY-MM
     */
    public function slotDates(Request $request): Response
    {
        $token = $this->token($request);
        $jobId = $this->ownedJobId($request, $token);
        if ($jobId === null || !$this->bookings->withinSelfServiceWindow($token)) {
            return Response::json(['dates' => []])->withHeader('Cache-Control', 'no-store');
        }

        $month = $request->string('month');
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = Clock::format(Clock::nowUtc(), 'Y-m');
        }

        return Response::json(['dates' => $this->availability->datesWithSlots($jobId, $month)])
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * GET /rdv/{token}/creneaux?job_id=X&date=YYYY-MM-DD
     */
    public function slotsForDate(Request $request): Response
    {
        $token = $this->token($request);
        $jobId = $this->ownedJobId($request, $token);
        $date = $request->string('date');
        if ($jobId === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !$this->bookings->withinSelfServiceWindow($token)) {
            return Response::json(['slots' => []])->withHeader('Cache-Control', 'no-store');
        }

        return Response::json(['slots' => $this->availability->slotsForDate($jobId, $date)])
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * POST /rdv/{token}/replanifier — le client choisit une date/heure ;
     * le technicien est résolu et vérifié côté serveur au moment de la
     * soumission (jamais transmis par le client), même logique de choix
     * automatique que le sélecteur admin (technicien déjà assigné s'il est
     * encore libre à ce créneau, sinon le premier disponible).
     */
    public function reschedule(Request $request): Response
    {
        $token = $this->token($request);
        $jobId = $this->ownedJobId($request, $token);
        $date = $request->string('date');
        $time = $request->string('time');
        if ($jobId === null || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            return $this->redirectWithFlash($token, 'Créneau invalide.');
        }

        $job = $this->db->selectOne('SELECT mode, technician_id, scheduled_start FROM jobs WHERE id = :id', ['id' => $jobId]);
        if ($job === null) {
            return $this->redirectWithFlash($token, 'Prestation introuvable.');
        }

        $slots = $this->availability->slotsForDate($jobId, $date);
        $techs = $slots[$time] ?? [];
        if ($techs === []) {
            return $this->redirectWithFlash($token, 'Ce créneau n\'est plus disponible, merci d\'en choisir un autre.');
        }
        $currentTechId = (int) ($job['technician_id'] ?? 0);
        $chosen = null;
        foreach ($techs as $t) {
            if ((int) $t['id'] === $currentTechId) {
                $chosen = $t;
                break;
            }
        }
        $chosen ??= $techs[0];

        $startUtc = Clock::fromDisplay($date . ' ' . $time)->format('Y-m-d H:i:s');

        try {
            $this->bookings->schedule($token, [
                (string) $job['mode'] => [
                    'technician_id' => (int) $chosen['id'],
                    'bay_id' => $chosen['bay_id'] ?? null,
                    'start_utc' => $startUtc,
                ],
            ]);
        } catch (HttpException $e) {
            return $this->redirectWithFlash($token, $e->getMessage());
        }

        if ($job['scheduled_start'] === null) {
            return $this->redirectWithFlash($token, 'C\'est noté : votre rendez-vous est confirmé. Vous recevez la confirmation par e-mail.', 'ok');
        }
        $before = Clock::format(new \DateTimeImmutable((string) $job['scheduled_start'], new \DateTimeZone('UTC')), 'Y-m-d\\TH:i');

        return Response::redirect('/rdv/' . $token . '?deplace=1&avant=' . rawurlencode($before));
    }

    /**
     * POST /rdv/{token}/annuler
     */
    public function cancel(Request $request): Response
    {
        $token = $this->token($request);
        try {
            $this->bookings->cancel($token, $request->string('raison'));
        } catch (HttpException $e) {
            return $this->redirectWithFlash($token, $e->getMessage());
        }

        return $this->redirectWithFlash($token, 'Votre rendez-vous est annulé. Vous recevez la confirmation par e-mail.', 'ok');
    }

    // --- Helpers -----------------------------------------------------------

    private function token(Request $request): string
    {
        return (string) $request->attribute('token');
    }

    /**
     * Vérifie que le job appartient bien à la commande de ce token (jamais
     * faire confiance à un job_id transmis par le client sans ce contrôle).
     */
    private function ownedJobId(Request $request, string $token): ?int
    {
        $jobId = $request->int('job_id');
        if ($jobId <= 0) {
            return null;
        }
        try {
            $bookingId = (int) $this->bookings->findByManageToken($token)['id'];
        } catch (NotFoundException) {
            return null;
        }
        $owned = $this->db->scalar('SELECT id FROM jobs WHERE id = :j AND booking_id = :b', ['j' => $jobId, 'b' => $bookingId]);

        return $owned !== null ? $jobId : null;
    }

    /**
     * @return array{contact_phone:?string, contact_email:?string, terms_url:?string}
     */
    private function contact(): array
    {
        $rows = $this->db->select(
            "SELECT `key`, `value` FROM settings WHERE `key` IN ('company.phone', 'company.email', 'company.terms_url')",
        );
        $byKey = [];
        foreach ($rows as $r) {
            $byKey[$r['key']] = $r['value'];
        }

        return [
            'contact_phone' => $byKey['company.phone'] ?? null,
            'contact_email' => $byKey['company.email'] ?? null,
            'terms_url' => $byKey['company.terms_url'] ?? null,
        ];
    }

    private function redirectWithFlash(string $token, string $message, string $type = 'error'): Response
    {
        // Pas de session admin ici (visiteur public) — message transmis en
        // query string, affiché puis ignoré au rendu (repli simple, pas de
        // flash-session nécessaire pour une seule page sans navigation complexe).
        return Response::redirect('/rdv/' . $token . '?msg=' . rawurlencode($message) . '&msgtype=' . $type);
    }
}
