<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Support\SchemaStatus;
use Keepnew\Support\TunnelTexts;

/**
 * API publique du catalogue (lecture seule) — consommée par le widget.
 */
final class CatalogApiController
{
    public function __construct(
        private readonly CatalogRepository $catalog,
        private readonly Database $db,
        private readonly string $appUrl = '',
        private readonly ?\Keepnew\Social\InstagramFeed $instagram = null,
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
                // 'rug' : le formulaire demande les dimensions de chaque tapis
                // au lieu d'une taille ou d'options.
                'kind' => (string) ($s['kind'] ?? 'standard'),
                // Conseils de préparation (un par ligne en admin), repris sur
                // l'écran de confirmation comme dans l'e-mail.
                'prep_tips' => self::tipLines((string) ($s['prep_tips'] ?? '')),
                // À domicile, le client doit fournir l'eau et l'électricité :
                // la question est posée avant l'ajout au panier.
                'needs_utilities' => (int) ($s['needs_utilities'] ?? 0) === 1,
                // Prix d'appel HTVA (« dès … ») : le moins cher, tous lieux et
                // variantes confondus. Le prix de base seul affichait 80 € pour
                // une formule qui en coûte 65 en atelier — l'argument
                // de vente le plus fort de la carte disparaissait.
                // Par lieu : « dès 65 € » est le prix ATELIER d'un shampoing de
                // sièges ; à quelqu'un qui a choisi « à domicile », c'est 80.
                'from_prices' => $fromPrices[(int) $s['id']] ?? [],
                'from_price_cents' => $fromPrices[(int) $s['id']] !== []
                    ? min($fromPrices[(int) $s['id']] ?? [(int) $s['base_price_cents']])
                    : (int) $s['base_price_cents'],
            ],
            $this->catalog->allServices(onlyActive: true),
        );

        $contact = $this->db->select(
            "SELECT `key`, `value` FROM settings WHERE `key` IN ('company.phone', 'company.email', 'company.terms_url', 'finance.vat_rate_bp',
                'company.instagram_url', 'company.facebook_url', 'confirm.photo_1', 'confirm.photo_2', 'confirm.photo_3')",
        );
        $contactByKey = [];
        foreach ($contact as $row) {
            $contactByKey[$row['key']] = $row['value'];
        }

        $rugPricing = $this->rugPricing();
        // Le réglage « masquée » de l'admin n'était lu nulle part côté
        // public : une catégorie masquée restait proposée au client.
        $tree = $this->catalog->categoryTree(onlyVisible: true);
        $visibleIds = [];
        $collect = static function (array $nodes) use (&$collect, &$visibleIds): void {
            foreach ($nodes as $n) {
                $visibleIds[(int) $n['id']] = true;
                $collect($n['children'] ?? []);
            }
        };
        $collect($tree);
        $services = array_values(array_filter(
            $services,
            static fn (array $s): bool => isset($visibleIds[(int) $s['category_id']])
                && ($s['kind'] !== 'rug' || $rugPricing !== null),
        ));

        return Response::json([
            'categories' => $tree,
            'services' => $services,
            // Coordonnées publiques de l'entreprise — utilisées pour orienter vers
            // un devis sur mesure quand une adresse est hors zone de service.
            'contact' => [
                'phone' => $contactByKey['company.phone'] ?? null,
                // Le consentement du tunnel portait sur des documents que le
                // client ne pouvait pas ouvrir : le lien est désormais fourni.
                'terms_url' => $contactByKey['company.terms_url'] ?? null,
                'email' => $contactByKey['company.email'] ?? null,
                'whatsapp_url' => self::whatsappUrl((string) ($contactByKey['company.phone'] ?? '')),
                // Où déposer le véhicule : le récapitulatif d'un rendez-vous
                // en atelier doit le dire, pas seulement « atelier ».
                'workshop_address' => $this->workshopAddress(),
                // Où ramène la croix du formulaire quand il est ouvert hors du
                // site (lien d'e-mail vers l'application) : jamais la connexion admin.
                'site_url' => \Keepnew\Support\PublicSite::url($this->db, $this->appUrl),
                // Écran de confirmation : réseaux sociaux et photos avant/après
                // (Réglages → Entreprise). Vides : le bloc n'est pas affiché.
                'instagram_url' => self::httpUrl($contactByKey['company.instagram_url'] ?? null),
                'facebook_url' => self::httpUrl($contactByKey['company.facebook_url'] ?? null),
                'confirm_photos' => array_values(array_filter(array_map(
                    static fn (string $k): ?string => ($contactByKey[$k] ?? '') !== '' ? (string) $contactByKey[$k] : null,
                    ['confirm.photo_1', 'confirm.photo_2', 'confirm.photo_3'],
                ))),
                // Derniers posts Instagram (copies locales + lien du post) :
                // remplacent les photos ci-dessus dès qu'il y en a.
                'social_posts' => $this->instagram?->posts() ?? [],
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
            // « Pouvez-vous nous fournir l'eau et l'électricité ? » et ses textes.
            'utilities' => (new \Keepnew\Booking\Utilities($this->db))->texts(),
            // Photo du premier écran, modifiable dans Admin → Textes du formulaire.
            'hero_image' => TunnelTexts::heroImageUrl($this->db),
            // Tarif des tapis (TVAC) pour l'estimation en direct : paliers au m²,
            // minimum par tapis et par commande, remise atelier, remise
            // « prestations suivantes » (points de base). Null si les tapis ne
            // sont pas encore installés.
            'rug_pricing' => $rugPricing,
        ]);
    }

    /** @return array<string, mixed>|null */
    private function rugPricing(): ?array
    {
        if (!RugService::enabled($this->db) || !SchemaStatus::hasColumn($this->db, 'services', 'kind')) {
            return null;
        }
        $p = (new RugSettings($this->db))->pricing();
        $bp = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'discount.multi_item_percent_bp'") ?? 1000);
        $min = (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'discount.multi_item_min_items'") ?? 2);

        return [
            'tiers' => $p->tiers(),
            'min_rug_cents' => $p->minRugCents(),
            'min_order_cents' => $p->minOrderCents(),
            'atelier_discount_cents' => $p->atelierDiscountCents(),
            'multi_bp' => $min <= 2 ? max(0, $bp) : 0,
            'visit_extra_min' => (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'rug.visit_extra_min'") ?? 10),
        ];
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

        // Prix de base par lieu (HTVA) : celui du lieu s'il est renseigné, sinon
        // celui du service — même règle que LineResolver.
        $modeBase = [];
        foreach ($this->catalog->serviceModes($id) as $m) {
            if ((int) ($m['is_active'] ?? 1) !== 1) {
                continue;
            }
            $modeBase[$m['mode']] = $m['price_cents'] !== null ? (int) $m['price_cents'] : (int) $service['base_price_cents'];
        }

        return Response::json([
            'id' => (int) $service['id'],
            'name' => $service['name'],
            'description' => $service['description'] ?? null,
            'booking_mode' => $service['booking_mode'] ?? 'instant',
            'variant_type' => $service['variant_type'],
            'modes' => array_map(static fn (array $m): array => ['mode' => $m['mode']], $this->catalog->serviceModes($id)),
            'variants' => array_map(
                static fn (array $v): array => [
                    'id' => (int) $v['id'],
                    'label' => $v['label'],
                    'description' => ($v['description'] ?? '') !== '' ? $v['description'] : null,
                    'image_path' => ($v['image_path'] ?? '') !== '' ? $v['image_path'] : null,
                    'is_default' => (bool) $v['is_default'],
                    // Prix HTVA de la variante pour chaque lieu. Les cartes de
                    // variantes n'affichaient aucun prix : pour savoir ce que
                    // coûte un canapé 4 places, il fallait cliquer et attendre
                    // le devis. Le site, lui, les affiche toutes.
                    'prices' => array_map(
                        static fn (int $base): int => $v['price_override_cents'] !== null
                            ? (int) $v['price_override_cents']
                            : $base + (int) $v['price_delta_cents'],
                        $modeBase,
                    ),
                ],
                $this->catalog->serviceVariants($id),
            ),
            'extras' => array_map(
                static fn (array $e): array => [
                    'id' => (int) $e['extra_id'],
                    'label' => $e['label'],
                    'description' => ($e['description'] ?? '') !== '' ? $e['description'] : null,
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
     * @return array<int, array<string, int>> service_id => [lieu => centimes HTVA]
     */
    private function fromPrices(): array
    {
        $rows = $this->db->select(
            "SELECT s.id, s.base_price_cents, m.mode, m.price_cents AS mode_price,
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
            $out[$id] ??= [];
            if ($r['mode'] !== null) {
                $out[$id][(string) $r['mode']] = $price;
            }
        }

        return $out;
    }

    /**
     * Lien WhatsApp à partir du numéro public belge : « +32 (0)4 55 13 84 19 »
     * → https://wa.me/32455138419 (le 0 de l'indicatif local saute après 32).
     */
    public static function whatsappUrl(string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        }
        if (str_starts_with($digits, '320')) {
            $digits = '32' . substr($digits, 3);
        } elseif (str_starts_with($digits, '0')) {
            $digits = '32' . substr($digits, 1);
        }

        return strlen($digits) >= 10 ? 'https://wa.me/' . $digits : null;
    }

    private function workshopAddress(): ?string
    {
        $row = $this->db->selectOne(
            'SELECT name, address_line, postal_code, city FROM locations WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1',
        );
        if ($row === null) {
            return null;
        }
        $address = trim(implode(', ', array_filter([
            (string) $row['address_line'],
            trim($row['postal_code'] . ' ' . $row['city']),
        ])));

        return $address !== '' ? $row['name'] . ' — ' . $address : (string) $row['name'];
    }

    /**
     * @return list<string>
     */
    private static function tipLines(string $raw): array
    {
        $tips = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim(ltrim(trim($line), '-•✦* '));
            if ($line !== '' && !in_array($line, $tips, true)) {
                $tips[] = $line;
            }
        }

        return $tips;
    }

    private static function httpUrl(?string $url): ?string
    {
        $url = trim((string) $url);

        return preg_match('~^https?://~i', $url) === 1 ? $url : null;
    }
}
