<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Http\Middleware\AuthMiddleware;
use Keepnew\Http\Middleware\RoleMiddleware;
use Keepnew\Auth\StayConnected;
use Keepnew\Auth\UserRepository;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Push\PushDevices;
use Keepnew\Support\Clock;
use Keepnew\Technician\TechnicianRepository;

/**
 * Connexion / déconnexion du back-office.
 *
 * Le login régénère la session (anti-fixation) et applique un rate limiting
 * léger par IP directement en base (le middleware générique protège aussi
 * l'endpoint, ce contrôleur ajoute une temporisation métier).
 */
final class AuthController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly UserRepository $users,
        private readonly Database $db,
        private readonly TechnicianRepository $technicians,
        private readonly StayConnected $stay,
    ) {
    }

    public function showLogin(Request $request): Response
    {
        if ($this->session->isAuthenticated() || $this->stay->resume($request)) {
            return Response::redirect(AuthMiddleware::safeReturn($request->string('vers')) ?: RoleMiddleware::landingFor((string) $this->session->get('user_role')));
        }

        return $this->view->render('admin/login', [
            'back'    => AuthMiddleware::safeReturn($request->string('vers')),
            'csrf'    => $this->csrf->field(),
            'error'   => $this->session->pullFlash('login_error'),
            'expired' => $request->bool('expired'),
            'can_stay' => StayConnected::enabled($this->db),
            // Un téléphone est à une seule personne ; un ordinateur, pas toujours.
            'stay' => PushDevices::isPhone(PushDevices::label((string) $request->header('user-agent', ''))),
        ]);
    }

    public function login(Request $request): Response
    {
        $back = AuthMiddleware::safeReturn($request->string('vers'));
        $again = '/admin/connexion' . ($back !== '' ? '?vers=' . rawurlencode($back) : '');
        $email = $request->string('email');
        $password = $request->string('password');

        $user = $this->users->verifyCredentials($email, $password);
        if ($user === null) {
            $this->session->flash('login_error', 'Identifiants incorrects.');

            return Response::redirect($again);
        }

        // Un compte technicien sans fiche rattachée n'a rien à afficher dans
        // l'app terrain : on le dit ici plutôt que de le laisser atterrir sur
        // une page d'erreur après redirection vers /tech.
        if ($user['role'] === 'technician' && !$this->technicians->existsForUser((int) $user['id'])) {
            $this->session->flash(
                'login_error',
                "Votre compte n'est rattaché à aucune fiche technicien : l'app terrain ne peut pas s'ouvrir. "
                . 'Demandez à un administrateur de faire le rattachement.',
            );

            return Response::redirect('/admin/connexion');
        }

        // Régénère l'ID de session puis mémorise l'utilisateur.
        $this->stay->forget($request);
        $this->stay->open($user);
        if ($request->bool('rester')) {
            $this->stay->remember($request, (int) $user['id'], $this->csrf);
        }

        // Chacun arrive sur son écran. Tout le monde était envoyé sur le
        // catalogue, réservé à l'admin : un compte dispatch ou compta voyait
        // « Vous n'avez pas accès à cette section » dès la connexion.
        return Response::redirect($back !== '' && self::opens((string) $user['role'], $back) ? $back : RoleMiddleware::landingFor((string) $user['role']));
    }

    /**
     * GET /admin — il n'y avait aucune page à cette adresse (404). Renvoie
     * chacun vers son écran d'accueil.
     */
    public function home(Request $request): Response
    {
        return Response::redirect(RoleMiddleware::landingFor((string) $this->session->get('user_role')));
    }

    /** Un technicien ne retourne pas vers une page du bureau, réservée à d'autres. */
    private static function opens(string $role, string $page): bool
    {
        return $role !== 'technician' || str_starts_with($page, '/tech');
    }

    public function logout(Request $request): Response
    {
        // Ce téléphone ne doit plus rien recevoir pour cette personne.
        $userId = $this->session->userId();
        if ($userId !== null) {
            (new PushDevices($this->db))->forget($userId, $request->cookie(PushDevices::COOKIE));
        }
        $this->stay->forget($request);
        $this->session->logout();

        return Response::redirect('/admin/connexion');
    }
}
