<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Catalog\KeepnewCatalogue;
use Keepnew\Core\Database;
use Keepnew\Support\Money;

/**
 * Importe la grille tarifaire Keepnew (KeepnewCatalogue) dans la base.
 *
 * Trois garanties, qui sont la raison d'être de cette classe :
 *
 * 1. IDEMPOTENT. Chaque catégorie et prestation est repérée par son slug
 *    (`keepnew-…`) : un élément déjà présent n'est jamais recréé ni écrasé.
 *    Relancer l'import ne fait rien de plus que la première fois, et ce que
 *    l'équipe a retouché dans le catalogue depuis reste intact.
 * 2. APERÇU D'ABORD. `preview()` décrit exactement ce que `apply()` fera —
 *    créations, prix réellement facturés, prestations hors grille — sans rien
 *    écrire. Rien n'est appliqué à l'aveugle sur une base de production.
 * 3. JAMAIS PLUS CHER QUE LE SITE. La base stocke des montants HTVA au
 *    centime, or environ un montant TVAC sur six n'a AUCUN équivalent HTVA
 *    exact à 21 % : 80,00 € TVAC tombe entre 6 611 c (79,99 €) et 6 612 c
 *    (80,01 €). Quand le montant exact est impossible, on retient le HTVA
 *    qui donne le TVAC le plus proche SANS DÉPASSER le prix affiché — le
 *    client ne paie jamais plus que ce que le site annonce — et l'aperçu le
 *    signale.
 */
final class CatalogueImporter
{
    /** Catégorie de la grille → [code Brevo, relance après N jours (null = pas de relance)]. */
    private const CRM = [
        'keepnew-canapes' => ['CANAPE', 365],
        'keepnew-matelas' => ['MATELAS', 365],
        'keepnew-vehicules' => ['VEHICULE', 120],
        'keepnew-polissage' => ['POLISSAGE', 365],
        'keepnew-terrasses' => ['TERRASSE', 365],
        'keepnew-camping-cars' => ['CAMPING_CAR', 365],
        'keepnew-pro' => ['FLOTTE', null],
    ];

    /** Valeurs du seed qu'on peut remplacer sans écraser une saisie réelle. */
    private const PLACEHOLDERS = [
        'company.phone' => ['', '+32 4 000 00 00'],
        'company.email' => ['', 'hello@keepnew.be'],
        'company.name' => ['', 'Keepnew SRL'],
        'company.vat' => ['', 'BE1009875116'],
    ];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Ce que l'import ferait, sans rien écrire.
     *
     * @return array{
     *   categories: list<array{name:string, status:string}>,
     *   services: list<array<string, mixed>>,
     *   outside: list<array{id:int, name:string, category:string}>,
     *   emptied: list<array{id:int, name:string}>,
     *   settings: list<array{key:string, from:string, to:string}>,
     *   workshop: ?array{from:string, to:string},
     *   gaps: int,
     *   to_create: int
     * }
     */
    public function preview(): array
    {
        $def = KeepnewCatalogue::definition();
        $vat = $this->vatRateBp();
        $existingCats = $this->slugs('service_categories');
        $existingSvcs = $this->slugs('services');

        $categories = [];
        $services = [];
        $gaps = 0;
        $toCreate = 0;
        $gridSlugs = [];

        foreach ($def['categories'] as $cat) {
            $catExists = isset($existingCats[$cat['slug']]);
            $categories[] = ['name' => $cat['name'], 'status' => $catExists ? 'exists' : 'create'];
            $toCreate += $catExists ? 0 : 1;

            foreach ($cat['services'] as $svc) {
                $gridSlugs[] = $svc['slug'];
                $exists = isset($existingSvcs[$svc['slug']]);
                $toCreate += $exists ? 0 : 1;
                $prices = $this->priceTable($svc, $vat);
                foreach ($prices as $p) {
                    if ($p['charged'] !== $p['advertised']) {
                        $gaps++;
                    }
                }
                $services[] = [
                    'category' => $cat['name'],
                    'name' => $svc['name'],
                    'status' => $exists ? 'exists' : 'create',
                    'booking' => $svc['booking'],
                    'badge' => $svc['badge'] ?? null,
                    'prices' => $prices,
                ];
            }
        }

        return [
            'categories' => $categories,
            'services' => $services,
            'outside' => $this->outsideServices($gridSlugs),
            'emptied' => $this->emptiedCategories($this->gridCategorySlugs($def), $gridSlugs, true),
            'settings' => $this->settingChanges($def['company']),
            'workshop' => $this->workshopChange($def['workshop']),
            'gaps' => $gaps,
            'to_create' => $toCreate,
        ];
    }

