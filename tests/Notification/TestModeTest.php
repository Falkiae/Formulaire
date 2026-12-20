<?php

declare(strict_types=1);

namespace Keepnew\Tests\Notification;

use Keepnew\Core\Database;
use Keepnew\Notification\AttachmentMailerInterface;
use Keepnew\Notification\SendingPause;
use Keepnew\Notification\SmsProviderInterface;
use Keepnew\Notification\TemplateMailerInterface;
use Keepnew\Notification\TestMode;
use Keepnew\Notification\TestModeMailer;
use Keepnew\Notification\TestModeSms;
use PHPUnit\Framework\TestCase;

/**
 * Mode test : aucun message n'atteint un client. Les e-mails partent vers
 * l'adresse de test avec le destinataire réel en tête, les SMS ne partent
 * pas, et l'activation met les envois automatiques en pause. Tout se passe
 * dans une transaction annulée.
 */
final class TestModeTest extends TestCase
{
    protected function setUp(): void
    {
        TestMode::forget();
        SendingPause::forget();
    }

    protected function tearDown(): void
    {
        TestMode::forget();
        SendingPause::forget();
    }

    public function testEmailsAreRedirectedAndSmsBlocked(): void
    {
        $db = $this->database();
        $db->run('START TRANSACTION');
        try {
            $db->run("DELETE FROM settings WHERE `key` IN ('messages.test_mode', 'messages.test_email', 'messages.paused', 'messages.paused_at')");
            TestMode::forget();
            SendingPause::forget();

            $inner = new class () implements TemplateMailerInterface, AttachmentMailerInterface {
                /** @var list<array<string, mixed>> */
                public array $sent = [];

                public function send(string $to, string $subject, string $htmlBody): string
                {
                    $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $htmlBody];

                    return 'ref' . count($this->sent);
                }

                public function name(): string
                {
                    return 'fake';
                }

                public function supportsTemplates(): bool
                {
                    return true;
                }

                public function sendTemplate(string $to, int $templateId, array $params, string $subject = ''): string
                {
                    $this->sent[] = ['to' => $to, 'template' => $templateId];

                    return 'tpl';
                }

                public function sendWithAttachments(string $to, string $subject, string $htmlBody, array $attachments, ?string $fromAddress = null): string
                {
                    $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $htmlBody, 'files' => count($attachments)];

                    return 'att';
                }
            };
            $sms = new class () implements SmsProviderInterface {
                public int $sent = 0;

                public function send(string $to, string $message): string
                {
                    ++$this->sent;

                    return 'sms';
                }

                public function name(): string
                {
                    return 'fake';
                }
            };
            $mailer = new TestModeMailer($inner, $db);
            $guardedSms = new TestModeSms($sms, $db);

            // Mode test coupé : rien ne change.
            $mailer->send('client@example.test', 'Bonjour', '<html><body><p>Texte</p></body></html>');
            $guardedSms->send('+32470000000', 'Coucou');
            self::assertSame('client@example.test', $inner->sent[0]['to']);
            self::assertSame(1, $sms->sent);

            // Adresse invalide : refusé, rien n'est activé.
            try {
                TestMode::enable($db, 'pas une adresse');
                self::fail('Une adresse invalide doit être refusée.');
            } catch (\InvalidArgumentException) {
            }
            self::assertFalse(TestMode::isActive($db));

            TestMode::enable($db, 'equipe@example.test');
            self::assertTrue(TestMode::isActive($db));
            self::assertTrue(SendingPause::isPaused($db), 'Le mode test met les envois automatiques en pause.');

            $ref = $mailer->send('client@example.test', 'Votre rendez-vous', '<html><body><p>Texte</p></body></html>');
            $last = $inner->sent[1];
            self::assertSame('equipe@example.test', $last['to']);
            self::assertSame('[TEST] Votre rendez-vous', $last['subject']);
            self::assertStringContainsString('Destinataire réel : <strong>client@example.test</strong>', $last['body']);
            self::assertMatchesRegularExpression('/<body><div[^>]*>.*Mode test/s', $last['body'], 'Le bandeau est en tête du corps.');
            self::assertStringStartsWith('test:', $ref);

            $mailer->sendWithAttachments('compta@example.test', 'Facture', '<p>PDF</p>', [['name' => 'f.pdf', 'content' => 'x']], 'info@example.test');
            self::assertSame('equipe@example.test', $inner->sent[2]['to'], 'Les factures (vers Accountable comprises) sont aussi détournées.');

            // Un modèle Brevo ne porte pas le bandeau : refusé, l'application
            // retombe sur son propre texte (send), lui aussi détourné.
            try {
                $mailer->sendTemplate('client@example.test', 12, []);
                self::fail('Un modèle Brevo ne doit pas partir en mode test.');
            } catch (\RuntimeException) {
            }
            self::assertCount(3, $inner->sent);

            try {
                $guardedSms->send('+32470000000', 'Coucou');
                self::fail('Aucun SMS ne doit partir en mode test.');
            } catch (\RuntimeException $e) {
                self::assertSame(TestMode::SMS_REASON, $e->getMessage());
            }
            self::assertSame(1, $sms->sent);

            // Désactivé : les envois redeviennent normaux, la pause reste.
            TestMode::disable($db);
            $mailer->send('client@example.test', 'Bonjour', '<p>Texte</p>');
            self::assertSame('client@example.test', $inner->sent[3]['to']);
            self::assertTrue(SendingPause::isPaused($db));

            // Relu sans cache.
            TestMode::forget();
            self::assertFalse(TestMode::isActive($db));
            self::assertSame('equipe@example.test', TestMode::email($db));
        } finally {
            $db->run('ROLLBACK');
        }
    }

    public function testNoTestAddressMeansNothingLeaves(): void
    {
        $db = $this->database();
        $db->run('START TRANSACTION');
        try {
            $db->run("DELETE FROM settings WHERE `key` IN ('messages.test_mode', 'messages.test_email')");
            $db->run("INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES ('messages.test_mode', '1', 'bool', 'messages', 'x')");
            TestMode::forget();
            $inner = new class () implements \Keepnew\Notification\MailerInterface {
                public int $sent = 0;

                public function send(string $to, string $subject, string $htmlBody): string
                {
                    ++$this->sent;

                    return 'x';
                }

                public function name(): string
                {
                    return 'fake';
                }
            };
            $mailer = new TestModeMailer($inner, $db);
            try {
                $mailer->send('client@example.test', 'Bonjour', '<p>Texte</p>');
                self::fail('Sans adresse de test, rien ne doit partir.');
            } catch (\RuntimeException) {
            }
            self::assertSame(0, $inner->sent);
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
