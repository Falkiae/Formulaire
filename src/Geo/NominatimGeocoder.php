<?php

declare(strict_types=1);

namespace Keepnew\Geo;

/**
 * Géocodage d'une adresse (rue/code postal/ville) en coordonnées GPS, via
 * Nominatim (service gratuit d'OpenStreetMap, aucune clé API). Utilisé pour
 * alimenter la carte du panneau job — sans lien avec GeoProviderInterface
 * (qui estime un temps de trajet entre deux points déjà connus, pas un
 * géocodage).
 *
 * Politique d'usage Nominatim : un User-Agent identifiant obligatoire, ~1
 * requête/seconde. Appelé ponctuellement (création/consultation d'une
 * adresse par un humain), jamais en lot — largement sous ces limites.
 * Renvoie toujours null en cas d'échec (jamais bloquant pour l'appelant).
 *
 * Le premier résultat n'est pas toujours le bon : quand Nominatim ne connaît
 * pas le numéro, il propose la rue du même nom d'une autre commune. Chaque
 * résultat est donc comparé au registre officiel des rues, ou à défaut au code
 * postal. Mieux vaut pas de position qu'une position dans la mauvaise commune.
 */
final class NominatimGeocoder
{
    /** Résultats demandés : le bon n'est pas toujours le premier. */
    private const RESULTS = 8;

    /** Code postal approché (4000 pour 4020) : jusqu'où le résultat reste plausible. */
    private const NEAR_M = 4000;

    /** @var \Closure(string): array{status:int, body:string} */
    private readonly \Closure $http;

    /** @param (\Closure(string): array{status:int, body:string})|null $http adresse demandée */
    public function __construct(
        private readonly string $endpoint = 'https://nominatim.openstreetmap.org/search',
        private readonly string $userAgent = 'Keepnew-Booking/1.0 (+https://keepnew.be)',
        private readonly int $timeoutSeconds = 5,
        private readonly ?StreetPoints $streets = null,
        ?\Closure $http = null,
    ) {
        $this->http = $http ?? $this->get(...);
    }

    /**
     * @return array{lat:float, lng:float}|null
     */
    public function geocode(string $street, string $number, string $postalCode, string $city, string $country = 'Belgique'): ?array
    {
        $found = $this->locate($street, $number, $postalCode, $city, $country);

        return $found !== null ? ['lat' => $found['lat'], 'lng' => $found['lng']] : null;
    }

    /**
     * Comme geocode(), en disant aussi si le numéro a été trouvé (`exact`) ou
     * seulement la rue.
     *
     * @return array{lat:float, lng:float, exact:bool}|null
     */
    public function locate(string $street, string $number, string $postalCode, string $city, string $country = 'Belgique'): ?array
    {
        if (trim($street) === '' || trim($postalCode) === '') {
            return null;
        }

        $query = trim(sprintf('%s %s, %s %s, %s', $street, $number, $postalCode, $city, $country));
        ['status' => $status, 'body' => $body] = ($this->http)($this->endpoint . '?' . http_build_query(['q' => $query, 'format' => 'json', 'limit' => self::RESULTS, 'addressdetails' => 1]));
        if ($status < 200 || $status >= 300) {
            return null;
        }
        $data = json_decode($body, true);

        return is_array($data) ? $this->pick($data, $street, $number, trim($postalCode)) : null;
    }

    /**
     * Le résultat qui est vraiment à cette adresse.
     *
     * @param array<mixed> $data
     * @return array{lat:float, lng:float, exact:bool}|null
     */
    private function pick(array $data, string $street, string $number, string $postal): ?array
    {
        $official = $this->streets?->street($postal, $street);
        $wanted = preg_match('/\d+/', $number, $m) === 1 ? $m[0] : '';
        $center = $this->streets?->postal($postal);
        $exact = $inPostal = $near = null;
        foreach ($data as $r) {
            if (!is_array($r) || !is_numeric($r['lat'] ?? null) || !is_numeric($r['lon'] ?? null)) {
                continue;
            }
            [$lat, $lng] = [(float) $r['lat'], (float) $r['lon']];
            $a = is_array($r['address'] ?? null) ? $r['address'] : [];
            $samePostal = in_array($postal, preg_split('/\D+/', (string) ($a['postcode'] ?? '')) ?: [], true);
            $right = $official !== null ? $this->streets->fits($postal, $street, $lat, $lng) === true : $samePostal;
            $found = preg_match('/\d+/', (string) ($a['house_number'] ?? ''), $m) === 1 ? $m[0] : '';
            if ($right && $wanted !== '' && $found === $wanted) {
                $exact ??= ['lat' => $lat, 'lng' => $lng, 'exact' => true];
                if ($samePostal) {
                    return ['lat' => $lat, 'lng' => $lng, 'exact' => true];
                }
            }
            if ($right) {
                $inPostal ??= ['lat' => $lat, 'lng' => $lng, 'exact' => false];
            } elseif ($center !== null && Distance::haversineKm($lat, $lng, $center['lat'], $center['lng']) * 1000 <= self::NEAR_M) {
                $near ??= ['lat' => $lat, 'lng' => $lng, 'exact' => false];
            }
        }
        // Une longue rue peut continuer, avec le même numéro, dans la commune
        // voisine : ce résultat-là ne sert qu'à défaut d'un meilleur.
        if ($exact !== null) {
            return $exact;
        }
        // Numéro inconnu : le milieu de la bonne rue.
        if ($official !== null) {
            return ['lat' => $official['lat'], 'lng' => $official['lng'], 'exact' => false];
        }

        return $inPostal ?? $near;
    }

    /** @return array{status:int, body:string} */
    private function get(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => ['User-Agent: ' . $this->userAgent],
        ]);
        $response = curl_exec($ch);
        $status = $response === false ? 0 : (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => (string) $response];
    }
}
