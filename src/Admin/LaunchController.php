<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Brevo\BrevoSync;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Launch\FormerClients;
use Keepnew\Launch\Welcome;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SendingPause;
use Keepnew\Notification\TestMode;
use Keepnew\Support\Clock;

/**
 * Réglages → Lancement : les trois gestes du passage à la nouvelle plateforme,
 * chacun une seule fois. Réservé aux administrateurs. L'entrée de menu
 * disparaît quand les trois sont faits.
 */
final class LaunchController
{
    /** Premier jour proposé pour la relance des anciens clients. */
    private const DEFAULT_FROM = '2027-01-14';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly Welcome $welcome,
        private readonly FormerClients $former,
        private readonly BrevoSync $brevo,
        private readonly NotificationService $notifications,
    ) {
    }

    /** Les trois étapes sont-elles faites ? (l'entrée de menu disparaît) */
    public static function finished(Database $db): bool
    {
        return Welcome::enabled($db) && !SendingPause::isPaused($db)
            && Welcome::sentAt($db) !== null && SendingPause::catchupDoneAt($db) !== null;
    }

    /** GET /admin/lancement */
    public function index(Request $request): Response
    {
        if (!Welcome::enabled($this->db)) {
            return $this->view->render('admin/timeclock/missing', [
                'title' => 'Lancement', 'file' => '044_lancement.sql', 'what' => 'cette page',
                'user_name' => $this->session->get('user_name'),
            ]);
        }
        $this->session->set('launch_done', self::finished($this->db));

        $people = $this->welcome->recipients();
        $by = ['new' => 0, 'skipped' => 0, 'queued' => 0, 'sent' => 0, 'failed' => 0];
        foreach ($people as $p) {
            $by[$p['status'] === 'sending' ? 'queued' : $p['status']]++;
        }
        $relaunch = $this->former->state();
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');

        return $this->view->render('admin/launch/index', [
            'csrf' => $this->csrf->field(),
            'csrf_token' => $this->csrf->token(),
            'test_mode' => TestMode::isActive($this->db),
            'paused' => SendingPause::isPaused($this->db),
            'since' => self::localDay(SendingPause::activeSince($this->db)),
            'brevo' => $this->brevo->launchState(),
            'people' => $people,
            'count' => $by,
            'welcome_at' => self::localDay(Welcome::sentAt($this->db)),
            'relaunch' => $relaunch,
            'relaunch_done_at' => self::localDay(SendingPause::catchupDoneAt($this->db)),
            'messages' => ['maintenance' => $this->former->template('maintenance'), 'winback' => $this->former->template('winback')],
            'offer' => [
                'text' => $this->setting('winback.offer'),
                'code' => $this->setting('winback.coupon_code'),
            ],
            'months' => (int) round($this->former->awayDays() / 30.4),
            'from' => max(SendingPause::catchupFrom($this->db) ?? self::DEFAULT_FROM, $today),
            'today' => $today,
            'per_day' => $relaunch['per_day'] ?: SendingPause::CATCHUP_DEFAULT,
            'flash' => $this->session->pullFlash('launch_ok'),
            'error' => $this->session->pullFlash('launch_err'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** POST /admin/lancement/activer — étape 1 : rappels et Brevo. */
    public function activate(Request $request): Response
    {
        if (($no = $this->refusedInTestMode()) !== null) {
            return $no;
        }
        if (SendingPause::isPaused($this->db)) {
            SendingPause::resume($this->db);
        }
        if ($this->brevo->enabled()) {
            $this->brevo->backfill();
        }

        return $this->back(1);
    }

    /** POST /admin/lancement/bienvenue/choix — coche ou décoche un client. */
    public function choose(Request $request): Response
    {
        $this->welcome->choose($request->int('client'), $request->bool('garder'));
        $status = null;
        $n = 0;
        foreach ($this->welcome->recipients() as $r) {
            $n += $r['status'] === 'new' ? 1 : 0;
            $status = $r['id'] === $request->int('client') ? $r['status'] : $status;
        }

        return Response::json(['ok' => $status !== null, 'garde' => $status === 'new', 'nombre' => $n]);
    }

    /** POST /admin/lancement/bienvenue/test — chaque version utile, à l'utilisateur connecté. */
    public function test(Request $request): Response
    {
        $email = (string) $this->db->scalar('SELECT email FROM users WHERE id = :id', ['id' => (int) $this->session->userId()]);
        $used = array_values(array_unique(array_filter(array_map(
            static fn (array $r): string => $r['status'] === 'skipped' ? '' : $r['event'],
            $this->welcome->recipients(),
        ))));
        $sent = 0;
        $message = 'Aucun client concerné pour l\'instant : importez d\'abord vos rendez-vous.';
        foreach ($used as $event) {
            $template = (int) $this->db->scalar(
                "SELECT t.id FROM notification_templates t JOIN notification_events e ON e.id = t.event_id
                  WHERE e.event_key = :k AND t.channel = 'email' ORDER BY t.is_active DESC, t.id LIMIT 1",
                ['k' => $event],
            );
            $r = $this->notifications->sendTest($template, [], 0, $email);
            $sent += $r['ok'] ? 1 : 0;
            $message = $r['ok'] ? $message : $r['message'];
        }
        $ok = $sent > 0 && $sent === count($used);

        return Response::json([
            'ok' => $ok,
            'message' => $ok ? ($sent > 1 ? $sent . ' tests envoyés' : 'Test envoyé') . ' à ' . $email : $message,
        ]);
    }

    /** POST /admin/lancement/bienvenue — étape 2 : l'envoi, une seule fois par client. */
    public function send(Request $request): Response
    {
        if (($no = $this->refusedInTestMode()) !== null) {
            return $no;
        }
        $off = $this->db->select(
            "SELECT e.label FROM notification_events e WHERE e.event_key IN ('" . implode("','", [Welcome::ONE, Welcome::SEVERAL, Welcome::SUBSCRIPTION]) . "')
                AND (e.is_active = 0 OR NOT EXISTS (SELECT 1 FROM notification_templates t WHERE t.event_id = e.id AND t.channel = 'email' AND t.is_active = 1))",
        );
        if ($off !== []) {
            $this->session->flash('launch_err', 'Rien n\'est parti : le message « ' . $off[0]['label'] . ' » est désactivé dans Messages aux clients.');

            return $this->back(2);
        }
        $request->bool('reessayer') ? $this->welcome->retry() : $this->welcome->send();

        return $this->back(2);
    }

    /** POST /admin/lancement/relance — étape 3 : programmer la relance étalée. */
    public function schedule(Request $request): Response
    {
        if (($no = $this->refusedInTestMode()) !== null) {
            return $no;
        }
        if (SendingPause::isPaused($this->db)) {
            $this->session->flash('launch_err', 'Commencez par activer les rappels (étape 1) : tant qu\'ils sont en pause, aucune relance ne part.');

            return $this->back(1);
        }
        $from = $request->string('depuis');
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $from);
        if ($day === false || $day->format('Y-m-d') !== $from) {
            $this->session->flash('launch_err', 'Choisissez le jour du premier envoi.');

            return $this->back(3);
        }
        if ($this->former->candidates() === []) {
            $this->session->flash('launch_err', 'Aucun ancien client à relancer pour l\'instant.');

            return $this->back(3);
        }
        $from = max($from, Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'));
        if ((new \DateTimeImmutable($from))->format('N') === '7') {
            $from = (new \DateTimeImmutable($from))->modify('+1 day')->format('Y-m-d'); // rien ne part le dimanche
        }
        SendingPause::setCatchup($this->db, max(SendingPause::CATCHUP_MIN, $request->int('par_jour') ?: SendingPause::CATCHUP_DEFAULT), $from);

        return $this->back(3);
    }

    /** POST /admin/lancement/relance/arreter */
    public function stop(Request $request): Response
    {
        SendingPause::setCatchup($this->db, 0);

        return $this->back(3);
    }

    /** En mode test, tout partirait vers l'adresse de test et serait noté comme envoyé. */
    private function refusedInTestMode(): ?Response
    {
        if (!TestMode::isActive($this->db)) {
            return null;
        }
        $this->session->flash('launch_err', 'Le mode test est actif : désactivez-le d\'abord dans Messages aux clients.');

        return $this->back(1);
    }

    private function back(int $step): Response
    {
        return Response::redirect('/admin/lancement#etape-' . $step);
    }

    private static function localDay(?string $utc): ?string
    {
        return $utc === null ? null : Welcome::day(Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC'))));
    }

    private function setting(string $key): string
    {
        return trim((string) $this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]));
    }
}
