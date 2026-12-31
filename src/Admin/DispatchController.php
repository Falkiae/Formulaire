<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\Utilities;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Support\Clock;
use Keepnew\Technician\Leave;
use Keepnew\Technician\TechnicianRepository;
use Keepnew\Zone\ZoneRepository;

/**
 * Dispatch : vue Jour du planning — une colonne par technicien sur une grille
 * horaire, la liste « À placer » à côté, avec les mêmes filtres
 * territoire/technicien que le calendrier Semaine/Mois.
 *
 * Une carte se glisse sur une colonne (POST /admin/dispatch/reassign) ; la
 * fiche du rendez-vous garde son sélecteur de créneaux pour qui préfère le
 * clavier ou travaille sur téléphone.
 */
final class DispatchController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly DispatchService $dispatch,
        private readonly ZoneRepository $zones,
        private readonly TechnicianRepository $technicians,
        private readonly Database $db,
        private readonly BookingService $bookings,
    ) {
    }

    /**
     * GET /admin/dispatch?date=YYYY-MM-DD&mode=&tech=&zone_id=&location_id=
     */
    public function index(Request $request): Response
    {
        $date = $request->string('date') ?: Clock::format(Clock::nowUtc(), 'Y-m-d');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            $date = Clock::format(Clock::nowUtc(), 'Y-m-d');
        }

        $filters = ScheduleFilters::parse($request);
        $today = Clock::format(Clock::nowUtc(), 'Y-m-d');
        $leave = $this->dispatch->leave($date, $date);
        $jobs = Leave::mark($this->dispatch->range($date, $date, $filters), $leave, $today);
        $unassigned = $this->dispatch->unscheduledJobs();

        // range() exclut déjà les jobs annulés (status NOT IN ('cancelled')).
        $vatRateBp = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'finance.vat_rate_bp'") ?? 2100);
        $totalDurationMin = array_sum(array_map(static fn (array $j): int => $j['duration_min'] ?? 0, $jobs));
        $totalHtCents = array_sum(array_map(static fn (array $j): int => $j['total_ht_cents'], $jobs));
        $totalTvacCents = (int) round($totalHtCents * (10000 + $vatRateBp) / 10000);

        // Itinéraire : arrêts domicile géolocalisés, dans l'ordre chronologique
        // déjà garanti par DispatchService::range() (ORDER BY scheduled_start).
        $stops = array_values(array_filter(
            $jobs,
            static fn (array $j): bool => $j['mode'] === 'onsite' && $j['lat'] !== null && $j['lng'] !== null,
        ));
        $routeUrl = count($stops) >= 2
            ? 'https://www.google.com/maps/dir/' . implode('/', array_map(
                static fn (array $j): string => $j['lat'] . ',' . $j['lng'],
                $stops,
            ))
            : null;

        return $this->view->render('admin/dispatch', [
            'csrf_token' => $this->csrf->token(),
            'date' => $date,
            'today' => $today,
            'now_local' => Clock::format(Clock::nowUtc(), 'H:i'),
            'prev' => (new \DateTimeImmutable($date))->modify('-1 day')->format('Y-m-d'),
            'next' => (new \DateTimeImmutable($date))->modify('+1 day')->format('Y-m-d'),
            'technicians' => $this->dispatch->activeTechnicians(),
            'jobs' => $jobs,
            'tours' => Leave::mark($this->dispatch->rugTours($date, $date, $filters), $leave, $today),
            // Congés du jour : [technicien][date], voir Leave::days().
            'leave' => $leave,
            // Temps bloqué du jour : [technicien][date], voir DispatchService::blocks().
            'blocks' => $this->dispatch->blocks($date, $date, (int) $filters['technician_id']),
            'blocks_on' => $this->dispatch->blocksEnabled(),
            'unassigned' => $unassigned,
            'filters' => $filters,
            'filter_qs' => ScheduleFilters::queryString($filters),
            'territories' => ScheduleFilters::territories($this->zones, $this->technicians),
            'week_of' => (new \DateTimeImmutable($date))->modify('-' . (((int) (new \DateTimeImmutable($date))->format('N')) - 1) . ' days')->format('Y-m-d'),
            'month_of' => (new \DateTimeImmutable($date))->format('Y-m'),
            'summary' => [
                'job_count' => count($jobs),
                'total_duration_min' => $totalDurationMin,
                'total_tvac_cents' => $totalTvacCents,
                'route_url' => $routeUrl,
            ],
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * GET /admin/dispatch/trajets?job_id=&techs=1,2&from=&to=  (JSON)
     *
     * Ce qui occupe les journées affichées et la route avant et après, vues
     * depuis le rendez-vous qu'on glisse. Lecture seule.
     */
    public function routes(Request $request): Response
    {
        $from = $request->string('from');
        $to = $request->string('to');
        $isDate = static fn (string $d): bool => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && strtotime($d) !== false;
        if (!$isDate($from) || !$isDate($to) || $to < $from || (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days > 6) {
            return Response::json(['error' => 'Dates invalides.'], 422);
        }
        // Le calcul peut prendre un instant : ne bloque pas les autres
        // requêtes de la même session (ouvrir une fiche, enregistrer).
        session_write_close();

        $active = array_map('intval', array_column($this->dispatch->activeTechnicians(), 'id'));
        $techs = array_values(array_intersect($active, array_map('intval', explode(',', $request->string('techs')))));
        $data = $this->dispatch->routeDays($request->int('job_id'), $techs, $from, $to);

        return $data === null ? Response::json(['error' => 'Rendez-vous introuvable.'], 404) : Response::json($data);
    }

    /**
     * POST /admin/dispatch/reassign  (JSON) — { job_id, technician_id, start_utc?, force? }
     *
     * Refusé (409) si le technicien est déjà pris, ou si l'heure est trop juste
     * pour la route et que `force` (« Placer quand même ») n'est pas demandé.
     */
    public function reassign(Request $request): Response
    {
        $jobId = $request->int('job_id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $jobId]) ?? 0);
        $previousStart = $bookingId > 0 ? $this->bookings->nextAppointmentStart($bookingId) : null;

        // « Oui, le client a l'eau et l'électricité » : gardé avec la place.
        $answered = $bookingId > 0 && $request->string('utilities') === 'yes';
        $result = $this->dispatch->orNothing(
            function () use ($answered, $bookingId): void {
                if ($answered) {
                    (new Utilities($this->db))->confirm($bookingId, 'office');
                }
            },
            fn (): array => $this->dispatch->reassign(
                $jobId,
                $request->int('technician_id'),
                $request->string('start_utc') ?: null,
                $this->session->userId(),
                $request->bool('force'),
            ),
        );

        // Statut de la commande, confirmation d'une demande planifiée,
        // « rendez-vous déplacé », rappels : tout suit le planning.
        if ($result['ok'] && $bookingId > 0) {
            $this->bookings->afterScheduleChange($bookingId, $previousStart, $this->session->userId());
        }

        if (!empty($result['utilities'])) {
            $result['message'] = Utilities::refusal();
        } elseif ($result['off'] !== null) {
            $result['message'] = Leave::sentence($result['off']);
        }
        $status = $result['ok'] ? 200 : 409;

        return Response::json($result, $status);
    }
}
