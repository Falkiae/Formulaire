<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Numéros de téléphone au format international (E.164), pour les SMS et
 * pour Brevo, qui refuse « 0470/12.34.56 » comme « +32 470 12 34 56 ».
 * Les numéros sans indicatif sont considérés belges.
 */
final class Phone
{
    /** « 0470/12.34.56 » → « +32470123456 » ; null si inutilisable. */
    public static function e164(?string $raw): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $plus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return null;
        }
        if ($plus) {
            $intl = $digits;
        } elseif (str_starts_with($digits, '00')) {
            $intl = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $intl = '32' . substr($digits, 1);
        } elseif (strlen($digits) <= 9) {
            // « 470 12 34 56 » : numéro belge sans le 0 initial.
            $intl = '32' . $digits;
        } else {
            $intl = $digits;
        }
        // Belgique : « +32 (0)470… » saisi tel quel.
        if (str_starts_with($intl, '320')) {
            $intl = '32' . substr($intl, 3);
        }
        $len = strlen($intl);

        return $len >= 9 && $len <= 15 ? '+' . $intl : null;
    }

    /** Vrai pour un mobile belge (04xx) : seuls ceux-là reçoivent un SMS. */
    public static function isBelgianMobile(?string $raw): bool
    {
        $n = self::e164($raw);

        return $n !== null && preg_match('/^\+324\d{8}$/', $n) === 1;
    }
}
