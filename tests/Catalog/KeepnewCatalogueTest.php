<?php

declare(strict_types=1);

namespace Keepnew\Tests\Catalog;

use Keepnew\Admin\CatalogueImporter;
use Keepnew\Catalog\KeepnewCatalogue;
use Keepnew\Support\Money;
use PHPUnit\Framework\TestCase;

/**
 * Grille tarifaire Keepnew : fidèle au site, et jamais plus chère que lui.
 *
 * Test pur (aucune base) : il tourne partout, y compris là où les tests
 * d'intégration sont ignorés.
 */
final class KeepnewCatalogueTest extends TestCase
{
    private const VAT = 2100;

    /**
     * Le piège qui justifie tout le reste : à 21 %, certains montants TVAC
     * n'ont aucun équivalent HTVA au centime.
     */
    public function testSomeTvacAmountsHaveNoExactHtvaEquivalent(): void
    {
        self::assertSame(7999, Money::addVat(6611, self::VAT));
        self::assertSame(8001, Money::addVat(6612, self::VAT));
        // 80,00 € est inatteignable : on retient le HTVA qui donne 79,99 €.
        self::assertSame(6611, CatalogueImporter::htNotAbove(8000, self::VAT));
    }

    public function testExactAmountsStayExact(): void
    {
        foreach ([9000, 11000, 15000, 18000, 22000, 9500] as $tvac) {
            self::assertSame($tvac, Money::addVat(CatalogueImporter::htNotAbove($tvac, self::VAT), self::VAT), (string) $tvac);
        }
    }

    /**
     * Garantie commerciale : quel que soit le gabarit ou le lieu, le client ne
     * paie jamais plus que le prix affiché sur le site, et au pire un centime
     * de moins.
     */
    public function testNoPriceEverExceedsTheWebsiteAndNoneIsMoreThanOneCentBelow(): void
    {
        $checked = 0;
        foreach ($this->services() as $svc) {
            foreach ($svc['modes'] as $mode => $tvac) {
                $baseHt = CatalogueImporter::htNotAbove($tvac * 100, self::VAT);
                foreach (KeepnewCatalogue::normalizedVariants($svc) ?: [null] as $v) {
                    if ($v === null) {
                        $advertised = $tvac * 100;
                        $charged = Money::addVat($baseHt, self::VAT);
                    } else {
                        $advertised = ($tvac + $v['delta']) * 100;
                        $charged = Money::addVat($baseHt + CatalogueImporter::sharedDelta($svc['modes'], $v['delta'], self::VAT), self::VAT);
                    }
                    $where = "{$svc['slug']} / {$mode} / " . ($v['code'] ?? '—');
                    self::assertLessThanOrEqual($advertised, $charged, "plus cher que le site : {$where}");
                    self::assertGreaterThanOrEqual($advertised - 1, $charged, "plus d'un centime d'écart : {$where}");
                    $checked++;
                }
            }
        }
        self::assertSame(55, $checked, 'nombre de prix de la grille');
    }

    /** Relevés de la page /tarifs du site, gabarit × lieu. */
    public function testVehicleGridMatchesTheWebsite(): void
    {
        $grid = [
            'keepnew-voiture-shampoing-sieges' => [[80, 80, 90, 100], [65, 65, 75, 85]],
            'keepnew-voiture-interieur-exterieur' => [[95, 105, 110, 120], [80, 90, 95, 105]],
            'keepnew-voiture-renovation-interieur' => [[180, 190, 195, 205], [155, 165, 170, 180]],
            'keepnew-voiture-renovation-complete' => [[240, 250, 255, 280], [215, 225, 230, 255]],
        ];
        foreach ($this->services() as $svc) {
            if (!isset($grid[$svc['slug']])) {
                continue;
            }
            [$onsite, $workshop] = $grid[$svc['slug']];
            foreach ($svc['variants'] as $i => $v) {
                self::assertSame($onsite[$i], $svc['modes']['onsite'] + $v['delta'], "{$svc['slug']} domicile {$v['code']}");
                self::assertSame($workshop[$i], $svc['modes']['workshop'] + $v['delta'], "{$svc['slug']} atelier {$v['code']}");
            }
            unset($grid[$svc['slug']]);
        }
        self::assertSame([], $grid, 'formules véhicule absentes de la grille');
    }

    /**
     * La conversion en écarts (ce que l'admin sait éditer) doit restituer
     * exactement les prix et durées de la grille.
     */
    public function testVariantDeltasRebuildTheWebsitePricesAndDurations(): void
    {
        foreach ($this->services() as $svc) {
            $norm = KeepnewCatalogue::normalizedVariants($svc);
            foreach ($svc['variants'] as $i => $v) {
                if (!isset($v['price'])) {
                    continue;
                }
                $base = (int) reset($svc['modes']);
                self::assertSame($v['price'], $base + $norm[$i]['delta'], "{$svc['slug']} {$v['code']} prix");
                self::assertSame($v['duration'], $svc['duration'] + $norm[$i]['duration_delta'], "{$svc['slug']} {$v['code']} durée");
            }
        }
    }

    public function testSlugsAreUniqueAndNamespaced(): void
    {
        $slugs = [];
        foreach (KeepnewCatalogue::definition()['categories'] as $cat) {
            $slugs[] = $cat['slug'];
            foreach ($cat['services'] as $svc) {
                $slugs[] = $svc['slug'];
            }
        }
        self::assertSame($slugs, array_values(array_unique($slugs)));
        foreach ($slugs as $s) {
            self::assertStringStartsWith(KeepnewCatalogue::SLUG_PREFIX, $s);
        }
    }

    /**
     * Un service à variantes doit en avoir exactement une par défaut, sinon le
     * tunnel ne sait pas quoi présélectionner.
     */
    public function testEachServiceWithVariantsHasExactlyOneDefault(): void
    {
        foreach ($this->services() as $svc) {
            if ($svc['variants'] === []) {
                continue;
            }
            $defaults = array_filter($svc['variants'], static fn (array $v): bool => !empty($v['default']));
            self::assertCount(1, $defaults, $svc['slug']);
        }
    }

    /** Ce qui est sur devis sur le site l'est aussi dans le tunnel. */
    public function testQuoteOnlyServicesAreRequests(): void
    {
        $modes = [];
        foreach ($this->services() as $svc) {
            $modes[$svc['slug']] = $svc['booking'];
        }
        foreach (['keepnew-polissage-cire', 'keepnew-polissage-ceramique', 'keepnew-terrasse', 'keepnew-camping-car', 'keepnew-flotte-pro'] as $slug) {
            self::assertSame('request', $modes[$slug], $slug);
        }
        foreach (['keepnew-canape', 'keepnew-matelas-domicile', 'keepnew-voiture-interieur-exterieur'] as $slug) {
            self::assertSame('instant', $modes[$slug], $slug);
        }
    }

    /** @return list<array<string, mixed>> */
    private function services(): array
    {
        $out = [];
        foreach (KeepnewCatalogue::definition()['categories'] as $cat) {
            foreach ($cat['services'] as $svc) {
                $out[] = $svc;
            }
        }

        return $out;
    }
}
