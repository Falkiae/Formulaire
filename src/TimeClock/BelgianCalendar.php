<?php

declare(strict_types=1);

namespace Keepnew\TimeClock;

/**
 * Jours fériés légaux belges (les dix jours payés), calculés sans extension
 * PHP : Pâques par l'algorithme grégorien anonyme (Meeus/Jones/Butcher).
 */
final class BelgianCalendar
{
    /** @var array<int, array<string, string>> */
    private static array $cache = [];

    /**
     * @return array<string, string> date Y-m-d → nom du jour férié
     */
    public static function holidays(int $year): array
    {
        if (isset(self::$cache[$year])) {
            return self::$cache[$year];
        }
        $easter = self::easter($year);
        $d = static fn (string $md): string => sprintf('%04d-%s', $year, $md);
        $rel = static fn (int $days): string => $easter->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');

        $list = [
            $d('01-01') => 'Nouvel An',
            $rel(1) => 'Lundi de Pâques',
            $d('05-01') => 'Fête du Travail',
            $rel(39) => 'Ascension',
            $rel(50) => 'Lundi de Pentecôte',
            $d('07-21') => 'Fête nationale',
            $d('08-15') => 'Assomption',
            $d('11-01') => 'Toussaint',
            $d('11-11') => 'Armistice',
            $d('12-25') => 'Noël',
        ];
        ksort($list);

        return self::$cache[$year] = $list;
    }

    public static function isHoliday(string $date): bool
    {
        return isset(self::holidays((int) substr($date, 0, 4))[$date]);
    }

    public static function easter(int $year): \DateTimeImmutable
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;

        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $month, $day));
    }
}
