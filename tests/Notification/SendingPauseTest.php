<?php

declare(strict_types=1);

namespace Keepnew\Tests\Notification;

use Keepnew\Core\Database;
use Keepnew\Notification\SendingPause;
use PHPUnit\Framework\TestCase;

/**
 * « Envois aux clients en pause » : la reprise écarte ce qui attendait,
 * garde ce qui est programmé plus tard, et borne les relances à la date de
 * reprise (rien n'est rattrapé). Tout se passe dans une transaction annulée.
 */
final class SendingPauseTest extends TestCase
{
    protected function setUp(): void
    {
        SendingPause::forget();
    }

    protected function tearDown(): void
    {
        SendingPause::forget();
    }

    public function testPauseThenResumeSkipsOnlyWhatWasDue(): void
    {
        $db = $this->database();
        $db->run('START TRANSACTION');
        try {
            $db->run("DELETE FROM settings WHERE `key` IN ('messages.paused', 'messages.paused_at', 'messages.active_since')");
            SendingPause::forget();
            self::assertFalse(SendingPause::isPaused($db));
            self::assertNull(SendingPause::activeSince($db));
            self::assertSame('2026-01-01 00:00:00', SendingPause::notBefore($db, '2026-01-01 00:00:00'));
            self::assertSame(0, SendingPause::resume($db), 'Reprendre sans pause ne fait rien.');

            SendingPause::pause($db);
            self::assertTrue(SendingPause::isPaused($db));
            self::assertNotNull(SendingPause::pausedAt($db));

            $now = new \DateTimeImmutable('2030-06-01 10:00:00', new \DateTimeZone('UTC'));
            $insert = "INSERT INTO notifications_log (event_key, channel, recipient, status, scheduled_at)
                       VALUES ('test_pause', 'email', 'pause@example.test', 'queued', :at)";
            $db->run($insert, ['at' => '2030-05-31 08:00:00']);
            $due = (int) $db->pdo()->lastInsertId();
            $db->run($insert, ['at' => '2030-06-02 08:00:00']);
            $later = (int) $db->pdo()->lastInsertId();

            $skipped = SendingPause::resume($db, $now);
            self::assertGreaterThanOrEqual(1, $skipped);
            self::assertFalse(SendingPause::isPaused($db));
            self::assertSame('2030-06-01 10:00:00', SendingPause::activeSince($db));

            $row = $db->selectOne('SELECT status, error FROM notifications_log WHERE id = :id', ['id' => $due]);
            self::assertSame('skipped', $row['status']);
            self::assertSame(SendingPause::SKIP_REASON, $row['error']);
            $row = $db->selectOne('SELECT status FROM notifications_log WHERE id = :id', ['id' => $later]);
            self::assertSame('queued', $row['status'], 'Un message programmé après la reprise part normalement.');

            // Les relances ne remontent jamais avant la reprise.
            self::assertSame('2030-06-01 10:00:00', SendingPause::notBefore($db, '2030-05-01 00:00:00'));
            self::assertSame('2030-07-01 00:00:00', SendingPause::notBefore($db, '2030-07-01 00:00:00'));

            // Le réglage relu depuis la base (sans cache) donne le même état.
            SendingPause::forget();
            self::assertFalse(SendingPause::isPaused($db));
            self::assertSame('2030-06-01 10:00:00', SendingPause::activeSince($db));
        } finally {
            $db->run('ROLLBACK');
        }
    }

    public function testPauseTwiceKeepsTheFirstDate(): void
    {
        $db = $this->database();
        $db->run('START TRANSACTION');
        try {
            $db->run("UPDATE settings SET `value` = '0' WHERE `key` = 'messages.paused'");
            $db->run("DELETE FROM settings WHERE `key` = 'messages.paused_at'");
            SendingPause::forget();
            SendingPause::pause($db);
            $first = SendingPause::pausedAt($db);
            $db->run("UPDATE settings SET `value` = '2000-01-01 00:00:00' WHERE `key` = 'messages.paused_at'");
            SendingPause::forget();
            SendingPause::pause($db);
            self::assertNotNull($first);
            self::assertSame('2000-01-01 00:00:00', SendingPause::pausedAt($db), 'Déjà en pause : la date reste celle du début.');
        } finally {
            $db->run('ROLLBACK');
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
