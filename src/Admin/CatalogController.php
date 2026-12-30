<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\Utilities;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Catalog\ExtraRepository;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Support\ImageUpload;
use Keepnew\Support\Money;

/**
 * Back-office catalogue : liste des catégories/services, fiche service éditable
 * (prix/durée de base, prix/durée par mode, activation), avec historisation des
 * prix. Le simulateur de prix est piloté par SimulatorController.
 */
final class CatalogController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly CatalogRepository $catalog,
        private readonly ExtraRepository $extras,
        private readonly ImageUpload $images,
        private readonly Database $db,
    ) {
    }

    /**
     * GET /admin/catalogue — services d'une catégorie, en cartes, dans l'ordre
     * du formulaire client. Onglet = catégorie (?categorie=id).
     */
    public function index(Request $request): Response
    {
        $categories = $this->catalog->allCategories();
        $services = $this->catalog->allServices();
        $counts = [];
        foreach ($services as $svc) {
            $cid = (int) $svc['category_id'];
            $counts[$cid] = ($counts[$cid] ?? 0) + 1;
        }
        // Onglets : catégories racines, visibles d'abord, puis celles qui ont
        // des services ; une catégorie vide et masquée reste accessible mais
        // en fin de liste.
        $tabs = array_values(array_filter($categories, static fn (array $c): bool => $c['parent_id'] === null));
        usort($tabs, static function (array $a, array $b) use ($counts): int {
            $ka = [(int) ($a['is_visible'] ?? 1) === 1 ? 0 : 1, isset($counts[(int) $a['id']]) ? 0 : 1, (int) $a['sort_order']];
            $kb = [(int) ($b['is_visible'] ?? 1) === 1 ? 0 : 1, isset($counts[(int) $b['id']]) ? 0 : 1, (int) $b['sort_order']];

            return $ka <=> $kb;
        });
        $current = $request->int('categorie');
        $ids = array_map(static fn (array $c): int => (int) $c['id'], $categories);
        if (!in_array($current, $ids, true)) {
            $current = $tabs !== [] ? (int) $tabs[0]['id'] : 0;
        }
        // Une sous-catégorie s'affiche avec sa racine.
        $inTab = [$current];
        foreach ($categories as $c) {
            if ((int) ($c['parent_id'] ?? 0) === $current) {
                $inTab[] = (int) $c['id'];
            }
        }

        return $this->view->render('admin/catalog/index', [
            'csrf' => $this->csrf->field(),
            'tabs' => $tabs,
            'categories' => $categories,
            'counts' => $counts,
            'current' => $current,
            'services' => array_values(array_filter($services, static fn (array $s): bool => in_array((int) $s['category_id'], $inTab, true))),
            'summary' => $this->catalog->catalogSummary(),
            'vat_rate_bp' => $this->vatRateBp(),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('catalog_ok'),
        ]);
    }

    /**
     * POST /admin/catalogue/service/{id}/visibilite — En ligne / Masqué.
     */
    public function toggleService(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $service = $this->catalog->findService($id);
        if ($service === null) {
            throw new NotFoundException('Prestation introuvable.');
        }
        $on = (int) $service['is_active'] !== 1;
        $this->catalog->setServiceActive($id, $on);
        $this->session->flash('catalog_ok', '« ' . $service['name'] . ' » ' . ($on ? 'est en ligne : les clients peuvent le réserver.' : 'est masqué du formulaire.'));

        return Response::redirect('/admin/catalogue?categorie=' . (int) $service['category_id'] . '#svc-' . $id);
    }

    /**
     * GET /admin/catalogue/service/{id} — fiche service en quatre parties.
     */
    public function editService(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $service = $this->catalog->findService($id);
        if ($service === null) {
            throw new NotFoundException('Prestation introuvable.');
        }

        $attached = [];
        foreach ($this->catalog->serviceExtras($id, false) as $x) {
            $attached[(int) $x['extra_id']] = $x;
        }
        $raw = [];
        foreach ($this->db->select('SELECT * FROM service_extras WHERE service_id = :id', ['id' => $id]) as $r) {
            $raw[(int) $r['extra_id']] = $r;
        }

        return $this->view->render('admin/catalog/service', [
            'csrf' => $this->csrf->field(),
            'service' => $service,
            'utilities' => Utilities::enabled($this->db) ? (new Utilities($this->db))->texts() : null,
            'categories' => $this->catalog->allCategories(),
            'modes' => $this->catalog->serviceModes($id),
            'variants' => $this->catalog->serviceVariants($id, false),
            // Seules les options actives sont proposées ; les liaisons des options
            // désactivées restent intactes (l'enregistrement ne traite que les lignes affichées).
            'extras' => $this->extras->all(true),
            'attached' => $attached,
            'attached_raw' => $raw,
            'skills' => $this->catalog->allSkills(),
            'skill_ids' => $this->catalog->serviceSkillIds($id),
            'workshop_name' => (string) ($this->db->scalar('SELECT name FROM locations WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1') ?? ''),
            'vat_rate_bp' => $this->vatRateBp(),
            'booking_url' => (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'booking.page_url'") ?? ''),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('catalog_ok'),
            'error' => $this->session->pullFlash('catalog_error'),
        ]);
    }

    /**
     * POST /admin/catalogue/service/{id} — enregistre toute la fiche d'un coup :
     * description, lieux (prix et durée de départ), tailles (prix et durée
     * finaux, convertis en écarts pour le moteur), options, compétences.
     */
    public function saveService(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $service = $this->catalog->findService($id);
        if ($service === null) {
            throw new NotFoundException('Prestation introuvable.');
        }
        $back = "/admin/catalogue/service/{$id}";
        $userId = $this->session->userId();

        $name = $request->string('name');
        $categoryId = $request->int('category_id');
        $modes = array_values(array_filter(['onsite', 'workshop'], static fn (string $m): bool => $request->bool("mode_{$m}")));
        if ($name === '' || $categoryId <= 0) {
            $this->session->flash('catalog_error', 'Le nom et la catégorie sont obligatoires.');

            return Response::redirect($back);
        }
        if ($modes === []) {
            $this->session->flash('catalog_error', 'Cochez au moins un lieu : chez le client ou à l\'atelier.');

            return Response::redirect($back . '#lieu');
        }

        $this->catalog->updateServiceDetails($id, [
            'name' => $name,
            'category_id' => $categoryId,
            'short_description' => $request->string('short_description'),
            'badge_label' => $request->string('badge_label'),
            'description' => trim((string) $request->string('description')),
            'prep_tips' => (string) $request->string('prep_tips'),
            'booking_mode' => $request->string('booking_mode', (string) $service['booking_mode']),
        ] + ($request->bool('utilities_shown') ? ['needs_utilities' => $request->bool('needs_utilities')] : []));
        if ($request->bool('utilities_shown') && $request->bool('needs_utilities')) {
            (new Utilities($this->db))->saveTexts($request->array('utilities'));
        }

        // Prix de départ actuel du lieu principal : sert à reconnaître une
        // taille dont le prix affiché n'a pas été touché.
        $oldOnsite = $this->catalog->serviceMode($id, 'onsite');
        $oldWorkshop = $this->catalog->serviceMode($id, 'workshop');
        $oldMainRow = $oldOnsite ?? $oldWorkshop;
        $oldMain = $oldMainRow !== null && $oldMainRow['price_cents'] !== null ? (int) $oldMainRow['price_cents'] : (int) $service['base_price_cents'];
        $oldVariants = [];
        foreach ($this->catalog->serviceVariants($id, false) as $v) {
            $oldVariants[(int) $v['id']] = $v;
        }

        // Lieux : prix et durée de départ (la plus petite taille).
        $start = [];
        foreach (['onsite', 'workshop'] as $mode) {
            if (!in_array($mode, $modes, true)) {
                $this->catalog->deleteServiceMode($id, $mode);
                continue;
            }
            $this->catalog->createServiceMode($id, $mode);
            // Lieu ajouté à l'instant : son prix n'est pas encore à l'écran,
            // il part du prix actuel du service.
            $oldMode = $this->catalog->serviceMode($id, $mode);
            $oldPrice = $oldMode !== null && $oldMode['price_cents'] !== null ? (int) $oldMode['price_cents'] : (int) $service['base_price_cents'];
            $price = $request->string("price_{$mode}") !== ''
                ? $this->priceFromForm($request->string("price_{$mode}"), $oldPrice)
                : (int) $service['base_price_cents'];
            $duration = $request->string("duration_{$mode}") !== ''
                ? max(0, $request->int("duration_{$mode}"))
                : (int) $service['base_duration_min'];
            $occupancy = $mode === 'workshop' && $request->string('occupancy_workshop') !== ''
                ? max($duration, $request->int('occupancy_workshop'))
                : null;
            $this->catalog->updateModePricing($id, $mode, $price, $duration, $occupancy, $userId);
            $start[$mode] = [$price, $duration];
        }
        // La base suit le lieu principal (domicile s'il est proposé) : c'est
        // elle que montrent les listes et le « dès … » du formulaire.
        [$basePrice, $baseDuration] = $start['onsite'] ?? $start['workshop'];
        $this->catalog->updateServiceBase($id, [
            'base_price_cents' => $basePrice,
            'base_duration_min' => $baseDuration,
            'is_active' => $request->bool('is_active') ? 1 : 0,
        ], $userId);

        // Tailles : le formulaire donne le prix et la durée FINAUX au lieu
        // principal ; on stocke l'écart avec le départ, que le moteur ajoute
        // aussi au prix de l'autre lieu.
        $defaultKey = $request->string('size_default');
        $removed = 0;
        $kept = [];
        $sizeImageErrors = [];
        foreach ($request->array('sizes') as $key => $row) {
            if (!is_array($row)) {
                continue;
            }
            $label = trim((string) ($row['label'] ?? ''));
            $variantId = (int) ($row['id'] ?? 0);
            if (!empty($row['remove']) || ($label === '' && $variantId > 0)) {
                if ($variantId > 0 && $this->variantOf($variantId, $id)) {
                    $this->catalog->deleteVariant($variantId);
                    $removed++;
                }
                continue;
            }
            if ($label === '') {
                continue; // ligne ajoutée puis laissée vide
            }
            $priceRaw = trim((string) ($row['price'] ?? ''));
            $old = $oldVariants[$variantId] ?? null;
            $oldAbs = $old !== null
                ? ($old['price_override_cents'] !== null ? (int) $old['price_override_cents'] : $oldMain + (int) $old['price_delta_cents'])
                : null;
            $delta = $priceRaw === '' ? 0 : ($oldAbs !== null ? $this->priceFromForm($priceRaw, $oldAbs) : $this->eurosTvacToHtCents($priceRaw)) - $basePrice;
            $durRaw = trim((string) ($row['duration'] ?? ''));
            $durDelta = $durRaw === '' ? 0 : (int) $durRaw - $baseDuration;
            $data = [
                'label' => $label,
                'description' => mb_substr(trim((string) ($row['description'] ?? '')), 0, 255),
                'price_delta_cents' => $delta,
                'duration_delta_min' => $durDelta,
                'is_active' => empty($row['hidden']) ? 1 : 0,
                'is_default' => (string) $key === $defaultKey,
            ];
            if ($variantId > 0 && $this->variantOf($variantId, $id)) {
                $this->catalog->updateVariant($variantId, $id, $data);
                $this->db->run('UPDATE service_variants SET price_override_cents = NULL, duration_override_min = NULL WHERE id = :id', ['id' => $variantId]);
                $kept[] = $variantId;
            } else {
                $newId = $this->catalog->createVariant($id, $data);
                if ($data['is_default']) {
                    $this->catalog->updateVariant($newId, $id, $data);
                }
                $kept[] = $newId;
                $variantId = $newId;
            }

            // Photo de la taille (champ fichier à plat : size_image_<clé>).
            $sizeFile = $request->file('size_image_' . $key);
            if ($sizeFile !== null) {
                try {
                    $this->catalog->setVariantImage($variantId, $this->images->store($sizeFile, 'catalog'));
                } catch (\RuntimeException $e) {
                    $sizeImageErrors[] = $label . ' : ' . $e->getMessage();
                }
            } elseif (!empty($row['remove_image'])) {
                $this->catalog->setVariantImage($variantId, null);
            }
        }
        if ($kept !== []) {
            $this->catalog->reorder('variants', $kept);
        }

        // Options : cochée = proposée, avec un prix propre facultatif.
        $current = [];
        foreach ($this->db->select('SELECT extra_id FROM service_extras WHERE service_id = :id', ['id' => $id]) as $r) {
            $current[(int) $r['extra_id']] = true;
        }
        foreach ($request->array('extras') as $extraId => $row) {
            $extraId = (int) $extraId;
            if (!is_array($row) || $extraId <= 0) {
                continue;
            }
            if (empty($row['on'])) {
                if (isset($current[$extraId])) {
                    $this->extras->detach($id, $extraId);
                }
                continue;
            }
            $price = trim((string) ($row['price'] ?? ''));
            $duration = trim((string) ($row['duration'] ?? ''));
            $existing = $this->db->selectOne('SELECT selection_type, exclusive_group FROM service_extras WHERE service_id = :s AND extra_id = :e', ['s' => $id, 'e' => $extraId]);
            $oldExtra = $this->db->scalar('SELECT price_cents FROM service_extras WHERE service_id = :s AND extra_id = :e', ['s' => $id, 'e' => $extraId]);
            $this->extras->attach(
                $id,
                $extraId,
                $price === '' ? null : ($oldExtra !== null ? $this->priceFromForm($price, (int) $oldExtra) : $this->eurosTvacToHtCents($price)),
                $duration === '' ? null : max(0, (int) $duration),
                (string) ($existing['selection_type'] ?? 'checkbox'),
                $existing['exclusive_group'] ?? null,
            );
        }

        $this->catalog->setServiceSkills($id, array_map('intval', $request->array('skills')));

        // Photo (upload facultatif ou retrait).
        $image = $service['image_path'] ?? null;
        if ($request->bool('remove_image')) {
            $image = null;
        }
        $file = $request->file('image');
        $imageError = null;
        if ($file !== null) {
            try {
                $image = $this->images->store($file, 'catalog');
            } catch (\RuntimeException $e) {
                $imageError = $e->getMessage();
            }
        }
        $this->catalog->setServiceImage($id, $image);

        $this->session->flash('catalog_ok', 'Service enregistré.' . ($removed > 0 ? ' Les tailles déjà commandées sont masquées plutôt que supprimées.' : ''));
        if ($imageError !== null) {
            $sizeImageErrors[] = 'Photo du service : ' . $imageError;
        }
        if ($sizeImageErrors !== []) {
            $this->session->flash('catalog_error', 'Photo non prise. ' . implode(' · ', $sizeImageErrors));
        }

        return Response::redirect($back);
    }

    /**
     * Prix saisi TVAC → HT. Si la valeur affichée (arrondie à l'euro) n'a
     * pas changé, on garde le montant HT exact : enregistrer sans rien
     * toucher ne doit pas déplacer un prix d'un centime.
     */
    private function priceFromForm(string $typed, int $currentHtCents): int
    {
        $typedCents = $this->eurosToCents($typed);
        if (abs($typedCents - Money::addVat($currentHtCents, $this->vatRateBp())) <= 1) {
            return $currentHtCents;
        }

        return Money::removeVat($typedCents, $this->vatRateBp());
    }

    private function variantOf(int $variantId, int $serviceId): bool
    {
        return (int) $this->db->scalar('SELECT COUNT(*) FROM service_variants WHERE id = :v AND service_id = :s', ['v' => $variantId, 's' => $serviceId]) === 1;
    }

    /**
     * POST /admin/catalogue/service — création d'une prestation.
     */
    public function createService(Request $request): Response
    {
        $name = $request->string('name');
        $categoryId = $request->int('category_id');
        if ($name === '' || $categoryId <= 0) {
            $this->session->flash('catalog_ok', 'Le nom et la catégorie sont obligatoires pour créer un service.');

            return Response::redirect('/admin/catalogue');
        }

        $id = $this->catalog->createService([
            'category_id' => $categoryId,
            'name' => $name,
            'base_price_cents' => $this->eurosTvacToHtCents($request->string('base_price')),
            'base_duration_min' => max(0, $request->int('base_duration', 60)),
        ]);

        $this->session->flash('catalog_ok', 'Service créé. Complétez les tailles, les options et la photo, puis mettez-le en ligne (Lieu et équipe → Visibilité).');

        return Response::redirect("/admin/catalogue/service/{$id}");
    }

    /**
     * POST /admin/catalogue/service/{id}/dupliquer — duplication en un clic.
     */
    public function duplicateService(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $newId = $this->catalog->duplicateService($id);
        if ($newId === null) {
            throw new NotFoundException('Prestation introuvable.');
        }

        $this->session->flash('catalog_ok', 'Service dupliqué. La copie est masquée tant que vous ne la mettez pas en ligne.');

        return Response::redirect("/admin/catalogue/service/{$newId}");
    }

    /**
     * POST /admin/catalogue/service/{id}/supprimer — suppression ou désactivation.
     */
    public function deleteService(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $service = $this->catalog->findService($id);
        $action = $this->catalog->deleteOrDeactivateService($id);
        $this->session->flash(
            'catalog_ok',
            $action === 'deleted' ? 'Service supprimé.' : 'Service déjà commandé : masqué du formulaire plutôt que supprimé (l\'historique est conservé).',
        );

        return Response::redirect('/admin/catalogue' . ($service !== null ? '?categorie=' . (int) $service['category_id'] : ''));
    }

    // --- Variantes -----------------------------------------------------------

    /**
     * POST /admin/catalogue/service/{id}/variante — ajout d'une variante.
     */
    public function createVariant(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $label = $request->string('label');
        if ($label !== '') {
            $this->catalog->createVariant($id, [
                'label' => $label,
                'price_delta_cents' => $this->eurosTvacToHtCents($request->string('price_delta')),
                'duration_delta_min' => $request->int('duration_delta'),
                'is_active' => 1,
            ]);
            $this->session->flash('catalog_ok', 'Variante ajoutée.');
        }

        return Response::redirect("/admin/catalogue/service/{$id}");
    }

    /**
     * POST /admin/catalogue/service/{id}/variante/{variantId} — mise à jour.
     */
    public function updateVariant(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $variantId = (int) $request->attribute('variantId');
        $this->catalog->updateVariant($variantId, $id, [
            'label' => $request->string('label'),
            'price_delta_cents' => $this->eurosTvacToHtCents($request->string('price_delta')),
            'duration_delta_min' => $request->int('duration_delta'),
            'is_active' => $request->bool('is_active') ? 1 : 0,
            'is_default' => $request->bool('is_default'),
        ]);
        $this->session->flash('catalog_ok', 'Variante enregistrée.');

        return Response::redirect("/admin/catalogue/service/{$id}");
    }

    /**
     * POST /admin/catalogue/service/{id}/variante/{variantId}/supprimer.
     */
    public function deleteVariant(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $variantId = (int) $request->attribute('variantId');
        $deleted = $this->catalog->deleteVariant($variantId);
        $this->session->flash(
            'catalog_ok',
            $deleted ? 'Variante supprimée.' : 'Variante déjà utilisée : désactivée plutôt que supprimée.',
        );

        return Response::redirect("/admin/catalogue/service/{$id}");
    }

    // --- Réordonnancement ----------------------------------------------------

    /**
     * POST /admin/catalogue/services/ordre — réordonnancement (JSON, drag & drop).
     */
    public function reorderServices(Request $request): Response
    {
        $this->catalog->reorder('services', array_map('intval', $request->array('order')));

        return Response::json(['status' => 'ok']);
    }

    /**
     * POST /admin/catalogue/service/{id}/variantes/ordre — réordonnancement.
     */
    public function reorderVariants(Request $request): Response
    {
        $this->catalog->reorder('variants', array_map('intval', $request->array('order')));

        return Response::json(['status' => 'ok']);
    }

    /**
     * Convertit un montant saisi en euros (« 79 » ou « 79,50 ») en centimes.
     */
    private function eurosToCents(string $euros): int
    {
        $normalized = str_replace([' ', ','], ['', '.'], trim($euros));
        if ($normalized === '' || !is_numeric($normalized)) {
            return 0;
        }

        return (int) round(((float) $normalized) * 100);
    }

    /**
     * Taux de TVA courant (points de base), pour convertir les prix saisis
     * en TVAC (formulaires admin) vers le HT stocké en base.
     */
    private function vatRateBp(): int
    {
        return (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'finance.vat_rate_bp'") ?? 2100);
    }

    /**
     * Convertit un montant saisi en euros TVAC vers des centimes HT.
     */
    private function eurosTvacToHtCents(string $euros): int
    {
        return Money::removeVat($this->eurosToCents($euros), $this->vatRateBp());
    }
}
