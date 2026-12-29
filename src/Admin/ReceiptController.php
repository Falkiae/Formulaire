<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Receipts\ReceiptJournal;

/**
 * Finances → Recettes : le montant de chaque jour, à recopier dans le journal
 * des recettes d'Accountable. Voir ReceiptJournal.
 */
final class ReceiptController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly ReceiptJournal $journal,
    ) {
    }

    /** GET /admin/recettes?mois=AAAA-MM */
    public function index(Request $request): Response
    {
        return $this->view->render('admin/receipts/index', [
            'csrf' => $this->csrf->field(),
            'j' => ReceiptJournal::enabled($this->db) ? $this->journal->page($request->string('mois')) : null,
            'flash' => $this->session->pullFlash('rec_ok'),
            'can_undo' => (bool) $this->session->pullFlash('rec_undo'),
            'error' => $this->session->pullFlash('rec_error'),
        ]);
    }

    /** POST /admin/recettes/reporter : « C'est reporté ». */
    public function report(Request $request): Response
    {
        return $this->act($request, function () use ($request): string {
            $done = $this->journal->report($request->string('du'), $request->string('au'), $request->string('vu'), $this->session->userId());
            $this->session->flash('rec_undo', true);

            return $done;
        });
    }

    /** POST /admin/recettes/annuler : « Annuler le dernier ». */
    public function undo(Request $request): Response
    {
        return $this->act($request, fn (): string => $this->journal->undo($this->session->userId()));
    }

    /** POST /admin/recettes/corriger : « C'est corrigé ». */
    public function correct(Request $request): Response
    {
        return $this->act($request, fn (): string => $this->journal->correct($request->string('jour'), $request->int('montant'), $this->session->userId()));
    }

    private function act(Request $request, callable $do): Response
    {
        $month = $request->string('mois');
        try {
            if (!ReceiptJournal::enabled($this->db)) {
                throw new \DomainException('Importez d\'abord la migration 037 dans phpMyAdmin.');
            }
            $this->session->flash('rec_ok', $do());
        } catch (\DomainException $e) {
            $this->session->flash('rec_error', $e->getMessage());
        }

        return Response::redirect('/admin/recettes' . (preg_match('/^\d{4}-\d{2}$/', $month) === 1 ? '?mois=' . $month : ''));
    }
}
