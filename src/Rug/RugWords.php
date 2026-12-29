<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Support\Clock;

/**
 * Les mots du suivi des tapis au bureau : jours, heures, qui se déplace.
 *
 * On dit toujours qui bouge (« on va les chercher », « le client les
 * apporte »), jamais « dépôt » ni « retrait » : ces mots changent de sens
 * selon qu'on parle du client ou de l'atelier.
 */
final class RugWords
{
    private const DAYS = ['dimanche', 'lundi', 'mardi', 'mercredi', 'jeudi', 'vendredi', 'samedi'];
    private const MONTHS = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const SHORT = [1 => 'janv.', 'févr.', 'mars', 'avril', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    public static function today(): string
    {
        return Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
    }

    /** « lundi 11 » ; avec le mois s'il n'est pas celui d'aujourd'hui, ou si demandé. */
    public static function date(string $date, ?string $today = null, bool $month = false): string
    {
        $d = new \DateTimeImmutable(substr($date, 0, 10));
        $n = (int) $d->format('j');
        $out = self::DAYS[(int) $d->format('w')] . ' ' . ($n === 1 ? '1er' : $n);

        return $month || $d->format('Y-m') !== substr($today ?? self::today(), 0, 7)
            ? $out . ' ' . self::MONTHS[(int) $d->format('n')]
            : $out;
    }

    /** « aujourd'hui », « demain », ou null. */
    public static function near(string $date, ?string $today): ?string
    {
        $today ??= self::today();

        return match (substr($date, 0, 10)) {
            $today => 'aujourd\'hui',
            (new \DateTimeImmutable($today))->modify('+1 day')->format('Y-m-d') => 'demain',
            default => null,
        };
    }

    /** « Aujourd'hui, lundi 11 », « Demain, mardi 12 », « Mercredi 13 ». */
    public static function day(string $date, ?string $today = null, bool $month = false): string
    {
        $near = self::near($date, $today);
        $long = self::date($date, $today, $month);

        return $near !== null ? ucfirst($near) . ', ' . $long : ucfirst($long);
    }

    /** « demain » ou « mercredi 13 » : dans une phrase ou une case étroite. */
    public static function soon(string $date, ?string $today = null): string
    {
        return self::near($date, $today) ?? self::date($date, $today);
    }

    /** Jour passé : « hier », « samedi », « le 3 janvier ». */
    public static function soonPast(string $date, ?string $today = null): string
    {
        $today ??= self::today();
        $ago = (int) (new \DateTimeImmutable($date))->diff(new \DateTimeImmutable($today))->format('%r%a');
        $d = new \DateTimeImmutable($date);

        return match (true) {
            $ago <= 0 => 'aujourd\'hui',
            $ago === 1 => 'hier',
            $ago < 7 => self::DAYS[(int) $d->format('w')],
            default => 'le ' . ((int) $d->format('j') === 1 ? '1er' : $d->format('j')) . ' ' . self::MONTHS[(int) $d->format('n')],
        };
    }

    /** « 19 déc. » */
    public static function short(string $date): string
    {
        $d = new \DateTimeImmutable(substr($date, 0, 10));
        $n = (int) $d->format('j');

        return ($n === 1 ? '1er' : $n) . ' ' . self::SHORT[(int) $d->format('n')];
    }

    /** Valeur UTC de la base → jour belge « 2027-01-11 ». */
    public static function dayOf(string $utc): string
    {
        return Clock::toDisplay(new \DateTimeImmutable($utc . ' UTC'))->format('Y-m-d');
    }

    /** « depuis samedi », « depuis hier », « depuis le 3 janvier » (valeur UTC). */
    public static function since(string $utc, ?string $today = null): string
    {
        return 'depuis ' . self::soonPast(self::dayOf($utc), $today);
    }

    /** « 09:25:00 » → « 9h25 » */
    public static function clock(string $time): string
    {
        [$h, $m] = array_map('intval', explode(':', substr($time, 0, 5)) + [0, 0]);

        return RugTourService::hm($h, $m);
    }

    /** « 9h à 12h30 » */
    public static function span(string $from, string $to): string
    {
        return self::clock($from) . ' à ' . self::clock($to);
    }

    /** « entre 9h et 12h30 » */
    public static function between(string $from, string $to): string
    {
        return 'entre ' . self::clock($from) . ' et ' . self::clock($to);
    }

    /** 95 → « 1 h 35 », 20 → « 20 min » */
    public static function minutes(int $min): string
    {
        if ($min < 60) {
            return max(0, $min) . ' min';
        }

        return intdiv($min, 60) . ' h' . ($min % 60 > 0 ? ' ' . sprintf('%02d', $min % 60) : '');
    }

    public static function m2(float $m2): string
    {
        return rtrim(rtrim(number_format($m2, 2, ',', ' '), '0'), ',') . ' m²';
    }

    /** « 160 × 230 cm », ou les mesures annoncées tant que le tapis n'est pas reçu. */
    public static function size(array $r): string
    {
        return (int) ($r['length_cm'] ?? $r['announced_length_cm'] ?? 0) . ' × ' . (int) ($r['width_cm'] ?? $r['announced_width_cm'] ?? 0) . ' cm';
    }

    /**
     * « T-26-0419 et 0420 »
     *
     * @param list<string|null> $numbers
     */
    public static function numbers(array $numbers): string
    {
        $out = [];
        $prefix = '';
        foreach (array_filter($numbers) as $n) {
            $p = substr((string) $n, 0, -4);
            $out[] = $p === $prefix ? substr((string) $n, -4) : (string) $n;
            $prefix = $p;
        }

        return self::join($out);
    }

    /**
     * « Anne, Paul et Marie »
     *
     * @param list<string> $names
     */
    public static function join(array $names): string
    {
        $last = array_pop($names);

        return $names === [] ? (string) $last : implode(', ', $names) . ' et ' . $last;
    }

    /** « 1 client », « 3 clients » (tapis ne change pas). */
    public static function count(int $n, string $word, ?string $plural = null): string
    {
        return $n . ' ' . ($n > 1 ? ($plural ?? $word . 's') : $word);
    }

    /**
     * Note d'un événement, dite avec les mots du suivi (l'historique garde les
     * anciennes tournures).
     */
    public static function event(string $note): string
    {
        $note = (string) preg_replace('/^Remis au partenaire \(lot n° \d+\)$/u', 'Parti chez le partenaire', $note);

        return strtr($note, [
            'Enlèvement prévu : ' => 'On va les chercher : ',
            'Retour prévu : ' => 'On les rapporte : ',
            'Dépôt à l\'atelier : ' => 'Le client les apporte à l\'atelier : ',
            'Retrait à l\'atelier : ' => 'Le client vient les chercher : ',
            'Retiré de la tournée d\'enlèvement' => 'Retiré de la tournée',
            'Retiré de la tournée de retour' => 'Retiré de la tournée',
            'Client absent à l\'enlèvement' => 'Client absent quand on est venu chercher les tapis',
            'Client absent au retour' => 'Client absent quand on a rapporté les tapis',
            'Anomalie : ' => 'Problème : ',
            'Anomalie réglée' => 'Problème réglé',
            'Revenu du partenaire : à contrôler' => 'Revenu du partenaire',
            'Commande annulée' => 'Demande annulée',
        ]);
    }
}
