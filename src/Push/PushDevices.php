<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Qui reçoit des notifications, sur quels appareils, et ce que chacun a coupé.
 */
final class PushDevices
{
    /** Cookie qui reconnaît ce téléphone ou cet ordinateur. */
    public const COOKIE = 'kn_appareil';

    public function __construct(private readonly Database $db)
    {
    }

    /** Migration 034 importée ? Sinon, rien ne s'affiche et rien ne part. */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'push_devices', 'endpoint');
    }

    public function hasAny(): bool
    {
        return self::enabled($this->db) && $this->db->scalar("SELECT 1 FROM push_devices WHERE status = 'on' LIMIT 1") !== null;
    }

    /** Quelqu'un à prévenir ? Avec la cloche, toujours ; sans elle, dès qu'un appareil est activé. */
    public function watching(): bool
    {
        return self::enabled($this->db) && (Bell::enabled($this->db) || $this->hasAny());
    }

    /**
     * Enregistre cet appareil pour cette personne. Un appareil n'est qu'à une
     * personne : la dernière qui l'active.
     *
     * @param string $token cookie de l'appareil, '' s'il n'en a pas encore
     * @return array{id:int, token:string}
     */
    public function subscribe(int $userId, string $token, string $endpoint, string $p256dh, string $auth, string $label): array
    {
        if (!WebPush::knownService($endpoint) || !WebPush::validKeys($p256dh, $auth)) {
            throw new \DomainException('Ce navigateur ne permet pas les notifications.');
        }
        if (preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            $token = bin2hex(random_bytes(16));
        }
        $hash = hash('sha256', $endpoint);
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');

        return $this->db->transaction(function (Database $db) use ($userId, $token, $endpoint, $hash, $p256dh, $auth, $label, $now): array {
            // Le navigateur a changé d'adresse : l'ancienne ne sert plus.
            $db->run('DELETE FROM push_devices WHERE token = :t AND endpoint_hash <> :h', ['t' => $token, 'h' => $hash]);
            $db->run(
                "INSERT INTO push_devices (user_id, token, endpoint, endpoint_hash, p256dh, auth, label, status, created_at)
                 VALUES (:u, :t, :e, :h, :p, :a, :l, 'on', :now)
                 ON DUPLICATE KEY UPDATE created_at = IF(user_id = VALUES(user_id) AND status = 'on', created_at, VALUES(created_at)),
                    user_id = VALUES(user_id), token = VALUES(token), p256dh = VALUES(p256dh), auth = VALUES(auth), label = VALUES(label), status = 'on'",
                ['u' => $userId, 't' => $token, 'e' => $endpoint, 'h' => $hash, 'p' => $p256dh, 'a' => $auth, 'l' => mb_substr($label, 0, 60), 'now' => $now],
            );

            return ['id' => (int) $db->scalar('SELECT id FROM push_devices WHERE endpoint_hash = :h', ['h' => $hash]), 'token' => $token];
        });
    }

    /**
     * « Retirer » : on garde la trace, sinon l'appareil se réactiverait tout
     * seul à la prochaine ouverture.
     */
    public function remove(int $userId, int $deviceId): void
    {
        $this->db->run("UPDATE push_devices SET status = 'removed' WHERE id = :id AND user_id = :u", ['id' => $deviceId, 'u' => $userId]);
    }

    /** Déconnexion : le téléphone ne reçoit plus rien pour cette personne. */
    public function forget(int $userId, string $token): void
    {
        if ($token !== '' && self::enabled($this->db)) {
            $this->db->run('DELETE FROM push_devices WHERE token = :t AND user_id = :u', ['t' => $token, 'u' => $userId]);
        }
    }

    /** Le service du navigateur dit que cet appareil n'existe plus. */
    public function gone(int $deviceId): void
    {
        $this->db->run("UPDATE push_devices SET status = 'gone' WHERE id = :id AND status = 'on'", ['id' => $deviceId]);
    }

    /** @return array<string, mixed>|null l'appareil d'où vient la page */
    public function current(int $userId, string $token): ?array
    {
        return preg_match('/^[0-9a-f]{32}$/', $token) === 1
            ? $this->db->selectOne('SELECT * FROM push_devices WHERE token = :t AND user_id = :u ORDER BY id DESC LIMIT 1', ['t' => $token, 'u' => $userId])
            : null;
    }

    /** @return list<array<string, mixed>> appareils actifs, le plus récent d'abord */
    public function of(int $userId): array
    {
        return $this->db->select("SELECT * FROM push_devices WHERE user_id = :u AND status = 'on' ORDER BY id DESC", ['u' => $userId]);
    }

    /** @return array{muted:list<string>, quiet:bool} */
    public function choices(int $userId): array
    {
        $r = $this->db->selectOne('SELECT muted, quiet FROM push_settings WHERE user_id = :u', ['u' => $userId]);

        return ['muted' => $r !== null && $r['muted'] !== '' ? explode(',', (string) $r['muted']) : [], 'quiet' => $r === null || (int) $r['quiet'] === 1];
    }

    /**
     * @param list<string> $shown familles présentes à l'écran
     * @param list<string> $on familles laissées allumées
     */
    public function choose(int $userId, array $shown, array $on, bool $quiet): void
    {
        // Ce qui n'était pas à l'écran garde son réglage.
        $muted = array_merge(array_diff($this->choices($userId)['muted'], $shown), array_diff($shown, $on));
        $muted = array_values(array_unique(array_intersect($muted, array_keys(Kinds::ALL))));
        $this->db->run(
            'INSERT INTO push_settings (user_id, muted, quiet) VALUES (:u, :m, :q) ON DUPLICATE KEY UPDATE muted = VALUES(muted), quiet = VALUES(quiet)',
            ['u' => $userId, 'm' => implode(',', $muted), 'q' => $quiet ? 1 : 0],
        );
    }

    /**
     * Ceux que cette famille concerne, par compte. « push » : leur téléphone
     * sonne (au moins un appareil, famille pas coupée). Les autres ne la
     * verront que dans la cloche ; sans cloche, ils ne sont pas dans la liste.
     *
     * @return array<int, array{quiet:bool, tech:int, push:bool}> (tech = fiche technicien, 0 sans)
     */
    public function listeners(string $kind): array
    {
        [$who] = Kinds::ALL[$kind];
        $bell = Bell::enabled($this->db);
        $out = [];
        foreach ($this->db->select(
            "SELECT u.id, t.id AS tech_id, s.muted, s.quiet,
                    EXISTS (SELECT 1 FROM push_devices d WHERE d.user_id = u.id AND d.status = 'on') AS has_device
               FROM users u
               LEFT JOIN technicians t ON t.user_id = u.id AND t.is_active = 1
               LEFT JOIN push_settings s ON s.user_id = u.id
              WHERE u.is_active = 1 AND " . (isset(Kinds::ROLES[$who]) ? "u.role IN ('" . implode("','", Kinds::ROLES[$who]) . "')" : 't.id IS NOT NULL') . '
              ORDER BY u.id',
        ) as $r) {
            $push = (int) $r['has_device'] === 1 && !in_array($kind, explode(',', (string) $r['muted']), true);
            if ($push || $bell) {
                $out[(int) $r['id']] = ['quiet' => $r['quiet'] === null || (int) $r['quiet'] === 1, 'tech' => (int) $r['tech_id'], 'push' => $push];
            }
        }

        return $out;
    }

    /**
     * L'équipe, pour la page du bureau : qui les a activées, et où.
     *
     * @return list<array{first:string, last:string, labels:string, on:bool}>
     */
    public function team(): array
    {
        return array_map(static fn (array $r): array => [
            'first' => (string) $r['first_name'], 'last' => (string) $r['last_name'],
            'labels' => (string) $r['labels'], 'on' => $r['labels'] !== null,
        ], $this->db->select(
            "SELECT u.first_name, u.last_name,
                    (SELECT GROUP_CONCAT(DISTINCT d.label ORDER BY d.id DESC SEPARATOR ', ') FROM push_devices d WHERE d.user_id = u.id AND d.status = 'on') AS labels
               FROM users u
              WHERE u.is_active = 1 AND (u.role IN ('admin','dispatcher','accountant') OR EXISTS (SELECT 1 FROM technicians t WHERE t.user_id = u.id AND t.is_active = 1))
              ORDER BY u.first_name, u.last_name",
        ));
    }

    /** « Cet iPhone », « Ce téléphone Android », « Cet ordinateur »… */
    public static function thisOne(string $label): string
    {
        return match (true) {
            in_array($label, ['iPhone', 'iPad'], true) => 'Cet ' . $label,
            $label === 'Téléphone Android' => 'Ce téléphone Android',
            $label === 'Tablette Android' => 'Cette tablette Android',
            $label === 'Mac' => 'Ce Mac',
            default => 'Cet ordinateur',
        };
    }

    /** Téléphone ou tablette (icône, conseils). */
    public static function isPhone(string $label): bool
    {
        return in_array($label, ['iPhone', 'iPad', 'Téléphone Android', 'Tablette Android'], true);
    }

    /** « iPhone », « Téléphone Android », « Ordinateur Windows »… */
    public static function label(string $userAgent, bool $touchMac = false): string
    {
        return match (true) {
            str_contains($userAgent, 'iPhone') => 'iPhone',
            str_contains($userAgent, 'iPad'), $touchMac && str_contains($userAgent, 'Macintosh') => 'iPad',
            str_contains($userAgent, 'Android') => str_contains($userAgent, 'Mobile') ? 'Téléphone Android' : 'Tablette Android',
            str_contains($userAgent, 'Macintosh') => 'Mac',
            str_contains($userAgent, 'Windows') => 'Ordinateur Windows',
            default => 'Ordinateur',
        };
    }
}
