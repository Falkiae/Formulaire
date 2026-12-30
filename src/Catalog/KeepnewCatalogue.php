<?php

declare(strict_types=1);

namespace Keepnew\Catalog;

/**
 * Grille tarifaire Keepnew, telle que publiée sur le site (relevé du
 * 15/12/2026 sur test.aforet.be : /tarifs et les pages de chaque service).
 *
 * Donnée PURE : aucune base, aucun effet de bord. L'importeur
 * (Keepnew\Admin\CatalogueImporter) la traduit en lignes SQL ; ce fichier,
 * lui, se lit comme la page tarifs et se teste sans base.
 *
 * Conventions :
 * - les prix sont saisis en euros TVAC, EXACTEMENT comme affichés au client.
 *   La base stocke du HTVA : la conversion est faite à l'import, et un test
 *   garantit que chaque prix revient à l'identique (110 € et pas 109,99 €),
 *   y compris gabarit × lieu pour les véhicules ;
 * - `modes` donne le prix de base PAR LIEU : `onsite` (à domicile) et/ou
 *   `workshop` (atelier de Visé). L'écart de gabarit (`delta`) s'ajoute au prix
 *   du lieu — le site applique le même écart à domicile et en atelier ;
 * - `price` sur une variante remplace le prix de base (canapé, matelas) ;
 * - `booking` vaut `instant` (créneau réservé en ligne) ou `request` (sur
 *   devis : prix « à partir de », confirmé après échange) ;
 * - les DURÉES ne figurent nulle part sur le site : ce sont des estimations,
 *   signalées comme telles à l'import, à ajuster dans le catalogue. Elles
 *   servent au planning, pas au prix.
 *
 * Les slugs portent le préfixe `keepnew-` : ils ne peuvent pas entrer en
 * collision avec un catalogue saisi à la main, et rendent l'import idempotent.
 */
final class KeepnewCatalogue
{
    public const SLUG_PREFIX = 'keepnew-';

    /**
     * Gabarits de véhicule communs aux formules de nettoyage : même écart de
     * prix à domicile et en atelier (vérifié sur les quatre grilles du site).
     */
    private const VEHICLE_SIZES = [
        ['code' => 'citadine', 'label' => 'Citadine', 'hint' => 'Clio, 208, Yaris…', 'duration' => 0],
        ['code' => 'berline', 'label' => 'Berline / Break', 'hint' => 'Golf, Série 3, Passat…', 'duration' => 15],
        ['code' => 'suv', 'label' => 'SUV / 4x4', 'hint' => '3008, Tiguan, X1…', 'duration' => 30],
        ['code' => 'utilitaire', 'label' => 'Camionnette / Utilitaire', 'hint' => 'Kangoo, Caddy, Transit…', 'duration' => 45],
    ];

