<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Geo\GeoPoint;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Notification\NotificationService;
use Keepnew\Request\RequestService;
use Keepnew\Rug\RugService;
use Keepnew\Rug\RugSettings;
use Keepnew\Rug\RugTourService;

/**
 * API appelée par le serveur du site keepnew.be (jamais par le navigateur) :
 * tarifs et créneaux des tapis, dépôt des demandes (tapis, terrasse, devis,
 * rappel).
 *
 * Chaque appel est signé avec la clé partagée site.api_secret :
 *   X-Keepnew-Time      : horodatage Unix (secondes), à ±5 minutes près
 *   X-Keepnew-Signature : hex(HMAC-SHA256(clé, temps \n MÉTHODE \n chemin \n requête \n corps))
 * où « requête » est http_build_query() des paramètres d'URL triés par clé
 * (RFC 3986) et « corps » le JSON brut envoyé (vide pour un GET).
 */
final class SiteApiController
{
    private const MAX_SKEW = 300;
    private const MAX_PHOTOS = 5;
    private const MAX_PHOTO_BYTES = 8_000_000;

    public function __construct(
        private readonly Database $db,
        private readonly RugSettings $settings,
        private readonly RugService $rugs,
        private readonly RugTourService $tours,
        private readonly RequestService $requests,
        private readonly NotificationService $notifications,
        private readonly string $appUrl,
        private readonly ?NominatimGeocoder $geocoder = null,
        private readonly ?\Keepnew\Request\RequestTeamNotifier $team = null,
    ) {
    }

    /**
     * Signature attendue pour un appel (utilisée aussi par les tests et le
     * client PHP du site).
     *
     * @param array<string, mixed> $query
     */
    public static function sign(string $secret, int $time, string $method, string $path, array $query, string $body): string
    {
        ksort($query);
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return hash_hmac('sha256', $time . "\n" . strtoupper($method) . "\n" . $path . "\n" . $qs . "\n" . $body, $secret);
    }

    /** GET /api/site/tapis/tarifs */
    public function rugPrices(Request $request): Response
    {
        if (($denied = $this->deny($request)) !== null) {
            return $denied;
        }
        $p = $this->rugs->pricing();

        return Response::json([
            'tiers' => $p->tiers(),
            'min_rug_cents' => $p->minRugCents(),
            'min_order_cents' => $p->minOrderCents(),
            'atelier_discount_cents' => $p->atelierDiscountCents(),
            // Remise « prestations suivantes » : −X % sur chaque tapis à partir
            // du 2ᵉ (le plus cher reste plein tarif), avant le minimum.
            'multi_bp' => $this->rugs->multiBp(),
            'zone' => $this->settings->string('rug.zone', ''),
            'enabled' => RugService::enabled($this->db),
        ]);
    }

    /**
     * GET /api/site/tapis/creneaux?mode=home|atelier&rugs=300x200,150x100
     *     &postal_code=&street=&number=&city=
     *
     * Prix de la commande et créneaux proposables : tournées à domicile qui
     * ont encore la place (trajet compris), ou créneaux de dépôt à l'atelier
     * où quelqu'un est présent.
     */
    public function rugSlots(Request $request): Response
    {
        if (($denied = $this->deny($request)) !== null) {
            return $denied;
        }
        $mode = $request->string('mode') === 'atelier' ? 'atelier' : 'home';
        $sizes = self::parseSizes($request->string('rugs'));
        if ($sizes === []) {
            return Response::json(['error' => 'validation', 'errors' => ['rugs' => 'Indiquez les dimensions (ex. 300x200).']], 422);
        }
        $quote = $this->rugs->pricing()->order($sizes, $mode, $this->rugs->multiBp(), true);
        $out = ['mode' => $mode, 'quote' => $quote, 'in_zone' => true, 'slots' => []];

        if ($mode === 'atelier') {
            foreach ($this->tours->atelierSlots('dropoff', null, 8) as $s) {
                $out['slots'][] = ['type' => 'slot', 'date' => $s['date'], 'from' => $s['from'], 'to' => $s['to'], 'label' => $s['label']];
            }
            if ($out['slots'] === []) {
                $out['reason'] = $this->settings->atelierRules() === [] ? 'no_atelier_rules' : 'no_presence';
            }

            return Response::json($out);
        }

        $postal = trim($request->string('postal_code'));
        $out['in_zone'] = $postal === '' || $this->settings->inZone($postal);
        if ($postal === '' || !$out['in_zone']) {
            $out['reason'] = $postal === '' ? 'need_address' : 'out_of_zone';

            return Response::json($out);
        }
        $point = $this->point($request->string('street'), $request->string('number'), $postal, $request->string('city'));
        $out['located'] = $point->hasCoordinates();
        foreach ($this->tours->openSlots($point, count($sizes), (float) $quote['m2'], 'pickup', null, 8) as $t) {
            $out['slots'][] = ['type' => 'tour', 'tour_id' => $t['tour_id'], 'date' => $t['date'], 'from' => $t['from'], 'to' => $t['to'], 'label' => $t['label']];
        }
        if ($out['slots'] === []) {
            $out['reason'] = $this->settings->tourRules() === [] ? 'no_rules' : ($this->tours->openTourCount() === 0 ? 'no_open_tours' : 'full');
        }

        return Response::json($out);
    }

