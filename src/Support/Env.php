<?php

declare(strict_types=1);

namespace Keepnew\Support;

/**
 * Chargement d'un fichier .env (clé=valeur) vers un tableau associatif.
 *
 * Volontairement minimal : pas de dépendance externe. Le fichier .env doit
 * rester HORS webroot. Aucun secret n'est écrit dans les superglobales ;
 * on retourne un tableau que la configuration consomme.
 *
 * Format supporté :
 *   - lignes `CLE=valeur`
 *   - commentaires débutant par `#`, y compris en fin de ligne après une
 *     espace (`SMS_PROVIDER=brevo   # none | twilio | brevo`)
 *   - valeurs entre guillemets simples ou doubles (les guillemets sont retirés ;
 *     un `#` entre guillemets fait partie de la valeur)
 *   - lignes vides ignorées
 */
final class Env
{
    /**
     * Lit un fichier .env et renvoie ses paires clé/valeur.
     *
     * @return array<string, string>
     */
    public static function load(string $path): array
    {
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }

        $vars = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);

            // Ignore les commentaires et les lignes sans séparateur.
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = self::value($value);

            if ($key !== '') {
                $vars[$key] = $value;
            }
        }

        return $vars;
    }

    /**
     * Valeur d'une ligne : guillemets retirés, commentaire de fin de ligne
     * ignoré. Sans ça, « APP_KEY=        # clé aléatoire » donnait pour clé
     * le texte du commentaire, et « SMS_PROVIDER=brevo  # none | brevo »
     * n'activait jamais les SMS.
     */
    private static function value(string $raw): string
    {
        $value = trim($raw);
        if ($value === '') {
            return '';
        }
        $quote = $value[0];
        if ($quote === '"' || $quote === "'") {
            $end = strpos($value, $quote, 1);
            if ($end !== false) {
                return substr($value, 1, $end - 1);
            }
        }
        // Un « # » précédé d'une espace (ou en tête) ouvre un commentaire.
        if ($value[0] === '#') {
            return '';
        }
        if (preg_match('/\s#/', $value, $m, PREG_OFFSET_CAPTURE) === 1) {
            $value = rtrim(substr($value, 0, $m[0][1]));
        }

        return $value;
    }
}
