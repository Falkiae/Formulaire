<?php

declare(strict_types=1);

namespace Keepnew\Social;

use Keepnew\Core\Database;

/**
 * Les 3 derniers posts Instagram de Keepnew, pour l'écran de fin du formulaire.
 *
 * La tâche planifiée demande les posts à Instagram (API « Instagram avec
 * connexion Instagram ») toutes les 6 heures et garde une copie des images
 * dans public/uploads/instagram : le formulaire n'appelle jamais Instagram,
 * donc ni script ni cookie de Meta chez le client, et les adresses d'images
 * d'Instagram (qui expirent) ne sont jamais montrées.
 *
 * La clé d'accès vaut 60 jours ; elle est renouvelée chaque semaine, ce qui
 * remet ses 60 jours à zéro. Si Instagram ne répond pas, les posts déjà
 * récupérés restent affichés (sinon les photos des Réglages).
 */
final class InstagramFeed
{
    public const KEY_TOKEN = 'instagram.access_token';
    private const KEY_FEED = 'instagram.feed';
    private const KEY_SYNCED = 'instagram.synced_at';
    private const KEY_ERROR = 'instagram.last_error';
    private const KEY_REFRESHED = 'instagram.token_refreshed_at';
    private const KEY_EXPIRES = 'instagram.token_expires_at';

    public const COUNT = 3;
    private const SYNC_EVERY_HOURS = 6;
    private const REFRESH_EVERY_DAYS = 7;
    private const TOKEN_DAYS = 60;
    private const MAX_IMAGE_BYTES = 8_000_000;
    private const API = 'https://graph.instagram.com';

    /** @var callable(string):array{status:int, body:string} */
    private $http;

    /**
     * @param string $uploadDir public/uploads (les images vont dans instagram/)
     * @param (callable(string):array{status:int, body:string})|null $http GET d'une adresse (remplacé dans les tests)
     */
    public function __construct(
        private readonly Database $db,
        private readonly string $uploadDir,
        ?callable $http = null,
    ) {
        $this->http = $http ?? self::curlGet(...);
    }

    public function enabled(): bool
    {
        return $this->get(self::KEY_TOKEN) !== '';
    }

    /** Une synchro est due (jamais faite, ou plus vieille que 6 heures). */
    public function due(?\DateTimeImmutable $now = null): bool
    {
        if (!$this->enabled()) {
            return false;
        }
        $last = $this->get(self::KEY_SYNCED);
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

        return $last === '' || $this->date($last) <= $now->modify('-' . self::SYNC_EVERY_HOURS . ' hours');
    }

    /** Nouvelle clé collée dans les Réglages : elle vaut 60 jours à partir de maintenant. */
    public function tokenSaved(?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $this->set(self::KEY_REFRESHED, $now->format('Y-m-d H:i:s'));
        $this->set(self::KEY_EXPIRES, $now->modify('+' . self::TOKEN_DAYS . ' days')->format('Y-m-d H:i:s'));
        $this->set(self::KEY_ERROR, '');
        $this->set(self::KEY_SYNCED, '');
    }