    /**
     * @return array{
     *   categories: list<array<string, mixed>>,
     *   company: array<string, string>,
     *   workshop: array<string, mixed>
     * }
     */
    public static function definition(): array
    {
        return [
            'company' => [
                'company.name' => 'Keepnew SRL',
                'company.vat' => 'BE1009875116',
                'company.phone' => '+32 (0)4 55 13 84 19',
                'company.email' => 'info@keepnew.be',
            ],
            'workshop' => [
                'name' => 'Atelier Keepnew Visé',
                'slug' => 'atelier-vise',
                'address_line' => 'Rue des Cyclistes Frontières 24',
                'postal_code' => '4600',
                'city' => 'Visé',
                // Position du numéro 24 (BeST Address) : elle sert à
                // l'itinéraire du client, au planning et aux kilomètres payés.
                'lat' => 50.74679,
                'lng' => 5.70658,
            ],
            'categories' => [
                [
                    'slug' => 'keepnew-canapes',
                    'name' => 'Canapés & fauteuils',
                    'description' => 'Tissu, cuir, microfibre, velours',
                    'icon' => '🛋️',
                    'image' => 'catalogue/canape.webp',
                    'services' => [[
                        'slug' => 'keepnew-canape',
                        'name' => 'Nettoyage de canapé',
                        'short' => 'Taches, odeurs, poils d\'animaux — à domicile, prix fixe.',
                        'description' => 'Keepnew nettoie tous les types de canapés : tissu, microfibre, velours, cuir, alcantara, canapé d\'angle, convertible, panoramique, méridienne ou relax. Nous traitons les taches du quotidien (boisson, graisse, transpiration, animaux, poussières, odeurs) avec un nettoyage en profondeur pour retrouver un canapé frais et assaini.',
                        'booking' => 'instant',
                        'variant_type' => 'places',
                        'modes' => ['onsite' => 110],
                        'duration' => 90,
                        'variants' => [
                            ['code' => 'places_1_3', 'label' => 'Canapé 1 à 3 places', 'price' => 110, 'duration' => 90, 'default' => true],
                            ['code' => 'places_4_5', 'label' => 'Canapé 4 à 5 places', 'price' => 150, 'duration' => 120],
                            ['code' => 'places_6_8', 'label' => 'Canapé 6 à 8 places', 'price' => 180, 'duration' => 150],
                            ['code' => 'places_8_plus', 'label' => 'Canapé 8 places et +', 'price' => 220, 'duration' => 180],
                        ],
                    ]],
                ],
                [
                    'slug' => 'keepnew-matelas',
                    'name' => 'Matelas',
                    'description' => 'Acariens, taches, odeurs',
                    'icon' => '🛏️',
                    'image' => 'catalogue/matelas.webp',
                    'services' => [[
                        'slug' => 'keepnew-matelas-domicile',
                        'name' => 'Nettoyage de matelas',
                        'short' => 'Taches, odeurs et allergènes éliminés, matières préservées.',
                        'description' => 'Keepnew nettoie vos matelas à domicile avec des méthodes professionnelles pour éliminer taches, odeurs et allergènes, tout en préservant les matières. Produits adaptés aux environnements familiaux, respectueux des enfants et des animaux.',
                        'booking' => 'instant',
                        'variant_type' => 'dimension',
                        'modes' => ['onsite' => 90],
                        'duration' => 45,
                        'variants' => [
                            ['code' => 'matelas_1p', 'label' => 'Matelas 1 personne', 'price' => 90, 'duration' => 45, 'default' => true],
                            ['code' => 'matelas_2p', 'label' => 'Matelas 2 personnes', 'price' => 110, 'duration' => 60],
                        ],
                    ]],
                ],
                [
                    'slug' => 'keepnew-vehicules',
                    'name' => 'Véhicules',
                    'description' => 'Intérieur & extérieur, chez vous ou à l\'atelier de Visé',
                    'icon' => '🚗',
                    'image' => 'catalogue/voiture.webp',
                    'services' => [
                        self::vehicle(
                            'keepnew-voiture-shampoing-sieges',
                            'Shampoing des sièges',
                            'Nouveau',
                            'Aspiration et shampoing des sièges, parfum longue durée.',
                            'La formule parfaite pour nettoyer en profondeur vos sièges et faire disparaître les taches : aspiration des sièges, shampoing des sièges, parfum longue durée. Habitacle et extérieur non inclus.',
                            80, 65, [0, 0, 10, 20], 90,
                        ),
                        self::vehicle(
                            'keepnew-voiture-interieur-exterieur',
                            'Intérieur & Extérieur',
                            'Le plus demandé',
                            'Habitacle aspiré, vitres, plastiques + lavage manuel, jantes, hydrophobe.',
                            'Nettoyage intérieur et extérieur pour préserver votre véhicule. Habitacle : dépoussiérage minutieux et aspiration complète, traitement léger des plastiques, vitres sans traces. Extérieur : prélavage mousse active, jantes et passages de roues, lavage manuel délicat, séchage complet et seuils de portes, brillant pneus, protection hydrophobe. Parfum d\'ambiance.',
                            95, 80, [0, 10, 15, 25], 120,
                        ),
                        self::vehicle(
                            'keepnew-voiture-renovation-interieur',
                            'Remise à neuf intérieur',
                            null,
                            'Shampoing sièges, cuirs et carpettes, pare-brise, volant dégraissé.',
                            'Retrouvez un intérieur de véhicule comme neuf : tout l\'intérieur de la formule « Intérieur & Extérieur », plus le shampoing des sièges, le nettoyage des cuirs, le shampoing des carpettes, le nettoyage complet de l\'habitacle, des vitres et du pare-brise, le dégraissage du volant et un parfum longue durée. Extérieur non inclus.',
                            180, 155, [0, 10, 15, 25], 180,
                        ),
                        self::vehicle(
                            'keepnew-voiture-renovation-complete',
                            'Remise à neuf complète',
                            'Idéal fins de leasing',
                            'La remise à neuf intérieure + le nettoyage extérieur complet.',
                            'Tout de la « Remise à neuf intérieur », plus le nettoyage extérieur complet : prélavage mousse active, jantes et passages de roues, lavage manuel délicat, séchage complet et seuils de portes, brillant pneus, traitement des plastiques extérieurs, protection hydrophobe. Idéal avant une restitution de leasing ou une vente.',
                            240, 215, [0, 10, 15, 40], 240,
                        ),
                    ],
                ],
                [
                    'slug' => 'keepnew-polissage',
                    'name' => 'Polissage & céramique',
                    'description' => 'En atelier à Visé, sur devis',
                    'icon' => '✨',
                    'image' => 'catalogue/polissage.webp',
                    'services' => [
                        self::polish('keepnew-polissage-cire', 'Polissage 1 step + cire', 'Brillance retrouvée, micro-rayures atténuées, protection cire.', [550, 650, 720, 790, 890]),
                        self::polish('keepnew-polissage-ceramique', 'Polissage 1 step + céramique', 'Polissage puis traitement céramique : protection durable de la carrosserie.', [800, 900, 950, 1050, 1150]),
                    ],
                ],
                [
                    'slug' => 'keepnew-terrasses',
                    'name' => 'Terrasses',
                    'description' => 'Nettoyage haute pression, prix au m²',
                    'icon' => '🏡',
                    'image' => 'catalogue/terrasse.webp',
                    'services' => [[
                        'slug' => 'keepnew-terrasse',
                        'name' => 'Nettoyage de terrasse',
                        'short' => 'Prix au m² selon le revêtement, minimum 95 €.',
                        'description' => 'Nettoyage haute pression, prix au m² selon le revêtement : carrelage / grès cérame 6 €/m², béton brut & dalle 7 €/m², pavés & autobloquants (joints inclus) 7 €/m², bois / résine (nettoyage manuel et basse pression) 9 €/m². Option anti-mousse longue durée (protection 12–18 mois) : + 1 €/m². Tarif minimum de 95 € pour les surfaces de moins de 15 m². Le prix exact est confirmé dans votre devis.',
                        'booking' => 'request',
                        'variant_type' => 'dimension',
                        'modes' => ['onsite' => 95],
                        'duration' => 180,
                        'variants' => [
                            ['code' => 'carrelage', 'label' => 'Carrelage / grès cérame — 6 €/m²', 'price' => 95, 'duration' => 180, 'default' => true],
                            ['code' => 'beton', 'label' => 'Béton brut & dalle — 7 €/m²', 'price' => 95, 'duration' => 180],
                            ['code' => 'paves', 'label' => 'Pavés & autobloquants — 7 €/m²', 'price' => 95, 'duration' => 180],
                            ['code' => 'bois', 'label' => 'Bois / résine — 9 €/m²', 'price' => 95, 'duration' => 240],
                        ],
                    ]],
                ],
                [
                    'slug' => 'keepnew-camping-cars',
                    'name' => 'Camping-cars & caravanes',
                    'description' => 'Intérieur & extérieur, sur devis',
                    'icon' => '🚐',
                    'image' => null,
                    'services' => [[
                        'slug' => 'keepnew-camping-car',
                        'name' => 'Nettoyage camping-car ou caravane',
                        'short' => 'Devis gratuit et sans engagement.',
                        'description' => 'Chaque véhicule de loisirs est différent (longueur, aménagement, état). Nous établissons un devis gratuit et sans engagement : nettoyage extérieur complet, intérieur (banquettes, couchages, cuisine, salle d\'eau) ou les deux.',
                        'booking' => 'request',
                        'variant_type' => 'none',
                        'modes' => ['onsite' => 0, 'workshop' => 0],
                        'duration' => 240,
                        'variants' => [],
                    ]],
                ],
                [
                    'slug' => 'keepnew-pro',
                    'name' => 'Flottes & abonnements PRO',
                    'description' => 'Pour les entreprises et indépendants',
                    'icon' => '🏢',
                    'image' => null,
                    'services' => [[
                        'slug' => 'keepnew-flotte-pro',
                        'name' => 'Flotte et véhicules de société',
                        'short' => 'Dès 79 € HTVA par véhicule, sur votre lieu de travail.',
                        'description' => 'Intérieur & extérieur, prix HTVA par véhicule et par passage, sur votre lieu de travail : citadine 79 €, berline 87 €, SUV / break 91 €, utilitaire / camionnette 100 €. Abonnement : −10 % (6 mois), −12 % (12 mois), −15 % (2 ans). Remise flotte de 5 % dès 5 véhicules. Jusqu\'à 100 % déductible selon votre situation fiscale.',
                        'booking' => 'request',
                        'variant_type' => 'none',
                        'modes' => ['onsite' => 0],
                        'duration' => 120,
                        'variants' => [],
                    ]],
                ],
            ],
        ];
    }

