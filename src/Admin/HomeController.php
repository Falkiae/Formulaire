<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Technician\TechnicianRepository;

/**
 * GET /admin/accueil — page « Aujourd'hui » : chiffres du jour, liste
 * « À traiter », techniciens sur la route.
 * GET /admin/nav-compteurs — pastille du menu (JSON, lue par le menu).
 */
final class HomeController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly HomeService $home,
        private readonly TechnicianRepository $technicians,
        private readonly Csrf $csrf,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->view->render('admin/home', $this->home->dashboard() + [
            'user_name' => (string) $this->session->get('user_name'),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('home_ok'),
            'flash_error' => $this->session->pullFlash('home_error'),
        ]);
    }

    public function counters(Request $request): Response
    {
        // Le compte a pu être relié à une fiche technicien depuis la connexion.
        $this->session->set('user_is_tech', $this->technicians->existsForUser((int) $this->session->userId()));
        // Lancement terminé : son entrée quitte le menu.
        $this->session->set('launch_done', $this->home->launchDone());

        return Response::json([
            'prestations' => $this->home->toScheduleCount(),
            'demandes' => $this->home->requestsCount(),
            'tapis' => $this->home->rugsCount(),
            'envois_en_pause' => $this->home->sendingPaused(),
            'mode_test' => $this->home->testMode(),
        ]);
    }
}
