<?php

declare(strict_types=1);

namespace Keepnew\Tests\Auth;

use Keepnew\Auth\StayConnected;
use Keepnew\Auth\UserRepository;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Http\Middleware\AuthMiddleware;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/** « Rester connecté » : la session se rouvre seule, et se coupe quand il le faut. */
final class StayConnectedTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private Session $session;
    private Csrf $csrf;
    private StayConnected $stay;
    private int $account = 0;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        if (!StayConnected::enabled($this->db)) {
            self::markTestSkipped('Migration 035 non importée.');
        }
        $this->session = new Session(false);
        $this->csrf = new Csrf($this->session);
        $this->stay = new StayConnected($this->db, $this->session);
        $this->account = (new UserRepository($this->db))->create(['email' => 'reste-' . bin2hex(random_bytes(4)) . '@example.test', 'password' => 'mot-de-passe-1', 'first_name' => 'Nora', 'last_name' => 'T', 'role' => 'dispatcher']);
    }

    protected function tearDown(): void
    {
        $this->session->logout();
        $this->closeSandbox();
    }

    /** Se connecter avec la case cochée ; renvoie le cookie posé sur l'appareil. */
    private function device(): string
    {
        $this->stay->open((new UserRepository($this->db))->find($this->account));
        $this->stay->remember($this->request(), $this->account, $this->csrf);
        // Le secret n'est pas dans la base : on en met un connu.
        $row = $this->db->selectOne('SELECT id, selector FROM user_logins WHERE user_id = :u ORDER BY id DESC LIMIT 1', ['u' => $this->account]);
        $secret = bin2hex(random_bytes(32));
        $this->db->run('UPDATE user_logins SET secret_hash = :h WHERE id = :id', ['h' => hash('sha256', $secret), 'id' => $row['id']]);

        return $row['selector'] . '.' . $secret;
    }

    private function request(string $cookie = ''): Request
    {
        return new Request('GET', '/tech', [], [], [], $cookie !== '' ? ['cookie' => StayConnected::COOKIE . '=' . $cookie] : [], []);
    }

    /** @return string « ok », ou l'adresse où l'on est renvoyé */
    private function visit(string $cookie = ''): string
    {
        $r = (new AuthMiddleware($this->session, $this->stay))->handle($this->request($cookie), static fn (Request $q): Response => Response::html('ok'));

        return $r->status() === 200 ? 'ok' : 'dehors';
    }

    public function testClosedAppReopensWithoutAsking(): void
    {
        $cookie = $this->device();
        $token = $this->csrf->token();
        $this->session->logout(); // L'app est fermée : le cookie de session disparaît.
        self::assertSame('ok', $this->visit($cookie));
        self::assertSame($this->account, $this->session->userId());
        self::assertSame('dispatcher', $this->session->get('user_role'));
        self::assertTrue($this->csrf->verify($token), 'Une page restée ouverte peut encore être envoyée.');

        $this->session->logout();
        self::assertSame('dehors', $this->visit(), 'Sans la case, on se reconnecte.');
    }

    public function testTwoHoursWithoutUsingTheAppNoLongerDisconnect(): void
    {
        $cookie = $this->device();
        $this->session->set('last_activity', time() - 3 * 3600);
        self::assertSame('ok', $this->visit($cookie));

        $this->session->set('last_activity', time() - 3 * 3600);
        $this->db->run('DELETE FROM user_logins');
        self::assertSame('dehors', $this->visit());
    }

    public function testTheBellRefreshingItselfDoesNotKeepAnOfficeSessionOpen(): void
    {
        $this->device();
        $before = time() - 7000;
        $visit = fn (string $path): Response => (new AuthMiddleware($this->session, $this->stay))
            ->handle(new Request('GET', $path, [], [], [], [], []), static fn (Request $q): Response => Response::html('ok'));
        $this->session->set('last_activity', $before);
        self::assertSame(200, $visit('/mes-notifications/compte')->status());
        self::assertSame($before, $this->session->get('last_activity'), 'Personne n\'a touché l\'écran.');
        $visit('/mes-notifications/cloche');
        self::assertGreaterThan($before, $this->session->get('last_activity'));
    }

    public function testNewPasswordDisabledAccountAndForgottenDeviceCutAccess(): void
    {
        $users = new UserRepository($this->db);
        $cookie = $this->device();
        self::assertSame('ok', $this->visit($cookie));
        $users->updatePassword($this->account, 'mot-de-passe-2');
        self::assertSame('dehors', $this->visit($cookie), 'Même session ouverte : coupée à la page suivante.');

        $cookie = $this->device();
        self::assertSame('ok', $this->visit($cookie));
        $users->setActive($this->account, false);
        self::assertSame('dehors', $this->visit($cookie));

        $users->setActive($this->account, true);
        $cookie = $this->device();
        $this->stay->forget($this->request($cookie));
        $this->session->logout();
        self::assertSame('dehors', $this->visit($cookie));
    }

    public function testNinetyDaysAfterTheLastUseAndWrongSecrets(): void
    {
        $cookie = $this->device();
        $this->session->logout();
        self::assertSame('dehors', $this->visit(substr($cookie, 0, -4) . '0000'));
        self::assertSame('dehors', $this->visit('n-importe-quoi'));

        $this->db->run('UPDATE user_logins SET last_used_at = UTC_TIMESTAMP() - INTERVAL 80 DAY WHERE user_id = :u', ['u' => $this->account]);
        self::assertSame('ok', $this->visit($cookie));
        self::assertSame(0, (int) $this->db->scalar('SELECT TIMESTAMPDIFF(DAY, last_used_at, UTC_TIMESTAMP()) FROM user_logins WHERE user_id = :u', ['u' => $this->account]), 'Chaque utilisation repousse les 90 jours.');

        $this->session->logout();
        $this->db->run('UPDATE user_logins SET last_used_at = UTC_TIMESTAMP() - INTERVAL 91 DAY WHERE user_id = :u', ['u' => $this->account]);
        self::assertSame('dehors', $this->visit($cookie));
    }
}
