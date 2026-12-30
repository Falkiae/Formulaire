<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Distances par la route, d'un point à un autre et dans ce sens-là
 * (OpenRouteService, en voiture).
 *
 * Route comptée : la plus courte de celles qui prennent au plus 4 minutes de
 * plus que la plus rapide. La plus rapide seule comptait des détours par
 * l'autoroute (34,8 km au lieu de 25,8 pour gagner 2 minutes).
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

    /** La règle, écrite à l'écran et dans l'Excel. */
    public const RULE = 'Route comptée : la plus courte, si elle prend au plus 4 minutes de plus que la plus rapide.';

    /** L'ancienne adresse (api.openrouteservice.org) ne répond plus depuis le 24/11/2026. */
    private const ENDPOINT = 'https://api.heigit.org/openrouteservice/v2/directions/driving-car';

    /** Temps en plus accepté pour une route plus courte. */
    private const EXTRA_SECONDS = 4 * 60;

    /** Un trajet par appel, 40 appels par minute chez OpenRouteService : le reste attend le passage suivant. */
    private const MAX_CALLS = 30;

    /** Appels en même temps. */
    private const PARALLEL = 4;

    /** Une page ne reste pas bloquée si le service est lent. */
    private const MAX_SECONDS = 10;

    /** Un point sans route n'est pas redemandé avant ce délai. */
    private const LOST_DAYS = 30;

    /** Codes d'OpenRouteService : trajet trop long pour comparer des routes (100 km) ; aucune route. */
    private const TOO_LONG = 2004;
    private const NO_ROUTE = [2009, 2010];

    private ?string $problem = null;

    private int $left = 0;

    /** Ce que le service a répondu au dernier refus, mot pour mot. */
    private string $answer = '';

    /** @var \Closure(string, list<string>, string): list<array{status:int, body:string}> */
    private readonly \Closure $http;

    /**
     * @param (\Closure(string, list<string>, string): list<array{status:int, body:string}>)|null $http adresse, corps (un par trajet), clé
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
        DistanceFiller::resume($this->db);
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
        [$status, $metres] = $this->ask([[$pair, true]], $key)[0];

        return $metres !== null ? null : $this->problemFor($status);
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

    /** Trajets qui attendent encore leur distance après la dernière mesure. */
    public function left(): int
    {
        return $this->left;
    }

    public static function explain(string $problem): string
    {
        return match ($problem) {
            'no_key' => 'Il manque la clé OpenRouteService : les distances par la route ne sont pas calculées.',
            'refused' => 'OpenRouteService refuse la clé.',
            'quota' => 'La limite gratuite du jour est atteinte chez OpenRouteService : rouvrez cette page demain.',
            'busy' => 'OpenRouteService limite les demandes à 40 par minute : rouvrez cette page dans une minute.',
            default => 'OpenRouteService ne répond pas pour le moment : rouvrez cette page plus tard.',
        };
    }

    /**
     * @param array{0:float, 1:float} $from latitude, longitude
     * @param array{0:float, 1:float} $to
     */
    public static function key(array $from, array $to): string
    {
        // La règle fait partie de l'empreinte : les distances de l'ancienne
        // (la plus rapide) ne servent plus et sont mesurées à nouveau.
        return hash('sha256', 'court+4min|' . self::point($from) . '|' . self::point($to));
    }

    /** Repère gardé dans la même table pour un trajet sans route possible. */
    private static function lostKey(string $key): string
    {
        return hash('sha256', 'sans route|' . $key);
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
        $known = $wanted = $lost = [];
        foreach ($pairs as [$from, $to]) {
            $k = self::key($from, $to);
            if (self::point($from) === self::point($to)) {
                $known[$k] = 0;
            } else {
                $wanted[$k] = [$from, $to];
                $lost[self::lostKey($k)] = $k;
            }
        }
        $since = Clock::nowUtc()->modify('-' . self::LOST_DAYS . ' days')->format('Y-m-d H:i:s');
        foreach (array_chunk([...array_keys($wanted), ...array_keys($lost)], 400) as $keys) {
            foreach ($this->db->select(
                'SELECT pair_key, distance_m, measured_at FROM travel_distances WHERE pair_key IN (' . implode(',', array_fill(0, count($keys), '?')) . ')',
                $keys,
            ) as $r) {
                if (!isset($lost[$r['pair_key']])) {
                    $known[$r['pair_key']] = (int) $r['distance_m'];
                    unset($wanted[$r['pair_key']]);
                } elseif ($r['measured_at'] > $since) {
                    unset($wanted[$lost[$r['pair_key']]]);
                }
            }
        }
        $this->left = count($wanted);
        if ($wanted === [] || !$call) {
            return $known;
        }
        $key = $this->apiKey();
        if ($key === '') {
            $this->problem = 'no_key';

            return $known;
        }

        $todo = [];
        foreach ($wanted as $k => $pair) {
            $todo[] = [$k, $pair, true];
        }
        $end = microtime(true) + self::MAX_SECONDS;
        for ($calls = 0; $todo !== [] && $calls < self::MAX_CALLS && $this->problem === null && microtime(true) < $end;) {
            $group = array_splice($todo, 0, min(self::PARALLEL, self::MAX_CALLS - $calls));
            $calls += count($group);
            foreach ($this->ask(array_map(static fn (array $g): array => [$g[1], $g[2]], $group), $key) as $i => [$status, $metres, $code, $answer]) {
                [$k, $pair, $compare] = $group[$i];
                if ($metres !== null) {
                    $known[$k] = $metres;
                    $this->keep($k, $metres);
                    $this->left--;
                } elseif ($code === self::TOO_LONG && $compare) {
                    array_unshift($todo, [$k, $pair, false]); // une seule route : la plus rapide
                } elseif ($code === self::TOO_LONG || in_array($code, self::NO_ROUTE, true)) {
                    $this->keep(self::lostKey($k), 0);
                    $this->left--;
                } elseif ($this->problem === null) {
                    $this->answer = $answer;
                    $this->problem = $this->problemFor($status);
                }
            }
        }

        return $known;
    }

    private function keep(string $key, int $metres): void
    {
        $this->db->run(
            'INSERT INTO travel_distances (pair_key, distance_m, measured_at) VALUES (:k, :m, :n)
             ON DUPLICATE KEY UPDATE distance_m = VALUES(distance_m), measured_at = VALUES(measured_at)',
            ['k' => $key, 'm' => $metres, 'n' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        );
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
     * @param list<array{0:array{0:array{0:float, 1:float}, 1:array{0:float, 1:float}}, 1:bool}> $group trajet, comparer plusieurs routes
     * @return list<array{0:int, 1:?int, 2:int, 3:string}> code HTTP (0 = pas de réponse), mètres, code d'erreur du service, sa réponse
     */
    private function ask(array $group, string $key): array
    {
        $bodies = array_map(static fn (array $g): string => (string) json_encode([
            'coordinates' => array_map(static fn (array $p): array => [round($p[1], 6), round($p[0], 6)], $g[0]), // longitude d'abord
            'preference' => 'fastest',
            'units' => 'm',
            'instructions' => false,
            'geometry' => false,
        ] + ($g[1] ? ['alternative_routes' => ['target_count' => 3, 'share_factor' => 0.6, 'weight_factor' => 1.6]] : [])), $group);
        $out = [];
        foreach (($this->http)(self::ENDPOINT, $bodies, $key) as $r) {
            $json = json_decode($r['body'], true);
            $json = is_array($json) ? $json : [];
            if ($r['status'] === 200) {
                $metres = self::shortest(is_array($json['routes'] ?? null) ? $json['routes'] : []);
                $out[] = [$metres !== null ? 200 : 0, $metres, 0, ''];
                continue;
            }
            $error = $json['error'] ?? $json['message'] ?? '';
            $said = is_array($error) ? ($error['message'] ?? '') : $error;
            // Une page HTML plutôt qu'une réponse : le code suffit.
            $said = is_string($said) ? mb_substr(trim(strip_tags($said)), 0, 160) : '';
            $out[] = [$r['status'], null, is_array($error) ? (int) ($error['code'] ?? 0) : 0, $r['status'] !== 0 ? trim($said . ' (' . $r['status'] . ')') : ''];
        }
        $this->answer = $out[0][3] ?? '';

        return $out;
    }

    /**
     * La route la plus courte parmi celles qui valent la plus rapide, à
     * EXTRA_SECONDS près.
     *
     * @param array<mixed> $routes
     */
    private static function shortest(array $routes): ?int
    {
        $found = [];
        foreach ($routes as $r) {
            $s = is_array($r) ? ($r['summary'] ?? null) : null;
            if (is_array($s) && is_numeric($s['distance'] ?? null) && is_numeric($s['duration'] ?? null)) {
                $found[] = [(float) $s['duration'], (float) $s['distance']];
            }
        }
        if ($found === []) {
            return null;
        }
        $limit = min(array_column($found, 0)) + self::EXTRA_SECONDS;

        return (int) round(min(array_column(array_filter($found, static fn (array $f): bool => $f[0] <= $limit), 1)));
    }

    /** @param array{0:float, 1:float} $p au mètre près */
    private static function point(array $p): string
    {
        return number_format($p[0], 5, '.', '') . ',' . number_format($p[1], 5, '.', '');
    }

    /**
     * @param list<string> $bodies envoyés en même temps
     * @return list<array{status:int, body:string}> dans le même ordre
     */
    private static function post(string $url, array $bodies, string $key): array
    {
        $multi = curl_multi_init();
        $all = [];
        foreach ($bodies as $body) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $body,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_HTTPHEADER => ['Authorization: ' . $key, 'Content-Type: application/json', 'Accept: application/json', 'User-Agent: Booking/1.0'],
            ]);
            curl_multi_add_handle($multi, $ch);
            $all[] = $ch;
        }
        do {
            $state = curl_multi_exec($multi, $running);
            if ($running > 0 && curl_multi_select($multi, 1.0) === -1) {
                usleep(20000);
            }
        } while ($running > 0 && $state === CURLM_OK);
        $out = [];
        foreach ($all as $ch) {
            $out[] = ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'body' => (string) curl_multi_getcontent($ch)];
            curl_multi_remove_handle($multi, $ch);
            curl_close($ch);
        }
        curl_multi_close($multi);

        return $out;
    }
}
