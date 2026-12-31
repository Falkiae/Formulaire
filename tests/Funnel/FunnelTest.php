<?php

declare(strict_types=1);

namespace Keepnew\Tests\Funnel;

use Keepnew\Auth\StayConnected;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Session;
use Keepnew\Funnel\FunnelRecorder;
use Keepnew\Funnel\FunnelStats;
use Keepnew\Geo\PostalNames;
use Keepnew\Http\Api\FunnelApiController;
use Keepnew\Tests\Support\Sandbox;
use PHPUnit\Framework\TestCase;

/**
 * Finances → Parcours : ce que le formulaire note, et ce que la page en dit.
 */
final class FunnelTest extends TestCase
{
    use Sandbox;

    private const PHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 Version/18.0 Mobile Safari/604.1';

    private Database $db;
    private FunnelRecorder $rec;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->db = $this->sandbox();
        $this->db->run('DELETE FROM funnel_visits');
        $this->db->run('DELETE FROM site_visits');
        $this->rec = new FunnelRecorder($this->db);
        $this->now = self::at('2041-04-10 12:00');
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    private static function at(string $utc): \DateTimeImmutable
    {
        return new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
    }

    /** @param array<string, mixed> $facts */
    private function open(string $step, array $facts = [], string $day = '2041-04-10', ?string $key = null): string
    {
        $key ??= bin2hex(random_bytes(16));
        $this->rec->form(['k' => $key, 'step' => $step] + $facts, self::at($day . ' 10:00'));

        return $key;
    }

    /** @return array<string, mixed> */
    private function row(string $key): array
    {
        return (array) $this->db->selectOne('SELECT * FROM funnel_visits WHERE visit_key = :k', ['k' => $key]);
    }

    /** @return array<string, mixed> */
    private function report(string $kind = 'mois', string $day = ''): array
    {
        return (new FunnelStats($this->db, $this->now))->report($kind, $day);
    }

    private function booking(int $cents): int
    {
        return $this->db->insert('bookings', [
            'reference' => 'PA-' . bin2hex(random_bytes(5)), 'total_cents' => $cents,
            'customer_id' => $this->db->insert('customers', ['first_name' => 'Alex', 'last_name' => 'Test', 'email' => bin2hex(random_bytes(6)) . '@example.test']),
        ]);
    }

    public function testOneOpeningIsOneLineAtItsFurthestStep(): void
    {
        $k = $this->open('where', ['d' => 'phone', 's' => 'google-ads', 'p' => '/tarifs']);
        $this->open('what', ['cart' => false], key: $k);
        $this->open('slot', ['cart' => true, 'slots' => 'some', 'first' => 5], key: $k);
        // Retour en arrière, puis un mois vide : ce qu'il a vu et atteint reste acquis.
        $this->open('what', ['slots' => 'none', 'first' => 40], key: $k);

        $row = $this->row($k);
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM funnel_visits'));
        self::assertSame(['2041-04-10', 'phone', 'google-ads', '/tarifs', 4, 'some', 5, 1], [
            $row['day'], $row['device'], $row['source'], $row['page'], (int) $row['step'], $row['slots'], (int) $row['first_slot_days'], (int) $row['in_cart'],
        ]);
    }

    public function testOutOfZonePostalCodeIsKeptThenForgottenOnceCorrected(): void
    {
        $k = $this->open('where', ['out' => '6000']);
        self::assertSame('6000', $this->row($k)['out_postal']);
        $this->open('where', ['cart' => false], key: $k);
        self::assertSame('6000', $this->row($k)['out_postal'], 'Une valeur absente ne change rien.');
        $this->open('where', ['out' => ''], key: $k);
        self::assertNull($this->row($k)['out_postal']);
        // Code qui n'existe pas : une faute de frappe.
        $this->open('where', ['out' => '9999'], key: $k);
        self::assertNull($this->row($k)['out_postal']);
    }

    public function testNothingUnexpectedIsStored(): void
    {
        foreach ([[], ['k' => 'court', 'step' => 'where'], ['k' => str_repeat('a', 32), 'step' => 'done'], ['k' => str_repeat('a', 32), 'step' => ['x']], ['k' => ['x'], 'step' => 'where']] as $bad) {
            $this->rec->form($bad, $this->now);
        }
        self::assertSame(0, (int) $this->db->scalar('SELECT COUNT(*) FROM funnel_visits'));

        $k = $this->open('where', ['d' => 'montre', 's' => '<script>', 'p' => '/tarifs?email=a@b.be', 'first' => 'x', 'cat' => '5', 'slots' => 'peut-être', 'out' => ['6000']]);
        $row = $this->row($k);
        self::assertSame(['desktop', 'direct', '', null, null, null, null], [$row['device'], $row['source'], $row['page'], $row['first_slot_days'], $row['category_id'], $row['slots'], $row['out_postal']]);
    }

