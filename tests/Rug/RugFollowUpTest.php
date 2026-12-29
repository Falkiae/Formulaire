<?php

declare(strict_types=1);

namespace Keepnew\Tests\Rug;

use Keepnew\Admin\RugController;
use Keepnew\Admin\RugDialogController;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Invoice\AccountableBridge;
use Keepnew\Invoice\InvoiceDispatcher;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Notification\MailerInterface;
use Keepnew\Rug\RugFollowUp;
use Keepnew\Rug\RugSheet;
use Keepnew\Rug\RugWords;
use Keepnew\Tests\Support\Sandbox;

/**
 * Suivi des tapis au bureau : ce qu'il faut faire, où en est chaque client,
 * la fiche, le passage du partenaire et les écrans.
 *
 * Tout est annulé à la fin de chaque test.
 */
final class RugFollowUpTest extends RugTestCase
{
    use Sandbox;

    private RugFollowUp $follow;
    private RugSheet $sheet;
    private int $admin = 0;
    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = RugWords::today();
        // Seules les commandes du test comptent.
        $this->db->run("UPDATE rug_orders SET status = 'cancelled' WHERE status = 'open'");
        $this->db->run('DELETE FROM rug_tour_stops');
        $this->admin = $this->db->insert('users', ['email' => 'suivi-' . bin2hex(random_bytes(4)) . '@example.test', 'password_hash' => '-', 'first_name' => 'Bureau', 'last_name' => 'Test', 'role' => 'admin']);
        // Le partenaire passe demain.
        $this->settings->save(['rug.partner_day' => (string) (new \DateTimeImmutable($this->today . ' +1 day'))->format('w'), 'rug.partner_days' => '7']);
        $this->settings->reset();
        $this->follow = new RugFollowUp($this->db, $this->tours, $this->settings);
        $this->sheet = new RugSheet($this->follow, $this->settings);
    }

    protected function tearDown(): void
    {
        $this->closeSandbox();
    }

    protected function connect(): Database
    {
        return $this->sandbox();
    }

    // --- Aides --------------------------------------------------------------------

    private function day(int $plus): string
    {
        return (new \DateTimeImmutable($this->today))->modify(sprintf('%+d days', $plus))->format('Y-m-d');
    }

    /** Suivi relu comme si on était ce jour-là. */
    private function at(int $plus): RugFollowUp
    {
        $this->follow->setToday($this->day($plus));

        return $this->follow;
    }

    /** @return list<int> tapis de la commande */
    private function ids(int $order): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->rugs->rugs($order));
    }

    /** Commande dont les tapis sont mesurés et à l'atelier. */
    private function atWorkshop(string $mode = 'home', array $rugs = [[300, 200]]): int
    {
        $order = $this->newOrder($mode, $rugs);
        $this->rugs->collect($order, array_fill_keys($this->ids($order), []), [], [], 1);

        return $order;
    }

    /** Commande prête à rendre, client prévenu. */
    private function ready(string $mode = 'home', array $rugs = [[300, 200]]): int
    {
        $order = $this->atWorkshop($mode, $rugs);
        $this->rugs->sendToPartner($this->ids($order), 1);
        $this->rugs->partnerBack(array_fill_keys($this->ids($order), ['result' => 'ok']), 1);

        return $order;
    }

    /** @return array<string, mixed>|null la ligne « À faire » de cette commande */
    private function task(int $order, int $plus = 0): ?array
    {
        $all = array_values(array_filter($this->at($plus)->tasks(), static fn (array $t): bool => $t['order'] === $order));
        self::assertLessThanOrEqual(1, count($all), 'une seule ligne par client');

        return $all[0] ?? null;
    }

    private function clientName(int $order): string
    {
        return (string) $this->follow->order($order)['name'];
    }

    /** @return array<string, mixed> */
    private function next(int $order, int $plus = 0): array
    {
        return $this->sheet->next($this->at($plus)->order($order));
    }

    // --- À faire --------------------------------------------------------------------

    public function testAClientWithoutADateMustBeCalled(): void
    {
        self::assertSame(0, $this->at(0)->count());
        $home = $this->newOrder('home', [[300, 200], [160, 230]]);
        $shop = $this->newOrder('atelier');

        $t = $this->task($home);
        self::assertSame(['fix', 'Appeler ' . $this->clientName($home), '2 tapis à aller chercher à Liège', 'Choisir une date', 'ask'], [$t['group'], $t['title'], $t['sub'], $t['label'], $t['go']]);
        self::assertSame('/admin/tapis/commande/' . $home . '/date', $t['href']);
        self::assertNotSame('', $t['phone']);
        self::assertSame('1 tapis à apporter à l\'atelier, sans date', $this->task($shop)['sub']);
        self::assertSame(2, $this->follow->count(), 'la pastille du menu compte les lignes');
        self::assertSame('Date à choisir : appeler le client', $this->next($home)['title']);
    }

    public function testClientsExpectedAtTheWorkshopToday(): void
    {
        $order = $this->newOrder('atelier');
        $this->db->run("UPDATE rug_orders SET dropoff_on = :d, dropoff_from = '10:00', dropoff_to = '11:30' WHERE id = :id", ['d' => $this->day(2), 'id' => $order]);

        self::assertNull($this->task($order), 'rien à faire avant le jour');
        self::assertSame(['Client arrivé', 'Changer la date'], array_column($this->next($order)['actions'], 'label'));

        $t = $this->task($order, 2);
        self::assertSame(['today', $this->clientName($order) . ' apporte 1 tapis', 'À l\'atelier, entre 10h et 11h30', 'Client arrivé'], [$t['group'], $t['title'], $t['sub'], $t['label']]);

        $t = $this->task($order, 3);
        self::assertSame(['fix', 'Choisir une date'], [$t['group'], $t['label']]);
        self::assertStringStartsWith('Client pas venu ', $t['sub']);
        self::assertSame('alert', $this->next($order, 3)['tone']);
    }

    public function testNobodyAtTheWorkshopIsAnnounced(): void
    {
        $order = $this->newOrder('atelier');
        // L'équipe du test ne travaille pas la nuit.
        $this->db->run("UPDATE rug_orders SET dropoff_on = :d, dropoff_from = '03:00', dropoff_to = '04:00' WHERE id = :id", ['d' => $this->day(1), 'id' => $order]);
        $t = array_values(array_filter($this->at(0)->tasks(), static fn (array $t): bool => $t['icon'] === 'alert'));
        self::assertCount(1, $t);
        self::assertSame(['tomorrow', 'Personne à l\'atelier demain', '1 client attendu entre 3h et 4h'], [$t[0]['group'], $t[0]['title'], $t[0]['sub']]);
    }

    public function testATourToValidateThenLateHours(): void
    {
        $order = $this->newOrder();
        $tour = $this->tours->addExtra($this->day(5), '09:00', '12:30', $this->tech['karim']);
        $this->rugs->schedulePickup($order, $tour, 1, true);
        self::assertNull($this->task($order), 'la date est fixée');
        self::assertStringStartsWith('On va le chercher ', $this->next($order)['title']);

        $this->db->run("UPDATE rug_tours SET status = 'closed' WHERE id = :id", ['id' => $tour]);
        $t = $this->at(4)->tasks();
        self::assertSame(['tomorrow', 'Tournée à valider', 'Karim, 9h à 12h30, 1 client', 'Voir et valider'], [$t[0]['group'], $t[0]['title'], $t[0]['sub'], $t[0]['label']]);

        // Pas répondue le soir venu : elle est encore à terminer le lendemain.
        $t = $this->at(6)->tasks();
        self::assertStringEndsWith(' pas terminée', $t[0]['title']);
        self::assertSame('Voir la tournée', $t[0]['label']);
        self::assertSame(['Encoder les tapis', 'Changer la date'], array_column($this->next($order, 6)['actions'], 'label'));
    }

    // --- Où en est chaque client ----------------------------------------------------

    public function testEachRugIsInOneStepOnly(): void
    {
        $this->newOrder('home', [[300, 200], [160, 230]]);
        $here = $this->atWorkshop();
        $away = $this->atWorkshop('home', [[200, 140], [120, 180]]);
        $this->rugs->sendToPartner($this->ids($away), 1);
        $ready = $this->ready();

        self::assertSame(['recevoir' => 2, 'atelier' => 1, 'partenaire' => 2, 'rendre' => 1], $this->at(0)->counts());
        self::assertSame([$here], array_column($this->follow->rows('atelier'), 'id'));
        self::assertSame([[$away, 2]], array_map(static fn (array $r): array => [$r['id'], $r['count']], $this->follow->rows('partenaire')));
        self::assertSame([$ready], array_column($this->follow->rows('rendre'), 'id'));

        $found = $this->follow->search((string) $this->rugs->rugs($here)[0]['number']);
        self::assertSame([$here], array_column($found, 'id'));
    }

    // --- Partenaire -----------------------------------------------------------------

    public function testThePartnerTakesAndBringsBack(): void
    {
        $order = $this->atWorkshop('home', [[300, 200], [160, 230]]);
        [$a, $b] = $this->ids($order);

        $p = $this->at(0)->passage();
        self::assertSame([$this->day(1), false, 2], [$p['date'], $p['is_today'], count($p['out'])]);
        self::assertNotContains('Le partenaire passe', array_column($this->follow->tasks(), 'title'));
        self::assertContains('Le partenaire passe', array_column($this->at(1)->tasks(), 'title'));
        self::assertSame('Le partenaire passe demain', $this->next($order)['sub']);

        // Ils partent : attendus au passage de la semaine suivante.
        $this->rugs->sendToPartner([$a, $b], 1);
        $p = $this->at(1)->passage();
        self::assertSame([0, 0, 2], [count($p['out']), count($p['back']), count($p['later'])]);
        $p = $this->at(8)->passage();
        self::assertSame([true, 2, 0], [$p['is_today'], count($p['back']), count($p['late'])]);
        self::assertContains('2 tapis pas revenus du partenaire', array_column($this->at(9)->tasks(), 'title'));

        // Un OK, l'autre avec un problème : le client n'est pas prévenu.
        $this->sent = [];
        $done = $this->rugs->partnerBack([$a => ['result' => 'ok'], $b => ['result' => 'problem', 'problem' => 'Tache persistante']], 1);
        self::assertSame(['ok' => 1, 'problem' => 1, 'later' => 0, 'told' => []], $done);
        self::assertSame(['ready', 'control'], array_column($this->rugs->rugs($order), 'status'));
        self::assertNull($this->rugs->find($order)['ready_notified_at']);
        self::assertSame([], $this->sent);

        $t = $this->task($order);
        self::assertSame([$this->clientName($order) . ' : tache persistante', '1 tapis revenu du partenaire', 'Régler le problème', 'sheet'], [$t['title'], $t['sub'], $t['label'], $t['go']]);
        self::assertSame(['Réglé, prêt à rendre', 'Le renvoyer au partenaire'], array_column($this->next($order)['actions'], 'label'));

        // Réglé : tout est prêt, le client est prévenu une seule fois.
        $this->rugs->solve($b, 1);
        self::assertSame(['ready', 'ready'], array_column($this->rugs->rugs($order), 'status'));
        self::assertNotNull($this->rugs->find($order)['ready_notified_at']);
        self::assertNotSame([], $this->sent);
        self::assertNull($this->task($order));
        self::assertSame('Prêts : le client choisit la date', $this->next($order)['title']);
    }

    public function testAProblemMustBeDescribedAndNothingIsSavedOtherwise(): void
    {
        $order = $this->atWorkshop('home', [[300, 200], [160, 230]]);
        [$a, $b] = $this->ids($order);
        $this->rugs->sendToPartner([$a, $b], 1);
        try {
            $this->rugs->partnerBack([$a => ['result' => 'ok'], $b => ['result' => 'problem', 'problem' => ' ']], 1);
            self::fail('un problème sans texte a été enregistré');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Décrivez le problème du tapis', $e->getMessage());
        }
        self::assertSame(['partner', 'partner'], array_column($this->rugs->rugs($order), 'status'));
    }

    public function testBackButCheckedLater(): void
    {
        $order = $this->atWorkshop();
        $this->rugs->sendToPartner($this->ids($order), 1);
        self::assertSame(1, $this->rugs->partnerBack([$this->ids($order)[0] => ['result' => 'later']], 1)['later']);

        self::assertContains('Contrôler 1 tapis', array_column($this->at(0)->tasks(), 'title'));
        self::assertSame('À contrôler', $this->next($order)['title']);
        self::assertSame(1, count($this->follow->passage()['control']));

        // Le même tapis passe ensuite à OK, une deuxième réponse ne change rien.
        $done = $this->rugs->partnerBack([$this->ids($order)[0] => ['result' => 'ok']], 1);
        self::assertSame([$this->clientName($order)], $done['told']);
        self::assertSame(['ok' => 0, 'problem' => 0, 'later' => 0, 'told' => []], $this->rugs->partnerBack([$this->ids($order)[0] => ['result' => 'ok']], 1));
    }

    public function testARugGoesBackToThePartner(): void
    {
        $order = $this->ready();
        $rug = $this->ids($order)[0];
        $this->rugs->sendBack($rug, 1);
        self::assertSame('atelier', $this->rugs->rug($rug)['status']);
        self::assertNull($this->rugs->find($order)['ready_notified_at'], 'le client sera prévenu à nouveau');
        self::assertContains($rug, array_map('intval', array_column($this->at(0)->passage()['out'], 'id')));

        // Un tapis encore chez le client ne peut pas y retourner.
        $this->expectException(ValidationException::class);
        $this->rugs->sendBack($this->ids($this->newOrder())[0], 1);
    }

    public function testARugWithAReturnDateCannotLeaveAgain(): void
    {
        $order = $this->ready();
        $this->rugs->scheduleReturn($order, $this->tours->addExtra($this->day(5), '09:00', '12:30', $this->tech['karim']), 1, true);
        try {
            $this->rugs->sendBack($this->ids($order)[0], 1);
            self::fail('le tapis est reparti alors que la date est fixée avec le client');
        } catch (ValidationException $e) {
            self::assertStringContainsString('La date est déjà fixée avec le client', $e->getMessage());
        }
        self::assertSame('ready', $this->rugs->rug($this->ids($order)[0])['status']);
    }

    // --- Prix pendant qu'on mesure ----------------------------------------------------

    public function testTheLivePriceIsTheOneSaved(): void
    {
        $order = $this->newOrder('home', [[300, 200], [160, 230]]);
        [$a, $b] = $this->ids($order);
        $announced = (int) $this->rugs->find($order)['total_cents'];

        $p = $this->rugs->preview($order, []);
        self::assertSame([true, $announced, $announced], [$p['same'], $p['old'], $p['total']]);
        self::assertTrue($this->rugs->preview($order, [$a => ['length' => '200', 'width' => '300']])['same'], 'longueur et largeur inversées : même tapis');

        $in = [$a => ['length' => 400, 'width' => 300], $b => ['absent' => true]];
        $p = $this->rugs->preview($order, $in);
        self::assertFalse($p['same']);
        self::assertArrayNotHasKey($b, $p['lines']);
        self::assertSame($announced, (int) $this->rugs->find($order)['total_cents'], 'rien n\'est enregistré');

        $this->rugs->collect($order, $in, [], [], 1);
        self::assertSame($p['total'], (int) $this->rugs->find($order)['total_cents']);
        self::assertSame($p['total'], (int) $this->rugs->priceDetail($order)['due']);
    }

    // --- Écrans -----------------------------------------------------------------------

    public function testEveryScreenOpens(): void
    {
        $away = $this->atWorkshop();
        $this->rugs->sendToPartner($this->ids($away), 1);
        $late = $this->ready();
        $new = $this->newOrder('home', [[300, 200], [160, 230]]);
        $here = $this->atWorkshop('atelier');
        $tour = $this->tours->addExtra($this->day(5), '09:00', '12:30', $this->tech['karim']);
        $this->rugs->schedulePickup($new, $tour, 1, true);
        [$list, $ask] = $this->controllers();

        $get = static fn (object $c, string $do, string $path, array $q = [], array $attr = []): string => $c->{$do}(new Request('GET', $path, $q, [], $attr))->body();
        $page = $get($list, 'index', '/admin/tapis');
        self::assertStringContainsString('À faire', $page);
        foreach (['recevoir' => $new, 'atelier' => $here, 'partenaire' => $away, 'rendre' => $late] as $step => $id) {
            $page = $get($list, 'index', '/admin/tapis', ['etape' => $step, 'fiche' => (string) $id]);
            self::assertStringContainsString($this->clientName($id), $page, $step);
            self::assertStringContainsString('kn-tp-steps', $page, $step);
        }
        self::assertStringContainsString($this->clientName($here), $get($list, 'partner', '/admin/tapis/partenaire'));
        self::assertStringContainsString($this->clientName($new), $get($list, 'tours', '/admin/tapis/tournees'));
        self::assertStringContainsString($this->clientName($new), $get($list, 'tour', '/admin/tapis/tournee/' . $tour, [], ['id' => $tour]));
        self::assertStringContainsString($this->clientName($late), $get($list, 'show', '/admin/tapis/commande/' . $late, [], ['id' => $late]));

        foreach (['arrival' => [$new, 'Enregistrer l\'arrivée'], 'date' => [$late, 'Choisir'], 'handBack' => [$late, 'Tapis rendus'], 'cancel' => [$new, 'Annuler']] as $do => [$id, $words]) {
            foreach ([['partial' => '1'], []] as $q) {
                self::assertStringContainsString($words, $get($ask, $do, '/admin/tapis/commande/' . $id . '/x', $q, ['id' => $id]), $do);
            }
        }
        self::assertStringContainsString('déjà reçus', $get($ask, 'arrival', '/admin/tapis/commande/' . $here . '/arrivee', ['partial' => '1'], ['id' => $here]));

        $json = json_decode($get($ask, 'price', '/admin/tapis/commande/' . $new . '/prix', ['rug' => [$this->ids($new)[0] => ['length' => '400', 'width' => '300']]], ['id' => $new]), true);
        $quote = $this->rugs->preview($new, [$this->ids($new)[0] => ['length' => 400, 'width' => 300]]);
        self::assertSame([$quote['total'], false], [$json['total'] ?? null, $json['same'] ?? null]);
    }

    public function testThePartnerFormSaves(): void
    {
        $order = $this->atWorkshop('home', [[300, 200], [160, 230]]);
        [$a, $b] = $this->ids($order);
        [$list] = $this->controllers();
        $post = static fn (string $do, array $body): string => (string) ($list->{$do}(new Request('POST', '/admin/tapis/partenaire', [], $body))->headers()['Location'] ?? '');

        $post('partnerSend', ['rugs' => [$a, $b]]);
        self::assertSame(['partner', 'partner'], array_column($this->rugs->rugs($order), 'status'));
        $post('partnerBack', ['r' => [$a => 'ok']]);
        self::assertSame(['ready', 'partner'], array_column($this->rugs->rugs($order), 'status'), 'sans réponse, le tapis reste chez le partenaire');
    }

    /** @return array{0:RugController, 1:RugDialogController} */
    private function controllers(): array
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            ini_set('session.use_cookies', '0');
            ini_set('session.use_only_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = ['user_id' => $this->admin, 'user_role' => 'admin', 'user_name' => 'Bureau'];
        $session = new Session(false);
        $csrf = new Csrf($session);
        $view = new View(dirname(__DIR__, 2) . '/views');
        $bills = new InvoiceDispatcher($this->db, $this->notifications, new AccountableBridge($this->db, $this->createMock(MailerInterface::class), new InvoicePdf($this->db)));
        $this->follow->setToday($this->today);

        return [
            new RugController($view, $session, $csrf, $this->db, $this->rugs, $this->tours, $this->settings, $this->notifications, $bills, $this->follow, $this->sheet),
            new RugDialogController($view, $session, $csrf, $this->db, $this->rugs, $this->tours, $this->settings, $this->follow),
        ];
    }
}