    /**
     * Renouvelle la clé si besoin, récupère les derniers posts et leurs images.
     *
     * @return array{posts:int, error:?string}
     */
    public function sync(?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $token = $this->get(self::KEY_TOKEN);
        if ($token === '') {
            return ['posts' => 0, 'error' => null];
        }
        $this->set(self::KEY_SYNCED, $now->format('Y-m-d H:i:s'));

        try {
            $token = $this->refreshIfDue($token, $now);
            $media = $this->api('/me/media?fields=id,media_type,media_url,thumbnail_url,permalink,timestamp&limit=12&access_token=' . rawurlencode($token));
            $posts = [];
            foreach ((array) ($media['data'] ?? []) as $m) {
                if (count($posts) >= self::COUNT) {
                    break;
                }
                $post = $this->keep(is_array($m) ? $m : []);
                if ($post !== null) {
                    $posts[] = $post;
                }
            }
            if ($posts === []) {
                throw new \RuntimeException('aucune photo trouvée sur le compte.');
            }
            $this->cleanUp(array_column($posts, 'image'));
            $this->set(self::KEY_FEED, json_encode($posts, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $this->set(self::KEY_ERROR, '');

            return ['posts' => count($posts), 'error' => null];
        } catch (\Throwable $e) {
            $msg = mb_substr($e->getMessage(), 0, 300);
            $this->set(self::KEY_ERROR, $now->format('Y-m-d H:i:s') . ' ' . $msg);

            return ['posts' => 0, 'error' => $msg];
        }
    }

    /**
     * Posts à montrer, images présentes sur le disque uniquement.
     *
     * @return list<array{image:string, url:string}>
     */
    public function posts(): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $feed = json_decode($this->get(self::KEY_FEED), true);
        $out = [];
        foreach (is_array($feed) ? $feed : [] as $p) {
            if (!is_array($p) || !is_string($p['image'] ?? null) || !is_string($p['url'] ?? null)) {
                continue;
            }
            if (!preg_match('#^instagram/[A-Za-z0-9_]+\.(jpg|png|webp)$#', $p['image']) || !is_file($this->uploadDir . '/' . $p['image'])) {
                continue;
            }
            $out[] = ['image' => $p['image'], 'url' => $p['url']];
        }

        return array_slice($out, 0, self::COUNT);
    }

    /**
     * Ligne d'état pour les Réglages.
     *
     * @return array{ok:bool, text:string}|null
     */
    public function status(): ?array
    {
        if (!$this->enabled()) {
            return null;
        }
        $fmt = static fn (string $d): string => (new \DateTimeImmutable($d, new \DateTimeZone('UTC')))
            ->setTimezone(new \DateTimeZone('Europe/Brussels'))->format('d/m/Y à H:i');
        $error = $this->get(self::KEY_ERROR);
        $synced = $this->get(self::KEY_SYNCED);
        $expires = $this->get(self::KEY_EXPIRES);
        $n = count($this->posts());
        if ($error !== '') {
            $when = substr($error, 0, 19);
            $text = 'Dernière tentative le ' . $fmt($when) . ' : ' . trim(substr($error, 19))
                . ($n > 1 ? " Les {$n} posts déjà récupérés restent affichés." : ($n === 1 ? ' Le post déjà récupéré reste affiché.' : ''));

            return ['ok' => false, 'text' => $text];
        }
        if ($synced === '') {
            return ['ok' => true, 'text' => 'Clé enregistrée : les posts arrivent au prochain passage de la tâche planifiée.'];
        }
        $text = "{$n} post" . ($n > 1 ? 's' : '') . ' affiché' . ($n > 1 ? 's' : '') . ' · mis à jour le ' . $fmt($synced);
        if ($expires !== '') {
            $text .= ' · clé renouvelée automatiquement (valable jusqu\'au ' . substr($fmt($expires), 0, 10) . ')';
        }

        return ['ok' => true, 'text' => $text];
    }

    /** Renouvelle la clé une fois par semaine (une clé de moins de 24 h ne peut pas l'être). */
    private function refreshIfDue(string $token, \DateTimeImmutable $now): string
    {
        $refreshed = $this->get(self::KEY_REFRESHED);
        if ($refreshed !== '' && $this->date($refreshed) > $now->modify('-' . self::REFRESH_EVERY_DAYS . ' days')) {
            return $token;
        }
        try {
            $r = $this->api('/refresh_access_token?grant_type=ig_refresh_token&access_token=' . rawurlencode($token));
        } catch (\RuntimeException $e) {
            // On garde la clé actuelle : elle peut encore servir quelques jours.
            return $token;
        }
        $new = (string) ($r['access_token'] ?? '');
        if ($new === '') {
            return $token;
        }
        $days = max(1, (int) floor(((int) ($r['expires_in'] ?? self::TOKEN_DAYS * 86400)) / 86400));
        $this->set(self::KEY_TOKEN, $new);
        $this->set(self::KEY_REFRESHED, $now->format('Y-m-d H:i:s'));
        $this->set(self::KEY_EXPIRES, $now->modify("+{$days} days")->format('Y-m-d H:i:s'));

        return $new;
    }

    /**
     * Un post gardé : sa photo copiée chez nous et son lien.
     *
     * @param array<string, mixed> $m
     * @return array{image:string, url:string}|null
     */
    private function keep(array $m): ?array
    {
        $id = preg_replace('/\D/', '', (string) ($m['id'] ?? ''));
        $permalink = (string) ($m['permalink'] ?? '');
        $type = (string) ($m['media_type'] ?? '');
        $src = (string) ($type === 'VIDEO' ? ($m['thumbnail_url'] ?? '') : ($m['media_url'] ?? ''));
        if ($id === '' || !preg_match('#^https://(www\.)?instagram\.com/[A-Za-z0-9_./?=&-]+$#', $permalink) || !self::isInstagramCdn($src)) {
            return null;
        }
        $res = ($this->http)($src);
        $body = $res['body'];
        if ($res['status'] !== 200 || $body === '' || strlen($body) > self::MAX_IMAGE_BYTES) {
            return null;
        }
        $info = @getimagesizefromstring($body);
        $ext = match ($info['mime'] ?? '') {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => null,
        };
        if ($ext === null) {
            return null;
        }
        $dir = $this->uploadDir . '/instagram';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('impossible de créer le dossier uploads/instagram.');
        }
        $rel = "instagram/{$id}.{$ext}";
        if (@file_put_contents($this->uploadDir . '/' . $rel, $body) === false) {
            throw new \RuntimeException('impossible d\'enregistrer une image dans uploads/instagram.');
        }

        return ['image' => $rel, 'url' => $permalink];
    }