    /**
     * Applique l'import. Renvoie le décompte de ce qui a été fait.
     *
     * @param bool $deactivateOthers désactive les prestations actives hors
     *        grille. Désactiver et non supprimer : c'est réversible depuis le
     *        catalogue, et l'historique des commandes qui les référencent est
     *        conservé.
     * @return array{categories:int, services:int, deactivated:int, hidden:int, settings:int, workshop:int}
     */
    public function apply(bool $deactivateOthers): array
    {
        $def = KeepnewCatalogue::definition();
        $vat = $this->vatRateBp();

        return $this->db->transaction(function (Database $db) use ($def, $vat, $deactivateOthers): array {
            $created = ['categories' => 0, 'services' => 0, 'deactivated' => 0, 'hidden' => 0, 'settings' => 0, 'workshop' => 0];
            $existingCats = $this->slugs('service_categories');
            $existingSvcs = $this->slugs('services');
            $gridSlugs = [];

            foreach ($def['categories'] as $catOrder => $cat) {
                $catId = $existingCats[$cat['slug']] ?? null;
                if ($catId === null) {
                    $catId = $db->insert('service_categories', [
                        'parent_id' => null,
                        'name' => $cat['name'],
                        'slug' => $cat['slug'],
                        'description' => $cat['description'],
                        'icon' => $cat['icon'],
                        'image_path' => $cat['image'],
                        'sort_order' => $catOrder,
                        'is_visible' => 1,
                    ]);
                    $created['categories']++;
                }
                // Code Brevo et délai de relance par défaut, sans écraser un
                // réglage fait dans Admin → Brevo.
                if (isset(self::CRM[$cat['slug']])) {
                    [$code, $days] = self::CRM[$cat['slug']];
                    $db->run(
                        'UPDATE service_categories SET crm_code = COALESCE(crm_code, :c), rebook_after_days = COALESCE(rebook_after_days, :d) WHERE id = :id',
                        ['c' => $code, 'd' => $days, 'id' => $catId],
                    );
                }

                foreach ($cat['services'] as $svcOrder => $svc) {
                    $gridSlugs[] = $svc['slug'];
                    if (isset($existingSvcs[$svc['slug']])) {
                        continue;
                    }
                    $this->insertService($db, (int) $catId, $svc, $svcOrder, $vat);
                    $created['services']++;
                }
            }

            if ($deactivateOthers) {
                foreach ($this->outsideServices($gridSlugs) as $o) {
                    $db->run('UPDATE services SET is_active = 0 WHERE id = :id', ['id' => $o['id']]);
                    $created['deactivated']++;
                }
            }

            // Les anciennes catégories restées sans aucune prestation active
            // sont masquées et rangées après la grille : le client ne les
            // voyait déjà pas, mais elles encombraient le catalogue.
            foreach ($this->emptiedCategories($this->gridCategorySlugs($def), $gridSlugs, false) as $i => $c) {
                $db->run('UPDATE service_categories SET is_visible = 0, sort_order = :o WHERE id = :id', ['o' => 1000 + $i, 'id' => $c['id']]);
                $created['hidden']++;
            }

            foreach ($this->settingChanges($def['company']) as $s) {
                $db->run('UPDATE settings SET `value` = :v WHERE `key` = :k', ['v' => $s['to'], 'k' => $s['key']]);
                $created['settings']++;
            }

            if ($this->workshopChange($def['workshop']) !== null) {
                $w = $def['workshop'];
                $db->run(
                    "UPDATE locations SET name = :n, slug = :s, address_line = :a, postal_code = :p, city = :c, lat = :lat, lng = :lng
                     WHERE slug = 'atelier-alleur' AND address_line = 'Rue de l''Atelier 12'",
                    ['n' => $w['name'], 's' => $w['slug'], 'a' => $w['address_line'], 'p' => $w['postal_code'],
                     'c' => $w['city'], 'lat' => $w['lat'], 'lng' => $w['lng']],
                );
                $created['workshop'] = 1;
            }

            return $created;
        });
    }

