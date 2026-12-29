<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

/**
 * « Mes notifications » : activer cet appareil, choisir ce qu'on reçoit,
 * installer l'app. Et la cloche, qui garde tout pendant 30 jours. Chacun ne
 * voit et ne règle que les siennes.
 */
final class PushController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly PushDevices $devices,
        private readonly PushQueue $queue,
        private readonly JobWatcher $watcher,
        private readonly WebPush $push,
        private readonly Bell $bell,
    ) {
    }

    /**
     * GET /mes-notifications/cloche — la liste. L'ouvrir, c'est l'avoir vue.
     *
     * ?depuis=bureau : ouverte depuis le bureau · ?partial=1 : le contenu
     * seul, pour le panneau à côté du menu sur ordinateur.
     */
    public function bell(Request $request): Response
    {
        $office = $this->isOffice();
        $tech = $this->hasTechSheet();
        $desk = $office && (!$tech || $request->string('depuis') === 'bureau');
        if (!Bell::enabled($this->db) || $this->kinds() === []) {
            return Response::redirect($tech && !$desk ? '/tech' : '/admin');
        }
        $lines = $this->bell->lines($this->userId(), $office && $tech);
        if ($lines !== []) {
            $this->bell->seen($this->userId(), max(array_column($lines, 'id')));
        }
        $this->session->set('cloche', 0);
        $this->planningSeen($request, $lines);
        $data = [
            'lines' => $lines,
            'settings' => $desk ? '/admin/mes-notifications' : '/tech/notifications',
            'back' => $desk ? '/admin' : '/tech',
            'who' => explode(' ', trim((string) $this->session->get('user_name')))[0] . ($office ? ($tech ? ' · bureau et planning' : ' · bureau') : ''),
            'label' => PushDevices::label((string) $request->header('user-agent', '')),
        ];

        return ($request->bool('partial') ? Response::html($this->view->capture('push/_panel', $data)) : $this->view->render('push/bell', $data))
            ->withHeader('cache-control', 'no-store');
    }

    /** GET /mes-notifications/compte : le chiffre sur la cloche. */
    public function count(Request $request): Response
    {
        $n = $this->kinds() === [] ? null : Bell::badge($this->db, $this->userId());
        // Gardé pour la page suivante du bureau, qui l'affiche sans attendre.
        $this->session->set('cloche', $n);

        return Response::json(['count' => $n])->withHeader('cache-control', 'no-store');
    }

    /** POST /mes-notifications/vu : « J'ai vu », sur « Votre planning a changé ». */
    public function planningRead(Request $request): Response
    {
        $this->bell->seen($this->userId(), null, true);

        return Response::json(['ok' => true]);
    }

    /**
     * Ce qui vient d'être lu dans la cloche n'a plus à s'afficher dans « Votre
     * planning a changé » : le même cookie que « J'ai vu » (tech.js).
     *
     * @param list<array<string, mixed>> $lines
     */
    private function planningSeen(Request $request, array $lines): void
    {
        $at = array_column(array_filter($lines, static fn (array $l): bool => (Kinds::TYPES[$l['type']][0] ?? '') === 'planning'), 'at');
        if ($at !== [] && max($at) > (string) $request->cookie('kn_vu', '') && !headers_sent()) {
            setcookie('kn_vu', max($at), ['expires' => time() + 259200, 'path' => '/tech', 'samesite' => 'Lax']);
        }
    }

    /** GET /tech/notifications */
    public function phone(Request $request): Response
    {
        if (!PushDevices::enabled($this->db) || !$this->hasTechSheet()) {
            return Response::redirect('/tech');
        }

        return $this->view->render('push/phone', $this->common($request) + [
            'who' => explode(' ', trim((string) $this->session->get('user_name')))[0] . ($this->isOffice() ? ' · bureau et technicien' : ''),
        ]);
    }

    /** GET /admin/mes-notifications */
    public function office(Request $request): Response
    {
        return $this->view->render('push/office', PushDevices::enabled($this->db)
            ? $this->common($request) + ['ready' => true, 'devices' => $this->devices->of($this->userId()), 'team' => $this->devices->team()]
            : ['ready' => false]);
    }

    /** GET /mes-notifications/installer?depuis=bureau */
    public function install(Request $request): Response
    {
        $office = $request->string('depuis') === 'bureau' || !$this->hasTechSheet();

        return $this->view->render('push/install', [
            'android' => str_contains((string) $request->header('user-agent', ''), 'Android'),
            'office' => $office,
            'back' => $office ? '/admin/mes-notifications' : '/tech',
        ]);
    }

    /** GET /mes-notifications/etat : ce qu'il faut au navigateur pour s'inscrire. */
    public function state(Request $request): Response
    {
        if (!PushDevices::enabled($this->db) || $this->kinds() === []) {
            return Response::json(['on' => false, 'ready' => false]);
        }

        return Response::json([
            'ready' => true,
            'user' => $this->userId(),
            'key' => $this->push->publicKey(),
            'csrf' => $this->csrf->token(),
            'device' => (string) ($this->devices->current($this->userId(), $request->cookie(PushDevices::COOKIE))['status'] ?? ''),
        ])->withHeader('cache-control', 'no-store');
    }

    /** POST /mes-notifications/appareil : ce téléphone ou cet ordinateur. */
    public function subscribe(Request $request): Response
    {
        $this->allowed();
        $first = !$this->devices->watching();
        try {
            $d = $this->devices->subscribe(
                $this->userId(),
                $request->cookie(PushDevices::COOKIE),
                $request->string('endpoint'),
                $request->string('p256dh'),
                $request->string('auth'),
                PushDevices::label((string) $request->header('user-agent', ''), $request->string('touch') === '1'),
            );
        } catch (\DomainException $e) {
            return Response::json(['error' => $e->getMessage()], 422);
        }
        if ($first) {
            // Premier appareil de l'équipe : on part du planning tel qu'il est.
            $this->watcher->seed();
        }

        if (!headers_sent()) {
            // setcookie() et non un en-tête de Response : celui-ci remplacerait le cookie de session.
            setcookie(PushDevices::COOKIE, $d['token'], [
                'expires' => time() + 400 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) || $request->header('x-forwarded-proto') === 'https',
            ]);
        }

        return Response::json(['ok' => true]);
    }

    /** POST /mes-notifications/test */
    public function test(Request $request): Response
    {
        $this->allowed();
        $device = $this->devices->current($this->userId(), $request->cookie(PushDevices::COOKIE));
        if ($device === null || $device['status'] !== 'on') {
            return Response::json(['error' => 'Activez d\'abord les notifications sur cet appareil.'], 409);
        }

        return $this->queue->test($device, $this->page())
            ? Response::json(['ok' => true])
            : Response::json(['error' => 'Le test n\'est pas parti. Réessayez dans un instant.'], 502);
    }

    /** POST /mes-notifications/choix */
    public function choose(Request $request): Response
    {
        $this->allowed();
        $list = static fn (string $key): array => array_values(array_filter(explode(',', $request->string($key))));
        $this->devices->choose($this->userId(), array_values(array_intersect($list('shown'), array_merge(...array_values($this->kinds())))), $list('on'), $request->string('quiet') === '1');

        return Response::json(['ok' => true]);
    }

    /** POST /mes-notifications/retirer */
    public function remove(Request $request): Response
    {
        $this->allowed();
        // « Cet appareil » se reconnaît à son cookie : son numéro change si le
        // navigateur vient de renouveler son inscription.
        $id = $request->string('id') === 'ici'
            ? (int) ($this->devices->current($this->userId(), $request->cookie(PushDevices::COOKIE))['id'] ?? 0)
            : (int) $request->string('id');
        $this->devices->remove($this->userId(), $id);

        return Response::redirect('/admin/mes-notifications');
    }

    /** @return array<string, mixed> */
    private function common(Request $request): array
    {
        return [
            'csrf' => $this->csrf->field(),
            'kinds' => $this->kinds(),
            'choices' => $this->devices->choices($this->userId()),
            'current' => $this->devices->current($this->userId(), $request->cookie(PushDevices::COOKIE)),
            'label' => PushDevices::label((string) $request->header('user-agent', '')),
        ];
    }

    private function page(): string
    {
        return $this->hasTechSheet() ? '/tech/notifications' : '/admin/mes-notifications';
    }

    private function allowed(): void
    {
        if (!PushDevices::enabled($this->db) || $this->kinds() === []) {
            throw new HttpException(403, 'Pas de notifications pour ce compte.');
        }
    }

    /** @return array{office?:list<string>, tech?:list<string>} */
    private function kinds(): array
    {
        return Kinds::forUser((string) $this->session->get('user_role', ''), $this->hasTechSheet());
    }

    private function isOffice(): bool
    {
        return in_array((string) $this->session->get('user_role'), ['admin', 'dispatcher', 'accountant'], true);
    }

    private function hasTechSheet(): bool
    {
        return $this->db->scalar('SELECT 1 FROM technicians WHERE user_id = :u AND is_active = 1 LIMIT 1', ['u' => $this->userId()]) !== null;
    }

    private function userId(): int
    {
        return (int) $this->session->userId();
    }
}
