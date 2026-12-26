<?php

declare(strict_types=1);

namespace Keepnew\Tests\Social;

use Keepnew\Core\Database;
use Keepnew\Social\InstagramFeed;
use PHPUnit\Framework\TestCase;

/**
 * Instagram est simulé : on vérifie la synchro (posts gardés, images
 * copiées, renouvellement de la clé, erreurs) sans appeler Meta.
 */
final class InstagramFeedTest extends TestCase
{
    private Database $db;
    private \PDO $pdo;
    private string $dir;
    /** @var list<string> */
    private array $calls = [];
    /** @var array<string, array{status:int, body:string}> */
    private array $answers = [];

    protected function setUp(): void
    {
        $dsn = getenv('KN_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('KN_TEST_DSN non défini : test d\'intégration ignoré.');
        }
        try {
            $this->pdo = new \PDO($dsn, getenv('KN_TEST_USER') ?: 'root', getenv('KN_TEST_PASSWORD') ?: '', [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            ]);
        } catch (\PDOException $e) {
            self::markTestSkipped('Base indisponible : ' . $e->getMessage());
        }
        $this->db = new Database($this->pdo);
        $this->pdo->beginTransaction();
        $this->pdo->exec("DELETE FROM settings WHERE `key` LIKE 'instagram.%'");
        $this->dir = sys_get_temp_dir() . '/kn-ig-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        if (isset($this->pdo) && $this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
        if (isset($this->dir) && is_dir($this->dir)) {
            foreach (glob($this->dir . '/instagram/*') ?: [] as $f) {
                unlink($f);
            }
            @rmdir($this->dir . '/instagram');
            @rmdir($this->dir);
        }
    }

    private function feed(): InstagramFeed
    {
        return new InstagramFeed($this->db, $this->dir, function (string $url): array {
            $this->calls[] = $url;
            foreach ($this->answers as $prefix => $answer) {
                if (str_starts_with($url, $prefix)) {
                    return $answer;
                }
            }

            return ['status' => 404, 'body' => ''];
        });
    }

    private function token(string $t): void
    {
        $this->db->run("INSERT INTO settings (`key`, `value`) VALUES ('instagram.access_token', :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)", ['v' => $t]);
    }

    private static function png(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
    }

    private function media(array $items): void
    {
        $this->answers['https://graph.instagram.com/me/media'] = ['status' => 200, 'body' => json_encode(['data' => $items])];
    }

    public function testKeepsTheThreeLatestPhotosAndCopiesThem(): void
    {
        $this->token('IGTEST');
        $feed = $this->feed();
        $feed->tokenSaved();
        $this->media([
            ['id' => '11', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent-bru2-1.cdninstagram.com/a.jpg', 'permalink' => 'https://www.instagram.com/p/AAA/'],
            ['id' => '12', 'media_type' => 'IMAGE', 'media_url' => 'https://evil.example.com/b.jpg', 'permalink' => 'https://www.instagram.com/p/BBB/'],
            ['id' => '13', 'media_type' => 'VIDEO', 'thumbnail_url' => 'https://scontent.cdninstagram.com/c.jpg', 'media_url' => 'https://x.cdninstagram.com/c.mp4', 'permalink' => 'https://www.instagram.com/reel/CCC/'],
            ['id' => '14', 'media_type' => 'CAROUSEL_ALBUM', 'media_url' => 'https://scontent.cdninstagram.com/d.jpg', 'permalink' => 'https://www.instagram.com/p/DDD/'],
            ['id' => '15', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent.cdninstagram.com/e.jpg', 'permalink' => 'https://www.instagram.com/p/EEE/'],
        ]);
        $this->answers['https://scontent'] = ['status' => 200, 'body' => self::png()];

        $r = $feed->sync();

        self::assertNull($r['error']);
        self::assertSame(3, $r['posts']);
        self::assertSame([
            ['image' => 'instagram/11.png', 'url' => 'https://www.instagram.com/p/AAA/'],
            ['image' => 'instagram/13.png', 'url' => 'https://www.instagram.com/reel/CCC/'],
            ['image' => 'instagram/14.png', 'url' => 'https://www.instagram.com/p/DDD/'],
        ], $feed->posts());
        self::assertFileExists($this->dir . '/instagram/13.png');
        // Jamais d'image ailleurs que chez Instagram, ni de vidéo.
        foreach ($this->calls as $url) {
            self::assertStringNotContainsString('evil.example.com', $url);
            self::assertStringNotContainsString('.mp4', $url);
        }
        self::assertTrue($feed->status()['ok']);
        self::assertFalse($feed->due());
    }

    public function testInvalidKeyKeepsThePreviousPosts(): void
    {
        $this->token('IGTEST');
        $feed = $this->feed();
        $feed->tokenSaved();
        $this->media([['id' => '21', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent.cdninstagram.com/a.jpg', 'permalink' => 'https://www.instagram.com/p/AAA/']]);
        $this->answers['https://scontent'] = ['status' => 200, 'body' => self::png()];
        $feed->sync();

        $this->answers['https://graph.instagram.com/me/media'] = ['status' => 400, 'body' => json_encode(['error' => ['message' => 'Error validating access token', 'code' => 190]])];
        $r = $feed->sync(new \DateTimeImmutable('+7 hours', new \DateTimeZone('UTC')));

        self::assertStringContainsString('trop courte', (string) $r['error']);
        self::assertCount(1, $feed->posts());
        $status = $feed->status();
        self::assertFalse($status['ok']);
        self::assertStringContainsString('reste affiché', $status['text']);
    }

    public function testKeyIsRenewedOnceAWeek(): void
    {
        $this->token('OLD');
        $feed = $this->feed();
        $feed->tokenSaved(new \DateTimeImmutable('-8 days', new \DateTimeZone('UTC')));
        $this->answers['https://graph.instagram.com/refresh_access_token'] = ['status' => 200, 'body' => json_encode(['access_token' => 'NEW', 'token_type' => 'bearer', 'expires_in' => 5184000])];
        $this->media([['id' => '31', 'media_type' => 'IMAGE', 'media_url' => 'https://scontent.cdninstagram.com/a.jpg', 'permalink' => 'https://www.instagram.com/p/AAA/']]);
        $this->answers['https://scontent'] = ['status' => 200, 'body' => self::png()];

        self::assertTrue($feed->due());
        $feed->sync();

        self::assertSame('NEW', $this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'instagram.access_token'"));
        self::assertStringContainsString('access_token=NEW', end($this->calls) === false ? '' : implode(' ', $this->calls));

        // Une semaine ne s'est pas écoulée : pas de nouveau renouvellement.
        $this->calls = [];
        $feed->sync(new \DateTimeImmutable('+7 hours', new \DateTimeZone('UTC')));
        foreach ($this->calls as $url) {
            self::assertStringNotContainsString('refresh_access_token', $url);
        }
    }

    public function testInvalidKeySaysWhatWasPasted(): void
    {
        $cases = [
            '1234567890123456' => 'identifiant de l\'app',
            str_repeat('a1', 16) => 'clé secrète',
            'EAA' . str_repeat('x', 150) => 'clé Facebook',
            'IG' . str_repeat('x', 150) => 'générez-en une nouvelle',
        ];
        $this->answers['https://graph.instagram.com/me/media'] = ['status' => 400, 'body' => json_encode(['error' => ['message' => 'Invalid OAuth access token', 'code' => 190]])];
        foreach ($cases as $token => $expected) {
            $this->token((string) $token);
            $feed = $this->feed();
            $feed->tokenSaved();
            self::assertStringContainsString($expected, (string) $feed->sync()['error'], (string) $token);
        }
    }

    public function testNothingWithoutKey(): void
    {
        $feed = $this->feed();
        self::assertFalse($feed->enabled());
        self::assertFalse($feed->due());
        self::assertSame([], $feed->posts());
        self::assertNull($feed->status());
        self::assertSame(['posts' => 0, 'error' => null], $feed->sync());
        self::assertSame([], $this->calls);
    }
}