    /**
     * Variantes exprimées en ÉCARTS par rapport à la base de la prestation.
     *
     * La grille se lit mieux en prix absolus (« canapé 4 à 5 places : 150 € »),
     * mais le catalogue de l'admin ne sait éditer que des écarts (Δ prix,
     * Δ durée) : une variante importée en prix forcé y serait invisible et
     * intouchable. On convertit donc ici, une fois, et l'importeur comme les
     * tests passent par cette seule conversion.
     *
     * @param array<string, mixed> $svc
     * @return list<array{code:string, label:string, delta:int, duration_delta:int, default:bool}>
     */
    public static function normalizedVariants(array $svc): array
    {
        $out = [];
        foreach ($svc['variants'] as $v) {
            if (isset($v['price'])) {
                // Un prix absolu n'a de sens que pour une prestation à un seul
                // lieu : l'écart se calcule contre le prix de ce lieu.
                if (count($svc['modes']) !== 1) {
                    throw new \LogicException("Prix absolu de variante sur plusieurs lieux : {$svc['slug']}");
                }
                $delta = (int) $v['price'] - (int) reset($svc['modes']);
                $durationDelta = (int) ($v['duration'] ?? $svc['duration']) - (int) $svc['duration'];
            } else {
                $delta = (int) $v['delta'];
                $durationDelta = (int) ($v['duration_delta'] ?? 0);
            }
            $out[] = [
                'code' => (string) $v['code'],
                'label' => (string) $v['label'],
                'delta' => $delta,
                'duration_delta' => $durationDelta,
                'default' => !empty($v['default']),
            ];
        }

        return $out;
    }

