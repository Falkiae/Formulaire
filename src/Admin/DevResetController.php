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
 * POST /admin/reinitialiser — supprime tous les rendez-vous.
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
        ]);
    }

    public function wipe(Request $request): Response
    {
        if (trim($request->string('confirmation')) !== DevResetService::CONFIRMATION) {
            $this->session->flash('reset_error', 'Rien n\'a été supprimé : tapez « ' . DevResetService::CONFIRMATION . ' » pour confirmer.');

            return Response::redirect('/admin/reinitialiser');
        }

        $done = $this->reset->wipe($request->bool('with_customers'));
        $msg = $done['bookings'] === 0
            ? 'Il n\'y avait aucun rendez-vous à supprimer.'
            : $done['bookings'] . ' commande(s) supprimée(s), avec leurs rendez-vous, '
                . $done['notifications'] . ' notification(s) et ' . $done['invoices'] . ' facture(s).';
        if ($done['customers'] > 0) {
            $msg .= ' ' . $done['customers'] . ' client(s) supprimé(s).';
        }
        $this->session->flash('reset_ok', $msg);

        return Response::redirect('/admin/reinitialiser');
    }
}