    /**
     * @param array<string, mixed> $svc
     */
    private function insertService(Database $db, int $catId, array $svc, int $order, int $vat): void
    {
        $modes = $svc['modes'];
        // Prix de base : celui du domicile s'il existe, sinon de l'atelier.
        $basePriceTvac = (int) ($modes['onsite'] ?? $modes['workshop'] ?? 0);

        $serviceId = $db->insert('services', [
            'category_id' => $catId,
            'name' => $svc['name'],
            'slug' => $svc['slug'],
            'short_description' => $svc['short'],
            'badge_label' => $svc['badge'] ?? null,
            'description' => $svc['description'],
            'variant_type' => $svc['variant_type'],
            'base_price_cents' => self::htNotAbove($basePriceTvac * 100, $vat),
            'base_duration_min' => $svc['duration'],
            'booking_mode' => $svc['booking'],
            'is_active' => 1,
            'sort_order' => $order,
        ]);

        foreach ($modes as $mode => $tvac) {
            $db->insert('service_delivery_modes', [
                'service_id' => $serviceId,
                'mode' => $mode,
                'price_cents' => self::htNotAbove((int) $tvac * 100, $vat),
                'active_duration_min' => $svc['duration'],
                'occupancy_duration_min' => $mode === 'workshop' ? $svc['duration'] : null,
                'travel_surcharge_cents' => 0,
                'is_active' => 1,
            ]);
        }

        // Toujours en écarts : c'est ce que l'éditeur de l'admin sait modifier.
        foreach (KeepnewCatalogue::normalizedVariants($svc) as $i => $v) {
            $db->insert('service_variants', [
                'service_id' => $serviceId,
                'code' => $v['code'],
                'label' => $v['label'],
                'price_delta_cents' => self::sharedDelta($modes, $v['delta'], $vat),
                'duration_delta_min' => $v['duration_delta'],
                'price_override_cents' => null,
                'duration_override_min' => null,
                'is_default' => $v['default'] ? 1 : 0,
                'is_active' => 1,
                'sort_order' => $i,
            ]);
        }
    }

    /**
     * Prix affiché (site) et prix réellement facturé, par variante et par lieu.
     *
     * @param array<string, mixed> $svc
     * @return list<array{label:string, mode:string, advertised:int, charged:int}>
     */
    private function priceTable(array $svc, int $vat): array
    {
        $out = [];
        foreach ($svc['modes'] as $mode => $tvac) {
            $baseHt = self::htNotAbove((int) $tvac * 100, $vat);
            if ($svc['variants'] === []) {
                $out[] = ['label' => '—', 'mode' => $mode, 'advertised' => (int) $tvac * 100, 'charged' => Money::addVat($baseHt, $vat)];
                continue;
            }
            foreach (KeepnewCatalogue::normalizedVariants($svc) as $v) {
                $advertised = ((int) $tvac + $v['delta']) * 100;
                $charged = Money::addVat($baseHt + self::sharedDelta($svc['modes'], $v['delta'], $vat), $vat);
                $out[] = ['label' => $v['label'], 'mode' => $mode, 'advertised' => $advertised, 'charged' => $charged];
            }
        }

        return $out;
    }

    /**
     * Le plus grand HTVA dont le TVAC ne dépasse pas la cible.
     */
    public static function htNotAbove(int $tvacCents, int $vatBp): int
    {
        if ($tvacCents <= 0) {
            return 0;
        }
        $ht = Money::removeVat($tvacCents, $vatBp);
        while ($ht > 0 && Money::addVat($ht, $vatBp) > $tvacCents) {
            $ht--;
        }
        while (Money::addVat($ht + 1, $vatBp) <= $tvacCents) {
            $ht++;
        }

        return $ht;
    }

    /**
     * Écart HTVA d'un gabarit, partagé par tous les lieux de la prestation.
     *
     * Le site applique le même écart TVAC à domicile et en atelier ; en HTVA,
     * l'arrondi peut faire varier l'écart d'un centime selon le lieu. On
     * retient l'écart qui ne fait jamais payer plus que le site, dans AUCUN
     * lieu, et qui s'en approche le plus.
     *
     * @param array<string, int> $modes prix TVAC de base par lieu (euros)
     */
    public static function sharedDelta(array $modes, int $deltaEuros, int $vatBp): int
    {
        if ($deltaEuros === 0) {
            return 0;
        }
        $rough = Money::removeVat($deltaEuros * 100, $vatBp);
        $best = null;
        $bestScore = PHP_INT_MAX;
        for ($d = $rough - 4; $d <= $rough + 4; $d++) {
            $score = 0;
            foreach ($modes as $tvac) {
                $target = ((int) $tvac + $deltaEuros) * 100;
                $charged = Money::addVat(self::htNotAbove((int) $tvac * 100, $vatBp) + $d, $vatBp);
                if ($charged > $target) {
                    continue 2; // dépasse le prix affiché : exclu
                }
                $score += $target - $charged;
            }
            if ($score < $bestScore) {
                $bestScore = $score;
                $best = $d;
            }
        }

        return $best ?? $rough - 1;
    }

