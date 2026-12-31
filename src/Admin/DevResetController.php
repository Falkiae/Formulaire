<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

/**
 * OUTIL DE DÉVELOPPEMENT — à retirer avant la mise en service réelle
 * (voir DevResetService pour la liste de ce qu'il faut supprimer).
 *
 * GET  /admin/reinitialiser — état de la base et formulaire.
 * POST /admin/reinitialiser — supprime toute l'activité (voir DevResetService).
 */
final class DevResetController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly DevResetService $reset,
    ) {
    }

    public function show(Request $request): Response
    {
        return $this->view->render('admin/dev_reset', [
            'counts' => $this->reset->counts(),
            'confirmation' => DevResetService::CONFIRMATION,
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('reset_ok'),
            'error' => $this->session->pullFlash('reset_error'),
            'user_name' => $this->session->get('user_name'),
            'locked' => $this->reset->locked(),
        ]);
    }

    public function wipe(Request $request): Response
    {
        if ($this->reset->locked()) {
            $this->session->flash('reset_error', 'Rien n\'a été supprimé : la plateforme est en service.');

            return Response::redirect('/admin/reinitialiser');
        }
        if (trim($request->string('confirmation')) !== DevResetService::CONFIRMATION) {
            $this->session->flash('reset_error', 'Rien n\'a été supprimé : tapez « ' . DevResetService::CONFIRMATION . ' » pour confirmer.');

            return Response::redirect('/admin/reinitialiser');
        }

        $done = $this->reset->wipe($request->bool('with_customers'));
        $parts = [];
        foreach ([
            'bookings' => 'commande(s) et leurs rendez-vous', 'requests' => 'demande(s) de devis',
            'rug_orders' => 'demande(s) tapis', 'subscriptions' => 'abonnement(s)', 'time_entries' => 'pointage(s)',
            'invoices' => 'facture(s) et note(s) de crédit', 'notifications' => 'message(s)', 'customers' => 'client(s)',
        ] as $k => $label) {
            if (($done[$k] ?? 0) > 0) {
                $parts[] = $done[$k] . ' ' . $label;
            }
        }
        $msg = $parts === [] ? 'Il n\'y avait rien à supprimer.' : 'Supprimé : ' . implode(', ', $parts) . '.';
        $this->session->flash('reset_ok', $msg);

        return Response::redirect('/admin/reinitialiser');
    }
}
