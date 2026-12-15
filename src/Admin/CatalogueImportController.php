<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

/**
 * Import de la grille tarifaire Keepnew : aperçu, puis application.
 *
 * Deux temps volontairement séparés : l'aperçu ne touche à rien, et montre
 * ce que l'application fera — y compris les prix réellement facturés et les
 * prestations existantes qui feraient doublon.
 */
final class CatalogueImportController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly CatalogueImporter $importer,
    ) {
    }

    /**
     * GET /admin/catalogue/importer
     */
    public function preview(Request $request): Response
    {
        return $this->view->render('admin/catalog/import', [
            'preview' => $this->importer->preview(),
            'csrf' => $this->csrf->field(),
            'flash' => $this->session->pullFlash('import_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * POST /admin/catalogue/importer
     */
    public function apply(Request $request): Response
    {
        $done = $this->importer->apply($request->bool('deactivate_others'));

        $parts = [];
        if ($done['categories'] > 0) {
            $parts[] = $done['categories'] . ' catégorie' . ($done['categories'] > 1 ? 's' : '');
        }
        if ($done['services'] > 0) {
            $parts[] = $done['services'] . ' prestation' . ($done['services'] > 1 ? 's' : '');
        }
        $msg = $parts === []
            ? 'Rien à créer : la grille Keepnew est déjà en place.'
            : 'Créé : ' . implode(', ', $parts) . '.';
        if ($done['deactivated'] > 0) {
            $msg .= ' ' . $done['deactivated'] . ' prestation(s) hors grille désactivée(s) — réactivables depuis le catalogue.';
        }
        if ($done['hidden'] > 0) {
            $msg .= ' ' . $done['hidden'] . ' ancienne(s) catégorie(s) vide(s) masquée(s).';
        }
        if ($done['settings'] > 0) {
            $msg .= ' Coordonnées de la société complétées.';
        }
        if ($done['workshop'] > 0) {
            $msg .= ' Adresse de l\'atelier corrigée (Visé).';
        }
        $this->session->flash('import_ok', $msg);

        return Response::redirect('/admin/catalogue/importer');
    }
}
