<?php

declare(strict_types=1);

namespace Keepnew\Tests\Security;

use Keepnew\Booking\BookingService;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Notification\EmailComposer;
use Keepnew\Security\AbuseGuard;
use Keepnew\Support\Phone;
use PHPUnit\Framework\TestCase;

/**
 * Anti-abus du formulaire public : liens refusés, SMS belges seulement,
 * piège au temps, plafonds sur 24 h et relance de panier unique par personne.
 * Les tests avec base tournent dans une transaction annulée.
 */
final class AbuseGuardTest extends TestCase
{
    public function testLinksAreDetected(): void
    {
        foreach (['https://evil.com', 'Jean http://x.be', 'www.promo.be', 'Voir evil.com', 'bit.ly/abc', '[ici](https://a.b)', '<a href=x>', '//cdn.x'] as $bad) {
            self::assertTrue(AbuseGuard::hasLink($bad), $bad);
        }
        foreach (['Jean-Marc', "O'Brien", 'Rue St. Paul', 'Av. de la Liberté', 'Liège', 'Dupont & Co', 'Bte 3.2', 'J.-M. Lefèvre', 'Rue des Cyclistes Frontières', '12/3'] as $ok) {
            self::assertFalse(AbuseGuard::hasLink($ok), $ok);
        }
    }

    public function testBookingRefusesLinksInNameAndAddress(): void
    {
        $method = new \ReflectionMethod(BookingService::class, 'assertCustomerAndAddress');
        $method->setAccessible(true);
        $customer = ['first_name' => 'Gagnez https://evil.com', 'last_name' => 'Lambert', 'email' => 'nina@exemple.be', 'phone' => '0470000000'];
        $address = ['street' => 'www.promo.com', 'number' => '1', 'postal_code' => '4000', 'city' => 'Liège'];
        try {
            $method->invoke(null, $customer, $address, [['mode' => 'onsite']]);
            self::fail('Un lien dans le nom aurait dû être refusé.');
        } catch (ValidationException $e) {
            self::assertSame(AbuseGuard::LINK_MESSAGE, $e->errors()['customer.first_name'] ?? null);
            self::assertSame(AbuseGuard::LINK_MESSAGE, $e->errors()['address.street'] ?? null);
            self::assertArrayNotHasKey('address.city', $e->errors());
        }
    }

    public function testEmailValuesFromCustomersNeverBecomeLinks(): void
    {
        $ctx = EmailComposer::defuse([
            'customer' => ['first_name' => 'Voir https://evil.com', 'email' => 'nina@exemple.be'],
            'booking' => ['manage_url' => 'https://booking.keepnew.be/rdv/abc'],
        ]);
        self::assertStringNotContainsString('https://', $ctx['customer']['first_name']);
        self::assertSame('Voir https://evil.com', str_replace("\u{200B}", '', $ctx['customer']['first_name']));
        self::assertSame('nina@exemple.be', $ctx['customer']['email']);
        self::assertSame('https://booking.keepnew.be/rdv/abc', $ctx['booking']['manage_url']);
    }

    public function testSmsOnlyForBelgianMobiles(): void
    {
        foreach (['0470 12 34 56', '+32 470 12 34 56', '0032470123456', '470123456'] as $ok) {
            self::assertTrue(Phone::isBelgianMobile($ok), $ok);
        }
        foreach (['+33 6 12 34 56 78', '04 222 33 44', '+44 7700 900123', '+882 1234 5678', '087 12 34 56'] as $bad) {
            self::assertFalse(Phone::isBelgianMobile($bad), $bad);
        }
    }

