<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Core\Database;
use Keepnew\Support\Money;

/**
 * Aide au chiffrage d'une demande (fiche demande, bloc « Chiffrer ») : ce
 * que le client a choisi sur le site, et les prix du catalogue pour le
 * transformer en lignes de devis en quelques clics.
 *
 *   - terrace : revêtement (€/m² TVAC lu dans le libellé de la taille),
 *               surface, anti-mousse, minimum sous 15 m² ;
 *   - polish  : gabarit × formule (cire / céramique) du catalogue,
 *               une formule ou les deux au choix ;
 *   - caravan : prix à la main, avec ce qu'il faut savoir sur place ;
 *   - fleet   : chiffrage du calculateur du site (prix HTVA).
 *
 * Classe sans écriture : elle prépare un tableau pour la vue et son script.
 */
final class QuoteHelper
{
    /** Option anti-mousse du simulateur du site, TVAC par m². */
    public const ANTIMOSS_CENTS = 100;
    /** Prix minimum d'une terrasse, TVAC. */
    public const TERRACE_MIN_CENTS = 9500;
    public const TERRACE_MIN_M2 = 15;

    /**
     * @param array<string, mixed> $r demande (RequestService::find)
     * @return array<string, mixed>|null
     */
    public static function build(Database $db, array $r): ?array
    {
        $details = [];
        foreach (RequestService::details($r) as [$k, $v]) {
            $details[mb_strtolower($k)] = $v;
        }
        $slug = $r['service_id'] !== null ? (string) ($db->scalar('SELECT slug FROM services WHERE id = :id', ['id' => (int) $r['service_id']]) ?? '') : '';
        $vatBp = (int) ($db->scalar("SELECT `value` FROM settings WHERE `key` = 'finance.vat_rate_bp'") ?: 2100);

        $pricing = RequestService::pricing($r);
        if ($pricing !== null) {
            return self::fleet($pricing, $vatBp);
        }
        if ($r['kind'] === 'terrace' || $slug === 'keepnew-terrasse') {
            return self::terrace($db, $r, $details);
        }
        if (str_starts_with($slug, 'keepnew-polissage') || isset($details['formule']) && str_contains(mb_strtolower((string) $r['title']), 'polissage')) {
            return self::polish($db, $details, $vatBp);
        }
        if ($slug === 'keepnew-camping-car' || isset($details['longueur'])) {
            return self::caravan($r, $details);
        }

        return null;
    }

    /** @param array<string, string> $details */
    private static function terrace(Database $db, array $r, array $details): array
    {
        $surfaces = [];
        $rows = $db->select(
            "SELECT v.label FROM service_variants v JOIN services s ON s.id = v.service_id
              WHERE s.slug = 'keepnew-terrasse' AND v.is_active = 1 ORDER BY v.sort_order, v.id",
        );
        foreach ($rows as $v) {
            $label = (string) $v['label'];
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*€\s*\/\s*m/u', $label, $m)) {
                $name = trim((string) preg_replace('/\s*[·\-–]\s*\d+(?:[.,]\d+)?\s*€\s*\/\s*m.*$/u', '', $label));
                $surfaces[] = ['label' => $name !== '' ? $name : $label, 'rate' => (int) round((float) str_replace(',', '.', $m[1]) * 100)];
            }
        }
        if ($surfaces === []) {
            $surfaces = [
                ['label' => 'Carrelage / grès cérame', 'rate' => 600],
                ['label' => 'Béton brut & dalle', 'rate' => 700],
                ['label' => 'Pavés & autobloquants', 'rate' => 700],
                ['label' => 'Bois / résine', 'rate' => 900],
            ];
        }
        $asked = self::norm((string) ($details['revêtement'] ?? ''));
        $chosen = null;
        foreach ($surfaces as $i => $s) {
            $n = self::norm($s['label']);
            if ($asked !== '' && ($n === $asked || str_starts_with($n, $asked) || str_starts_with($asked, $n))) {
                $chosen = $i;
                break;
            }
        }
        $m2 = 0.0;
        if (preg_match('/(\d+(?:[.,]\d+)?)/', (string) ($details['superficie'] ?? ''), $m)) {
            $m2 = (float) str_replace(',', '.', $m[1]);
        }
        $opts = mb_strtolower((string) ($details['options'] ?? ''));
        $duration = (int) ($db->scalar("SELECT base_duration_min FROM services WHERE slug = 'keepnew-terrasse'") ?: 180);

