<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Funnel\FunnelStats;

/** Finances → Parcours. Lecture seule, réservé aux administrateurs. */
final class FunnelController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly FunnelStats $stats,
    ) {
    }

    /** GET /admin/parcours?periode=semaine|mois|annee&du=2027-02-14 (un jour de la période) */
    public function index(Request $request): Response
    {
        return $this->view->render('admin/funnel/index', $this->stats->report($request->string('periode'), $request->string('du')) + [
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}
