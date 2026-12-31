<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\BookingService;
use Keepnew\Booking\SeriesService;
use Keepnew\Booking\Utilities;
use Keepnew\Booking\VisitPlanner;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\ClientMute;
use Keepnew\Subscription\SubscriptionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

/**
 * Rendez-vous récurrents (hors abonnement) : liste des séries, fiche, aperçu
 * des dates en direct, modifier le rythme, ajouter des dates, arrêter.
 */
final class SeriesController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly SeriesService $series,
        private readonly BookingService $bookings,
        private readonly DispatchService $dispatch,
    ) {
    }

    /** GET /admin/series */
    public function index(Request $request): Response
    {
        return $this->view->render('admin/series/index', [
            'enabled' => SeriesService::enabled($this->db),
            'rows' => $this->series->all(),
            'can_edit' => $this->canEdit(),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** GET /admin/serie/{id} */
    public function show(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $visits = $this->series->visits((int) $s['id']);

        return $this->view->render('admin/series/show', [
            's' => $s,
            'rule' => $this->series->rule($s),
            'visits' => $visits,
            'sum' => $this->series->summary($s, $visits),
            'upcoming' => count($this->series->upcomingIds((int) $s['id'])),
            'muted' => $this->series->muted((int) $s['id']),
            'can_mute' => ClientMute::enabled($this->db),
            'can_edit' => $this->canEdit(),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('series_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * POST /admin/series/apercu — dates calculées en direct, avec les
     * technicien·nes libres (création, modification, ajout de dates).
     */
    public function preview(Request $request): Response
    {
        try {
            $kind = $request->string('kind');
            $ignore = [];
            if ($kind === 'add') {
                $s = $this->series->find($request->int('series_id'));
                $rule = $this->series->rule($s);
                $dates = $this->series->nextDates($s, max(1, min(SeriesService::MAX_DATES, $request->int('count', 1))));
                $work = $this->series->work(json_decode((string) $s['template'], true));
            } else {
                $rule = $this->series->validate(self::ruleInput($request));
                $dates = SeriesService::datesFor($rule);
                if ($kind === 'edit') {
                    $s = $this->series->find($request->int('series_id'));
                    $work = $this->series->work(json_decode((string) $s['template'], true));
                    $ignore = $this->series->rhythmIds($s);
                } else {
                    $lines = json_decode($request->string('lines_json'), true);
                    $work = $this->bookings->workOf(
                        is_array($lines) ? array_values(array_filter($lines, 'is_array')) : [],
                        $request->string('mode') === 'workshop' ? 'workshop' : 'onsite',
                    );
                }
            }
        } catch (ValidationException $e) {
            return Response::json(['errors' => $e->errors()], 422);
        }
        $plan = $this->series->plan(
            SeriesService::rowsFrom($request->string('rows_json'), $dates),
            $rule['arrival_time'],
            $work,
            $rule['technician_id'],
            $ignore,
            SeriesService::keepsDay($rule),
        );
        $was = null;
        if ($kind === 'edit') {
            $days = $this->series->days($ignore);
            $was = array_map(static fn (?int $id): string => $id !== null ? $days[$id] : '', VisitPlanner::pair($days, $plan)[0]);
        }
        $n = count($plan);

        return Response::json([
            'rows' => self::previewRows($plan, $was, true),
            'endless' => $rule['end_mode'] === 'endless',
            'days' => self::monthDays($rule),
            'warn' => (new VisitPlanner($this->db))->dayWarning($plan, $rule['anchor_date'], $rule['arrival_time'], $rule['technician_id']),
            'say' => $kind === 'add' || $plan === [] ? null : [
                'title' => self::sentence($rule, $rule['arrival_time']),
                'text' => ($rule['end_mode'] === 'endless' ? 'Sans fin' : $n . ' rendez-vous') . ' à partir du ' . DateFmt::long($plan[0]['date'], false) . '.'
                    . ($kind === 'edit' ? ' Le prix ne change pas.' : ''),
            ],
        ]);
    }

    /**
     * Lignes de l'aperçu, pour l'écran (aussi pour les abonnements).
     *
     * @param list<array<string, mixed>> $plan
     * @param list<string>|null $was jour actuel de chaque rendez-vous
     * @return list<array<string, mixed>>
     */
    public static function previewRows(array $plan, ?array $was = null, bool $short = false): array
    {
        $year = $plan !== [] ? substr((string) $plan[0]['date'], 0, 4) : '';
        $label = static fn (string $ymd): string => SubscriptionService::shortDay(Clock::fromDisplay($ymd . ' 12:00:00'))
            . (substr($ymd, 0, 4) !== $year ? ' ' . substr($ymd, 0, 4) : '');
        $out = [];
        foreach ($plan as $i => $r) {
            $before = (string) ($was[$i] ?? '');
            $out[] = [
                'date' => $r['date'], 'series_date' => $r['series_date'], 'fixed' => $r['fixed'],
                'tech' => $r['tech'], 'tech_id' => $r['tech_id'], 'cars' => $r['cars'],
                'label' => $short ? $label((string) $r['date']) : $r['label'],
                'was' => $before !== '' && $before !== $r['date'] ? $label($before) : '',
                'hour' => $r['hour'], 'tech_name' => $r['tech_name'], 'state' => $r['state'], 'note' => $r['note'],
            ];
        }

        return $out;
    }

    /** « Toutes les 2 semaines, le dimanche, à 8 h 30 » */
    public static function sentence(array $rule, string $time): string
    {
        return SeriesService::ucfirst(SeriesService::every($rule)) . ', ' . SeriesService::dayLabel($rule) . ', à ' . SeriesService::hour($time);
    }

    /** @return array{nth:string, day:string}|null choix « le 2ᵉ mardi » ou « le 12 » d'un rythme mensuel */
    public static function monthDays(array $rule): ?array
    {
        return $rule['every_unit'] === 'month' ? [
            'nth' => SeriesService::dayLabel(['month_mode' => 'nth'] + $rule) . ' du mois',
            'day' => SeriesService::dayLabel(['month_mode' => 'day'] + $rule) . ' du mois',
        ] : null;
    }

    /** GET /admin/serie/{id}/modifier */
    public function editForm(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $upcoming = $this->series->rhythmIds($s);
        if ($upcoming === []) {
            return Response::redirect('/admin/serie/' . (int) $s['id'] . '/ajouter');
        }
        $rule = $this->series->rule($s);
        $first = $this->db->selectOne(
            'SELECT b.series_date, MIN(j.scheduled_start) AS at FROM bookings b JOIN jobs j ON j.booking_id = b.id WHERE b.id = :b GROUP BY b.id',
            ['b' => $upcoming[0]],
        );
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        $date = (string) $first['series_date'];
        if ($date < $today && $first['at'] !== null) {
            $date = Clock::format(new \DateTimeImmutable((string) $first['at'], new \DateTimeZone('UTC')), 'Y-m-d');
        }

        return $this->form($s, 'edit', ['first_date' => $date, 'count' => count($upcoming)] + $rule, []);
    }

    /** POST /admin/serie/{id}/modifier */
    public function update(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $input = self::ruleInput($request);
        try {
            $rule = $this->series->validate($input);
        } catch (ValidationException $e) {
            return $this->form($s, 'edit', $input + ['rows_json' => $request->string('rows_json')], $e->errors(), 422);
        }
        if (($missing = $this->answerUtilities($s, $request)) !== null) {
            return $this->form($s, 'edit', $input + ['rows_json' => $request->string('rows_json')], ['utilities' => $missing], 422);
        }
        $r = $this->series->replan(
            (int) $s['id'],
            $rule,
            SeriesService::rowsFrom($request->string('rows_json'), SeriesService::datesFor($rule)),
            $this->session->userId(),
        );

        return $this->back($s, 'Série modifiée : ' . self::dates($r['count']) . ' à venir.' . self::adapted($r['adapted']), $request->bool('send_email') ? 'series_updated' : null);
    }

    /** GET /admin/serie/{id}/ajouter */
    public function addForm(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));

        return $this->form($s, 'add', ['count' => 6] + $this->series->rule($s), []);
    }

    /** POST /admin/serie/{id}/ajouter */
    public function add(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $count = $request->int('count');
        if ($count < 1 || $count > SeriesService::MAX_DATES) {
            return $this->form($s, 'add', ['count' => $count] + $this->series->rule($s), ['series.count' => 'Indiquez entre 1 et ' . SeriesService::MAX_DATES . ' rendez-vous.'], 422);
        }
        if (($missing = $this->answerUtilities($s, $request)) !== null) {
            return $this->form($s, 'add', ['count' => $count, 'rows_json' => $request->string('rows_json')] + $this->series->rule($s), ['utilities' => $missing], 422);
        }
        $r = $this->series->addDates(
            (int) $s['id'],
            SeriesService::rowsFrom($request->string('rows_json'), $this->series->nextDates($s, $count)),
            $this->session->userId(),
        );

        return $this->back($s, self::dates($r['count']) . ($r['count'] > 1 ? ' ajoutées.' : ' ajoutée.') . self::adapted($r['adapted']), $request->bool('send_email') ? 'series_updated' : null);
    }

    /** POST /admin/serie/{id}/arreter */
    public function stop(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $n = $this->series->stop((int) $s['id'], $this->session->userId());

        return $this->back(
            $s,
            'Série arrêtée' . ($n > 0 ? ' : ' . $n . ' rendez-vous à venir annulé' . ($n > 1 ? 's' : '') : '') . '.',
            $n > 0 && $request->bool('send_email') ? 'series_stopped' : null,
        );
    }

    /** POST /admin/serie/{id}/notifications : couper ou réactiver les messages au client, pour toute la série. */
    public function notifications(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $notify = $request->string('notify') === '1';
        $this->series->setNotify((int) $s['id'], $notify);

        return $this->back($s, $notify ? 'Notifications au client réactivées pour toute la série.' : 'Notifications au client coupées pour toute la série.', null);
    }

    /** POST /admin/serie/{id}/terminer — « Ne pas prolonger » */
    public function close(Request $request): Response
    {
        $s = $this->series->find((int) $request->attribute('id'));
        $this->series->close((int) $s['id']);

        return $this->back($s, 'C\'est noté : cette série ne sera pas prolongée.', null);
    }

    /**
     * Champs du rythme, communs à la création et à la modification.
     *
     * @return array<string, mixed>
     */
    public static function ruleInput(Request $request): array
    {
        [$n, $unit] = match ($request->string('freq')) {
            'w1' => [1, 'week'],
            'w2' => [2, 'week'],
            'w3' => [3, 'week'],
            'm1' => [1, 'month'],
            default => [$request->int('every_n'), $request->string('every_unit')],
        };

        return [
            'freq' => $request->string('freq'),
            'every_n' => $n,
            'every_unit' => $unit,
            'month_mode' => $request->string('month_mode'),
            'first_date' => $request->string('first_date'),
            'arrival_time' => $request->string('arrival_time'),
            'technician_id' => $request->int('technician_id'),
            'end_mode' => $request->string('end_mode'),
            'count' => $request->int('count'),
            'end_date' => $request->string('end_date'),
        ];
    }

    /**
     * Série de véhicules à domicile sans réponse : « Oui » vaut pour toutes
     * ses dates ; sinon, aucune date ne se pose.
     *
     * @param array<string, mixed> $s
     * @return string|null ce qui manque
     */
    private function answerUtilities(array $s, Request $request): ?string
    {
        $utilities = new Utilities($this->db);
        if (!$utilities->seriesWaiting($s)) {
            return null;
        }
        if ($request->string('utilities') === 'yes') {
            $utilities->confirmAll('booking_series', (int) $s['id']);

            return null;
        }

        return $request->string('utilities') === 'no'
            ? 'Sans eau ni électricité, pas de rendez-vous à domicile. Ouvrez un rendez-vous de la série pour la passer à l\'atelier, ou arrêtez la série.'
            : 'Demandez au client s\'il peut fournir l\'eau et l\'électricité.';
    }

    /** Prévient le client si demandé, et le dit à l'équipe. */
    public static function told(SeriesService $series, string $event, int $id): string
    {
        if ($series->muted($id)) {
            return ' Le client n\'est pas prévenu (notifications coupées).';
        }

        return $series->notify($event, $id)
            ? ' Le client reçoit un seul e-mail.'
            : ' Aucun e-mail n\'est parti (pas d\'adresse, ou message désactivé) : prévenez le client par téléphone.';
    }

    public static function adapted(int $n): string
    {
        return $n > 0 ? ' ' . $n . ' date' . ($n > 1 ? 's ont' : ' a') . ' dû être adaptée' . ($n > 1 ? 's' : '') . ' (technicien ou jour) : vérifiez la liste.' : '';
    }

    private static function dates(int $n): string
    {
        return $n . ' date' . ($n > 1 ? 's' : '');
    }

    private function back(array $s, string $message, ?string $event): Response
    {
        if ($event !== null) {
            $message .= self::told($this->series, $event, (int) $s['id']);
        }
        $this->session->flash('series_ok', $message);

        return Response::redirect('/admin/serie/' . (int) $s['id']);
    }

    private function form(array $s, string $kind, array $rule, array $errors, int $status = 200): Response
    {
        $done = $this->series->summary($s)['done'];

        return $this->view->render('admin/series/edit', [
            's' => $s,
            'kind' => $kind,
            'rule' => $rule,
            'rhythm' => SeriesService::rhythm($this->series->rule($s)),
            'done' => $done,
            'before' => $kind === 'edit' ? count($this->series->upcomingIds((int) $s['id'])) - count($this->series->rhythmIds($s)) : 0,
            'errors' => $errors,
            'asks_utilities' => (new Utilities($this->db))->seriesWaiting($s),
            'technicians' => $this->dispatch->activeTechnicians(),
            'csrf' => $this->csrf->field(),
            'muted' => $this->series->muted((int) $s['id']),
            'user_name' => $this->session->get('user_name'),
        ], $status);
    }

    private function canEdit(): bool
    {
        return in_array((string) $this->session->get('user_role', ''), ['admin', 'dispatcher'], true);
    }
}
