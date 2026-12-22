<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

use Keepnew\Core\Database;
use Keepnew\Support\PublicSite;
use PHPUnit\Framework\TestCase;

/**
 * Racine du site public déduite de la page de réservation : jamais
 * l'application elle-même (sa racine mène à la connexion admin).
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class PublicSiteTest extends TestCase
{
    private Database $db;
    private ?string $saved = null;
    private bool $existed = false;

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        $pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
        ]);
        $this->db = new Database($pdo);
        $row = $this->db->selectOne("SELECT `value` FROM settings WHERE `key` = 'company.booking_page_url'");
        $this->existed = $row !== null;
        $this->saved = $row['value'] ?? null;
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        if ($this->existed) {
            $this->set((string) $this->saved);
        } else {
            $this->db->run("DELETE FROM settings WHERE `key` = 'company.booking_page_url'");
        }
    }

    private function set(string $value): void
    {
        $this->db->run(
            "INSERT INTO settings (`key`, `value`) VALUES ('company.booking_page_url', :v)
             ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
            ['v' => $value],
        );
    }

    public function testSiteRootFromBookingPage(): void
    {
        $this->set('https://keepnew.be/rendez-vous-en-ligne?x=1');
        self::assertSame('https://keepnew.be/', PublicSite::url($this->db, 'https://booking.keepnew.be'));
    }

    public function testNeverTheAppItself(): void
    {
        $this->set('https://booking.keepnew.be/widget-demo.html');
        self::assertNull(PublicSite::url($this->db, 'https://BOOKING.keepnew.be/'));
    }

    public function testEmptyOrInvalid(): void
    {
        $this->set('');
        self::assertNull(PublicSite::url($this->db, 'https://booking.keepnew.be'));
        $this->set('javascript:alert(1)');
        self::assertNull(PublicSite::url($this->db, 'https://booking.keepnew.be'));
    }
}