    /**
     * Formule de nettoyage véhicule : prix à domicile et en atelier pour une
     * citadine, puis l'écart par gabarit (identique aux deux lieux).
     *
     * @param array{int, int, int, int} $deltas écarts TVAC citadine/berline/SUV/utilitaire
     * @return array<string, mixed>
     */
    private static function vehicle(
        string $slug,
        string $name,
        ?string $badge,
        string $short,
        string $description,
        int $onsite,
        int $workshop,
        array $deltas,
        int $duration,
    ): array {
        $variants = [];
        foreach (self::VEHICLE_SIZES as $i => $size) {
            $variants[] = [
                'code' => $size['code'],
                'label' => $size['label'],
                'hint' => $size['hint'],
                'delta' => $deltas[$i],
                'duration_delta' => $size['duration'],
                'default' => $i === 0,
            ];
        }

        return [
            'slug' => $slug,
            'name' => $name,
            'badge' => $badge,
            'short' => $short,
            'description' => $description,
            'booking' => 'instant',
            'variant_type' => 'gabarit',
            'modes' => ['onsite' => $onsite, 'workshop' => $workshop],
            'duration' => $duration,
            'variants' => $variants,
        ];
    }

    /**
     * Polissage : uniquement en atelier, sur devis, « à partir de » par gabarit.
     *
     * @param array{int, int, int, int, int} $prices
     * @return array<string, mixed>
     */
    private static function polish(string $slug, string $name, string $short, array $prices): array
    {
        $sizes = [
            ['citadine', 'Citadine', 'Peugeot 208, Renault Clio, Toyota Yaris'],
            ['berline', 'Berline', 'BMW Série 3, Tesla Model 3'],
            ['break_suv', 'Break / SUV', 'Peugeot 3008, VW Tiguan, BMW X1'],
            ['pickup_l1', 'Pickup / Utilitaire L1', 'Ford Ranger, Renault Kangoo, VW Caddy'],
            ['utilitaire_l2_l3', 'Utilitaire L2 / L3', 'Renault Master, Mercedes Sprinter, Ford Transit'],
        ];
        $variants = [];
        foreach ($sizes as $i => [$code, $label, $hint]) {
            $variants[] = ['code' => $code, 'label' => $label, 'hint' => $hint, 'price' => $prices[$i], 'duration' => 480, 'default' => $i === 0];
        }

        return [
            'slug' => $slug,
            'name' => $name,
            'short' => $short,
            'description' => $short . ' Tarifs à partir de, confirmés après une courte analyse de la carrosserie en atelier.',
            'booking' => 'request',
            'variant_type' => 'gabarit',
            'modes' => ['workshop' => $prices[0]],
            'duration' => 480,
            'variants' => $variants,
        ];
    }
}