    /**
     * GET /api/site/tapis/etat
     *
     * Ce que le site peut proposer (tournées ouvertes, créneaux de dépôt
     * couverts) et pourquoi il n'y a rien : pour « Tester la liaison ».
     */
    public function rugStatus(Request $request): Response
    {
        if (($denied = $this->deny($request)) !== null) {
            return $denied;
        }
        if (!RugService::enabled($this->db)) {
            return Response::json(['enabled' => false, 'warnings' => ['Les demandes de tapis ne sont pas ouvertes : importez la migration 023 sur la plateforme.']]);
        }

        return Response::json(['enabled' => true] + $this->tours->siteStatus());
    }

    /**
     * POST /api/site/tapis
     * {customer{first_name,last_name,email,phone,company_name}, mode,
     *  address{street,number,postal_code,city}, rugs[{length,width,note}],
     *  tour_id (domicile) | slot{date,from,to} (atelier), notes, source_page}
     */
    public function rugCreate(Request $request): Response
    {
        if (($denied = $this->deny($request)) !== null) {
            return $denied;
        }
        if (!RugService::enabled($this->db)) {
            return Response::json(['error' => 'disabled', 'message' => 'Les demandes de tapis ne sont pas encore ouvertes.'], 503);
        }
        $in = $request->all();
        $mode = ($in['mode'] ?? 'home') === 'atelier' ? 'atelier' : 'home';
        $tourId = (int) ($in['tour_id'] ?? 0);
        if ($mode === 'home' && $tourId > 0) {
            // La tournée choisie doit encore avoir la place pour ce client.
            $sizes = [];
            foreach ((array) ($in['rugs'] ?? []) as $r) {
                $sizes[] = [(int) ($r['length'] ?? 0), (int) ($r['width'] ?? 0)];
            }
            $a = (array) ($in['address'] ?? []);
            $point = $this->point((string) ($a['street'] ?? ''), (string) ($a['number'] ?? ''), (string) ($a['postal_code'] ?? ''), (string) ($a['city'] ?? ''));
            $m2 = $this->rugs->pricing()->order($sizes, 'home')['m2'];
            $open = array_column($this->tours->openSlots($point, max(1, count($sizes)), (float) $m2, 'pickup', null, 40), 'tour_id');
            if (!in_array($tourId, $open, true)) {
                return Response::json(['error' => 'slot_full', 'message' => 'Ce passage vient d\'être complet : choisissez-en un autre.'], 409);
            }
        }
        $data = [
            'mode' => $mode,
            'customer' => (array) ($in['customer'] ?? []),
            'address' => (array) ($in['address'] ?? []),
            'rugs' => (array) ($in['rugs'] ?? []),
            'tour_id' => $mode === 'home' ? $tourId : 0,
            'slot' => $mode === 'atelier' ? (array) ($in['slot'] ?? []) : [],
            'notes' => (string) ($in['notes'] ?? ''),
            'source' => 'site',
            'source_page' => (string) ($in['source_page'] ?? ''),
        ];
        try {
            $id = $this->rugs->create($data);
        } catch (ValidationException $e) {
            return Response::json(['error' => 'validation', 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }
        $o = $this->rugs->find($id);

        return Response::json([
            'ok' => true,
            'order_id' => $id,
            'total_cents' => (int) ($o['total_cents'] ?? 0),
            'manage_url' => $this->appUrl . '/tapis/' . ($o['manage_token'] ?? ''),
        ], 201);
    }

    /**
     * POST /api/site/demandes
     * {kind: quote|terrace|callback, service_id | service_slug | service_hint, title, message,
     *  details[[libellé, valeur]], estimate_cents, customer{first_name,
     *  last_name, company_name, vat_number, email, phone},
     *  address{street,number,postal_code,city}, city, source_page,
     *  photos[{name, data (base64)}]}
     */
    public function requestCreate(Request $request): Response
    {
        if (($denied = $this->deny($request)) !== null) {
            return $denied;
        }
        $in = $request->all();
        $files = [];
        try {
            foreach (array_slice((array) ($in['photos'] ?? []), 0, self::MAX_PHOTOS) as $photo) {
                $raw = is_array($photo) ? (string) ($photo['data'] ?? '') : (string) $photo;
                $raw = (string) preg_replace('/^data:[^,]*,/', '', $raw);
                if ($raw === '' || strlen($raw) > (int) (self::MAX_PHOTO_BYTES * 1.4)) {
                    continue;
                }
                $bin = base64_decode($raw, true);
                if ($bin === false || $bin === '') {
                    continue;
                }
                $tmp = tempnam(sys_get_temp_dir(), 'knreq');
                if ($tmp === false) {
                    continue;
                }
                file_put_contents($tmp, $bin);
                $files[] = $tmp;
            }
            $data = [
                'kind' => (string) ($in['kind'] ?? 'quote'),
                'service_id' => $this->resolveService($in),
                'title' => (string) ($in['title'] ?? ''),
                'message' => (string) ($in['message'] ?? ''),
                'details' => (array) ($in['details'] ?? []),
                'estimate_cents' => (int) ($in['estimate_cents'] ?? 0),
                'pricing' => $in['pricing'] ?? null,
                'customer' => (array) ($in['customer'] ?? []),
                'address' => (array) ($in['address'] ?? []),
                'city' => (string) ($in['city'] ?? ''),
                'source' => 'site',
                'source_page' => (string) ($in['source_page'] ?? ''),
            ];
            try {
                $id = $this->requests->create($data, null, $files);
            } catch (ValidationException $e) {
                return Response::json(['error' => 'validation', 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
            } catch (\RuntimeException $e) {
                // Migration pas encore importée : le site garde le message et réessaie.
                return Response::json(['error' => 'unavailable', 'message' => $e->getMessage()], 503);
            }
        } finally {
            foreach ($files as $f) {
                @unlink($f);
            }
        }
        $this->notifications->triggerEntity('request', 'request_received', $id);
        $this->team?->notify($id);

        return Response::json(['ok' => true, 'request_id' => $id], 201);
    }

    /**
     * « 300x200, 150 x 100 » → [[300, 200], [150, 100]] (au plus 20 tapis).
     *
     * @return list<array{0:int, 1:int}>
     */
    public static function parseSizes(string $raw): array
    {
        $out = [];
        foreach (preg_split('/[,;]+/', $raw) ?: [] as $part) {
            if (preg_match('/^\s*(\d{2,4})\s*[x×*]\s*(\d{2,4})\s*$/u', $part, $m) === 1) {
                $l = (int) $m[1];
                $w = (int) $m[2];
                if ($l >= 20 && $w >= 20 && $l <= 2000 && $w <= 2000) {
                    $out[] = [max($l, $w), min($l, $w)];
                }
            }
            if (count($out) >= 20) {
                break;
            }
        }

        return $out;
    }

    /**
     * Service visé par une demande du site : service_id, sinon service_slug
     * (un slug ou une liste, le premier service actif trouvé), sinon
     * service_hint (mots cherchés dans le nom ou le slug, ex. « camping »).
     * 0 si rien ne correspond : la demande est créée sans service.
     */
    private function resolveService(array $in): int
    {
        $id = (int) ($in['service_id'] ?? 0);
        if ($id > 0) {
            return $id;
        }
        foreach ((array) ($in['service_slug'] ?? []) as $slug) {
            $slug = trim((string) $slug);
            if ($slug === '') {
                continue;
            }
            $found = (int) ($this->db->scalar('SELECT id FROM services WHERE slug = :s AND is_active = 1 ORDER BY id LIMIT 1', ['s' => $slug]) ?? 0);
            if ($found > 0) {
                return $found;
            }
        }
        foreach ((array) ($in['service_hint'] ?? []) as $hint) {
            $hint = trim((string) $hint);
            if (mb_strlen($hint) < 3) {
                continue;
            }
            $like = '%' . addcslashes($hint, '%_\\') . '%';
            $found = (int) ($this->db->scalar(
                'SELECT id FROM services WHERE is_active = 1 AND (name LIKE :n OR slug LIKE :s) ORDER BY sort_order, id LIMIT 1',
                ['n' => $like, 's' => $like]
            ) ?? 0);
            if ($found > 0) {
                return $found;
            }
        }

        return 0;
    }

    private function point(string $street, string $number, string $postal, string $city): GeoPoint
    {
        $coords = null;
        if ($this->geocoder !== null && trim($street) !== '') {
            try {
                $coords = $this->geocoder->geocode($street, $number, $postal, $city);
            } catch (\Throwable) {
                $coords = null;
            }
        }

        return new GeoPoint($coords['lat'] ?? null, $coords['lng'] ?? null, trim($postal) ?: null);
    }

    /** Refuse un appel non signé, mal signé ou trop ancien. */
    private function deny(Request $request): ?Response
    {
        $secret = $this->settings->string('site.api_secret', '');
        if (strlen($secret) < 32) {
            return Response::json(['error' => 'not_configured', 'message' => 'Clé du site non configurée.'], 503);
        }
        $time = (int) ($request->header('x-keepnew-time') ?? 0);
        $sig = strtolower(trim((string) $request->header('x-keepnew-signature', '')));
        if ($time <= 0 || $sig === '' || abs(time() - $time) > self::MAX_SKEW) {
            return Response::json(['error' => 'unauthorized'], 401);
        }
        $expected = self::sign($secret, $time, $request->method(), $request->path(), $request->queryParams(), $request->method() === 'GET' ? '' : $request->rawBody());
        if (!hash_equals($expected, $sig)) {
            return Response::json(['error' => 'unauthorized'], 401);
        }

        return null;
    }
}
