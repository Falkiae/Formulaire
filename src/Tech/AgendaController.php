<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Cash\CashService;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugTourService;
use Keepnew\Support\Clock;

/**
 * App technicien, onglet « Agenda » : mon planning, celui de l'équipe ou d'un
 * collègue ; déplacer un rendez-vous, le confier (gérant et planification).
 */
final class AgendaController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly AgendaService $agenda,
        private readonly CashService $cash,
        private readonly RugTourService $tours,
    ) {
    }

    /** @return array{0:array<string, mixed>, 1:array{me:int, manager:bool, sees_team:bool, move:string}}|null */
    private function who(): ?array
    {
        $tech = $this->db->selectOne('SELECT * FROM technicians WHERE user_id = :u', ['u' => (int) $this->session->userId()]);

        return $tech === null ? null : [$tech, AgendaService::access($tech, (string) $this->session->get('user_role', ''))];
    }

    private function noProfile(): Response
    {
        return $this->view->render('tech/no-profile', ['user_name' => $this->session->get('user_name')], 403);
    }

    private static function date(string $value, string $default): string
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $d !== false && $d->format('Y-m-d') === $value ? $value : $default;
    }

    /**
     * L'agenda demandé : le mien, l'équipe, ou un collègue.
     *
     * @param array<string, mixed> $tech
     * @param array{me:int, manager:bool, sees_team:bool, move:string} $access
     * @return array{view:string, person:?array<string, mixed>, team:array<int, array<string, mixed>>, shown:list<int>, query:string}
     */
    private function scope(Request $request, array $tech, array $access): array
    {
        $me = $access['me'];
        $team = array_replace(
            [$me => ['id' => $me, 'first' => trim((string) $tech['first_name']), 'last' => trim((string) $tech['last_name']), 'phone' => trim((string) ($tech['phone'] ?? ''))]],
            array_column($this->agenda->team(), null, 'id'),
        );
        $qui = $request->string('qui');
        $view = !$access['sees_team'] || count($team) < 2 ? 'moi' : ($qui === 'equipe' ? 'equipe' : (ctype_digit($qui) && (int) $qui !== $me && isset($team[(int) $qui]) ? 'autre' : 'moi'));

        return [
            'view' => $view,
            'person' => $view === 'autre' ? $team[(int) $qui] : null,
            'team' => $team,
            'shown' => $view === 'equipe' ? array_keys($team) : [$view === 'autre' ? (int) $qui : $me],
            'query' => $view === 'equipe' ? '&qui=equipe' : ($view === 'autre' ? '&qui=' . (int) $qui : ''),
        ];
    }

    /**
     * GET /tech/agenda?date=&qui=equipe|{id} — une semaine entière (la mienne
     * ou celle d'un collègue), ou une journée de toute l'équipe.
     */
    public function index(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        [$tech, $access] = $who;
        $nowLocal = Clock::toDisplay(Clock::nowUtc());
        $today = $nowLocal->format('Y-m-d');
        $date = self::date($request->string('date'), $today);
        $scope = $this->scope($request, $tech, $access);
        $shown = $scope['shown'];
        $whole = $scope['view'] !== 'equipe';

        $monday = AgendaService::monday($date);
        $sunday = (new \DateTimeImmutable($monday))->modify('+6 days')->format('Y-m-d');
        $stops = $this->agenda->stops($monday, $sunday, $shown, $scope['view'] === 'moi');
        if ($whole && RugService::enabled($this->db)) {
            $stops = [...$stops, ...AgendaService::presence($this->tours->atelierAgenda($monday, $sunday), $shown)];
        }
        $stops = [...$stops, ...$this->agenda->blocked($monday, $sunday, $shown)];
        $byDay = [];
        foreach ($stops as $s) {
            $byDay[$s['date']][] = $s;
        }
        $schedules = $this->agenda->schedules($whole ? $monday : $date, $whole ? $sunday : $date, $shown);
        $week = [];
        for ($i = 0; $i < 7; $i++) {
            $day = (new \DateTimeImmutable($monday))->modify('+' . $i . ' days')->format('Y-m-d');
            $n = count(array_filter($byDay[$day] ?? [], AgendaService::counts(...)));
            $week[$day] = ['n' => $n, 'dots' => AgendaService::dots($n, count($shown)), 'off' => $whole && $n === 0 && $schedules[$shown[0]][$day]['off']];
        }

        return $this->view->render('tech/agenda', $scope + [
            'csrf' => $this->csrf->field(),
            'tech' => $tech,
            'access' => $access,
            'role' => (string) $this->session->get('user_role', ''),
            'push' => \Keepnew\Push\PushDevices::enabled($this->db),
            'bell' => \Keepnew\Push\Bell::badge($this->db, (int) $this->session->userId()),
            'cash' => CashService::enabled($this->db) && $this->cash->startDate() !== null,
            'date' => $date,
            'today' => $today,
            'now' => (int) $nowLocal->format('G') * 60 + (int) $nowLocal->format('i'),
            'week' => $week,
            'days' => $byDay,
            'schedules' => $schedules,
            'moved' => $this->session->pullFlash('tech_moved'),
            'flash' => $this->session->pullFlash('tech_ok'),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /**
     * GET /tech/agenda/mois?mois=Y-m&date=&qui= — calendrier pour aller à une
     * date (fenêtre du bas, ou page entière sans JavaScript).
     */
    public function month(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        [$tech, $access] = $who;
        $today = Clock::format(Clock::nowUtc(), 'Y-m-d');
        $date = self::date($request->string('date'), $today);
        $month = $request->string('mois');
        $month = preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : substr($date, 0, 7);
        $scope = $this->scope($request, $tech, $access);

        $from = AgendaService::monday($month . '-01');
        $to = (new \DateTimeImmutable($from))->modify('+41 days')->format('Y-m-d');
        $count = [];
        foreach ($this->agenda->stops($from, $to, $scope['shown'], $scope['view'] === 'moi') as $s) {
            $count[$s['date']] = ($count[$s['date']] ?? 0) + (AgendaService::counts($s) ? 1 : 0);
        }

        return $this->view->render('tech/agenda-month', $scope + [
            'partial' => $request->header('X-Tech-Sheet') !== null,
            'back' => '/tech/agenda?date=' . $date . $scope['query'],
            'date' => $date,
            'today' => $today,
            'month' => $month,
            'from' => $from,
            'to' => $to,
            'count' => $count,
        ]);
    }

    /**
     * POST /tech/job/{id}/aujourdhui — « Je le fais aujourd'hui » : un
     * rendez-vous à venir passe à maintenant.
     */
    public function today(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        $access = $who[1];
        $job = $this->job($request, $access);
        $page = '/tech/job/' . (int) $job['id'];
        if ((int) $job['technician_id'] !== $access['me']) {
            return Response::redirect('/tech/agenda/rdv/' . (int) $job['id']);
        }
        if (!AgendaService::canMove($access, $job)) {
            $this->session->flash('tech_error', 'Vous ne pouvez pas changer la date : demandez au bureau.');
        } elseif ($this->agenda->doToday($job, $this->session->userId())) {
            $this->session->flash('tech_ok', 'Le rendez-vous est maintenant aujourd\'hui.');
        }

        return Response::redirect($page);
    }

    /**
     * Rendez-vous d'un collègue (ou le sien) qu'on a le droit de voir.
     *
     * @param array{me:int, manager:bool, sees_team:bool, move:string} $access
     * @return array<string, mixed>
     */
    private function job(Request $request, array $access): array
    {
        $job = $this->agenda->job((int) $request->attribute('id'));
        if ($job === null || (!$access['sees_team'] && (int) $job['technician_id'] !== $access['me'])) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }

        return $job;
    }

    /** L'agenda de la personne chez qui se trouve le rendez-vous, ce jour-là. */
    private static function back(array $access, int $techId, string $date): string
    {
        return '/tech/agenda?date=' . $date . ($techId === $access['me'] ? '' : '&qui=' . $techId);
    }

    /**
     * GET /tech/agenda/rdv/{id} — fiche courte d'un rendez-vous (fenêtre du
     * bas, ou page entière sans JavaScript).
     */
    public function sheet(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        $access = $who[1];
        $job = $this->job($request, $access);
        if ((int) $job['technician_id'] === $access['me']) {
            return Response::redirect('/tech/job/' . (int) $job['id'] . '?de=agenda');
        }

        return $this->view->render('tech/agenda-job', [
            'job' => $job,
            'access' => $access,
            'can_move' => AgendaService::canMove($access, $job),
            'partial' => $request->header('X-Tech-Sheet') !== null,
            'back' => self::back($access, (int) $job['technician_id'], (string) $job['stop']['date']),
        ]);
    }

    // ------------------------------------------------------------------
    // Déplacer
    // ------------------------------------------------------------------

    /**
     * GET /tech/job/{id}/deplacer?mois=Y-m&jour=Y-m-d — jours et heures libres
     * de la personne qui a le rendez-vous.
     */
    public function moveForm(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        $access = $who[1];
        $job = $this->job($request, $access);
        $back = $this->backFrom($access, $job);
        if (!AgendaService::canMove($access, $job)) {
            $this->session->flash('tech_error', in_array($job['status'], ['scheduled', 'en_route'], true)
                ? 'Vous ne pouvez pas déplacer ce rendez-vous : demandez au bureau.'
                : 'Ce rendez-vous est déjà commencé ou terminé : il ne se déplace plus.');

            return Response::redirect(self::back($access, (int) $job['technician_id'], (string) $job['stop']['date']));
        }

        $today = Clock::format(Clock::nowUtc(), 'Y-m-d');
        $day = self::date($request->string('jour'), '');
        $day = $day >= $today ? $day : '';
        $hours = $day === '' ? null : [
            'date' => $day,
            'times' => array_keys($this->agenda->freeTimes($job, $day)),
            'others' => array_values(array_filter(
                $this->agenda->stops($day, $day, [(int) $job['technician_id']]),
                static fn (array $s): bool => AgendaService::counts($s) && !($s['type'] !== 'tap' && $s['id'] === (int) $job['id']),
            )),
        ];
        if ($request->header('X-Tech-Sheet') !== null) {
            return $this->view->render('tech/_move_hours', ['hours' => $hours]);
        }

        $month = $request->string('mois');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? $month : substr($day ?: max($today, (string) $job['stop']['date']), 0, 7);
        $month = max($month, substr($today, 0, 7));

        return $this->view->render('tech/move', [
            'csrf' => $this->csrf->field(),
            'job' => $job,
            'access' => $access,
            'back' => $back,
            'today' => $today,
            'month' => $month,
            'free' => $this->agenda->freeDays($job, $month),
            'hours' => $hours,
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** Retour : sa fiche si le rendez-vous est à lui, sinon l'agenda du collègue. */
    private function backFrom(array $access, array $job): string
    {
        return (int) $job['technician_id'] === $access['me']
            ? '/tech/job/' . (int) $job['id']
            : self::back($access, (int) $job['technician_id'], (string) $job['stop']['date']);
    }

    /**
     * POST /tech/job/{id}/deplacer
     */
    public function move(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        $access = $who[1];
        $job = $this->job($request, $access);
        $form = '/tech/job/' . (int) $job['id'] . '/deplacer';
        if (!AgendaService::canMove($access, $job)) {
            return Response::redirect($form);
        }
        $date = self::date($request->string('jour'), '');
        $time = $request->string('heure');
        $reason = in_array($request->string('raison'), AgendaService::REASONS, true) ? $request->string('raison') : '';
        if ($date === '' || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1) {
            $this->session->flash('tech_error', 'Choisissez un jour et une heure.');

            return Response::redirect($form . ($date !== '' ? '?jour=' . $date : ''));
        }

        $r = $this->agenda->move($job, $date, $time, $reason, $this->session->userId());
        if (!$r['ok']) {
            $this->session->flash('tech_error', $r['error']);

            return Response::redirect($form . '?jour=' . $date);
        }
        $this->session->flash('tech_moved', [
            'title' => 'Rendez-vous déplacé.',
            'text' => $r['told'] ? $job['stop']['customer'] . ' reçoit la nouvelle date.' : 'Aucun message n\'est parti : prévenez ' . $job['stop']['customer'] . ' par téléphone.',
            'phone' => $r['told'] ? '' : (string) ($job['phone'] ?? ''),
        ]);

        return Response::redirect(self::back($access, (int) $job['technician_id'], $date));
    }

    // ------------------------------------------------------------------
    // Confier
    // ------------------------------------------------------------------

    /**
     * GET /tech/agenda/rdv/{id}/confier — qui est libre à ce moment-là.
     */
    public function assignForm(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        $access = $who[1];
        $job = $this->job($request, $access);
        $back = self::back($access, (int) $job['technician_id'], (string) $job['stop']['date']);
        if (!$access['manager'] || !AgendaService::canMove($access, $job)) {
            return Response::redirect($back);
        }

        return $this->view->render('tech/agenda-assign', [
            'csrf' => $this->csrf->field(),
            'job' => $job,
            'access' => $access,
            'people' => $this->agenda->candidates($job),
            'partial' => $request->header('X-Tech-Sheet') !== null,
            'back' => $back,
        ]);
    }

    /**
     * POST /tech/agenda/rdv/{id}/confier
     */
    public function assign(Request $request): Response
    {
        $who = $this->who();
        if ($who === null) {
            return $this->noProfile();
        }
        $access = $who[1];
        $job = $this->job($request, $access);
        $date = (string) $job['stop']['date'];
        $from = (int) $job['technician_id'];
        if (!$access['manager'] || !AgendaService::canMove($access, $job)) {
            return Response::redirect(self::back($access, $from, $date));
        }
        $to = $request->int('technician_id');
        $r = $this->agenda->assign($job, $to, $this->session->userId());
        if (!$r['ok']) {
            $this->session->flash('tech_error', $r['error']);

            return Response::redirect(self::back($access, $from, $date));
        }
        $name = trim((string) $this->db->scalar('SELECT first_name FROM technicians WHERE id = :t', ['t' => $to]));
        $this->session->flash('tech_moved', [
            'title' => 'Rendez-vous confié à ' . ($to === $access['me'] ? 'vous' : $name) . '.',
            'text' => $r['travel_fits'] ? 'Même heure : le client ne reçoit rien.' : 'Attention, le trajet est serré avec ses autres arrêts.',
            'phone' => '',
        ]);

        return Response::redirect(self::back($access, $to, $date));
    }
}
