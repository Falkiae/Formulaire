<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Distances par la route, d'un point à un autre et dans ce sens-là
 * (OpenRouteService, trajet en voiture le plus rapide).
 *
 * Une distance mesurée est gardée pour toujours : un mois déjà exporté ne
 * bouge plus. Quand le service ne répond pas, la distance manque, et l'écran
 * le dit : aucune estimation ne prend sa place, ces kilomètres sont payés.
 */
final class RoadDistances
{
    /** Mention demandée par les conditions d'OpenRouteService, partout où ses distances sont montrées. */
    public const SOURCE = 'Distances : © openrouteservice.org by HeiGIT, données © OpenStreetMap contributors';

    public const SETTING_KEY = 'geo.ors_api_key';

    /** L'ancienne adresse (api.openrouteservice.org) ne répond plus depuis le 24/11/2026. */
    private const ENDPOINT = 'https://api.heigit.org/openrouteservice/v2/matrix/driving-car';

    /** Points par appel : 50 × 50, sous la limite de 3 500 distances. */
    private const BATCH = 50;

    /** Appels par affichage de page : le reste est mesuré à l'ouverture suivante. */
    private const MAX_CALLS = 12;

    private ?string $problem = null;

    /** Ce que le service a répondu au dernier refus, mot pour mot. */
    private string $answer = '';

    /** @var \Closure(string, string, string): array{status:int, body:string} */
    private readonly \Closure $http;

