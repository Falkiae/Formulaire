<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

/**
 * GET /admin/prestations — toutes les interventions, par onglet et recherche.
 */
final class JobListController
{
    private const PER_PAGE = 50;

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly JobSearch $search,
        private readonly DispatchService $dispatch,
    ) {
    }

    public function index(Request $request): Response
    {
        $q = trim($request->string('q'));
        $tab = $request->string('vue');
        if (!isset(JobSearch::TABS[$tab])) {
            // Une recherche porte par défaut sur tout l'historique : chercher
            // un client, c'est vouloir toutes ses prestations.
            $tab = $q !== '' ? 'toutes' : 'a-venir';
        }
        $page = max(1, $request->int('page', 1));
        $filters = [
            'technician_id' => max(0, $request->int('tech')),
            'mode' => in_array($request->string('lieu'), ['onsite', 'workshop'], true) ? $request->string('lieu') : '',
        ];
        $result = $this->search->search($tab, $q, $page, self::PER_PAGE, $filters);
        $pages = max(1, (int) ceil($result['total'] / self::PER_PAGE));

        return $this->view->render('admin/jobs', [
            'rows' => $result['rows'],
            'counts' => $result['counts'],
            'days' => $result['days'],
            'filters' => $filters,
            'technicians' => $this->dispatch->activeTechnicians(),
            'total' => $result['total'],
            'tab' => $tab,
            'tabs' => JobSearch::TABS,
            'q' => $q,
            'page' => min($page, $pages),
            'pages' => $pages,
            'user_name' => $this->session->get('user_name'),
        ]);
    }
}