    /** Les images d'Instagram viennent de ses serveurs : rien d'autre n'est téléchargé. */
    private static function isInstagramCdn(string $url): bool
    {
        $p = parse_url($url);
        if (($p['scheme'] ?? '') !== 'https' || !isset($p['host'])) {
            return false;
        }
        $host = strtolower($p['host']);

        return str_ends_with($host, '.cdninstagram.com') || str_ends_with($host, '.fbcdn.net');
    }

    /** @param list<string> $keep */
    private function cleanUp(array $keep): void
    {
        foreach (glob($this->uploadDir . '/instagram/*') ?: [] as $file) {
            if (!in_array('instagram/' . basename($file), $keep, true)) {
                @unlink($file);
            }
        }
    }

    /** @return array<string, mixed> */
    private function api(string $path): array
    {
        $res = ($this->http)(self::API . $path);
        $data = json_decode($res['body'], true);
        if (!is_array($data)) {
            throw new \RuntimeException($res['status'] === 0
                ? 'Instagram est injoignable pour le moment, nouvel essai dans 6 heures.'
                : 'Instagram ne répond pas (code ' . $res['status'] . ').');
        }
        if (isset($data['error'])) {
            $code = (int) ($data['error']['code'] ?? 0);
            if ($code === 190) {
                throw new \RuntimeException($this->invalidKeyMessage((string) ($data['error']['message'] ?? '')));
            }
            throw new \RuntimeException('Instagram refuse la demande : ' . mb_substr((string) ($data['error']['message'] ?? 'erreur inconnue'), 0, 200));
        }

        return $data;
    }

    /**
     * Clé refusée : dit ce qui a été collé, d'après sa forme (sans jamais l'afficher).
     */
    private function invalidKeyMessage(string $instagramSays): string
    {
        $token = $this->get(self::KEY_TOKEN);
        $said = $instagramSays !== '' ? ' (Instagram : « ' . mb_substr($instagramSays, 0, 120) . ' »)' : '';
        if (preg_match('/^\d+$/', $token)) {
            return 'la valeur collée est un numéro (identifiant de l\'app), pas la clé d\'accès. Copiez le long texte donné par « Générer le token ».' . $said;
        }
        if (preg_match('/^[0-9a-f]{32}$/i', $token)) {
            return 'la valeur collée ressemble à la « clé secrète de l\'app », pas à la clé d\'accès. Copiez le long texte donné par « Générer le token ».' . $said;
        }
        if (str_starts_with($token, 'EAA')) {
            return 'c\'est une clé Facebook, pas une clé Instagram. Générez-la dans « Configuration de l\'API avec connexion Instagram » (elle commence par « IG »).' . $said;
        }
        if (strlen($token) < 100) {
            return 'la clé collée semble incomplète (trop courte). Recopiez-la en entier.' . $said;
        }
        if (stripos($instagramSays, 'expired') !== false || stripos($instagramSays, 'session') !== false) {
            return 'la clé a expiré ou a été révoquée : générez-en une nouvelle et collez-la ici.' . $said;
        }

        return 'Instagram refuse la clé : générez-en une nouvelle et collez-la ici.' . $said;
    }

    /** @return array{status:int, body:string} */
    private static function curlGet(string $url): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_MAXFILESIZE => self::MAX_IMAGE_BYTES,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        return ['status' => $status, 'body' => is_string($body) ? $body : ''];
    }

    private function date(string $s): \DateTimeImmutable
    {
        return new \DateTimeImmutable($s, new \DateTimeZone('UTC'));
    }

    private function get(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    private function set(string $key, string $value): void
    {
        $this->db->run(
            "INSERT INTO settings (`key`, `value`, value_type, `group`, label)
             VALUES (:k, :v, 'string', 'system', 'Instagram (écran de fin)')
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['k' => $key, 'v' => $value],
        );
    }
}
