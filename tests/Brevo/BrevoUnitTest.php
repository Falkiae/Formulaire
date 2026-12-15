<?php

declare(strict_types=1);

namespace Keepnew\Tests\Brevo;

use Keepnew\Brevo\BrevoClient;
use Keepnew\Brevo\BrevoException;
use Keepnew\Brevo\BrevoMailer;
use Keepnew\Brevo\BrevoWebhook;
use Keepnew\Notification\FallbackMailer;
use Keepnew\Notification\MailerInterface;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Phone;
use PHPUnit\Framework\TestCase;

/** Brevo sans base ni réseau : un faux transport HTTP remplace l'API. */
final class BrevoUnitTest extends TestCase
{
    /** @var list<array{0:string, 1:string, 2:?array<string, mixed>}> */
    private array $calls = [];

    private function client(int $status = 201, string $response = '{"messageId":"<abc@smtp-relay.brevo.com>"}'): BrevoClient
    {
        return new BrevoClient('xkeysib-test', function (string $method, string $url, ?string $body) use ($status, $response): array {
            $this->calls[] = [$method, $url, $body !== null ? json_decode($body, true) : null];

            return [$status, $response];
        });
    }

    public function testPhonesAreNormalisedForBrevo(): void
    {
        self::assertSame('+32470123456', Phone::e164('0470/12.34.56'));
        self::assertSame('+32470123456', Phone::e164('+32 (0)470 12 34 56'));
        self::assertSame('+32470123456', Phone::e164('0032 470 12 34 56'));
        self::assertSame('+32470123456', Phone::e164('470 12 34 56'));
        self::assertSame('+3242223344', Phone::e164('04 222 33 44'));
        self::assertSame('+33612345678', Phone::e164('+33 6 12 34 56 78'));
        self::assertNull(Phone::e164(''));
        self::assertNull(Phone::e164('abc'));
        self::assertNull(Phone::e164('123'));
        self::assertTrue(Phone::isBelgianMobile('0470 12 34 56'));
        self::assertFalse(Phone::isBelgianMobile('04 222 33 44'));
    }

    public function testMailerSendsHtmlWithSenderAndReturnsMessageId(): void
    {
        $mailer = new BrevoMailer($this->client(), 'hello@keepnew.be', 'Keepnew', 'contact@keepnew.be');
        $id = $mailer->send('nina@example.be', 'Sujet', '<p>Bonjour</p>');

        self::assertSame('<abc@smtp-relay.brevo.com>', $id);
        [$method, $url, $body] = $this->calls[0];
        self::assertSame('POST', $method);
        self::assertStringEndsWith('/smtp/email', $url);
        self::assertSame(['email' => 'hello@keepnew.be', 'name' => 'Keepnew'], $body['sender']);
        self::assertSame([['email' => 'nina@example.be']], $body['to']);
        self::assertSame('<p>Bonjour</p>', $body['htmlContent']);
        self::assertSame(['email' => 'contact@keepnew.be'], $body['replyTo']);
    }

    public function testTemplateSendPassesApplicationVariablesAsParams(): void
    {
        $mailer = new BrevoMailer($this->client(), 'hello@keepnew.be', 'Keepnew');
        $context = ['customer' => ['first_name' => 'Nina'], 'job' => ['day' => 'mardi 15 décembre'], '_job_start' => '2026-12-15 09:00:00'];
        $mailer->sendTemplate('nina@example.be', 12, NotificationService::publicContext($context), 'Rappel');

        $body = $this->calls[0][2];
        self::assertSame(12, $body['templateId']);
        self::assertSame('Nina', $body['params']['customer']['first_name']);
        self::assertArrayNotHasKey('_job_start', $body['params'], 'les clés internes ne partent pas chez Brevo');
        self::assertSame('Rappel', $body['subject']);
        self::assertArrayNotHasKey('htmlContent', $body);
    }

    public function testFallbackMailerTakesOverWhenBrevoFails(): void
    {
        $local = new class () implements MailerInterface {
            /** @var list<string> */
            public array $sent = [];

            public function send(string $to, string $subject, string $htmlBody): string
            {
                $this->sent[] = $to;

                return 'local-1';
            }

            public function name(): string
            {
                return 'smtp';
            }
        };
        $mailer = new FallbackMailer(new BrevoMailer($this->client(503, '{"message":"down"}'), 'hello@keepnew.be', 'Keepnew'), $local);

        $ref = $mailer->send('nina@example.be', 'Sujet', 'x');
        self::assertSame('smtp:local-1', $ref);
        self::assertSame(['nina@example.be'], $local->sent);
        self::assertSame('smtp', $mailer->lastUsed());
        self::assertSame('brevo+smtp', $mailer->name());
    }

    public function testErrorsSayWhetherToRetry(): void
    {
        foreach ([[500, true], [429, true], [400, false], [401, false]] as [$status, $retry]) {
            try {
                $this->client($status, '{"code":"x","message":"refus"}')->post('/contacts', []);
                self::fail('une erreur était attendue');
            } catch (BrevoException $e) {
                self::assertSame($status, $e->status);
                self::assertSame($retry, $e->retryable(), "HTTP {$status}");
                self::assertStringContainsString('refus', $e->getMessage());
            }
        }
        $this->expectException(BrevoException::class);
        (new BrevoClient(''))->get('/account');
    }

    public function testWebhookKeyIsStableAndSecret(): void
    {
        self::assertSame(32, strlen(BrevoWebhook::key('cle-a')));
        self::assertSame(BrevoWebhook::key('cle-a'), BrevoWebhook::key('cle-a'));
        self::assertNotSame(BrevoWebhook::key('cle-a'), BrevoWebhook::key('cle-b'));
        self::assertSame('hardbounce', BrevoWebhook::normalize('hard_bounce'));
        self::assertSame('hardbounce', BrevoWebhook::normalize('hardBounce'));
    }

    public function testRefusalsSayWhereToFixThem(): void
    {
        $ip = \Keepnew\Admin\BrevoController::explain(new BrevoException('Brevo : We have detected you are using an unrecognised IP address 51.91.12.34. Add it here.', 401));
        self::assertStringContainsString('IP autorisées', $ip);
        self::assertStringContainsString('51.91.12.34', $ip);

        $key = \Keepnew\Admin\BrevoController::explain(new BrevoException('Brevo : Key not found', 401));
        self::assertStringContainsString('xkeysib-', $key);
        self::assertStringContainsString('Key not found', $key);
    }
}
