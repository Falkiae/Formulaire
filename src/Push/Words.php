<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Support\Clock;
use Keepnew\Tech\AgendaService;

/**
 * Les mots des notifications. Elles s'affichent sur un écran verrouillé :
 * prénom, commune et heure, jamais le nom complet, l'adresse ni le téléphone.
 */
final class Words
{
    /** « Nina, Visé » ; une société garde son nom. */
    public static function who(?string $firstName, ?string $company, ?string $place): string
    {
        $name = trim((string) $company) ?: (trim((string) $firstName) ?: 'Client');
        $place = trim((string) $place);

        return $name . ($place !== '' ? ', ' . $place : '');
    }

    /** « 5000 Namur » → « Namur » ; à l'atelier, « atelier ». */
    public static function place(?string $city, ?string $mode = null): string
    {
        return $mode === 'workshop' ? 'atelier' : trim((string) preg_replace('/^\s*\d{4}\s*/', '', (string) $city));
    }

    /** Instant UTC → « mardi 29 à 14:00 ». */
    public static function when(string $utc): string
    {
        return self::day($utc) . ' à ' . self::hour($utc);
    }

    /** « mardi 29 à 09:00 devient mercredi 30 à 10:30 » ; le même jour, « mardi 29, 09:00 devient 10:30 ». */
    public static function moved(string $fromUtc, string $toUtc): string
    {
        return self::day($fromUtc) === self::day($toUtc)
            ? self::day($fromUtc) . ', ' . self::hour($fromUtc) . ' devient ' . self::hour($toUtc)
            : self::when($fromUtc) . ' devient ' . self::when($toUtc);
    }

    /** « A · B · C », sans les parties vides, première lettre en majuscule. */
    public static function line(string ...$parts): string
    {
        $s = implode(' · ', array_filter(array_map(trim(...), $parts), static fn (string $p): bool => $p !== ''));

        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }

    private static function day(string $utc): string
    {
        return AgendaService::day(self::local($utc, 'Y-m-d'));
    }

    private static function hour(string $utc): string
    {
        return self::local($utc, 'H:i');
    }

    private static function local(string $utc, string $format): string
    {
        return Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), $format);
    }
}