    /**
     * @param (\Closure(string, string, string): array{status:int, body:string})|null $http adresse, corps, clé
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $envKey = '',
        ?\Closure $http = null,
    ) {
        $this->http = $http ?? self::post(...);
    }

    /** La clé des Réglages, sinon celle du fichier .env. */
    public function apiKey(): string
    {
        $saved = trim((string) $this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => self::SETTING_KEY]));

        return self::clean($saved !== '' ? $saved : $this->envKey);
    }

    /** La clé seule : un copier-coller emporte souvent des espaces, un retour à la ligne, des guillemets ou « Bearer ». */
    public static function clean(string $key): string
    {
        $key = (string) preg_replace('/[\s\p{Cf}\x{00A0}"\'`«»“”‘’]+/u', ' ', $key);
        $key = trim((string) preg_replace('/^\s*(authorization\s*:|api_?key\s*=|bearer\s)+\s*/i', '', trim($key)));

        return str_replace(' ', '', (string) preg_replace('/^bearer\s+/i', '', $key));
    }

    /** Le compte OpenRouteService affiche la clé avec des astérisques : ce texte-là n'est pas la clé. */
    public static function masked(string $key): bool
    {
        return preg_match('/[*•…]|\.{3}/u', $key) === 1;
    }

    /** « eyJv…PQ==, 124 caractères » : assez pour la comparer à celle du compte, sans la montrer. */
    public function keyHint(): string
    {
        $key = $this->apiKey();
        $n = strlen($key);

        return $n === 0 ? '' : ($n > 20 ? substr($key, 0, 4) . '…' . substr($key, -4) . ', ' : '') . $n . ' caractère' . ($n > 1 ? 's' : '');
    }

    public function saveKey(string $key): void
    {
        $this->db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'string', 'integrations', 'Clé API OpenRouteService')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['k' => self::SETTING_KEY, 'v' => self::clean($key)],
        );
    }

    /**
     * Essaie la clé sur un vrai trajet, sans rien garder.
     *
     * @param array{0:array{0:float, 1:float}, 1:array{0:float, 1:float}} $pair
     * @return string|null le problème rencontré ; null = la clé fonctionne
     */
    public function check(array $pair): ?string
    {
        $key = $this->apiKey();
        if ($key === '') {
            return 'no_key';
        }
        [$status, $found] = $this->ask([self::key(...$pair) => $pair], $key);

        return $status === 200 && $found !== [] ? null : $this->problemFor($status);
    }

    /** La réponse du service au dernier refus : « Access to this API… (403) » ; '' = aucune. */
    public function answer(): string
    {
        return $this->answer;
    }

    /** Ce qui a empêché la dernière mesure : no_key, refused, quota, busy, down ; null = rien. */
    public function problem(): ?string
    {
        return $this->problem;
    }

    public static function explain(string $problem): string
    {
        return match ($problem) {
            'no_key' => 'Il manque la clé OpenRouteService : les distances par la route ne sont pas calculées.',
            'refused' => 'OpenRouteService refuse la clé.',
            'quota' => 'La limite gratuite du jour est atteinte chez OpenRouteService : rouvrez cette page demain.',
            'busy' => 'Trop de demandes à la fois chez OpenRouteService : rouvrez cette page dans une minute.',
            default => 'OpenRouteService ne répond pas pour le moment : rouvrez cette page plus tard.',
        };
    }

    /**
     * @param array{0:float, 1:float} $from latitude, longitude
     * @param array{0:float, 1:float} $to
     */
    public static function key(array $from, array $to): string
    {
        return hash('sha256', self::point($from) . '|' . self::point($to));
    }

    /**
     * Distances en mètres, par clé(). Celles qui manquent encore après l'appel
     * sont absentes du résultat ; problem() dit pourquoi.
     *
     * @param list<array{0:array{0:float, 1:float}, 1:array{0:float, 1:float}}> $pairs
     * @param bool $call false : seulement ce qui est déjà connu
     * @return array<string, int>
     */
    public function measure(array $pairs, bool $call = true): array
    {
        $this->problem = null;
        $known = $wanted = [];
        foreach ($pairs as [$from, $to]) {
            $k = self::key($from, $to);
            if (self::point($from) === self::point($to)) {
                $known[$k] = 0;
            } else {
                $wanted[$k] = [$from, $to];
            }
        }
        foreach (array_chunk(array_keys($wanted), 400) as $keys) {
            foreach ($this->db->select(
                'SELECT pair_key, distance_m FROM travel_distances WHERE pair_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')',
                $keys,
            ) as $r) {
                $known[$r['pair_key']] = (int) $r['distance_m'];
                unset($wanted[$r['pair_key']]);
            }
        }
        if ($wanted === [] || !$call) {
            return $known;
        }
        $key = $this->apiKey();
        if ($key === '') {
            $this->problem = 'no_key';

            return $known;
        }

        $todo = self::batches($wanted);
        for ($calls = 0; $todo !== [] && $calls < self::MAX_CALLS; $calls++) {
            $batch = array_shift($todo);
            [$status, $found] = $this->ask($batch, $key);
            if ($status === 200) {
                foreach ($found as $k => $metres) {
                    $known[$k] = $metres;
                    $this->db->run(
                        'INSERT INTO travel_distances (pair_key, distance_m, measured_at) VALUES (:k, :m, :n)
                         ON DUPLICATE KEY UPDATE distance_m = distance_m',
                        ['k' => $k, 'm' => $metres, 'n' => Clock::nowUtc()->format('Y-m-d H:i:s')],
                    );
                }
                continue;
            }
            // Un seul point loin de toute route fait refuser tout le lot : on
            // le coupe en deux pour garder les autres distances.
            if (in_array($status, [400, 404, 422], true)) {
                if (count($batch) > 1) {
                    array_push($todo, ...array_chunk($batch, (int) ceil(count($batch) / 2), true));
                }
                continue;
            }
            $this->problem = $this->problemFor($status);
            break;
        }

        return $known;
    }

    private function problemFor(int $status): string
    {
        // Le même code 403 sert pour une mauvaise clé et pour la limite du jour :
        // seul le texte de la réponse les distingue.
        return match (true) {
            in_array($status, [401, 403], true) => preg_match('/quota|limit/i', $this->answer) === 1 ? 'quota' : 'refused',
            $status === 429 => 'busy',
            default => 'down',
        };
    }

    /**
     * Regroupe les trajets pour demander le plus de distances par appel.
     *
     * @param array<string, array{0:array{0:float, 1:float}, 1:array{0:float, 1:float}}> $pairs
     * @return list<array<string, array{0:array{0:float, 1:float}, 1:array{0:float, 1:float}}>>
     */
    private static function batches(array $pairs): array
    {
        $out = $batch = $points = [];
        foreach ($pairs as $k => $pair) {
            $next = $points + [self::point($pair[0]) => true, self::point($pair[1]) => true];
            if (count($next) > self::BATCH && $batch !== []) {
                $out[] = $batch;
                $batch = [];
                $next = [self::point($pair[0]) => true, self::point($pair[1]) => true];
            }
            $batch[$k] = $pair;
            $points = $next;
        }
        if ($batch !== []) {
            $out[] = $batch;
        }

        return $out;
    }

    /**
     * @param array<string, array{0:array{0:float, 1:float}, 1:array{0:float, 1:float}}> $batch
     * @return array{0:int, 1:array<string, int>} code HTTP (0 = pas de réponse), distances trouvées
     */
    private function ask(array $batch, string $key): array
    {
        $index = $locations = [];
        foreach ($batch as $pair) {
            foreach ($pair as $p) {
                if (!isset($index[self::point($p)])) {
                    $index[self::point($p)] = count($locations);
                    $locations[] = [round($p[1], 6), round($p[0], 6)]; // longitude d'abord
                }
            }
        }
        $r = ($this->http)(self::ENDPOINT, (string) json_encode(['locations' => $locations, 'metrics' => ['distance'], 'units' => 'm']), $key);
        $this->answer = '';
        $json = json_decode($r['body'], true);
        if ($r['status'] !== 200) {
            $said = is_array($json) ? ($json['error'] ?? $json['message'] ?? '') : '';
            $said = is_array($said) ? ($said['message'] ?? '') : $said;
            // Une page HTML plutôt qu'une réponse : le code suffit.
            $said = is_string($said) ? mb_substr(trim(strip_tags($said)), 0, 160) : '';
            $this->answer = $r['status'] !== 0 ? trim($said . ' (' . $r['status'] . ')') : '';

            return [$r['status'], []];
        }
        $rows = is_array($json) ? ($json['distances'] ?? null) : null;
        if (!is_array($rows)) {
            return [0, []];
        }
        $found = [];
        foreach ($batch as $k => [$from, $to]) {
            $m = $rows[$index[self::point($from)]][$index[self::point($to)]] ?? null;
            if (is_numeric($m)) {
                $found[$k] = (int) round((float) $m);
            }
        }

        return [200, $found];
    }

    /** @param array{0:float, 1:float} $p au mètre près */
    private static function point(array $p): string
    {
        return number_format($p[0], 5, '.', '') . ',' . number_format($p[1], 5, '.', '');
    }

    /** @return array{status:int, body:string} */
    private static function post(string $url, string $body, string $key): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 12,
            CURLOPT_HTTPHEADER => ['Authorization: ' . $key, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: Booking/1.0'],
        ]);
        $response = curl_exec($ch);
        $status = $response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => (string) $response];
    }
}
