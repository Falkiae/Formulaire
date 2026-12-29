<?php

declare(strict_types=1);

namespace Keepnew\Auth;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Session;
use Keepnew\Push\PushDevices;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * « Rester connecté sur cet appareil ».
 *
 * La session PHP ne tient pas : son cookie disparaît quand le téléphone ferme
 * l'app, et l'hébergeur efface les sessions inactives. Un second cookie,
 * gardé 90 jours après la dernière utilisation, rouvre la session tout seul.
 *
 * L'accès est coupé par une déconnexion, un changement de mot de passe ou la
 * désactivation du compte, dès la page suivante.
 */
final class StayConnected
{
    public const COOKIE = 'kn_reste';
    public const DAYS = 90;

    public function __construct(
        private readonly Database $db,
        private readonly Session $session,
    ) {
    }

    /** Migration 035 importée ? Sinon, la connexion se comporte comme avant. */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'user_logins', 'selector');
    }

    /**
     * Ouvre la session de cette personne.
     *
     * @param array<string, mixed> $user ligne de la table users
     */
    public function open(array $user): void
    {
        $id = (int) $user['id'];
        $this->session->login($id);
        $this->session->set('user_role', $user['role']);
        $this->session->set('user_name', $user['first_name'] . ' ' . $user['last_name']);
        // Gérant ou planificateur qui va aussi sur la route : bouton « Ma journée » dans le menu.
        $this->session->set('user_is_tech', $this->db->scalar('SELECT 1 FROM technicians WHERE user_id = :u LIMIT 1', ['u' => $id]) !== null);
    }

    /** À la connexion, case cochée. */
    public function remember(Request $request, int $userId, Csrf $csrf): void
    {
        if (!self::enabled($this->db)) {
            return;
        }
        $now = Clock::nowUtc();
        $this->db->run('DELETE FROM user_logins WHERE last_used_at < :old', ['old' => $now->modify('-' . self::DAYS . ' days')->format('Y-m-d H:i:s')]);
        $selector = bin2hex(random_bytes(12));
        $secret = bin2hex(random_bytes(32));
        $this->db->insert('user_logins', [
            'user_id' => $userId, 'selector' => $selector, 'secret_hash' => hash('sha256', $secret),
            'password_mark' => hash('sha256', (string) $this->db->scalar('SELECT password_hash FROM users WHERE id = :u', ['u' => $userId])),
            'csrf' => $csrf->token(), 'label' => PushDevices::label((string) $request->header('user-agent', '')),
            'created_at' => $now->format('Y-m-d H:i:s'), 'last_used_at' => $now->format('Y-m-d H:i:s'),
        ]);
        $this->cookie($request, $selector . '.' . $secret, time() + self::DAYS * 86400);
    }

    /** Rouvre la session depuis le cookie de l'appareil, s'il est encore bon. */
    public function resume(Request $request): bool
    {
        $login = $this->login($request);
        if ($login === null) {
            return false;
        }
        $this->open($login);
        $this->session->set(Csrf::SESSION_KEY, $login['csrf']);
        $this->used($request, $login);

        return true;
    }

    /**
     * La session ouverte vaut-elle encore ? Non si l'appareil se souvient de
     * quelqu'un et que son accès a été coupé entre-temps.
     */
    public function stillAllowed(Request $request): bool
    {
        if ($request->cookie(self::COOKIE) === '' || !self::enabled($this->db)) {
            return true;
        }
        $login = $this->login($request);
        if ($login === null || (int) $login['id'] !== $this->session->userId()) {
            return false;
        }
        $this->used($request, $login);

        return true;
    }

    /** Déconnexion, ou connexion sans la case : cet appareil oublie. */
    public function forget(Request $request): void
    {
        $cookie = $request->cookie(self::COOKIE);
        if ($cookie === '') {
            return;
        }
        if (self::enabled($this->db)) {
            $this->db->run('DELETE FROM user_logins WHERE selector = :s', ['s' => explode('.', $cookie)[0]]);
        }
        $this->cookie($request, '', 1);
    }

    /** @return array<string, mixed>|null le compte, avec login_id, csrf et used_at */
    private function login(Request $request): ?array
    {
        $cookie = $request->cookie(self::COOKIE);
        if (preg_match('/^([0-9a-f]{24})\.([0-9a-f]{64})$/D', $cookie, $m) !== 1 || !self::enabled($this->db)) {
            return null;
        }
        $row = $this->db->selectOne(
            'SELECT u.id, u.role, u.first_name, u.last_name, u.password_hash, l.id AS login_id, l.secret_hash, l.password_mark, l.csrf, l.last_used_at
               FROM user_logins l JOIN users u ON u.id = l.user_id AND u.is_active = 1
              WHERE l.selector = :s AND l.last_used_at >= :old',
            ['s' => $m[1], 'old' => Clock::nowUtc()->modify('-' . self::DAYS . ' days')->format('Y-m-d H:i:s')],
        );

        return $row !== null
            && hash_equals((string) $row['secret_hash'], hash('sha256', $m[2]))
            && hash_equals((string) $row['password_mark'], hash('sha256', (string) $row['password_hash'])) ? $row : null;
    }

    /**
     * Repousse les 90 jours, une fois par jour au plus.
     *
     * @param array<string, mixed> $login
     */
    private function used(Request $request, array $login): void
    {
        $now = Clock::nowUtc();
        if ((string) $login['last_used_at'] < $now->modify('-1 day')->format('Y-m-d H:i:s')) {
            $this->db->run('UPDATE user_logins SET last_used_at = :now WHERE id = :id', ['now' => $now->format('Y-m-d H:i:s'), 'id' => (int) $login['login_id']]);
            $this->cookie($request, $request->cookie(self::COOKIE), time() + self::DAYS * 86400);
        }
    }

    private function cookie(Request $request, string $value, int $expires): void
    {
        if (!headers_sent()) {
            // setcookie() et non un en-tête de Response : celui-ci remplacerait le cookie de session.
            setcookie(self::COOKIE, $value, [
                'expires' => $expires, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) || $request->header('x-forwarded-proto') === 'https',
            ]);
        }
    }
}
