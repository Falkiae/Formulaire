<?php

declare(strict_types=1);

namespace Keepnew\Tests\Notification;

use Keepnew\Core\Database;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SentMessages;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/** Réglages → Messages envoyés : ce qui est compté, ce qui ne l'est pas, et les messages perdus. */
final class SentMessagesTest extends TestCase
{
    use Sandbox;

    private Database $db;
    private SentMessages $sent;
    private int $client;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        // Une période lointaine : les messages déjà en base ne gênent pas.
        $this->sent = new SentMessages($this->db, new \DateTimeImmutable('2041-04-10 09:00:00', new \DateTimeZone('UTC')));
        $this->client = $this->db->insert('customers', ['first_name' => 'Camille', 'last_name' => 'Essai', 'email' => 'camille.essai@example.test']);
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    /** @param array<string, mixed> $more */
    private function log(string $utc, string $channel = 'email', array $more = []): int
    {
        return $this->db->insert('notifications_log', $more + [
            'customer_id' => $this->client, 'event_key' => 'booking_confirmed', 'channel' => $channel,
            'recipient' => $channel === 'sms' ? '+32470000000' : 'camille.essai@example.test',
            'status' => 'sent', 'scheduled_at' => $utc, 'sent_at' => $utc,
        ]);
    }

    public function testCountsWhatReallyLeftForTheClients(): void
    {
        $this->log('2041-04-02 08:00:00', 'email', ['delivery_status' => 'délivré']);
        $this->log('2041-04-02 08:00:00', 'email', ['delivery_status' => 'ouvert']);
        $this->log('2041-04-03 08:00:00', 'email', ['delivery_status' => 'cliqué', 'event_key' => 'invoice_issued']);
        $this->log('2041-04-03 08:00:00');
        $this->log('2041-04-03 08:00:00', 'sms');
        // Jamais comptés : mode test, publicité, message annulé ou encore prévu, autre mois.
        $this->log('2041-04-03 08:00:00', 'email', ['provider_ref' => 'test:abc']);
        $this->log('2041-04-03 08:00:00', 'email', ['recipient' => 'meta_capi', 'event_key' => 'tracking_purchase']);
        $this->log('2041-04-03 08:00:00', 'email', ['status' => 'skipped', 'sent_at' => null, 'error' => 'Réservation annulée']);
        $this->log('2041-04-20 08:00:00', 'email', ['status' => 'queued', 'sent_at' => null]);
        $this->log('2041-03-03 08:00:00');

        $o = $this->sent->overview('mois');
        self::assertSame(['sent' => 4, 'arrived' => 3, 'opened' => 2, 'unknown' => 1, 'not_sent' => 0], $o['email']);
        self::assertSame(['sent' => 1, 'not_sent' => 0], $o['sms']);
        self::assertSame([['booking_confirmed', 3, 1], ['invoice_issued', 1, 0]], array_map(static fn (array $r): array => [$r['key'], $r['email'], $r['sms']], $o['rows']));
        self::assertSame([], $o['problems']);
        self::assertSame(1, $this->sent->overview('mois-dernier')['email']['sent']);
        self::assertSame(5, $this->sent->overview('annee')['email']['sent']);
        self::assertSame(0, $this->sent->overview('7j')['email']['sent'], 'Les 7 jours vont du 4 au 10 avril.');
    }

    public function testDaysFollowBrusselsTime(): void
    {
        $this->log('2041-03-31 22:30:00');          // 1er avril, 0:30 (heure d'été)
        $this->log('2041-04-30 21:30:00');          // 30 avril, 23:30
        $this->log('2041-04-30 22:30:00', 'sms');   // 1er mai

        $o = $this->sent->overview('mois');
        self::assertCount(30, $o['bars']);
        self::assertSame(['short' => '1', 'long' => 'lundi 1er avril', 'email' => 1, 'sms' => 0, 'future' => false], $o['bars'][0]);
        self::assertSame([1, 0, true], [$o['bars'][29]['email'], $o['bars'][29]['sms'], $o['bars'][29]['future']]);
        self::assertSame($o['email']['sent'] + $o['sms']['sent'], array_sum(array_map(static fn (array $b): int => $b['email'] + $b['sms'], $o['bars'])));

        $year = $this->sent->overview('annee')['bars'];
        self::assertCount(12, $year);
        self::assertSame([2, 1], [$year[3]['email'], $year[4]['sms']]);
        self::assertSame(['jeu. 4', 'mer. 10'], [$this->sent->overview('7j')['bars'][0]['short'], $this->sent->overview('7j')['bars'][6]['short']]);
    }

