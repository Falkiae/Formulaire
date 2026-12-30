<?php

declare(strict_types=1);

namespace Keepnew\Geo;

/**
 * Où se trouve chaque rue des provinces de Liège, Namur et Luxembourg, d'après
 * le registre officiel des adresses (config/street-points.tsv, produit par
 * bin/street-points.php).
 *
 * Un nom de rue existe souvent dans plusieurs communes : la rue de Bruxelles
 * est à Liège, Esneux, Awans et Verviers. Ce registre dit si une position
 * trouvée sur la carte est bien dans la rue demandée.
 */
final class StreetPoints
{
    /** Marge autour de la rue : les cartes ne placent pas les maisons au même endroit. */
    private const MARGIN_M = 500;

    private const SHORT = [
        'r' => 'rue', 'av' => 'avenue', 'ave' => 'avenue', 'bd' => 'boulevard', 'bld' => 'boulevard', 'bvd' => 'boulevard', 'blvd' => 'boulevard',
        'ch' => 'chaussee', 'chee' => 'chaussee', 'rte' => 'route', 'pl' => 'place', 'imp' => 'impasse', 'all' => 'allee',
        'st' => 'saint', 'ste' => 'sainte', 'dr' => 'docteur', 'gal' => 'general',
    ];

    /** Dernière ligne du fichier : il est complet. */
    public const END = "\n# fin\n";

    /** @var array<string, string>|null les rues de chaque code postal, une par ligne */
    private ?array $blocks = null;

    public function __construct(private readonly string $file)
    {
    }

    /**
     * Milieu de la rue et distance de sa maison la plus éloignée, en mètres.
     *
     * @return array{lat:float, lng:float, radius:int}|null null = rue inconnue dans ce code postal
     */
    public function street(string $postal, string $street): ?array
    {
        $name = self::normalize($street);
        if ($name === '' || !$this->covers($postal)) {
            return null;
        }
        // « Rue Haute 12 » : le numéro est parfois écrit avec la rue.
        $names = array_unique([$name, (string) preg_replace('/ \d+ ?[a-z]?$/', '', $name)]);
        foreach ($names as $n) {
            $found = $this->line($postal, $n);
            if ($found !== null) {
                return $found;
            }
        }
        foreach ($names as $n) {
            $found = $this->nearly($postal, $n);
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Milieu habité du code postal et distance de l'adresse la plus éloignée.
     *
     * @return array{lat:float, lng:float, radius:int}|null null = hors des trois provinces
     */
    public function postal(string $postal): ?array
    {
        return $this->line($postal, '*');
    }

    /** Le registre est-il là, et complet ? */
    public function ready(): bool
    {
        return $this->blocks() !== [];
    }

    public function covers(string $postal): bool
    {
        return preg_match('/^\d{4}$/', $postal) === 1 && $this->line($postal, '*') !== null;
    }

    /**
     * Cette position peut-elle être celle de l'adresse ? null = le registre ne
     * permet pas de le dire (autre province).
     */
    public function fits(string $postal, string $street, float $lat, float $lng, int $margin = self::MARGIN_M): ?bool
    {
        $where = $this->street($postal, $street) ?? $this->postal($postal);

        return $where === null ? null : Distance::haversineKm($lat, $lng, $where['lat'], $where['lng']) * 1000 <= $where['radius'] + $margin;
    }

    public static function normalize(string $street): string
    {
        $s = strtr(mb_strtolower(trim($street)), [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'å' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'û' => 'u', 'ù' => 'u', 'ü' => 'u', 'ú' => 'u',
            'ÿ' => 'y', 'ñ' => 'n', 'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss',
        ]);
        $words = preg_split('/[^a-z0-9]+/', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return implode(' ', array_map(static fn (string $w): string => self::SHORT[$w] ?? $w, $words));
    }

    /** @return array{lat:float, lng:float, radius:int}|null */
    private function line(string $postal, string $name): ?array
    {
        $block = $this->blocks()[$postal] ?? '';
        $start = "\n{$postal}\t{$name}\t";
        $at = strpos($block, $start);
        if ($at === false) {
            return null;
        }
        $at += strlen($start);

        return self::read(substr($block, $at, strcspn($block, "\n", $at)));
    }

    /**
     * Une faute de frappe, un pluriel : la seule rue du code postal qui
     * s'écrit presque pareil.
     *
     * @return array{lat:float, lng:float, radius:int}|null
     */
    private function nearly(string $postal, string $name): ?array
    {
        $max = strlen($name) >= 12 ? 2 : (strlen($name) >= 7 ? 1 : 0);
        if ($max === 0) {
            return null;
        }
        $digits = preg_replace('/\D+/', ' ', $name);
        $best = [];
        foreach (explode("\n", trim($this->blocks()[$postal] ?? '', "\n")) as $l) {
            [, $other, $rest] = explode("\t", $l, 3) + ['', '', ''];
            if (abs(strlen($other) - strlen($name)) > $max || strlen($other) > 255 || preg_replace('/\D+/', ' ', $other) !== $digits) {
                continue;
            }
            $d = levenshtein($name, $other);
            if ($d <= $max) {
                $best[$d][] = $rest;
            }
        }
        ksort($best);
        $best = reset($best) ?: [];

        return count($best) === 1 ? self::read($best[0]) : null;
    }

    /** @return array{lat:float, lng:float, radius:int} */
    private static function read(string $rest): array
    {
        [$lat, $lng, $radius] = explode("\t", $rest) + ['0', '0', '0'];

        return ['lat' => (float) $lat, 'lng' => (float) $lng, 'radius' => (int) $radius];
    }

    /** @return array<string, string> */
    private function blocks(): array
    {
        if ($this->blocks !== null) {
            return $this->blocks;
        }
        $this->blocks = [];
        $text = str_replace("\r", '', is_file($this->file) ? (string) file_get_contents($this->file) : '');
        // Fichier coupé (envoi FTP en cours) : comme s'il n'y en avait pas.
        if (!str_ends_with($text, self::END) || !preg_match_all('/\n(\d{4})\t\*\t/', $text, $m, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        foreach ($m[0] as $i => [, $at]) {
            $this->blocks[$m[1][$i][0]] = substr($text, $at, ($m[0][$i + 1][1] ?? strlen($text) - strlen(self::END)) - $at) . "\n";
        }

        return $this->blocks;
    }
}
