<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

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
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->view->render('admin/home', $this->home->dashboard() + [
            'user_name' => (string) $this->session->get('user_name'),
        ]);
    }

    public function counters(Request $request): Response
    {
        return Response::json([
            'prestations' => $this->home->toScheduleCount(),
            'demandes' => $this->home->requestsCount(),
            'tapis' => $this->home->rugsCount(),
            'envois_en_pause' => $this->home->sendingPaused(),
            'mode_test' => $this->home->testMode(),
        ]);
    }
}