    public function testLostMessagesAreGroupedByClientUntilSentAgain(): void
    {
        $this->log('2041-04-02 08:00:00', 'email', ['delivery_status' => 'rebond définitif']);
        $this->log('2041-04-03 08:00:00', 'email', ['delivery_status' => 'rebond définitif', 'event_key' => 'invoice_issued']);
        $this->log('2041-04-04 08:00:00', 'sms', ['status' => 'skipped', 'sent_at' => null, 'error' => NotificationService::SMS_NOT_BELGIAN]);
        $failed = $this->log('2041-04-05 08:00:00', 'email', ['status' => 'failed', 'sent_at' => null, 'error' => 'Délai dépassé', 'event_key' => 'quote_sent']);

        $o = $this->sent->overview('mois');
        self::assertSame(4, $o['problem_count']);
        self::assertSame(
            [['email', "L'envoi a échoué", 1], ['sms', "Le numéro n'est pas un mobile belge", 1], ['email', "L'adresse e-mail n'existe pas", 2]],
            array_map(static fn (array $p): array => [$p['channel'], $p['reason'], $p['count']], $o['problems']),
        );
        self::assertSame(['Camille Essai', $this->client], [$o['problems'][0]['name'], $o['problems'][0]['customer_id']]);
        self::assertSame([2, 1], [$o['email']['sent'], $o['email']['not_sent']], 'Un envoi raté n\'est pas compté comme parti.');
        self::assertSame([0, 1], [$o['sms']['sent'], $o['sms']['not_sent']]);

        // Renvoyé avec succès : ce n'est plus un problème.
        $this->log('2041-04-06 08:00:00', 'email', ['event_key' => 'quote_sent']);
        self::assertSame(3, $this->sent->overview('mois')['problem_count']);
        self::assertGreaterThan(0, $failed);
        self::assertTrue(SentMessages::lost('sent', 'rebond définitif'));
        self::assertTrue(SentMessages::lost('failed', null));
        self::assertFalse(SentMessages::lost('sent', 'ouvert'));
        self::assertFalse(SentMessages::lost('sent', null));
    }

    public function testDetailNamesEveryClient(): void
    {
        $other = $this->db->insert('customers', ['company_name' => 'Atelier Essai', 'email' => 'atelier.essai@example.test']);
        $request = $this->db->insert('requests', ['customer_id' => $other, 'kind' => 'message', 'title' => 'Essai']);
        $this->log('2041-04-02 07:12:00', 'email', ['delivery_status' => 'ouvert']);
        $this->log('2041-04-03 07:12:00', 'email', ['customer_id' => null, 'request_id' => $request, 'delivery_status' => 'bloqué']);
        $this->log('2041-04-04 07:12:00', 'sms');
        $this->log('2041-04-05 07:12:00', 'email', ['customer_id' => null, 'recipient' => 'inconnu@example.test']);

        $d = $this->sent->detail('mois', 'booking_confirmed');
        self::assertNotNull($d);
        self::assertSame([3, 1, 'en avril', null], [$d['email'], $d['sms'], $d['words'], $d['next']]);
        self::assertSame(
            [['inconnu@example.test', 'Parti', null], ['Camille Essai', 'Parti', $this->client], ['Atelier Essai', 'Pas arrivé', $other], ['Camille Essai', 'Ouvert', $this->client]],
            array_map(static fn (array $p): array => [$p['name'], $p['state'], $p['customer_id']], $d['people']),
        );
        self::assertSame('Mardi 2 avril à 9:12', $d['people'][3]['when']);
        self::assertNull($this->sent->detail('mois', 'rug_ready'));
        self::assertSame('ces 7 derniers jours', $this->sent->detail('7j', 'booking_confirmed')['words'] ?? null);

        for ($i = 0; $i < SentMessages::PAGE; $i++) {
            $this->log('2041-04-06 07:12:00');
        }
        $d = $this->sent->detail('mois', 'booking_confirmed');
        self::assertSame([SentMessages::PAGE, SentMessages::PAGE], [$d['next'] ?? null, count($d['people'] ?? [])]);
        $rest = $this->sent->detail('mois', 'booking_confirmed', SentMessages::PAGE);
        self::assertSame([null, 4], [$rest['next'] ?? null, count($rest['people'] ?? [])]);
    }
}
