<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;

/**
 * Le protocole « Web Push », sans bibliothèque : ce que le navigateur attend
 * pour accepter une notification.
 *
 *  - le contenu est chiffré pour l'appareil (RFC 8291, aes128gcm) : Apple et
 *    Google le transportent sans pouvoir le lire ;
 *  - chaque envoi est signé avec la clé de la plateforme (VAPID, RFC 8292),
 *    créée toute seule au premier usage et rangée dans les réglages.
 */
final class WebPush
{
    /** Taille d'enregistrement annoncée : tout le message tient dans un seul. */
    private const RECORD = 4096;

    /** En-tête d'une clé publique P-256 au format SPKI. */
    private const SPKI = '3059301306072a8648ce3d020106082a8648ce3d030107034200';

    /** @var array{public:string, private:string}|null */
    private ?array $keys = null;

    /** @var array<string, string> jeton signé par service */
    private array $tokens = [];

    public function __construct(private readonly Database $db, private readonly string $appUrl)
    {
    }

    /**
     * Clé publique donnée au navigateur (base64url, 65 octets).
     */
    public function publicKey(): string
    {
        return $this->keys()['public'];
    }

    /**
     * La requête à envoyer au service de l'appareil.
     *
     * @param array{endpoint:string, p256dh:string, auth:string} $device
     * @return array{url:string, headers:list<string>, body:string}
     */
    public function message(array $device, string $payload, string $topic, int $ttl): array
    {
        $body = self::encrypt($payload, self::decode($device['p256dh']), self::decode($device['auth']));

        return [
            'url' => $device['endpoint'],
            'headers' => [
                'Content-Type: application/octet-stream',
                'Content-Encoding: aes128gcm',
                'Content-Length: ' . strlen($body),
                'TTL: ' . $ttl,
                'Urgency: high',
                // 32 caractères au plus : une nouvelle version remplace celle
                // que le téléphone, éteint, n'a pas encore reçue.
                'Topic: ' . substr(self::encode(hash('sha256', $topic, true)), 0, 32),
                'Authorization: ' . $this->authorization($device['endpoint']),
            ],
            'body' => $body,
        ];
    }

    /**
     * Services des navigateurs : rien ne part ailleurs, même si un navigateur
     * trafiqué donne une autre adresse.
     */
    public static function knownService(string $endpoint): bool
    {
        $p = parse_url($endpoint);
        $host = strtolower((string) ($p['host'] ?? ''));

        return strlen($endpoint) <= 1000 && ($p['scheme'] ?? '') === 'https' && !isset($p['port']) && !isset($p['user'])
            && preg_match('/^(fcm\.googleapis\.com|([a-z0-9-]+\.)*push\.services\.mozilla\.com|([a-z0-9-]+\.)*push\.apple\.com|([a-z0-9-]+\.)*notify\.windows\.com)$/', $host) === 1;
    }

    /** Les clés données par le navigateur ont-elles la bonne forme ? */
    public static function validKeys(string $p256dh, string $auth): bool
    {
        $k = self::decode($p256dh);

        return strlen($k) === 65 && $k[0] === "\x04" && strlen(self::decode($auth)) === 16
            && openssl_pkey_get_public(self::publicPem($k)) !== false;
    }

    /**
     * Chiffrement RFC 8291. Les deux derniers paramètres ne servent qu'aux
     * tests (exemple officiel de la norme).
     */
    public static function encrypt(string $payload, string $deviceKey, string $auth, ?\OpenSSLAsymmetricKey $own = null, ?string $salt = null): string
    {
        $own ??= self::newKey();
        $salt ??= random_bytes(16);
        $ownPublic = self::rawPublic($own);
        $shared = openssl_pkey_derive(self::publicPem($deviceKey), $own, 32);
        if ($shared === false) {
            throw new \RuntimeException('Clé de l\'appareil illisible.');
        }
        $ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . $deviceKey . $ownPublic, $auth);
        $key = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
        $nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
        $tag = '';
        $cipher = openssl_encrypt($payload . "\x02", 'aes-128-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($cipher === false) {
            throw new \RuntimeException('Chiffrement impossible.');
        }

        return $salt . pack('N', self::RECORD) . chr(strlen($ownPublic)) . $ownPublic . $cipher . $tag;
    }

    /** « vapid t=…, k=… » : jeton valable 12 h, un par service. */
    private function authorization(string $endpoint): string
    {
        $audience = 'https://' . parse_url($endpoint, PHP_URL_HOST);
        $this->tokens[$audience] ??= $this->jwt($audience, time() + 43200);

        return 'vapid t=' . $this->tokens[$audience] . ', k=' . $this->publicKey();
    }

    private function jwt(string $audience, int $expires): string
    {
        $host = parse_url($this->appUrl, PHP_URL_HOST) ?: 'booking.keepnew.be';
        $head = self::encode('{"typ":"JWT","alg":"ES256"}');
        $claims = self::encode((string) json_encode(['aud' => $audience, 'exp' => $expires, 'sub' => 'https://' . $host], JSON_UNESCAPED_SLASHES));
        $der = '';
        if (!openssl_sign($head . '.' . $claims, $der, $this->keys()['private'], OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Signature impossible.');
        }

        return $head . '.' . $claims . '.' . self::encode(self::rawSignature($der));
    }

    /** Signature DER (deux entiers) → 64 octets attendus par le jeton. */
    private static function rawSignature(string $der): string
    {
        $at = 2;
        $out = '';
        for ($i = 0; $i < 2; $i++) {
            $len = ord($der[$at + 1]);
            $out .= str_pad(ltrim(substr($der, $at + 2, $len), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $len;
        }

        return $out;
    }

    /** @return array{public:string, private:string} */
    private function keys(): array
    {
        if ($this->keys !== null) {
            return $this->keys;
        }
        $read = fn (): ?string => ($v = $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'push.vapid_private'")) !== null && $v !== '' ? (string) $v : null;
        $pem = $read();
        if ($pem === null) {
            openssl_pkey_export(self::newKey(), $pem);
            // Deux activations au même moment : la première clé enregistrée
            // gagne, sinon les appareils de l'autre ne recevraient rien.
            $this->db->run(
                "INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label, is_secret)
                 VALUES ('push.vapid_private', :v, 'string', 'system', 'Clé des notifications sur le téléphone (ne pas modifier)', 1)",
                ['v' => $pem],
            );
            $pem = $read() ?? $pem;
        }
        $key = openssl_pkey_get_private((string) $pem);
        if ($key === false) {
            throw new \RuntimeException('Clé des notifications illisible.');
        }

        return $this->keys = ['private' => (string) $pem, 'public' => self::encode(self::rawPublic($key))];
    }

    private static function newKey(): \OpenSSLAsymmetricKey
    {
        $key = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        if ($key === false) {
            throw new \RuntimeException('OpenSSL ne peut pas créer de clé.');
        }

        return $key;
    }

    private static function rawPublic(\OpenSSLAsymmetricKey $key): string
    {
        $ec = openssl_pkey_get_details($key)['ec'];

        return "\x04" . str_pad($ec['x'], 32, "\0", STR_PAD_LEFT) . str_pad($ec['y'], 32, "\0", STR_PAD_LEFT);
    }

    private static function publicPem(string $raw): string
    {
        return "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode(hex2bin(self::SPKI) . $raw), 64, "\n") . "-----END PUBLIC KEY-----\n";
    }

    public static function encode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    public static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), false);
    }
}