        return [
            'type' => 'terrace',
            'surfaces' => $surfaces,
            'chosen' => $chosen,
            'm2' => $m2,
            'antimoss' => str_contains($opts, 'mousse'),
            'antimoss_rate' => self::ANTIMOSS_CENTS,
            'min' => self::TERRACE_MIN_CENTS,
            'min_m2' => self::TERRACE_MIN_M2,
            'estimate' => (int) ($r['estimate_cents'] ?? 0),
            'duration' => $duration,
        ];
    }

    /** @param array<string, string> $details */
    private static function polish(Database $db, array $details, int $vatBp): array
    {
        $grid = [];
        $labels = ['keepnew-polissage-cire' => 'cire', 'keepnew-polissage-ceramique' => 'ceramique'];
        $names = [];
        $duration = 480;
        foreach ($labels as $slug => $key) {
            $svc = $db->selectOne('SELECT id, name, base_price_cents, base_duration_min FROM services WHERE slug = :s', ['s' => $slug]);
            if ($svc === null) {
                continue;
            }
            $names[$key] = (string) $svc['name'];
            $duration = max($duration, (int) $svc['base_duration_min']);
            foreach ($db->select(
                'SELECT label, COALESCE(price_override_cents, :b + price_delta_cents) AS price FROM service_variants
                  WHERE service_id = :s AND is_active = 1 ORDER BY sort_order, id',
                ['s' => (int) $svc['id'], 'b' => (int) $svc['base_price_cents']],
            ) as $v) {
                $g = (string) $v['label'];
                $grid[$g] ??= ['label' => $g, 'cire' => 0, 'ceramique' => 0];
                // Prix catalogue HTVA arrondi au centime : 454,54 € HTVA → 550,00 € et non 549,99 €.
                $ttc = Money::addVat((int) $v['price'], $vatBp);
                $round = (int) (round($ttc / 100) * 100);
                $grid[$g][$key] = abs($ttc - $round) <= 5 ? $round : $ttc;
            }
        }
        $f = mb_strtolower((string) ($details['formule'] ?? ''));
        $formula = str_contains($f, 'céramique') || str_contains($f, 'ceramique') ? 'ceramique' : (str_contains($f, 'cire') ? 'cire' : 'conseil');

        // Gabarit présélectionné : celui que le client a nommé (« Berline », « SUV »…).
        $grid = array_values($grid);
        $vehicle = mb_strtolower((string) ($details['véhicule'] ?? ''));
        $chosen = 0;
        foreach ($grid as $i => $g) {
            foreach (preg_split('~\s*[/,]\s*|\s+~u', mb_strtolower($g['label'])) ?: [] as $word) {
                if (mb_strlen($word) >= 3 && preg_match('~\b' . preg_quote($word, '~') . '\b~u', $vehicle) === 1) {
                    $chosen = $i;
                    break 2;
                }
            }
        }

        return [
            'type' => 'polish',
            'gabarits' => $grid,
            'chosen' => $chosen,
            'names' => $names + ['cire' => 'Polissage 1 step + cire', 'ceramique' => 'Polissage 1 step + céramique'],
            'formula' => $formula,
            'vehicle' => (string) ($details['véhicule'] ?? ''),
            'state' => (string) ($details['état de la peinture'] ?? ''),
            'duration' => $duration,
        ];
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, string> $details
     */
    private static function caravan(array $r, array $details): array
    {
        $facts = [];
        foreach (['eau sur place' => 'Eau sur place', 'prise électrique' => 'Prise électrique'] as $k => $label) {
            if (isset($details[$k])) {
                $facts[] = [$label, $details[$k]];
            }
        }
        $label = implode(' · ', array_filter([
            'Nettoyage ' . mb_strtolower((string) ($details['prestation'] ?? '')),
            (string) ($details['véhicule'] ?? ''),
            (string) ($details['longueur'] ?? ''),
        ], static fn (string $s): bool => trim($s) !== '' && trim($s) !== 'Nettoyage'));

        return [
            'type' => 'caravan',
            'facts' => $facts,
            'label' => $label !== '' ? $label : (string) $r['title'],
            'options' => array_values(array_filter(array_map('trim', explode(',', (string) ($details['options'] ?? ''))))),
            'duration' => 240,
        ];
    }

    /** @param array<string, mixed> $p chiffrage du calculateur (RequestService::pricing) */
    private static function fleet(array $p, int $vatBp): array
    {
        $count = array_sum(array_map(static fn (array $v): int => (int) $v['qty'], $p['vehicles']));
        $passages = (int) $p['per_month'] * (int) $p['months'];
        $base = array_sum(array_map(static fn (array $v): int => (int) $v['qty'] * (int) $v['unit_cents'], $p['vehicles']));
        $fleetPct = $count >= (int) ($p['fleet_threshold'] ?? 0) ? (float) $p['fleet_pct'] : 0.0;
        $afterFleet = (int) round($base * (1 - $fleetPct / 100));
        $perPass = (int) round($afterFleet * (1 - (float) $p['eng_pct'] / 100));

        return [
            'type' => 'fleet',
            'vehicles' => $p['vehicles'],
            'count' => $count,
            'per_month' => (int) $p['per_month'],
            'freq_label' => (string) $p['freq_label'],
            'months' => (int) $p['months'],
            'eng_label' => (string) $p['eng_label'],
            'eng_pct' => (float) $p['eng_pct'],
            'fleet_pct' => $fleetPct,
            'passages' => $passages,
            'per_pass_ht' => $perPass,
            'per_month_ht' => $perPass * (int) $p['per_month'],
            'total_ht' => $perPass * $passages,
            'vat_bp' => $vatBp,
        ];
    }

    private static function norm(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ô' => 'o', 'û' => 'u', 'ç' => 'c', 'î' => 'i']);

        return trim((string) preg_replace('/[^a-z0-9]+/', ' ', $s));
    }
}
