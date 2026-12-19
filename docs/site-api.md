# API du site keepnew.be → plateforme de réservation

Le site keepnew.be envoie ses demandes à la plateforme par cette API :
tapis, terrasse, devis sur mesure (caravane, polissage…) et « être rappelé ».
Les appels partent **du serveur du site** (PHP), jamais du navigateur du
visiteur : la clé ne doit pas apparaître dans le code de la page.

- Adresse : `https://<plateforme>/api/site`
- Clé partagée : admin → Tapis → Réglages → « Liaison avec le site »
  (administrateur seulement ; le bouton « Créer une nouvelle clé » invalide
  l'ancienne).

## Signature

Chaque appel porte deux en-têtes :

| En-tête | Valeur |
|---|---|
| `X-Keepnew-Time` | horodatage Unix en secondes (écart toléré : 5 minutes) |
| `X-Keepnew-Signature` | `hex(HMAC-SHA256(clé, temps + "\n" + MÉTHODE + "\n" + chemin + "\n" + requête + "\n" + corps))` |

- `chemin` : par exemple `/api/site/tapis/creneaux` (sans le domaine).
- `requête` : les paramètres d'URL triés par nom, encodés comme
  `http_build_query($params, '', '&', PHP_QUERY_RFC3986)` ; vide s'il n'y en a pas.
- `corps` : le JSON brut envoyé (vide pour un GET).

Réponses en JSON. Erreurs : `401` signature absente, fausse ou trop ancienne ;
`422` données incomplètes (`errors` détaille chaque champ) ; `409` passage
complet entre-temps ; `503` clé non configurée ou tapis pas encore ouverts.

## Points d'entrée

### `GET /tapis/tarifs`
Paliers de prix au m², minimums, remise atelier, zone desservie. Pour garder
le simulateur du site aligné sur les prix de la plateforme.

### `GET /tapis/creneaux`
Paramètres : `mode` (`home` ou `atelier`), `rugs` (`300x200,150x100`, en cm),
et pour le domicile `street`, `number`, `postal_code`, `city`.

Renvoie `quote` (prix de chaque tapis, minimum, remise, total en centimes),
`in_zone` et `slots` :
- domicile : tournées qui ont encore la place pour ce client, trajet compris
  (`type: "tour"`, `tour_id`, `date`, `from`, `to`, `label`) ;
- atelier : créneaux de dépôt où quelqu'un est présent
  (`type: "slot"`, `date`, `from`, `to`, `label`).

### `POST /tapis`
```json
{
  "mode": "home",
  "customer": {"first_name": "", "last_name": "", "email": "", "phone": "", "company_name": ""},
  "address": {"street": "", "number": "", "postal_code": "", "city": ""},
  "rugs": [{"length": 300, "width": 200, "note": "tache de vin"}],
  "tour_id": 12,
  "notes": "",
  "source_page": "/nettoyage-tapis"
}
```
En mode `atelier`, remplacer `tour_id` par `"slot": {"date": "2027-01-04", "from": "10:00", "to": "11:30"}`.
Sans passage choisi, la demande arrive « à rappeler ». Réponse `201` :
`order_id`, `total_cents` et `manage_url` (page de suivi du client). Le client
reçoit l'e-mail de confirmation envoyé par la plateforme (Brevo).

### `POST /demandes`
```json
{
  "kind": "terrace",
  "service_id": null,
  "title": "Nettoyage de terrasse",
  "message": "Texte libre du client",
  "details": [["Surface", "35 m²"], ["Matériau", "Pierre bleue"]],
  "estimate_cents": 34900,
  "customer": {"first_name": "", "last_name": "", "company_name": "", "vat_number": "", "email": "", "phone": ""},
  "address": {"street": "", "number": "", "postal_code": "", "city": ""},
  "city": "4000 Liège",
  "source_page": "/terrasse",
  "photos": [{"name": "terrasse.jpg", "data": "<base64>"}]
}
```
`kind` : `terrace`, `quote` (formulaires sur mesure : caravane, polissage…) ou
`callback`. Au plus 5 photos (8 Mo chacune). Réponse `201` : `request_id`. Si
un e-mail est donné, le client reçoit « Demande bien reçue ».

## Client PHP prêt à l'emploi (côté site)

```php
final class KeepnewBooking
{
    public function __construct(private string $base, private string $secret) {}

    public function get(string $path, array $query = []): array
    {
        return $this->call('GET', $path, $query, '');
    }

    public function post(string $path, array $body): array
    {
        return $this->call('POST', $path, [], json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    private function call(string $method, string $path, array $query, string $body): array
    {
        $full = parse_url($this->base, PHP_URL_PATH) . $path;   // /api/site/...
        ksort($query);
        $qs = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $t = time();
        $sig = hash_hmac('sha256', $t . "\n" . $method . "\n" . $full . "\n" . $qs . "\n" . $body, $this->secret);
        $ch = curl_init($this->base . $path . ($qs !== '' ? '?' . $qs : ''));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Keepnew-Time: ' . $t, 'X-Keepnew-Signature: ' . $sig],
        ]);
        if ($body !== '') {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $out = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

        return ['status' => $code, 'data' => json_decode((string) $out, true) ?? []];
    }
}

// $api = new KeepnewBooking('https://reservation.keepnew.be/api/site', KEEPNEW_SITE_KEY);
// $slots = $api->get('/tapis/creneaux', ['mode' => 'home', 'rugs' => '300x200', 'postal_code' => '4000', 'street' => 'Rue…', 'city' => 'Liège']);
```
