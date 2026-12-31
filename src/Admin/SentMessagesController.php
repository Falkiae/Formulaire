<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\SentMessages;
use Keepnew\Notification\TestMode;

/** Réglages → Messages envoyés. Lecture seule, réservé aux administrateurs. */
final class SentMessagesController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Database $db,
        private readonly SentMessages $sent,
    ) {
    }

    /** GET /admin/messages-envoyes?periode=7j|mois|mois-dernier|annee */
    public function index(Request $request): Response
    {
        $period = SentMessages::period($request->string('periode'));

        return $this->view->render('admin/sent/index', $this->sent->overview($period) + [
            'period' => $period,
            'test_mode' => TestMode::isActive($this->db),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /** GET /admin/messages-envoyes/detail?periode=…&message=…&suite=30 — contenu du panneau. */
    public function detail(Request $request): Response
    {
        $period = SentMessages::period($request->string('periode'));
        $key = $request->string('message');
        $offset = max(0, $request->int('suite'));
        $detail = $this->sent->detail($period, $key, $offset);
        if ($detail === null) {
            return Response::html('', 404);
        }

        return $this->view->render('admin/sent/_detail', $detail + ['period' => $period, 'key' => $key, 'offset' => $offset])
            ->withHeader('Cache-Control', 'no-store');
    }
}