    public function testTooFastAndDailyLimits(): void
    {
        $db = $this->database();
        $db->run('START TRANSACTION');
        try {
            $guard = new AbuseGuard($db);
            $token = 'abuse' . bin2hex(random_bytes(10));
            $cartId = $db->insert('carts', ['token' => $token, 'status' => 'active', 'expires_at' => gmdate('Y-m-d H:i:s', time() + 86400)]);
            try {
                $guard->assertNotTooFast($token);
                self::fail('Un panier de 0 seconde aurait dû être refusé.');
            } catch (HttpException $e) {
                self::assertSame(429, $e->statusCode());
            }
            $db->run('UPDATE carts SET created_at = NOW() - INTERVAL 30 SECOND WHERE id = :id', ['id' => $cartId]);
            $guard->assertNotTooFast($token);
            $guard->assertNotTooFast('inconnu');

            // Adresse IP : 10 réservations réussies sur 24 h, la 11e est refusée.
            $ip = '203.0.113.' . random_int(1, 250);
            for ($i = 0; $i < AbuseGuard::MAX_PER_IP_DAY; $i++) {
                $guard->assertBookingAllowed($ip, '', '');
                $guard->recordBooking($ip);
            }
            $this->assertRefused(fn () => $guard->assertBookingAllowed($ip, '', ''));
            $guard->assertBookingAllowed('198.51.100.7', '', '');

            // Même personne : 3 réservations en ligne sur 24 h (e-mail ou téléphone).
            $email = 'abuse-' . bin2hex(random_bytes(4)) . '@exemple.test';
            $customerId = $db->insert('customers', ['first_name' => 'Test', 'last_name' => 'Abus', 'email' => $email, 'phone' => '+32 499 11 22 33']);
            for ($i = 0; $i < AbuseGuard::MAX_PER_CONTACT_DAY; $i++) {
                $guard->assertBookingAllowed('', $email, '');
                $db->insert('bookings', [
                    'reference' => 'KN-A-' . strtoupper(bin2hex(random_bytes(4))), 'customer_id' => $customerId,
                    'source_cart_id' => $cartId, 'status' => 'pending', 'manage_token' => bin2hex(random_bytes(16)),
                ]);
            }
            $this->assertRefused(fn () => $guard->assertBookingAllowed('', strtoupper($email), ''));
            $this->assertRefused(fn () => $guard->assertBookingAllowed('', 'autre@exemple.test', '0499/11.22.33'));
            $guard->assertBookingAllowed('', 'autre@exemple.test', '0499 99 88 77');
        } finally {
            $db->run('ROLLBACK');
        }
    }

    public function testCartReminderOncePerPersonPerWeek(): void
    {
        $db = $this->database();
        $db->run('START TRANSACTION');
        try {
            $guard = new AbuseGuard($db);
            $email = 'relance-' . bin2hex(random_bytes(4)) . '@exemple.test';
            $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
            self::assertFalse($guard->recentlyReminded($email, '0470 55 66 77', $now));
            $guard->markReminded($email, '0470 55 66 77', $now);
            self::assertTrue($guard->recentlyReminded(strtoupper($email), null, $now));
            self::assertTrue($guard->recentlyReminded('autre@exemple.test', '+32470556677', $now));
            self::assertFalse($guard->recentlyReminded($email, null, $now->modify('+8 days')));
            self::assertSame(0, (int) $db->scalar("SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE :b", ['b' => '%' . $email . '%']), 'Aucune adresse en clair.');
        } finally {
            $db->run('ROLLBACK');
        }
    }

    private function assertRefused(callable $fn): void
    {
        try {
            $fn();
            self::fail('Aurait dû être refusé.');
        } catch (HttpException $e) {
            self::assertSame(429, $e->statusCode());
            self::assertSame(AbuseGuard::LIMIT_MESSAGE, $e->getMessage());
        }
    }

    public function testTestersFromSettings(): void
    {
        $db = $this->database();
        $old = $db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => AbuseGuard::WHITELIST_KEY]);
        $guard = new AbuseGuard($db);
        try {
            $db->run('DELETE FROM settings WHERE `key` = :k', ['k' => AbuseGuard::WHITELIST_KEY]);
            self::assertFalse($guard->isTester('81.240.1.2', 'test@example.com'));

            $db->run("INSERT INTO settings (`key`, `value`) VALUES (:k, :v)", ['k' => AbuseGuard::WHITELIST_KEY, 'v' => "81.240.1.2\n  Test+Form@Example.com \n"]);
            self::assertTrue($guard->isTester('81.240.1.2', ''));
            self::assertTrue($guard->isTester('10.0.0.1', 'test+form@example.com'));
            self::assertFalse($guard->isTester('10.0.0.1', 'autre@example.com'));
            self::assertFalse($guard->isTester('81.240.1.20', ''));
        } finally {
            $db->run('DELETE FROM settings WHERE `key` = :k', ['k' => AbuseGuard::WHITELIST_KEY]);
            if ($old !== null && $old !== false) {
                $db->run("INSERT INTO settings (`key`, `value`) VALUES (:k, :v)", ['k' => AbuseGuard::WHITELIST_KEY, 'v' => $old]);
            }
        }
    }

    private function database(): Database
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }

        return new Database($pdo);
    }
}
