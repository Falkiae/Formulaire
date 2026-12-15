<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Support\TunnelTexts;

/**
 * API publique du catalogue (lecture seule) — consommée par le widget.
 */
final class CatalogApiController
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly Database $db,
    ) {
    }

    /**
     * GET /api/catalog — arborescence des catégories + prestations actives.
     */
    public function index(Request $request): Response
    {
        $modesByService = $this->catalog->allServiceModesByService();
        $fromPrices = $this->fromPrices();
        $services = array_map(
            static fn (array $s): array => [
                'id' => (int) $s['id'],
                'category_id' => (int) $s['category_id'],
                'name' => $s['name'],
                'slug' => $s['slug'],
                'short_description' => $s['short_description'],
                'variant_type' => $s['variant_type'],
                'base_price_cents' => (int) $s['base_price_cents'],
                'image_path' => $s['image_path'] ?? null,
                // Mise en avant (« Plus demandée », « La plus complète »…), texte
                // libre affiché tel quel sur la carte de la prestation.
                'badge_label' => $s['badge_label'] ?? null,
                // Modes ('onsite'/'workshop') que cette prestation supporte —
                // permet au widget de ne proposer que les prestations compatibles
                // avec le mode déjà choisi (ex. les véhicules ne sont qu'à domicile).
                'modes' => $modesByService[(int) $s['id']] ?? [],
                // `request` = sur devis : le tunnel saute le choix du créneau et
                // enregistre une demande, que l'équipe rappelle avec un devis.
                // La colonne existait en base, mais n'était jamais exposée : une
                // prestation sur devis se réservait comme les autres.
                'booking_mode' => $s['booking_mode'] ?? 'instant',
                // Prix d'appel HTVA (« dès … ») : le moins cher, tous lieux et
                // variantes confondus. Le prix de base seul affichait 80 € pour
                // une formule qui en coûte 65 en atelier — l'argument
                // de vente le plus fort de la carte disparaissait.
                'from_price_cents' => $fromPrices[(int) $s['id']] ?? (int) $s['base_price_cents'],
            ],
            $this->catalog->allServices(onlyActive: true),
        );

        $contact = $this->db->select(
            "SELECT `key`, `value` FROM settings WHERE `key` IN ('company.phone', 'company.email', 'company.terms_url', 'finance.vat_rate_bp')",
        );
        $contactByKey = [];
        foreach ($contact as $row) {
            $contactByKey[$row['key']] = $row['value'];
        }

        return Response::json([
            'categories' => $this->catalog->categoryTree(),
            'services' => $services,
            // Coordonnées publiques de l'entreprise — utilisées pour orienter vers
            // un devis sur mesure quand une adresse est hors zone de service.
            'contact' => [
                'phone' => $contactByKey['company.phone'] ?? null,
                // Le consentement du tunnel portait sur des documents que le
                // client ne pouvait pas ouvrir : le lien est désormais fourni.
                'terms_url' => $contactByKey['company.terms_url'] ?? null,
                'email' => $contactByKey['company.email'] ?? null,
            ],
            // Taux de TVA (points de base, ex. 2100 = 21 %) — permet au widget
            // d'afficher des prix TVAC avant même qu'un devis serveur existe
            // (même repli que CartPricingService::rules()).
            'vat_rate_bp' => (int) ($contactByKey['finance.vat_rate_bp'] ?? 2100),
            // Textes fixes des étapes du tunnel, éditables depuis
            // /admin/formulaire/textes — préchargés ici (déjà fetché sans
            // condition au démarrage du widget) pour être disponibles dès la
            // première étape, contrairement à /api/form (fetché tardivement).
            'texts' => TunnelTexts::resolve($this->db),
        ]);
    }

    /**
     * GET /api/services/{id} — configuration d'une prestation (modes, variantes, extras).
     */
    public function service(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $service = $this->catalog->findService($id);
        if ($service === null || (int) $service['is_active'] !== 1) {
            return Response::json(['error' => 'Prestation inconnue.'], 404);
        }

        return Response::json([
            'id' => (int) $service['id'],
            'name' => $service['name'],
            'variant_type' => $service['variant_type'],
            'modes' => array_map(static fn (array $m): array => ['mode' => $m['mode']], $this->catalog->serviceModes($id)),
            'variants' => array_map(
                static fn (array $v): array => [
                    'id' => (int) $v['id'],
                    'label' => $v['label'],
                    'is_default' => (bool) $v['is_default'],
                ],
                $this->catalog->serviceVariants($id),
            ),
            'extras' => array_map(
                static fn (array $e): array => [
                    'id' => (int) $e['extra_id'],
                    'label' => $e['label'],
                    'price_cents' => (int) $e['eff_price_cents'],
                    'selection_type' => $e['selection_type'],
                    'exclusive_group' => $e['exclusive_group'],
                    'image_path' => $e['image_path'] ?? null,
                ],
                $this->catalog->serviceExtras($id),
            ),
        ]);
    }

    /**
     * Prix d'appel HTVA de chaque prestation active : le moins cher de ses
     * combinaisons lieu × variante, avec les règles de PriceCalculator — un
     * écart s'ajoute au prix du lieu, un prix forcé le REMPLACE (quel que soit
     * le lieu).
     *
     * @return array<int, int> service_id => centimes HTVA
     */
    private function fromPrices(): array
    {
        $rows = $this->db->select(
            "SELECT s.id, s.base_price_cents, m.price_cents AS mode_price,
                    (SELECT COUNT(*) FROM service_variants v
                      WHERE v.service_id = s.id AND v.is_active = 1) AS nb_variants,
                    (SELECT MIN(v.price_delta_cents) FROM service_variants v
                      WHERE v.service_id = s.id AND v.is_active = 1 AND v.price_override_cents IS NULL) AS min_delta,
                    (SELECT MIN(v.price_override_cents) FROM service_variants v
                      WHERE v.service_id = s.id AND v.is_active = 1 AND v.price_override_cents IS NOT NULL) AS min_override
             FROM services s
             LEFT JOIN service_delivery_modes m ON m.service_id = s.id AND m.is_active = 1
             WHERE s.is_active = 1"
        );
        $out = [];
        foreach ($rows as $r) {
            $modeBase = $r['mode_price'] !== null ? (int) $r['mode_price'] : (int) $r['base_price_cents'];
            $candidates = [];
            if ((int) $r['nb_variants'] === 0) {
                $candidates[] = $modeBase;
            }
            if ($r['min_delta'] !== null) {
                $candidates[] = $modeBase + (int) $r['min_delta'];
            }
            if ($r['min_override'] !== null) {
                $candidates[] = (int) $r['min_override'];
            }
            if ($candidates === []) {
                $candidates[] = $modeBase;
            }
            $price = max(0, min($candidates));
            $id = (int) $r['id'];
            $out[$id] = isset($out[$id]) ? min($out[$id], $price) : $price;
        }

        return $out;
    }
}
