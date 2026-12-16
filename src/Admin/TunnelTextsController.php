<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Support\ImageUpload;
use Keepnew\Support\TunnelTexts;

/**
 * Textes fixes des 9 étapes du tunnel public — édition libre, effet immédiat
 * (pas de cycle brouillon/publication, contrairement aux questions dynamiques
 * de /admin/formulaire/{id}). Écriture directe sur `settings` (même pattern
 * que SettingsController), une seule clé JSON.
 */
final class TunnelTextsController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly ImageUpload $images,
    ) {
    }

    /**
     * GET /admin/formulaire/textes
     */
    public function index(Request $request): Response
    {
        return $this->view->render('admin/form/texts', [
            'csrf' => $this->csrf->field(),
            'texts' => TunnelTexts::resolve($this->db),
            'hero_image' => TunnelTexts::heroImageUrl($this->db),
            'hero_is_default' => TunnelTexts::heroImagePath($this->db) === '',
            'flash' => $this->session->pullFlash('tunnel_texts_ok'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * POST /admin/formulaire/textes
     */
    public function update(Request $request): Response
    {
        $submitted = [];
        foreach (TunnelTexts::DEFAULTS as $step => $keys) {
            foreach (array_keys($keys) as $key) {
                $submitted[$step][$key] = trim($request->string("{$step}__{$key}"));
            }
        }
        $result = TunnelTexts::overrides($submitted);
        $this->saveHeroImage($request);

        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $exists = $this->db->scalar("SELECT `key` FROM settings WHERE `key` = 'widget.tunnel_texts'");
        if ($exists === null) {
            $this->db->insert('settings', [
                'key' => 'widget.tunnel_texts',
                'value' => $json,
                'value_type' => 'json',
                'group' => 'widget',
                'label' => 'Textes des étapes du tunnel de réservation',
            ]);
        } else {
            $this->db->run("UPDATE settings SET `value` = :v WHERE `key` = 'widget.tunnel_texts'", ['v' => $json]);
        }

        $this->session->flash('tunnel_texts_ok', 'Textes enregistrés.');

        return Response::redirect('/admin/formulaire/textes');
    }

    /**
     * Image du premier écran : remplacée par un envoi, ou remise à l'image
     * d'origine. Stockée dans public/uploads (publique, affichée dans le
     * formulaire), ré-encodée en JPEG comme les photos du catalogue.
     */
    private function saveHeroImage(Request $request): void
    {
        $path = null;
        if ($request->bool('hero_reset')) {
            $path = '';
        }
        $file = $request->file('hero_image');
        if ($file !== null) {
            try {
                $path = $this->images->store($file, 'formulaire');
            } catch (\RuntimeException $e) {
                $this->session->flash('tunnel_texts_ok', 'Image ignorée : ' . $e->getMessage());

                return;
            }
        }
        if ($path === null) {
            return;
        }
        $exists = $this->db->scalar("SELECT `key` FROM settings WHERE `key` = 'widget.hero_image'");
        if ($exists === null) {
            $this->db->insert('settings', [
                'key' => 'widget.hero_image',
                'value' => $path,
                'value_type' => 'string',
                'group' => 'widget',
                'label' => 'Image du premier écran du formulaire',
            ]);
        } else {
            $this->db->run("UPDATE settings SET `value` = :v WHERE `key` = 'widget.hero_image'", ['v' => $path]);
        }
    }
}
