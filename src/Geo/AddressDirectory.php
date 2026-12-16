<?php

declare(strict_types=1);

namespace Keepnew\Geo;

use Keepnew\Core\Database;

/**
 * Annuaire des adresses belges (BeST Address) : localités d'un code postal
 * et suggestions de rues pendant la saisie.
 *
 * Tables remplies par database/geo/best-liege-namur-luxembourg.sql. Tant
 * qu'elles sont vides ou absentes, tout renvoie une liste vide et le
 * formulaire reste en saisie libre.
 */
final class AddressDirectory
{
    public const MAX_SUGGESTIONS = 8;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Localités du code postal, la principale d'abord.
     *
     * @return list<string>
     */
    public function localities(string $postal): array
    {
        if (!preg_match('/^\d{4}$/', $postal)) {
            return [];
        }
        try {
            $rows = $this->db->select(
                'SELECT name FROM geo_localities WHERE postal_code = ? ORDER BY address_count DESC, name',
                [$postal]
            );
        } catch (\PDOException) {
            return []; // migration 010 pas encore appliquée
        }

        return array_values(array_map(static fn (array $r): string => (string) $r['name'], $rows));
    }

    /**
     * Rues du code postal qui contiennent le texte saisi (sans tenir compte
     * des accents ni des majuscules). Celles qui commencent par ce texte, ou
     * dont un mot commence par lui, passent devant.
     *
     * @return list<array{name: string, locality: string}>
     */
    public function streets(string $postal, string $query): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        if (!preg_match('/^\d{4}$/', $postal) || mb_strlen($query) < 2) {
            return [];
        }
        $query = mb_substr($query, 0, 60);
        $like = strtr($query, ['\\' => '\\\\', '%' => '\\%', '_' => '\\_']);
        try {
            $rows = $this->db->select(
                'SELECT name, locality FROM geo_streets
                  WHERE postal_code = ? AND name LIKE ?
                  ORDER BY (name LIKE ?) DESC, (name LIKE ?) DESC, address_count DESC, name
                  LIMIT ' . self::MAX_SUGGESTIONS,
                [$postal, '%' . $like . '%', $like . '%', '% ' . $like . '%']
            );
        } catch (\PDOException) {
            return [];
        }

        return array_values(array_map(
            static fn (array $r): array => ['name' => (string) $r['name'], 'locality' => (string) $r['locality']],
            $rows
        ));
    }
}
