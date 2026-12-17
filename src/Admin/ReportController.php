<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

/**
 * Finances → Chiffres : chiffre d'affaires réalisé sur un mois, un trimestre
 * ou une année, comparé à l'an passé, mois par mois, par catégorie et par
 * technicien. Les montants sont TVAC.
 */
final class ReportController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly FinanceService $finance,
    ) {
    }

    public function index(Request $request): Response
    {
        $period = $this->finance->period($request->string('periode'), $request->string('du'));

        return $this->view->render('admin/report/index', [
            'p' => $period,
            'r' => $this->finance->report($period),
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}
