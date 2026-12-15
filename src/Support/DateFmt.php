<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Affichage des dates à l'européenne dans l'admin : 15/12/2026, 15/12/2026 10:57,
 * « mardi 15 décembre 2026 ».
 *
 * Les colonnes remplies par la base (`created_at` DEFAULT CURRENT_TIMESTAMP)
 * sont à l'heure du serveur MySQL : on les reformate sans les convertir. Les
 * colonnes écrites en UTC par l'application (UTC_TIMESTAMP(), Clock::nowUtc)
 * passent par `utc()`, qui les ramène à l'heure belge.
 */
final class DateFmt
{
    private const DAYS = [1 => 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi', 'dimanche'];
    private const MONTHS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    /** « 2026-12-15 » ou « 2026-12-15 10:57:28 » → « 15/12/2026 » (+ « 10:57 »). */
    public static function eu(mixed $value, bool $withTime = false): string
    {
        $d = self::parse($value);
        if ($d === null) {
            return '—';
        }

        return $d->format($withTime && self::hasTime($value) ? 'd/m/Y H:i' : 'd/m/Y');
    }

    /** Valeur stockée en UTC → heure belge, « 15/12/2026 11:57 ». */
    public static function utc(mixed $value, bool $withTime = true): string
    {
        $d = self::parse($value, new \DateTimeZone('UTC'));
        if ($d === null) {
            return '—';
        }

        return Clock::format($d, $withTime ? 'd/m/Y H:i' : 'd/m/Y');
    }

    /** « 2026-12-15 » → « mardi 15 décembre 2026 ». */
    public static function long(mixed $value, bool $withYear = true): string
    {
        $d = self::parse($value);
        if ($d === null) {
            return '—';
        }

        return self::DAYS[(int) $d->format('N')] . ' ' . (int) $d->format('j') . ' '
            . self::MONTHS[(int) $d->format('n')] . ($withYear ? ' ' . $d->format('Y') : '');
    }

    private static function parse(mixed $value, ?\DateTimeZone $tz = null): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeImmutable) {
            return $value;
        }
        $s = trim((string) $value);
        if ($s === '' || str_starts_with($s, '0000-00-00')) {
            return null;
        }
        try {
            return new \DateTimeImmutable($s, $tz);
        } catch (\Exception) {
            return null;
        }
    }

    private static function hasTime(mixed $value): bool
    {
        return $value instanceof \DateTimeImmutable || strlen(trim((string) $value)) > 10;
    }
}