    public function testOnlyTheServerConfirmsAndAddsTheRugsTakenDuringTheVisit(): void
    {
        $id = $this->booking(16600);
        $this->db->insert('rug_orders', [
            'customer_id' => (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :i', ['i' => $id]),
            'manage_token' => bin2hex(random_bytes(24)), 'visit_booking_id' => $id, 'total_cents' => 6900,
        ]);
        $k = $this->open('recap');
        $this->rec->booked($k, [$id], false);
        $this->open('recap', key: $k); // message du navigateur arrivé après
        $row = $this->row($k);
        self::assertSame([7, 'booking', 23500], [(int) $row['step'], $row['outcome'], (int) $row['total_cents']]);

        // Ouverture jamais comptée (robot, équipe) : la réservation ne crée rien.
        $this->rec->booked(bin2hex(random_bytes(16)), [$id], false);
        $this->rec->booked(null, [$id], false);
        $this->rec->rugOrdered('', 5000);
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM funnel_visits'));

        $q = $this->open('recap');
        $this->rec->booked($q, [$this->booking(9500)], true);
        $r = $this->open('recap');
        $this->rec->rugOrdered($r, 6900);
        self::assertSame(['quote', 'booking', 6900], [$this->row($q)['outcome'], $this->row($r)['outcome'], (int) $this->row($r)['total_cents']]);

        $now = $this->report()['now'];
        self::assertSame([3, 2, 1, 30400], [$now['done'], $now['bookings'], $now['quotes'], $now['cents']], 'Un devis demandé n\'est pas un montant réservé.');
    }

    public function testKeysAreForgottenTheNextDay(): void
    {
        $this->open('where', day: '2041-04-08');
        $yesterday = $this->open('where', day: '2041-04-09');
        $today = $this->open('where');
        self::assertSame(1, $this->rec->forgetKeys($this->now));
        self::assertNotSame([], $this->row($yesterday), 'Une ouverture en cours autour de minuit garde sa clé.');
        self::assertNotSame([], $this->row($today));
        self::assertSame(3, $this->report()['now']['opened']);
    }

    public function testFunnelReasonsAddUpAndWorstStepIsNamed(): void
    {
        $category = (int) $this->db->scalar('SELECT category_id FROM services WHERE id = :s', ['s' => $this->sofa]);
        $this->open('where', ['d' => 'phone', 'out' => '6000']);
        $this->open('where', ['d' => 'desktop']);
        $this->open('what', ['d' => 'phone', 'out' => '1000']); // a choisi l'atelier
        $this->open('details', ['d' => 'phone', 'util' => true]);
        $this->open('details', ['d' => 'phone', 'cart' => true]);
        $this->open('details', ['d' => 'phone']);
        $this->open('slot', ['d' => 'phone', 'cart' => true, 'slots' => 'none', 'cat' => $category]);
        $this->open('slot', ['d' => 'phone', 'cart' => true, 'slots' => 'some', 'first' => 12, 'cat' => $category]);
        $this->open('slot', ['d' => 'phone', 'cart' => true, 'slots' => 'some', 'first' => 10, 'cat' => $category]);
        $this->open('slot', ['d' => 'desktop', 'cart' => true, 'cat' => $category]);
        $this->open('contact', ['d' => 'phone', 'cerr' => true]);
        $this->open('recap', ['d' => 'phone', 'serr' => true, 'cerr' => true]);
        $done = $this->open('recap', ['d' => 'phone', 'slots' => 'some', 'first' => 3, 'cat' => $category]);
        $this->rec->booked($done, [$this->booking(11000)], false);

        $r = $this->report();
        $f = $r['funnel']['tous'];
        self::assertSame([1 => 13, 11, 10, 7, 3, 2, 1], $f['reached']);
        self::assertSame([1 => 2, 1, 3, 4, 1, 1], $f['stopped']);
        self::assertSame(4, $f['worst']);
        self::assertSame(['zone' => 1, 'where' => 1], $f['why'][1]);
        self::assertSame(['water' => 1, 'cart' => 1, 'price' => 1], $f['why'][3]);
        self::assertSame(['full' => 1, 'unseen' => 1, 'slots' => 2], $f['why'][4]);
        self::assertSame(['error' => 1], $f['why'][5]);
        self::assertSame(['refused' => 1], $f['why'][6]);
        foreach ($r['funnel'] as $d => $x) {
            foreach ($x['stopped'] as $i => $n) {
                self::assertSame($n, array_sum($x['why'][$i]), "{$d}, étape {$i}");
                self::assertSame($n, $x['reached'][$i] - $x['reached'][$i + 1], "{$d}, étape {$i}");
            }
        }
        foreach ([1, 4, 7] as $i) {
            self::assertSame($f['reached'][$i], $r['funnel']['phone']['reached'][$i] + $r['funnel']['desktop']['reached'][$i]);
        }
        self::assertSame([11, 3], [$f['leave_days'], $f['book_days']]);
        self::assertSame([['name' => 'Test', 'n' => 5, 'stopped' => 4]], $f['services']);
        self::assertSame(['people' => 2, 'workshop' => 1, 'towns' => [['label' => '1000 Bruxelles', 'n' => 1], ['label' => '6000 Charleroi', 'n' => 1]]], $r['zones']);
    }

    public function testOriginsBySourceAndPage(): void
    {
        foreach (['/', '/', '/', '/tarifs', '/tarifs', '/nettoyage-terrasse', '/blog/mon-article', '', '/nettoyage-tapis', '/contactez-nous'] as $i => $page) {
            $this->open('where', ['p' => $page, 's' => $i < 4 ? 'google' : 'meta']);
        }
        $k = $this->open('recap', ['p' => '/tarifs', 's' => 'google-ads']);
        $this->rec->booked($k, [$this->booking(20000)], false);
        $r = $this->report();
        self::assertSame(['Facebook et Instagram', 'Google, gratuit', 'Google Ads'], array_column($r['sources'], 'label'));
        self::assertSame(['label' => 'Google Ads', 'opened' => 1, 'done' => 1, 'cents' => 20000], $r['sources'][2]);
        self::assertCount(6, $r['pages']);
        self::assertSame(['label' => 'Tarifs', 'opened' => 3, 'done' => 1, 'cents' => 20000], $r['pages'][0]);
        self::assertSame('Accueil', $r['pages'][1]['label']);
        self::assertSame(['Autres pages', 2], [$r['pages'][5]['label'], $r['pages'][5]['opened']]);
        $names = array_column($r['pages'], 'label');
        self::assertContains('Directement sur le formulaire', $names);
        self::assertContains('Blog : Mon article', $names);
        self::assertSame(11, array_sum(array_column($r['pages'], 'opened')));
    }

    public function testComparisonIsFairAndOnlyWithACompletePeriod(): void
    {
        self::assertNull($this->report()['first']);
        $day = function (string $day, int $visits, int $opened): void {
            for ($i = 0; $i < $visits; $i++) {
                $this->rec->visit(['d' => 'phone', 's' => 'google'], self::at($day . ' 10:00'));
            }
            for ($i = 0; $i < $opened; $i++) {
                $this->open('where', day: $day);
            }
        };
        $day('2041-03-02', 10, 1);
        $day('2041-03-20', 30, 3);
        $day('2041-04-05', 12, 3);

        $r = $this->report();
        self::assertSame([12, 25], [$r['now']['visits'], $r['now']['visit_rate']]);
        self::assertSame(10, $r['prev']['visits'], 'Le 10 avril se compare au 10 mars, pas au mois entier.');
        self::assertTrue($r['prev']['same_day']);
        self::assertSame(10, $r['prev']['visit_rate'], 'Les pourcentages, eux, valent pour tout le mois.');
        self::assertSame(['Avril 2041', 'en avril', 'en mars'], [$r['p']['label'], $r['p']['when'], $r['p']['before']]);
        self::assertNull($r['next_link']);
        self::assertSame('/admin/parcours?periode=mois&du=2041-03-31', $r['prev_link']);

        $march = $this->report('mois', '2041-03-15');
        self::assertNull($march['prev'], 'Rien n\'était compté en février.');
        self::assertNull($march['prev_link']);
        self::assertSame('/admin/parcours?periode=mois&du=2041-04-01', $march['next_link']);
        self::assertNull($this->report('mois', '2041-02-01')['now']['visits']);

        // Semaine du 8 avril (lundi) : la précédente est comparable.
        $week = $this->report('semaine');
        self::assertSame(['Semaine du 8 avril', 'cette semaine', 'la semaine d\'avant'], [$week['p']['label'], $week['p']['when'], $week['p']['before']]);
        self::assertSame([0, 0], [$week['now']['visits'], $week['prev']['visits']]);
        self::assertNull($week['now']['visit_rate']);
        self::assertSame(['2041', 'en 2041'], [$this->report('annee')['p']['label'], $this->report('annee')['p']['when']]);
        foreach (['', 'demain', '2041-02-31', '2050-01-01', '0001-01-01'] as $bad) {
            self::assertSame('Avril 2041', $this->report('siècle', $bad)['p']['label']);
        }
    }

    public function testVisitsCountedLaterThanTheFormGiveNoWrongRate(): void
    {
        $this->open('where', day: '2041-04-02');
        $this->open('where', day: '2041-04-03');
        $before = $this->report()['now'];
        self::assertSame([2, null, null], [$before['opened'], $before['visits'], $before['visit_rate']]);
        for ($i = 0; $i < 4; $i++) {
            $this->rec->visit([], self::at('2041-04-09 10:00'));
        }
        $this->open('where', day: '2041-04-09');
        $now = $this->report()['now'];
        self::assertSame([4, 3, 25], [$now['visits'], $now['opened'], $now['visit_rate']], 'Une ouverture sur quatre visites, depuis qu\'on les compte.');
    }

    public function testDayIsBelgian(): void
    {
        $k = bin2hex(random_bytes(16));
        $this->rec->form(['k' => $k, 'step' => 'where'], self::at('2041-07-01 22:30'));
        self::assertSame('2041-07-02', $this->row($k)['day']);
    }

    public function testApiCountsVisitorsButNotRobotsNorTheTeam(): void
    {
        $session = new Session(false);
        $api = new FunnelApiController($this->rec, $session);
        $call = static function (string $what, string $body, string $agent = self::PHONE, string $cookie = '') use ($api): int {
            $headers = ['user-agent' => $agent, 'content-type' => 'text/plain;charset=UTF-8'] + ($cookie !== '' ? ['cookie' => $cookie] : []);

            return $api->{$what}(new Request('POST', '/api', [], [], [], $headers, [], $body))->status();
        };
        $count = fn (): array => [(int) $this->db->scalar('SELECT COUNT(*) FROM funnel_visits'), (int) $this->db->scalar('SELECT COALESCE(SUM(visits), 0) FROM site_visits')];
        $form = static fn (): string => (string) json_encode(['k' => bin2hex(random_bytes(16)), 'step' => 'where']);

        self::assertSame(204, $call('form', $form()));
        self::assertSame(204, $call('visit', '{"d":"phone","s":"meta"}'));
        self::assertSame([1, 1], $count());
        foreach (['', 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'Mozilla/5.0 HeadlessChrome/140.0', 'facebookexternalhit/1.1'] as $robot) {
            self::assertSame(204, $call('form', $form(), $robot));
            self::assertSame(204, $call('visit', '{}', $robot));
        }
        self::assertSame(204, $call('form', $form(), self::PHONE, StayConnected::COOKIE . '=abc.def'));
        foreach (['', 'pas du json', '"texte"', str_repeat('x', 5000)] as $junk) {
            self::assertSame(204, $call('form', $junk));
        }
        self::assertSame([1, 1], $count());

        try {
            $session->set('user_id', 1);
            $call('form', $form(), self::PHONE, 'kn_session=x');
            self::assertSame([1, 1], $count(), 'Équipe connectée dans ce navigateur.');
            $session->forget('user_id');
            $call('form', $form(), self::PHONE, 'kn_session=x');
            self::assertSame([2, 1], $count(), 'Ancien cookie, plus personne de connecté.');
        } finally {
            $session->logout();
        }
    }

    public function testAMissingTableNeverBreaksABooking(): void
    {
        $broken = new FunnelRecorder(new Database(new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION])));
        $log = ini_set('error_log', '/dev/null');
        try {
            $k = bin2hex(random_bytes(16));
            $broken->form(['k' => $k, 'step' => 'where']);
            $broken->visit([]);
            $broken->booked($k, [1], false);
            $broken->rugOrdered($k, 100);
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->addToAssertionCount(1);
    }

    public function testPostalNamesCoverBelgium(): void
    {
        foreach (['1000' => 'Bruxelles', '4000' => 'Liège', '4600' => 'Visé', '5000' => 'Namur', '6000' => 'Charleroi', '6700' => 'Arlon', '7000' => 'Mons', '9000' => 'Gent', '3500' => 'Hasselt', '8500' => 'Kortrijk'] as $code => $town) {
            self::assertSame($town, PostalNames::of((string) $code));
        }
        foreach (['', '0000', '9999', '400', '4000 '] as $none) {
            self::assertNull(PostalNames::of($none));
        }
    }
}