    /** @return array<string, int> slug => id */
    private function slugs(string $table): array
    {
        $out = [];
        foreach ($this->db->select("SELECT id, slug FROM {$table} WHERE slug LIKE :p", ['p' => KeepnewCatalogue::SLUG_PREFIX . '%']) as $r) {
            $out[$r['slug']] = (int) $r['id'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $def
     * @return list<string>
     */
    private function gridCategorySlugs(array $def): array
    {
        return array_map(static fn (array $c): string => (string) $c['slug'], $def['categories']);
    }

    /**
     * Catégories visibles hors grille qui n'ont (ou n'auront, si
     * $assumeOutsideDeactivated) plus aucune prestation active, sous-catégories
     * comprises.
     *
     * @param list<string> $gridCatSlugs
     * @param list<string> $gridSlugs
     * @return list<array{id:int, name:string}>
     */
    private function emptiedCategories(array $gridCatSlugs, array $gridSlugs, bool $assumeOutsideDeactivated): array
    {
        $cats = $this->db->select('SELECT id, parent_id, name, slug, is_visible FROM service_categories ORDER BY sort_order, name');
        $active = [];
        foreach ($this->db->select('SELECT category_id, slug FROM services WHERE is_active = 1') as $r) {
            if ($assumeOutsideDeactivated && !in_array($r['slug'], $gridSlugs, true)) {
                continue;
            }
            $active[(int) $r['category_id']] = true;
        }
        $children = [];
        foreach ($cats as $c) {
            if ($c['parent_id'] !== null) {
                $children[(int) $c['parent_id']][] = (int) $c['id'];
            }
        }
        $hasActive = function (int $id) use (&$hasActive, $active, $children): bool {
            if (isset($active[$id])) {
                return true;
            }
            foreach ($children[$id] ?? [] as $child) {
                if ($hasActive($child)) {
                    return true;
                }
            }

            return false;
        };

        $out = [];
        foreach ($cats as $c) {
            if ((int) $c['is_visible'] === 1 && !in_array($c['slug'], $gridCatSlugs, true) && !$hasActive((int) $c['id'])) {
                $out[] = ['id' => (int) $c['id'], 'name' => (string) $c['name']];
            }
        }

        return $out;
    }

    /**
     * Prestations actives qui ne font pas partie de la grille : ce sont elles
     * qui feraient doublon dans le tunnel une fois la grille importée.
     *
     * @param list<string> $gridSlugs
     * @return list<array{id:int, name:string, category:string}>
     */
    private function outsideServices(array $gridSlugs): array
    {
        $rows = $this->db->select(
            'SELECT s.id, s.name, s.slug, c.name AS category FROM services s
             JOIN service_categories c ON c.id = s.category_id
             WHERE s.is_active = 1 ORDER BY c.name, s.name',
        );
        $out = [];
        foreach ($rows as $r) {
            if (!in_array($r['slug'], $gridSlugs, true)) {
                $out[] = ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'category' => (string) $r['category']];
            }
        }

        return $out;
    }

    /**
     * Coordonnées à remplir : seulement là où la base porte encore une valeur
     * vide ou un exemple du seed — jamais par-dessus une saisie réelle.
     *
     * @param array<string, string> $company
     * @return list<array{key:string, from:string, to:string}>
     */
    private function settingChanges(array $company): array
    {
        $out = [];
        foreach ($company as $key => $value) {
            $current = (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
            if ($current !== $value && in_array($current, self::PLACEHOLDERS[$key] ?? [''], true)) {
                $out[] = ['key' => $key, 'from' => $current, 'to' => $value];
            }
        }

        return $out;
    }

    /**
     * L'atelier du seed est un exemple (« Rue de l'Atelier 12, Alleur ») ; le
     * vrai est à Visé. On ne le corrige que s'il porte encore l'exemple.
     *
     * @param array<string, mixed> $workshop
     * @return array{from:string, to:string}|null
     */
    private function workshopChange(array $workshop): ?array
    {
        $row = $this->db->selectOne(
            "SELECT name, address_line, postal_code, city FROM locations
             WHERE slug = 'atelier-alleur' AND address_line = 'Rue de l''Atelier 12'",
        );
        if ($row === null) {
            return null;
        }

        return [
            'from' => $row['name'] . ' — ' . $row['address_line'] . ', ' . $row['postal_code'] . ' ' . $row['city'],
            'to' => $workshop['name'] . ' — ' . $workshop['address_line'] . ', ' . $workshop['postal_code'] . ' ' . $workshop['city'],
        ];
    }

    private function vatRateBp(): int
    {
        return (int) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'finance.vat_rate_bp'") ?? 2100);
    }
}
