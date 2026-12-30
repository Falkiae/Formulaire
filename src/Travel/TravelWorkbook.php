<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Support\Xlsx;

/**
 * Le mois en Excel : une feuille par technicien, avec les lignes à reporter en
 * paie, et le détail de chaque trajet. Les montants sont des formules : un
 * kilomètre changé dans le fichier recalcule le reste.
 */
final class TravelWorkbook
{
    private const MONTHS = ['Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin', 'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
    private const NAVY = ['bold' => 1, 'color' => 'FFFFFF', 'fill' => '24355C', 'border' => 1];
    private const EUR = '#,##0.00\ "€"';
    private const SOURCE_STYLE = ['size' => 9, 'color' => '6B7280'];

    public static function monthName(string $month): string
    {
        return self::MONTHS[(int) substr($month, 5, 2) - 1] . ' ' . substr($month, 0, 4);
    }

    /** Ligne de paie du trajet domicile, dans les mots de Securex. */
    public static function homeLabel(string $role): string
    {
        return $role === 'passenger' ? 'Indemnité de mobilité' : 'Indemnité de mobilité chauffeurs';
    }

    /** @param array<string, mixed> $data voir TravelMonth::month() */
    public static function build(array $data): string
    {
        $book = new Xlsx();
        $techs = array_values(array_filter($data['techs'], static fn (array $t): bool => $t['days'] !== []));
        foreach ($techs as $t) {
            self::technician($book, $t, $data);
        }
        self::detail($book, $techs, $data['month']);

        return $book->bytes();
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed> $data
     */
    private static function technician(Xlsx $book, array $t, array $data): void
    {
        $month = $data['month'];
        $rates = $data['rates'];
        $between = max(3, $t['max_stops'] - 1);  // trajets entre chantiers, trois au moins comme sur le relevé papier
        $back = 3 + $between;                     // colonne « Chantier vers maison », après B et les trajets entre chantiers
        [$cHome, $cSite] = [$back + 1, $back + 2];
        [$label, $km, $amount] = [$cSite + 2, $cSite + 3, $cSite + 4];
        $days = (int) (new \DateTimeImmutable($month . '-01'))->format('t');
        [$top, $end] = [4, 3 + $days];
        $total = $end + 1;
        $c = Xlsx::col(...);
        $driver = $t['role'] !== 'passenger';

        // Tarifs du mois, dans le bloc de droite : les formules s'y réfèrent.
        [$rHome, $rSite, $rMin] = ['$' . $c($amount) . '$7', '$' . $c($amount) . '$8', '$' . $c($amount) . '$9'];

        $rows = [];
        $merges = [];
        $put = static function (int $col, int $row, array $cell) use (&$rows): void {
            $rows[$row]['cells'][$col] = $cell;
        };
        $merge = static function (int $a, int $b, int $row, array $cell) use (&$merges, $put, $c): void {
            for ($i = $a; $i <= $b; $i++) {
                $put($i, $row, $i === $a ? $cell : ['s' => $cell['s']]);
            }
            $merges[] = $c($a) . $row . ':' . $c($b) . $row;
        };

        $merge(1, $cSite, 1, ['v' => 'RELEVÉ MENSUEL DES DÉPLACEMENTS · CP 121', 's' => ['size' => 13] + self::NAVY]);
        $half = intdiv($cSite, 2);
        $merge(1, $half, 2, ['v' => 'TRAVAILLEUR : ' . $t['name'], 's' => ['bold' => 1, 'border' => 1]]);
        $merge($half + 1, $cSite, 2, ['v' => 'MOIS : ' . self::monthName($month), 's' => ['bold' => 1, 'border' => 1]]);
        $th = static fn (string $fill): array => ['bold' => 1, 'size' => 10, 'fill' => $fill, 'h' => 'center', 'wrap' => 1, 'border' => 1];
        $put(1, 3, ['v' => 'Jour', 's' => $th('DCE0E8')]);
        $put(2, 3, ['v' => "Maison vers\nchantier 1", 's' => $th('C9D3E4')]);
        for ($i = 1; $i <= $between; $i++) {
            $put(2 + $i, 3, ['v' => "Chantier $i\nvers " . ($i + 1), 's' => $th('CFE3CE')]);
        }
        $put($back, 3, ['v' => "Chantier\nvers maison", 's' => $th('C9D3E4')]);
        $put($cHome, 3, ['v' => $driver ? "Mobilité\nchauffeurs (€)" : "Mobilité\n(€)", 's' => $th('FBE2C0')]);
        $put($cSite, 3, ['v' => "Entre\nchantiers (€)", 's' => $th('D9CFEA')]);

        $kms = static fn (string $fill): array => ['fill' => $fill, 'color' => '1F3FBF', 'fmt' => '0.0', 'border' => 1];
        $columns = array_fill(2, $back - 1, 0);
        for ($d = 1; $d <= $days; $d++) {
            $r = $top + $d - 1;
            $day = $t['days'][sprintf('%s-%02d', $month, $d)] ?? null;
            $put(1, $r, ['v' => $d, 's' => ['bold' => 1, 'fill' => 'DCE0E8', 'h' => 'center', 'border' => 1]]);
            for ($col = 2; $col <= $back; $col++) {
                $put($col, $r, ['s' => $kms($col === 2 || $col === $back ? 'EEF2F8' : 'EFF6EE')]);
            }
            $home = ['s' => ['fill' => 'FDF1DF', 'fmt' => '#,##0.00', 'border' => 1]];
            $site = ['s' => ['fill' => 'EFEAF6', 'fmt' => '#,##0.00', 'border' => 1]];
            if ($day !== null) {
                $last = count($day['legs']) - 1;
                foreach ($day['legs'] as $i => $leg) {
                    $col = $i === $last ? $back : 2 + $i;
                    // Kilomètres inconnus : case orange, à compléter ; la formule les compte dès qu'ils sont là.
                    $rows[$r]['cells'][$col] = $leg['km'] === null
                        ? ['s' => ['fill' => 'F6B26B'] + $kms('')]
                        : ['v' => $leg['km'] / 10, 's' => ($leg['fix'] !== null ? ['italic' => 1] : []) + $rows[$r]['cells'][$col]['s']];
                    $columns[$col] += $leg['km'] ?? 0;
                }
                $home += ['v' => $day['home_units'] / 100000, 'f' => '(' . $c(2) . $r . '+' . $c($back) . $r . ')*' . $rHome];
                $site += ['v' => $day['site_units'] / 100000, 'f' => implode('+', array_map(
                    static fn (int $i): string => "IF({$c(2 + $i)}{$r}>1,MAX({$c(2 + $i)}{$r}*{$rSite},{$rMin}),0)",
                    range(1, $between),
                ))];
            }
            $put($cHome, $r, $home);
            $put($cSite, $r, $site);
        }
        $sum = static fn (string $fmt): array => ['bold' => 1, 'fill' => 'DCE0E8', 'fmt' => $fmt, 'border' => 1];
        $put(1, $total, ['v' => 'TOTAL', 's' => ['h' => 'center'] + $sum('0')]);
        foreach ($columns as $col => $v) {
            $put($col, $total, ['v' => $v / 10, 'f' => "SUM({$c($col)}{$top}:{$c($col)}{$end})", 's' => $sum('#,##0.0')]);
        }
        foreach ([[$cHome, $t['home_cents']], [$cSite, $t['site_cents']]] as [$col, $cents]) {
            // Arrondi au cent une seule fois, au total du mois.
            $put($col, $total, ['v' => $cents / 100, 'f' => "ROUND(ROUND(SUM({$c($col)}{$top}:{$c($col)}{$end}),6),2)", 's' => $sum('#,##0.00')]);
        }

        $merge(1, $cSite, $total + 2, ['v' => RoadDistances::SOURCE, 's' => self::SOURCE_STYLE]);

        // À reporter en paie.
        $put($label, 1, ['v' => 'À REPORTER EN PAIE', 's' => self::NAVY]);
        $put($km, 1, ['v' => 'Km', 's' => ['h' => 'right'] + self::NAVY]);
        $put($amount, 1, ['v' => 'Montant', 's' => ['h' => 'right'] + self::NAVY]);
        foreach ([
            [2, self::homeLabel($t['role']), $t['home_km'], "{$c(2)}{$total}+{$c($back)}{$total}", $t['home_cents'], $c($cHome) . $total, 'FDF1DF'],
            [3, 'Indemnité de temps de déplacement entre chantiers', $t['site_km'], "SUM({$c(3)}{$total}:{$c($back - 1)}{$total})", $t['site_cents'], $c($cSite) . $total, 'EFEAF6'],
        ] as [$r, $text, $k, $kf, $cents, $cf, $fill]) {
            $put($label, $r, ['v' => $text, 's' => ['bold' => 1, 'fill' => $fill, 'wrap' => 1, 'border' => 1]]);
            $put($km, $r, ['v' => $k / 10, 'f' => $kf, 's' => ['fill' => $fill, 'fmt' => '#,##0.0', 'border' => 1]]);
            $put($amount, $r, ['v' => $cents / 100, 'f' => $cf, 's' => ['bold' => 1, 'size' => 12, 'fill' => $fill, 'fmt' => self::EUR, 'border' => 1]]);
        }
        $put($label, 4, ['v' => 'Total', 's' => $sum('0')]);
        $put($km, 4, ['v' => ($t['home_km'] + $t['site_km']) / 10, 'f' => $c($km) . '2+' . $c($km) . '3', 's' => $sum('#,##0.0')]);
        $put($amount, 4, ['v' => ($t['home_cents'] + $t['site_cents']) / 100, 'f' => $c($amount) . '2+' . $c($amount) . '3', 's' => $sum(self::EUR)]);

        $merge($label, $amount, 6, ['v' => 'Tarifs du mois', 's' => ['bold' => 1, 'fill' => 'F2F2F2', 'border' => 1]]);
        foreach ([
            [7, $driver ? 'Mobilité chauffeurs, aller et retour' : 'Mobilité, aller et retour', $t['rate'] / 10000, '0.0000\ "€/km"'],
            [8, 'Entre chantiers', $rates['between'] / 10000, '0.0000\ "€/km"'],
            [9, 'Minimum par trajet de plus de 1 km', $rates['min_cents'] / 100, '0.00\ "€"'],
        ] as [$r, $text, $v, $fmt]) {
            $merge($label, $km, $r, ['v' => $text, 's' => ['border' => 1]]);
            $put($amount, $r, ['v' => $v, 's' => ['fmt' => $fmt, 'border' => 1]]);
        }
        $warn = ['bold' => 1, 'color' => '8A5A12', 'wrap' => 1];
        if (!$t['has_home']) {
            $merge($label, $amount, 11, ['v' => 'Domicile à compléter dans la fiche du technicien.', 's' => $warn]);
        }
        if ($t['missing'] > 0) {
            $merge($label, $amount, 12, ['v' => 'Cases orange : kilomètres à compléter (' . $t['missing'] . ').', 's' => $warn]);
        }

        $rows[1]['h'] = 24;
        $rows[2]['h'] = 24;
        $rows[3]['h'] = 38;
        $widths = array_fill(1, $cSite, 12.5) + [$cSite + 1 => 3, $label => 38, $km => 11, $amount => 14];
        $widths[1] = 9;
        $book->sheet($t['short'], $widths, $rows, $merges, 3);
    }

    /** @param list<array<string, mixed>> $techs */
    private static function detail(Xlsx $book, array $techs, string $month): void
    {
        $heads = ['Date' => 12, 'Technicien' => 22, 'De' => 44, 'Vers' => 44, 'Prestation à l\'arrivée' => 40, 'Km calculés' => 12, 'Km retenus' => 12, 'Ligne de paie' => 36, 'Montant' => 12, 'Remarque' => 32];
        $rows = [1 => ['h' => 24, 'cells' => []]];
        $widths = [];
        foreach (array_keys($heads) as $i => $h) {
            $rows[1]['cells'][$i + 1] = ['v' => $h, 's' => self::NAVY];
            $widths[$i + 1] = $heads[$h];
        }
        $text = ['border' => 1];
        $num = ['border' => 1, 'fmt' => '0.0'];
        $r = 1;
        foreach ($techs as $t) {
            foreach ($t['days'] as $day) {
                $last = count($day['legs']) - 1;
                foreach ($day['legs'] as $i => $leg) {
                    $stop = $day['stops'][$i] ?? null;
                    $note = match (true) {
                        $leg['fix'] === 0 => 'Non compté (corrigé à la main)',
                        $leg['fix'] !== null => 'Corrigé à la main',
                        $leg['km'] === null => 'Kilomètres à compléter',
                        $leg['check'] => 'Adresse sans numéro',
                        !$leg['home'] && $leg['km'] <= 10 => 'Jusqu\'à 1 km : rien',
                        default => '',
                    };
                    $rows[++$r] = ['cells' => [
                        1 => ['v' => (new \DateTimeImmutable($day['date']))->format('d/m/Y'), 's' => $text],
                        2 => ['v' => $t['name'], 's' => $text],
                        3 => ['v' => $i === 0 ? 'Domicile' : $day['stops'][$i - 1]['label'], 's' => $text],
                        4 => ['v' => $i === $last ? 'Domicile' : $stop['label'], 's' => $text],
                        5 => ['v' => $stop['services'] ?? '', 's' => $text],
                        6 => ['v' => $leg['auto'] !== null ? $leg['auto'] / 10 : null, 's' => $num],
                        7 => ['v' => $leg['km'] !== null ? $leg['km'] / 10 : null, 's' => ['bold' => 1] + $num],
                        8 => ['v' => $leg['home'] ? self::homeLabel($t['role']) : 'Entre chantiers', 's' => $text],
                        9 => ['v' => $leg['units'] / 100000, 's' => ['border' => 1, 'fmt' => '0.00']],
                        10 => ['v' => $note, 's' => $text],
                    ]];
                }
            }
        }
        if ($r === 1) {
            $rows[2] = ['cells' => [1 => ['v' => 'Aucun trajet en ' . mb_strtolower(self::monthName($month)) . '.', 's' => []]]];
        }
        $merges = [];
        if ($r > 1) {
            $rows[$r + 2] = ['cells' => [1 => ['v' => RoadDistances::SOURCE, 's' => self::SOURCE_STYLE]]];
            $rows[$r + 3] = ['cells' => [1 => ['v' => RoadDistances::RULE, 's' => self::SOURCE_STYLE]]];
            $merges[] = 'A' . ($r + 2) . ':D' . ($r + 2);
            $merges[] = 'A' . ($r + 3) . ':D' . ($r + 3);
        }
        $book->sheet('Détail des trajets', $widths, $rows, $merges, 1);
    }
}
