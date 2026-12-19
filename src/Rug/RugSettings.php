<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Core\Database;

/**
 * Réglages tapis (table settings, clés « rug.* ») : lus une fois, typés.
 */
final class RugSettings
{
    /** @var array<string, string>|null */
    private ?array $raw = null;

    public function __construct(private readonly Database $db)
    {
    }

    public function reset(): void
    {
        $this->raw = null;
    }

    /** @return array<string, string> */
    private function all(): array
    {
        if ($this->raw === null) {
            $this->raw = [];
            foreach ($this->db->select("SELECT `key`, `value` FROM settings WHERE `key` LIKE 'rug.%' OR `key` = 'site.api_secret'") as $row) {
                $this->raw[(string) $row['key']] = (string) $row['value'];
            }
        }

        return $this->raw;
    }

    public function string(string $key, string $default = ''): string
    {
        return $this->all()[$key] ?? $default;
    }

    public function int(string $key, int $default = 0): int
    {
        $v = trim($this->string($key));

        return $v === '' || !is_numeric($v) ? $default : (int) $v;
    }

    /** null : pas de limite (champ vide). */
    public function optionalFloat(string $key): ?float
    {
        $v = str_replace(',', '.', trim($this->string($key)));

        return $v === '' || !is_numeric($v) || (float) $v <= 0 ? null : (float) $v;
    }

    /** @return list<array<string, mixed>> */
    public function json(string $key): array
    {
        $d = json_decode($this->string($key, '[]'), true);

        return is_array($d) ? array_values(array_filter($d, 'is_array')) : [];
    }

    /**
     * Tournées de la semaine : jour (0 = dimanche … 6 = samedi), plage, technicien.
     *
     * @return list<array{day:int, from:string, to:string, technician_id:?int}>
     */
    public function tourRules(): array
    {
        $out = [];
        foreach ($this->json('rug.tour_rules') as $r) {
            $from = self::hhmm($r['from'] ?? '');
            $to = self::hhmm($r['to'] ?? '');
            $day = (int) ($r['day'] ?? -1);
            if ($from === null || $to === null || $to <= $from || $day < 0 || $day > 6) {
                continue;
            }
            $out[] = ['day' => $day, 'from' => $from, 'to' => $to, 'technician_id' => !empty($r['technician_id']) ? (int) $r['technician_id'] : null];
        }

        return $out;
    }

    /**
     * Créneaux de l'atelier : dépôt (dropoff) et retrait (pickup) par le client.
     *
     * @return list<array{day:int, kind:string, from:string, to:string}>
     */
    public function atelierRules(): array
    {
        $out = [];
        foreach ($this->json('rug.atelier_rules') as $r) {
            $from = self::hhmm($r['from'] ?? '');
            $to = self::hhmm($r['to'] ?? '');
            $day = (int) ($r['day'] ?? -1);
            $kind = ($r['kind'] ?? '') === 'pickup' ? 'pickup' : 'dropoff';
            if ($from === null || $to === null || $to <= $from || $day < 0 || $day > 6) {
                continue;
            }
            $out[] = ['day' => $day, 'kind' => $kind, 'from' => $from, 'to' => $to];
        }

        return $out;
    }

    /** @return array<string, string> date => libellé */
    public function closedDates(): array
    {
        $out = [];
        foreach ($this->json('rug.closed_dates') as $r) {
            $d = (string) ($r['date'] ?? '');
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1) {
                $out[$d] = trim((string) ($r['label'] ?? ''));
            }
        }
        // Ancien format : liste de dates simples.
        $plain = json_decode($this->string('rug.closed_dates', '[]'), true);
        foreach (is_array($plain) ? $plain : [] as $d) {
            if (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1) {
                $out[$d] = $out[$d] ?? '';
            }
        }
        ksort($out);

        return $out;
    }

    /** @return list<array{to:?float, rate:int}> tarif TVAC au m² par tranche (centimes) */
    public function priceTiers(): array
    {
        $tiers = [];
        foreach ($this->json('rug.price_tiers') as $t) {
            $rate = (int) ($t['rate'] ?? 0);
            if ($rate <= 0) {
                continue;
            }
            $to = isset($t['to']) && $t['to'] !== null && $t['to'] !== '' ? (float) $t['to'] : null;
            $tiers[] = ['to' => $to, 'rate' => $rate];
        }
        usort($tiers, static fn (array $a, array $b): int => ($a['to'] ?? INF) <=> ($b['to'] ?? INF));
        $clean = [];
        foreach ($tiers as $t) {
            $clean[] = $t;
            if ($t['to'] === null) {
                break;
            }
        }
        if ($clean === []) {
            $clean = [['to' => 4.0, 'rate' => 2700], ['to' => 8.0, 'rate' => 2000], ['to' => 15.0, 'rate' => 1700], ['to' => null, 'rate' => 1600]];
        }
        if (end($clean)['to'] !== null) {
            $clean[] = ['to' => null, 'rate' => end($clean)['rate']];
        }

        return $clean;
    }

    public function pricing(): RugPricing
    {
        return new RugPricing(
            $this->priceTiers(),
            $this->int('rug.min_rug_cents', 3900),
            $this->int('rug.min_order_cents', 8900),
            $this->int('rug.atelier_discount_cents', 2000),
        );
    }

    /** Tarif du partenaire au m², HTVA, après remise. */
    public function partnerNetPerM2Cents(): int
    {
        $tvac = $this->int('rug.partner_price_cents', 1999);
        $after = (int) round($tvac * (100 - max(0, min(100, $this->int('rug.partner_discount_pct', 35)))) / 100);

        return \Keepnew\Support\Money::removeVat($after, 2100);
    }

    public function partnerTvacPerM2Cents(): int
    {
        $tvac = $this->int('rug.partner_price_cents', 1999);

        return (int) round($tvac * (100 - max(0, min(100, $this->int('rug.partner_discount_pct', 35)))) / 100);
    }

    /** Code postal dans la zone des tournées (« 4000-4999, 6900 »). */
    public function inZone(string $postal): bool
    {
        $postal = trim($postal);
        $zone = trim($this->string('rug.zone', ''));
        if ($zone === '') {
            return true;
        }
        if (preg_match('/^\d{4}$/', $postal) !== 1) {
            return false;
        }
        $p = (int) $postal;
        foreach (preg_split('/[\s,;]+/', $zone) ?: [] as $part) {
            if (preg_match('/^(\d{4})(?:-(\d{4}))?$/', $part, $m) === 1) {
                $a = (int) $m[1];
                $b = isset($m[2]) ? (int) $m[2] : $a;
                if ($p >= min($a, $b) && $p <= max($a, $b)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function hhmm(mixed $v): ?string
    {
        $v = trim((string) $v);
        if (preg_match('/^(\d{1,2})[:hH](\d{2})/', $v, $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** Enregistre des réglages (clé => valeur texte). */
    public function save(array $values): void
    {
        foreach ($values as $key => $value) {
            if (!str_starts_with((string) $key, 'rug.')) {
                continue;
            }
            $this->db->run(
                "INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'string', 'rugs', :k2)
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
                ['k' => $key, 'v' => (string) $value, 'k2' => $key],
            );
        }
        $this->raw = null;
    }
}
