<?php

declare(strict_types=1);

namespace Keepnew\Tests\Rug;

use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\AccountableBridge;
use Keepnew\Invoice\InvoiceDispatcher;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Notification\MailerInterface;
use Keepnew\Core\Csrf;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Rug\RugFollowUp;
use Keepnew\Support\Clock;
use Keepnew\Tech\TechRugController;

/**
 * Parcours complet des tapis, étape par étape, côté bureau et côté
 * technicien : tournée validée avant toute action, tapis « Emporté » dans la
 * camionnette jusqu'au dépôt, arrêts faits ou retirés verrouillés,
 * partenaire, contrôle, retour, absence, annulation, dépôt à l'atelier et
 * tapis pris pendant un rendez-vous.
 *
 * Test d'intégration MySQL : ignoré sans KN_TEST_DSN.
 */
final class RugWorkflowTest extends RugTestCase
{
    private Session $session;
    /** @var array{id:int, user_id:int} */
    private array $tech;
    /** @var array{id:int, user_id:int} */
    private array $otherTech;

    protected function setUp(): void
    {
        parent::setUp();
        if (session_status() !== PHP_SESSION_ACTIVE) {
            // Session sans cookie ni en-tête : rien n'est envoyé en CLI.
            ini_set('session.use_cookies', '0');
            ini_set('session.use_only_cookies', '0');
            ini_set('session.cache_limiter', '');
            @session_start();
        }
        $_SESSION = [];
        $this->session = new Session(false);
        $techs = $this->db->select('SELECT id, user_id FROM technicians WHERE user_id IS NOT NULL AND is_active = 1 ORDER BY id LIMIT 2');
        self::assertCount(2, $techs, 'Il faut deux techniciens avec un compte dans la base de test.');
        $this->tech = ['id' => (int) $techs[0]['id'], 'user_id' => (int) $techs[0]['user_id']];
        $this->otherTech = ['id' => (int) $techs[1]['id'], 'user_id' => (int) $techs[1]['user_id']];
        $this->actAs($this->tech);
    }

    // --- Aides --------------------------------------------------------------------

    private function today(int $plusDays = 0): string
    {
        return Clock::toDisplay(Clock::nowUtc())->modify(($plusDays >= 0 ? '+' : '') . $plusDays . ' days')->format('Y-m-d');
    }

    /** Tournée neuve (heure de départ libre tirée au hasard). */
    private function newTour(int $plusDays = 0, ?int $techId = null, bool $validated = false): int
    {
        $date = $this->today($plusDays);
        do {
            $from = sprintf('%02d:%02d', random_int(5, 9), random_int(0, 59));
        } while ($this->db->scalar('SELECT id FROM rug_tours WHERE tour_date = :d AND window_from = :f', ['d' => $date, 'f' => $from . ':00']) !== null);
        $id = $this->tours->addExtra($date, $from, '13:00', $techId ?? $this->tech['id']);
        if ($validated) {
            $this->rugs->validateTour($id, 1);
        }

        return $id;
    }

    /** @param array{id:int, user_id:int} $tech */
    private function actAs(array $tech): void
    {
        $_SESSION['user_id'] = $tech['user_id'];
    }

    private function controller(): TechRugController
    {
        return new TechRugController(new View(dirname(__DIR__, 2) . '/views'), $this->session, new Csrf($this->session), $this->db, $this->rugs, $this->tours, $this->dispatcher(), new BillingProfile($this->db));
    }

    private function dispatcher(): InvoiceDispatcher
    {
        return new InvoiceDispatcher($this->db, $this->notifications, new AccountableBridge($this->db, $this->createMock(MailerInterface::class), new InvoicePdf($this->db)));
    }

    private function post(string $action, int $id, array $body = []): Response
    {
        $req = new Request('POST', '/tech/tapis/arret/' . $id, [], $body, ['id' => $id]);

        return $this->controller()->{$action}($req);
    }

    private function get(string $action, int $id, string $attr = 'id'): string
    {
        return $this->controller()->{$action}(new Request('GET', '/tech/tapis/' . $id, [], [], [$attr => $id]))->body();
    }

    private function flashError(): ?string
    {
        return $this->session->pullFlash('tech_error');
    }

    private function stopStatus(int $stopId): string
    {
        return (string) $this->db->scalar('SELECT status FROM rug_tour_stops WHERE id = :id', ['id' => $stopId]);
    }

    private function tourStatus(int $tourId): string
    {
        return (string) $this->db->scalar('SELECT status FROM rug_tours WHERE id = :id', ['id' => $tourId]);
    }

    /** @return list<string> ce que « À faire » demande pour cette commande */
    private function toDo(int $orderId): array
    {
        $tasks = (new RugFollowUp($this->db, $this->tours, $this->settings))->tasks();

        return array_values(array_column(array_filter($tasks, static fn (array $t): bool => $t['order'] === $orderId), 'label'));
    }

    /** Étape du suivi où se trouve la commande. */
    private function stepOf(int $orderId): ?string
    {
        return RugFollowUp::stepOf((new RugFollowUp($this->db, $this->tours, $this->settings))->order($orderId) ?? []);
    }

    /** @return list<string> statuts des tapis de la commande (hors annulés) */
    private function rugStatuses(int $orderId): array
    {
        return array_values(array_map(
            static fn (array $r): string => (string) $r['status'],
            array_filter($this->rugs->rugs($orderId), static fn (array $r): bool => $r['status'] !== 'cancelled'),
        ));
    }

    private function eventCount(array $events, string $key): int
    {
        return count(array_filter($events, static fn ($e): bool => $e === $key));
    }

    /** Tapis tous prêts (dépôt, partenaire, contrôle) pour tester le retour. */
    private function makeReady(int $orderId): void
    {
        $ids = array_map(static fn (array $r): int => (int) $r['id'], array_filter($this->rugs->rugs($orderId), static fn (array $r): bool => $r['status'] !== 'cancelled'));
        $this->rugs->deposit($ids, 1, null, true);
        $lot = $this->rugs->sendToPartner($ids, 1);
        $this->rugs->lotReturn($lot, $ids, 1);
        foreach ($ids as $id) {
            $this->rugs->controlOk($id, 1);
        }
    }

    // --- 1. Tournée pas validée : rien ne bouge -------------------------------------

    public function testTechnicianCannotActOnATourTheOfficeHasNotValidated(): void
    {
        $order = $this->newOrder();
        $tour = $this->newTour();
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];
        $rug = (int) $this->rugs->rugs($order)[0]['id'];

        // Tournée ouverte : pas de SMS au client.
        self::assertNotContains('rug_pickup_time', $this->events($order));
        self::assertNull($this->rugs->stop($order, 'pickup')['notified_at']);

        // L'app le dit et ne propose ni « Je suis arrivé » ni le formulaire.
        $page = $this->get('tour', $tour);
        self::assertStringContainsString('pas encore validée par le bureau', $page);
        self::assertStringNotContainsString('Je suis arrivé', $page);
        $stopPage = $this->get('stop', $stop);
        self::assertStringContainsString('pas encore validée par le bureau', $stopPage);
        self::assertStringNotContainsString('/collecter', $stopPage);
        self::assertStringNotContainsString('/absent"', $stopPage);

        // Un envoi forcé est refusé : le tapis reste chez le client.
        $res = $this->post('collect', $stop, ['rug' => [$rug => ['length' => 300, 'width' => 200]]]);
        self::assertSame('/tech/tapis/arret/' . $stop, $res->headers()['location'] ?? null);
        self::assertStringContainsString('pas encore validée', (string) $this->flashError());
        self::assertSame(['to_collect'], $this->rugStatuses($order));
        self::assertSame('planned', $this->stopStatus($stop));
        self::assertNotContains('rug_collected', $this->events($order));

        // « Client absent » aussi.
        $this->post('absent', $stop, ['reason' => 'Personne, j\'ai attendu 10 minutes']);
        self::assertStringContainsString('pas encore validée', (string) $this->flashError());
        self::assertSame('planned', $this->stopStatus($stop));
        self::assertNull($this->rugs->find($order)['absent_status'] === 'pending' ? 'absent' : null);

        // Tournée fermée à la réservation mais pas validée : toujours bloqué.
        $this->tours->setOpen($tour, false);
        self::assertSame('closed', $this->tourStatus($tour));
        $this->post('collect', $stop, ['rug' => [$rug => ['length' => 300, 'width' => 200]]]);
        self::assertSame(['to_collect'], $this->rugStatuses($order));
    }

    // --- 2. Tournée validée : SMS, prise, camionnette, dépôt ------------------------

    public function testValidatedTourPickupGoesToTheVanUntilDeposited(): void
    {
        $order = $this->newOrder();
        $tour = $this->newTour();
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];
        $rug = (int) $this->rugs->rugs($order)[0]['id'];

        self::assertSame(1, $this->rugs->validateTour($tour, 1));
        self::assertSame('validated', $this->tourStatus($tour));
        self::assertContains('rug_pickup_time', $this->events($order));
        self::assertNotNull($this->rugs->stop($order, 'pickup')['notified_slot']);
        self::assertStringContainsString('Arrêt suivant', $this->get('tour', $tour));
        self::assertStringContainsString('/collecter', $this->get('stop', $stop));

        $res = $this->post('collect', $stop, ['rug' => [$rug => ['length' => 300, 'width' => 200, 'material' => 'Laine']]]);
        self::assertNull($this->flashError());
        self::assertStringStartsWith('/tech/tapis/arret/' . $stop . '?ok=', $res->headers()['location'] ?? '');
        self::assertStringContainsString('camionnette', (string) $this->session->pullFlash('tech_ok'));

        // Pas « à l'atelier » : dans la camionnette du technicien.
        $r = $this->rugs->rug($rug);
        self::assertSame('taken', $r['status']);
        self::assertSame($this->tech['id'], (int) $r['taken_by']);
        self::assertNotNull($r['taken_at']);
        self::assertMatchesRegularExpression('/^T-\d{2}-\d{4}$/', (string) $r['number']);
        self::assertSame('done', $this->stopStatus($stop));
        self::assertSame('done', $this->tourStatus($tour));
        self::assertContains('rug_collected', $this->events($order));
        self::assertContains($rug, array_map('intval', array_column($this->rugs->takenBy($this->tech['id']), 'id')));
        self::assertSame('atelier', $this->stepOf($order));
        self::assertStringContainsString('dans la camionnette', $this->get('tour', $tour));

        // Pas encore à l'atelier : il ne peut pas partir chez le partenaire.
        try {
            $this->rugs->sendToPartner([$rug], 1);
            self::fail('Un tapis dans la camionnette ne part pas chez le partenaire.');
        } catch (ValidationException) {
        }

        // Un autre technicien ne peut pas le déposer à sa place.
        self::assertSame(0, $this->rugs->deposit([$rug], $this->otherTech['user_id'], $this->otherTech['id']));
        self::assertSame('taken', $this->rugs->rug($rug)['status']);

        // « J'ai déposé » : à l'atelier, avec son nom dans l'historique.
        $res = $this->controller()->deposit(new Request('POST', '/tech/tapis/deposer', [], ['rug_ids' => [$rug], 'back' => '/tech/tapis/' . $tour]));
        self::assertSame('/tech/tapis/' . $tour, $res->headers()['location'] ?? null);
        self::assertSame('atelier', $this->rugs->rug($rug)['status']);
        self::assertNotContains($rug, array_map('intval', array_column($this->rugs->takenBy($this->tech['id']), 'id')));
        self::assertContains('deposited', array_column($this->rugs->events($order), 'kind'));

        // Un second dépôt ne change rien ; un lien de retour externe est ignoré.
        $res = $this->controller()->deposit(new Request('POST', '/tech/tapis/deposer', [], ['rug_ids' => [$rug], 'back' => '//evil.test']));
        self::assertSame('/tech', $res->headers()['location'] ?? null);
        self::assertStringContainsString('Cochez', (string) $this->flashError());
    }

    // --- 3. Arrêt fait ou retiré : verrouillé ----------------------------------------

    public function testDoneOrRemovedStopsAreLocked(): void
    {
        $order = $this->newOrder();
        $tour = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];
        $rug = (int) $this->rugs->rugs($order)[0]['id'];

        // Placé dans une tournée déjà validée : SMS tout de suite.
        self::assertContains('rug_pickup_time', $this->events($order));

        $this->post('collect', $stop, ['rug' => [$rug => ['length' => 300, 'width' => 200]]]);
        self::assertNull($this->flashError());

        // Deuxième envoi (double clic, retour arrière) : refusé, rien ne change.
        $before = $this->rugs->rug($rug);
        $this->post('collect', $stop, ['rug' => [$rug => ['length' => 500, 'width' => 400]]]);
        self::assertStringContainsString('déjà terminé', (string) $this->flashError());
        self::assertSame($before['price_cents'], $this->rugs->rug($rug)['price_cents']);

        // « Client absent » sur un arrêt fait : refusé partout.
        $this->post('absent', $stop, ['reason' => 'Personne, j\'ai attendu 10 minutes']);
        self::assertStringContainsString('déjà terminé', (string) $this->flashError());
        self::assertSame('done', $this->stopStatus($stop));
        try {
            $this->rugs->markAbsent($stop, 1);
            self::fail('Absent sur un arrêt fait.');
        } catch (ValidationException) {
        }
        // Et on ne retire pas un arrêt déjà fait de la tournée.
        try {
            $this->rugs->removeStop($stop, 1);
            self::fail('Retirer un arrêt fait.');
        } catch (ValidationException) {
        }
        self::assertSame('done', $this->stopStatus($stop));

        // Client retiré de la tournée par le bureau : le technicien est prévenu.
        $order2 = $this->newOrder();
        $tour2 = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order2, $tour2, 1, true);
        $stop2 = (int) $this->rugs->stop($order2, 'pickup')['id'];
        $this->rugs->removeStop($stop2, 1);
        self::assertNull($this->rugs->find($order2)['dropoff_on']);
        self::assertStringContainsString('retiré de la tournée', $this->get('stop', $stop2));
        $this->post('collect', $stop2, ['rug' => [(int) $this->rugs->rugs($order2)[0]['id'] => ['length' => 300, 'width' => 200]]]);
        self::assertStringContainsString('retiré de la tournée', (string) $this->flashError());
        self::assertSame(['to_collect'], $this->rugStatuses($order2));
        self::assertSame('cancelled', $this->stopStatus($stop2));
        // Retirer deux fois ne fait rien.
        $this->rugs->removeStop($stop2, 1);
        self::assertSame('cancelled', $this->stopStatus($stop2));
    }

    // --- 4. Tournée d'un autre jour ou d'un autre technicien -------------------------

    public function testFutureToursAndOtherTechniciansToursAreOffLimits(): void
    {
        $order = $this->newOrder();
        $tour = $this->newTour(3, null, true);
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];
        $rug = (int) $this->rugs->rugs($order)[0]['id'];

        self::assertStringContainsString('prévue le', $this->get('tour', $tour));
        $this->post('collect', $stop, ['rug' => [$rug => ['length' => 300, 'width' => 200]]]);
        self::assertStringContainsString('prévue le', (string) $this->flashError());
        self::assertSame(['to_collect'], $this->rugStatuses($order));

        self::assertNull(TechRugController::lockReason('validated', '2026-12-21', '2026-12-21'));
        self::assertNull(TechRugController::lockReason('done', '2026-12-20', '2026-12-21'));
        self::assertNotNull(TechRugController::lockReason('validated', '2026-12-22', '2026-12-21'));
        self::assertNotNull(TechRugController::lockReason('open', '2026-12-21', '2026-12-21'));
        self::assertNotNull(TechRugController::lockReason('closed', '2026-12-21', '2026-12-21'));

        // Tournée confiée à un collègue : invisible pour lui.
        $this->actAs($this->otherTech);
        try {
            $this->get('tour', $tour);
            self::fail('Tournée d\'un autre technicien visible.');
        } catch (NotFoundException) {
        }
        try {
            $this->post('collect', $stop, ['rug' => [$rug => ['length' => 300, 'width' => 200]]]);
            self::fail('Arrêt d\'un autre technicien modifiable.');
        } catch (NotFoundException) {
        }
    }

    /** « Prendre en avance » : confirmé, le client sort de la tournée ; les autres gardent leur heure. */
    public function testRugsCanBeTakenBeforeTheTourDay(): void
    {
        $early = $this->newOrder();
        $other = $this->newOrder();
        $tour = $this->newTour(3);
        $this->rugs->schedulePickup($early, $tour, 1, true);
        $this->rugs->schedulePickup($other, $tour, 1, true);
        $this->rugs->validateTour($tour, 1);
        $stop = (int) $this->rugs->stop($early, 'pickup')['id'];
        $otherStop = $this->rugs->stop($other, 'pickup');
        $rug = (int) $this->rugs->rugs($early)[0]['id'];
        $measures = ['rug' => [$rug => ['length' => 300, 'width' => 200]]];

        // Sans confirmation : rien ne bouge, même « Client absent ».
        self::assertStringContainsString('Prendre en avance', $this->get('stop', $stop));
        self::assertStringNotContainsString('/collecter', $this->get('stop', $stop));
        $this->post('collect', $stop, $measures);
        self::assertStringContainsString('prévue le', (string) $this->flashError());
        $this->post('absent', $stop, ['reason' => 'Personne sur place', 'avance' => '1']);
        self::assertNotNull($this->flashError());
        self::assertSame('planned', $this->stopStatus($stop));

        // Aucun tapis donné : l'enlèvement reste prévu, l'écran de mesure revient.
        $res = $this->post('collect', $stop, ['avance' => '1', 'rug' => [$rug => ['absent' => '1']]]);
        self::assertStringContainsString('reste prévu dans la tournée', (string) $this->flashError());
        self::assertStringContainsString('avance=1', (string) json_encode($res->headers(), JSON_UNESCAPED_SLASHES));
        self::assertSame(['to_collect'], $this->rugStatuses($early));

        $this->post('collect', $stop, $measures + ['avance' => '1']);
        self::assertNull($this->flashError());
        self::assertSame(['taken'], $this->rugStatuses($early));
        self::assertSame($this->tech['id'], (int) $this->rugs->rugs($early)[0]['taken_by']);
        self::assertContains('pickup_early', array_column($this->rugs->events($early), 'kind'));
        $page = $this->get('stop', $stop);
        self::assertStringContainsString((string) $this->rugs->rugs($early)[0]['number'], $page);
        self::assertStringNotContainsString('ne passez pas chez lui', $page);

        // La tournée garde l'autre client, à la même heure, et reste ouverte au travail.
        self::assertSame([(int) $otherStop['id']], array_map(static fn (array $s): int => (int) $s['id'], $this->tours->stops($tour)));
        self::assertSame($otherStop['eta'], $this->rugs->stop($other, 'pickup')['eta']);
        self::assertSame([], $this->tours->changedSlots($tour));
        self::assertSame('validated', $this->tourStatus($tour));

        // Deux fois de suite : refusé, sans second numéro.
        $this->post('collect', $stop, $measures + ['avance' => '1']);
        self::assertStringContainsString('déjà terminé', (string) $this->flashError());

        // Le jour même n'est pas « en avance ».
        self::assertFalse(\Keepnew\Rug\RugService::isEarly(['kind' => 'pickup', 'status' => 'planned', 'tour_date' => '2026-12-29'], '2026-12-29'));
    }

    /** « Rendre en avance » : confirmé, encaissé et facturé comme le jour prévu ; le client sort de la tournée. */
    public function testRugsCanBeReturnedBeforeTheTourDay(): void
    {
        $order = $this->newOrder();
        $other = $this->newOrder();
        $rug = (int) $this->rugs->rugs($order)[0]['id'];
        $this->rugs->collect($order, [$rug => ['length' => 300, 'width' => 200]], [], [], 1);
        $tour = $this->newTour(3);
        $this->rugs->scheduleReturn($order, $tour, 1, true);
        $this->rugs->schedulePickup($other, $tour, 1, true);
        $this->rugs->validateTour($tour, 1);
        $stop = (int) $this->rugs->stop($order, 'return')['id'];
        $otherStop = $this->rugs->stop($other, 'pickup');
        $pay = ['method' => 'cash', 'received' => '1'];

        // Pas encore prêts : rien à rendre, même en forçant l'adresse.
        $page = $this->get('stop', $stop);
        self::assertStringContainsString('pas encore prêts', $page);
        self::assertStringNotContainsString('tk-early', $page);
        $this->post('giveBack', $stop, $pay + ['avance' => '1']);
        self::assertStringContainsString('pas prêts', (string) $this->flashError());
        self::assertSame('planned', $this->stopStatus($stop));

        // Prêts, sans confirmation : rien ne bouge.
        $this->makeReady($order);
        $page = $this->get('stop', $stop);
        self::assertStringContainsString('Rendre en avance', $page);
        self::assertStringNotContainsString('/rendre"', $page);
        $this->post('giveBack', $stop, $pay);
        self::assertStringContainsString('prévue le', (string) $this->flashError());
        self::assertSame('open', $this->rugs->find($order)['status']);

        // Confirmé, sans moyen de paiement : l'écran de paiement revient.
        $res = $this->post('giveBack', $stop, ['avance' => '1']);
        self::assertStringContainsString('payé', (string) $this->flashError());
        self::assertStringContainsString('avance=1', (string) json_encode($res->headers(), JSON_UNESCAPED_SLASHES));

        $due = $this->rugs->priceDetail($order)['due'];
        $this->post('giveBack', $stop, $pay + ['avance' => '1']);
        self::assertNull($this->flashError());
        $o = $this->rugs->find($order);
        self::assertSame('returned', $o['status']);
        self::assertSame(['returned'], $this->rugStatuses($order));
        self::assertSame('paid', (string) $this->db->scalar('SELECT payment_status FROM bookings WHERE id = :b', ['b' => (int) $o['booking_id']]));
        self::assertSame($due, (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :b', ['b' => (int) $o['booking_id']]));
        self::assertContains('return_early', array_column($this->rugs->events($order), 'kind'));
        $page = $this->get('stop', $stop);
        self::assertStringContainsString('Tapis rendus', $page);
        self::assertStringNotContainsString('ne passez pas chez lui', $page);
        // Le paiement se corrige comme après un retour le jour prévu.
        self::assertStringContainsString('/tech/tapis/arret/' . $stop . '/paiement', $page);

        // La tournée garde l'autre client, à la même heure, et n'est pas « terminée ».
        self::assertSame([(int) $otherStop['id']], array_map(static fn (array $s): int => (int) $s['id'], $this->tours->stops($tour)));
        self::assertSame($otherStop['eta'], $this->rugs->stop($other, 'pickup')['eta']);
        self::assertSame('validated', $this->tourStatus($tour));

        // Deux fois de suite : refusé, une seule commande facturée.
        $this->post('giveBack', $stop, $pay + ['avance' => '1']);
        self::assertStringContainsString('déjà terminé', (string) $this->flashError());
        self::assertSame((int) $o['booking_id'], (int) $this->rugs->find($order)['booking_id']);
    }

    /** Tapis prêts sans date de retour : listés, rendus et encaissés sans tournée. */
    public function testReadyRugsWithoutAReturnDateCanBeReturned(): void
    {
        $listed = fn (int $id): bool => \Keepnew\Rug\RugService::readyWithoutDate($this->db, $id) !== [];
        $order = $this->newOrder();
        $rug = (int) $this->rugs->rugs($order)[0]['id'];
        $this->rugs->collect($order, [$rug => ['length' => 300, 'width' => 200]], [], [], 1);
        $pay = ['method' => 'cash', 'received' => '1'];

        // Pas encore prêts : ni listés, ni rendus par l'adresse directe.
        self::assertFalse($listed($order));
        $this->post('giveBackOrder', $order, $pay);
        self::assertStringContainsString('ne sont pas prêts', (string) $this->flashError());
        self::assertSame('open', $this->rugs->find($order)['status']);

        $this->makeReady($order);
        self::assertTrue($listed($order));
        self::assertStringContainsString('/tech/tapis/commande/' . $order . '"', $this->get('ready', $order));
        $page = $this->get('order', $order);
        self::assertStringContainsString('Rendre maintenant', $page);
        self::assertStringContainsString('aucune date de retour prévue', $page);
        self::assertStringNotContainsString('/rendre"', $page);
        self::assertStringNotContainsString('/absent"', $page);

        // Une date choisie : il quitte la liste, l'arrêt de la tournée prend le relais.
        $tour = $this->newTour(3, $this->otherTech['id']);
        $this->rugs->scheduleReturn($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'return')['id'];
        self::assertFalse($listed($order));
        $this->post('giveBackOrder', $order, $pay);
        self::assertStringContainsString('a maintenant une date', (string) $this->flashError());
        self::assertSame('open', $this->rugs->find($order)['status']);
        $this->rugs->removeStop($stop, 1);
        self::assertTrue($listed($order));

        // Client absent, frais à décider : le bureau d'abord.
        $this->db->run("UPDATE rug_orders SET absent_status = 'pending' WHERE id = :o", ['o' => $order]);
        self::assertFalse($listed($order));
        $this->post('giveBackOrder', $order, $pay);
        self::assertStringContainsString('décider des frais', (string) $this->flashError());
        $this->rugs->decideAbsence($order, false, 1);
        self::assertTrue($listed($order));

        // Moyen de paiement oublié : l'écran de paiement revient.
        $res = $this->post('giveBackOrder', $order, []);
        self::assertStringContainsString('payé', (string) $this->flashError());
        self::assertSame('/tech/tapis/commande/' . $order . '?maintenant=1', $res->headers()['location'] ?? null);

        $res = $this->post('giveBackOrder', $order, $pay);
        self::assertNull($this->flashError());
        $o = $this->rugs->find($order);
        self::assertSame('returned', $o['status']);
        self::assertSame(['returned'], $this->rugStatuses($order));
        $job = $this->db->selectOne('SELECT id, technician_id, status FROM jobs WHERE booking_id = :b', ['b' => (int) $o['booking_id']]);
        self::assertSame([$this->tech['id'], 'completed'], [(int) $job['technician_id'], $job['status']]);
        self::assertSame('/tech/job/' . (int) $job['id'] . '/termine', $res->headers()['location'] ?? null);
        self::assertSame('paid', (string) $this->db->scalar('SELECT payment_status FROM bookings WHERE id = :b', ['b' => (int) $o['booking_id']]));

        // Deux fois de suite : refusé, une seule commande facturée.
        self::assertFalse($listed($order));
        $this->post('giveBackOrder', $order, $pay);
        self::assertStringContainsString('déjà été rendus', (string) $this->flashError());
        self::assertSame((int) $o['booking_id'], (int) $this->rugs->find($order)['booking_id']);

        // Dépôt à l'atelier : le client vient les reprendre, pas de liste.
        $atelier = $this->newOrder('atelier');
        $this->db->run("UPDATE rugs SET status = 'ready' WHERE order_id = :o", ['o' => $atelier]);
        self::assertFalse($listed($atelier));
    }

    /** Rendus au bureau avant la tournée : elle reste à faire, sans ce client. */
    public function testOfficeReturnBeforeTheTourDayDoesNotCloseTheTour(): void
    {
        $order = $this->newOrder();
        $rug = (int) $this->rugs->rugs($order)[0]['id'];
        $this->rugs->collect($order, [$rug => ['length' => 300, 'width' => 200]], [], [], 1);
        $this->makeReady($order);
        $tour = $this->newTour(3, null, true);
        $this->rugs->scheduleReturn($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'return')['id'];
        $this->rugs->completeReturn($order, 'qr', 1);
        self::assertSame('cancelled', $this->stopStatus($stop));
        self::assertSame('validated', $this->tourStatus($tour));
        self::assertSame([], $this->tours->stops($tour));
    }

    /** Seul client d'une tournée pas encore validée : elle n'est pas « terminée » avant son jour. */
    public function testEarlyPickupOfTheOnlyClientLeavesTheTourUsable(): void
    {
        $order = $this->newOrder();
        $tour = $this->newTour(3);
        $this->db->run("UPDATE rug_tours SET status = 'closed' WHERE id = :t", ['t' => $tour]);
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $rug = (int) $this->rugs->rugs($order)[0]['id'];
        $this->post('collect', (int) $this->rugs->stop($order, 'pickup')['id'], ['avance' => '1', 'rug' => [$rug => ['length' => 300, 'width' => 200]]]);
        self::assertSame(['taken'], $this->rugStatuses($order));
        self::assertSame('closed', $this->tourStatus($tour));
        $later = $this->newOrder();
        $this->rugs->schedulePickup($later, $tour, 1, true);
        self::assertSame('planned', $this->stopStatus((int) $this->rugs->stop($later, 'pickup')['id']));
    }

    // --- 5. Parcours complet à domicile, par le technicien ---------------------------

    public function testFullHomeFlowThroughTheTechnicianApp(): void
    {
        $order = $this->newOrder('home', [[300, 200], [150, 100], [100, 60]]);
        [$a, $b, $c] = array_map(static fn (array $r): int => (int) $r['id'], $this->rugs->rugs($order));
        $announced = (int) $this->rugs->find($order)['total_cents'];
        $pickupTour = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order, $pickupTour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];

        // Mesures invalides : refusé, rien n'est enregistré.
        $this->post('collect', $stop, ['rug' => [$a => ['length' => 5, 'width' => 5]]]);
        self::assertStringContainsString('Mesures invalides', (string) $this->flashError());
        self::assertSame(['to_collect', 'to_collect', 'to_collect'], $this->rugStatuses($order));
        self::assertSame('planned', $this->stopStatus($stop));

        // A plus grand, B tel quel, C pas confié, un tapis donné en plus.
        $this->post('collect', $stop, [
            'rug' => [$a => ['length' => 320, 'width' => 210], $b => [], $c => ['absent' => 1]],
            'extra' => [['length' => 120, 'width' => 80, 'material' => 'Coton']],
        ]);
        self::assertNull($this->flashError());
        $rugs = array_column($this->rugs->rugs($order, true), null, 'id');
        self::assertSame('cancelled', $rugs[$c]['status']);
        self::assertSame(['taken', 'taken', 'taken'], $this->rugStatuses($order));
        self::assertSame([320, 210], [(int) $rugs[$a]['length_cm'], (int) $rugs[$a]['width_cm']]);
        self::assertSame([150, 100], [(int) $rugs[$b]['length_cm'], (int) $rugs[$b]['width_cm']]);
        $o = $this->rugs->find($order);
        self::assertSame($announced, (int) $o['announced_cents']);
        self::assertNotSame($announced, (int) $o['total_cents']);
        self::assertContains('price_changed', array_column($this->rugs->events($order), 'kind'));
        $ids = array_map('intval', array_column(array_filter($this->rugs->rugs($order), static fn (array $r): bool => $r['status'] === 'taken'), 'id'));
        self::assertCount(3, $ids);

        // Rendu impossible tant que tout n'est pas prêt.
        try {
            $this->rugs->completeReturn($order, 'cash', 1);
            self::fail('Rendu avec des tapis encore dans la camionnette.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('pas prêts', $e->getMessage());
        }

        // Dépôt, partenaire (seulement les tapis à l'atelier), retour du lot.
        self::assertSame(3, $this->rugs->deposit($ids, $this->tech['user_id'], $this->tech['id']));
        $lot = $this->rugs->sendToPartner($ids, 1);
        self::assertSame(['partner', 'partner', 'partner'], $this->rugStatuses($order));
        self::assertSame(2, $this->rugs->lotReturn($lot, array_slice($ids, 0, 2), 1));
        self::assertSame('at_partner', (string) $this->db->scalar('SELECT status FROM rug_lots WHERE id = :l', ['l' => $lot]));
        self::assertSame(1, $this->rugs->lotReturn($lot, [$ids[2]], 1));
        self::assertSame('returned', (string) $this->db->scalar('SELECT status FROM rug_lots WHERE id = :l', ['l' => $lot]));
        self::assertSame(0, $this->rugs->lotReturn($lot, $ids, 1));

        // Anomalie : bloque le contrôle et la demande de retour.
        $this->rugs->setAnomaly($ids[0], 'Tache persistante', 1);
        try {
            $this->rugs->controlOk($ids[0], 1);
            self::fail('Contrôle OK malgré une anomalie.');
        } catch (ValidationException) {
        }
        $this->rugs->controlOk($ids[1], 1);
        $this->rugs->controlOk($ids[2], 1);
        self::assertNull($this->rugs->find($order)['ready_notified_at']);
        self::assertNotContains('rug_ready', $this->events($order));
        $this->rugs->setAnomaly($ids[0], '', 1);
        $this->rugs->controlOk($ids[0], 1);
        self::assertNotNull($this->rugs->find($order)['ready_notified_at']);
        // Un message par canal (e-mail + SMS), une seule fois.
        $readyCount = $this->eventCount($this->events($order), 'rug_ready');
        self::assertGreaterThanOrEqual(1, $readyCount);
        self::assertFalse($this->rugs->readyCheck($order));
        $this->rugs->setStatus($ids[0], 'ready', 1);
        self::assertSame($readyCount, $this->eventCount($this->events($order), 'rug_ready'));

        // Retour dans une tournée déjà validée : SMS de l'heure tout de suite.
        $returnTour = $this->newTour(0, null, true);
        $this->rugs->chooseReturn($order, $returnTour, null, null, true);
        $rStop = (int) $this->rugs->stop($order, 'return')['id'];
        self::assertContains('rug_return_time', $this->events($order));
        $stopPage = $this->get('stop', $rStop);
        self::assertStringContainsString('Tapis à rendre', $stopPage);
        self::assertStringContainsString('Comment le client paie', $stopPage);
        self::assertStringNotContainsString('n° 3', $stopPage);

        // Rendu sans moyen de paiement : refusé.
        $this->post('giveBack', $rStop, []);
        self::assertStringContainsString('payé', (string) $this->flashError());
        self::assertSame('open', $this->rugs->find($order)['status']);

        $due = $this->rugs->priceDetail($order)['due'];
        // Le client veut une facture : facture complète, l'adresse est obligatoire.
        $this->post('giveBack', $rStop, ['method' => 'qr', 'received' => '1', 'wants_invoice' => '1', 'bill_kind' => 'particulier', 'bill_last' => 'Exemple']);
        self::assertStringContainsString('la rue', (string) $this->flashError());
        self::assertSame('open', $this->rugs->find($order)['status']);

        $res = $this->post('giveBack', $rStop, [
            'method' => 'qr', 'received' => '1', 'wants_invoice' => '1', 'bill_kind' => 'particulier', 'bill_last' => 'Exemple',
            'bill_street' => 'Rue Saint-Gilles', 'bill_number' => '10', 'bill_postal' => '4000', 'bill_city' => 'Liège',
        ]);
        self::assertSame('/tech/tapis/arret/' . $rStop, $res->headers()['location'] ?? null);
        $o = $this->rugs->find($order);
        self::assertSame('returned', $o['status']);
        self::assertSame(['returned', 'returned', 'returned'], $this->rugStatuses($order));
        self::assertSame('done', $this->stopStatus($rStop));
        self::assertSame('done', $this->tourStatus($returnTour));
        $booking = $this->db->selectOne('SELECT * FROM bookings WHERE id = :b', ['b' => (int) $o['booking_id']]);
        self::assertSame($due, (int) $booking['total_cents']);
        self::assertSame('paid', $booking['payment_status']);
        self::assertSame($this->tech['id'], (int) $this->db->scalar('SELECT technician_id FROM jobs WHERE booking_id = :b', ['b' => (int) $booking['id']]));
        self::assertSame('draft', $this->db->scalar('SELECT status FROM invoices WHERE booking_id = :b', ['b' => (int) $booking['id']]));
        self::assertSame((string) $due, (string) $this->db->scalar('SELECT amount_cents FROM rug_tour_stops WHERE id = :id', ['id' => $rStop]));

        // Rendu une deuxième fois : refusé, pas de seconde facture.
        $this->post('giveBack', $rStop, ['method' => 'cash']);
        self::assertStringContainsString('déjà terminé', (string) $this->flashError());
        self::assertSame(1, (int) $this->db->scalar('SELECT COUNT(*) FROM bookings WHERE notes = :n', ['n' => 'Tapis · commande n° ' . $order]));
        try {
            $this->rugs->completeReturn($order, 'cash', 1);
            self::fail('Commande rendue deux fois.');
        } catch (NotFoundException) {
        }
    }

    // --- 6. Absences ----------------------------------------------------------------

    public function testAbsenceAtPickupAndAtReturn(): void
    {
        // Absent à l'enlèvement : à rappeler, frais au choix du bureau.
        $order = $this->newOrder();
        $tour = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];
        $res = $this->post('absent', $stop, ['reason' => 'Personne, j\'ai attendu 10 minutes']);
        self::assertSame('/tech/tapis/' . $tour, $res->headers()['location'] ?? null);
        $o = $this->rugs->find($order);
        self::assertSame('absent', $this->stopStatus($stop));
        self::assertSame('pending', $o['absent_status']);
        self::assertNull($o['dropoff_on']);
        self::assertSame(0, (int) $o['fee_cents']);
        self::assertSame('done', $this->tourStatus($tour));
        self::assertSame(['Facturer ou non'], $this->toDo($order));

        // Nouvelle tournée, tapis pris : l'absence en attente est levée sans frais.
        $tour2 = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order, $tour2, 1, true);
        $stop2 = (int) $this->rugs->stop($order, 'pickup')['id'];
        $this->post('collect', $stop2, ['rug' => [(int) $this->rugs->rugs($order)[0]['id'] => []]]);
        self::assertNull($this->flashError());
        self::assertSame('waived', $this->rugs->find($order)['absent_status']);
        self::assertSame(0, (int) $this->rugs->find($order)['fee_cents']);

        // Absent au retour : le bureau facture les frais, ajoutés au rendu.
        $this->makeReady($order);
        $rt = $this->newTour(0, null, true);
        $this->rugs->chooseReturn($order, $rt, null, null, true);
        $rStop = (int) $this->rugs->stop($order, 'return')['id'];
        $this->post('absent', $rStop, ['reason' => 'Autre raison', 'detail' => 'Chien']);
        $o = $this->rugs->find($order);
        self::assertSame('pending', $o['absent_status']);
        self::assertNull($o['return_on']);
        $this->rugs->decideAbsence($order, true, 1);
        $fee = $this->settings->int('rug.absent_fee_cents', 2500);
        self::assertSame($fee, (int) $this->rugs->find($order)['fee_cents']);
        // Décider deux fois ne double pas les frais.
        $this->rugs->decideAbsence($order, true, 1);
        self::assertSame($fee, (int) $this->rugs->find($order)['fee_cents']);

        $rt2 = $this->newTour(0, null, true);
        $this->rugs->chooseReturn($order, $rt2, null, null, true);
        $due = $this->rugs->priceDetail($order)['due'];
        $bookingId = $this->rugs->completeReturn($order, 'transfer', 1, $this->tech['id']);
        self::assertSame($due, (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :b', ['b' => $bookingId]));
        self::assertSame('pending', (string) $this->db->scalar('SELECT payment_status FROM bookings WHERE id = :b', ['b' => $bookingId]));
        self::assertNotNull($this->db->scalar("SELECT id FROM booking_items WHERE booking_id = :b AND label_snapshot LIKE 'Frais de déplacement%'", ['b' => $bookingId]));
    }

    // --- 7. Annulation --------------------------------------------------------------

    public function testCancellingAnOrder(): void
    {
        // Avant l'enlèvement : retiré de la tournée, tapis annulés.
        $order = $this->newOrder();
        $tour = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $stop = (int) $this->rugs->stop($order, 'pickup')['id'];
        $this->rugs->cancel($order, 'client injoignable', 1);
        self::assertSame('cancelled', $this->rugs->find($order)['status']);
        self::assertSame('cancelled', $this->stopStatus($stop));
        self::assertSame([], $this->rugStatuses($order));
        $this->post('collect', $stop, ['rug' => [(int) $this->rugs->rugs($order, true)[0]['id'] => []]]);
        self::assertNotNull($this->flashError());
        try {
            $this->rugs->collect($order, [(int) $this->rugs->rugs($order, true)[0]['id'] => []], [], [], null, $this->tech['id']);
            self::fail('Collecte d\'une commande annulée.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('annulée', $e->getMessage());
        }
        try {
            $this->rugs->schedulePickup($order, $this->newTour(1), 1, true);
            self::fail('Tournée pour une commande annulée.');
        } catch (ValidationException) {
        }

        // Après l'enlèvement : refusé, les tapis sont chez nous.
        $order2 = $this->newOrder();
        $tour2 = $this->newTour(0, null, true);
        $this->rugs->schedulePickup($order2, $tour2, 1, true);
        $this->post('collect', (int) $this->rugs->stop($order2, 'pickup')['id'], ['rug' => [(int) $this->rugs->rugs($order2)[0]['id'] => []]]);
        try {
            $this->rugs->cancel($order2, '', 1);
            self::fail('Annulation avec un tapis dans la camionnette.');
        } catch (ValidationException $e) {
            self::assertStringContainsString('déjà pris en charge', $e->getMessage());
        }
        self::assertSame('open', $this->rugs->find($order2)['status']);
        self::assertSame(['taken'], $this->rugStatuses($order2));
    }

    // --- 8. Placement dans les tournées ----------------------------------------------

    public function testSchedulingGuards(): void
    {
        $order = $this->newOrder();

        // Tournée passée ou terminée.
        $past = $this->newTour(-2);
        try {
            $this->rugs->schedulePickup($order, $past, 1, true);
            self::fail('Tournée passée.');
        } catch (ValidationException) {
        }
        $done = $this->newTour(1);
        $this->db->run("UPDATE rug_tours SET status = 'done' WHERE id = :id", ['id' => $done]);
        try {
            $this->rugs->schedulePickup($order, $done, 1, true);
            self::fail('Tournée terminée.');
        } catch (ValidationException) {
        }
        // Revalider une tournée terminée ne la rouvre pas.
        $this->rugs->validateTour($done, 1);
        self::assertSame('done', $this->tourStatus($done));

        // Tournée fermée sans forcer : refusé ; en forçant : accepté.
        $closed = $this->newTour(2);
        $this->tours->setOpen($closed, false);
        try {
            $this->rugs->schedulePickup($order, $closed, 1);
            self::fail('Tournée fermée.');
        } catch (ValidationException) {
        }
        $this->rugs->schedulePickup($order, $closed, 1, true);
        self::assertSame($this->today(2), $this->rugs->find($order)['dropoff_on']);

        // Déplacé dans une autre tournée : l'ancien arrêt est annulé.
        $old = (int) $this->rugs->stop($order, 'pickup')['id'];
        $other = $this->newTour(4);
        $this->rugs->schedulePickup($order, $other, 1, true);
        self::assertSame('cancelled', $this->stopStatus($old));
        self::assertSame($other, (int) $this->rugs->stop($order, 'pickup')['tour_id']);
        self::assertSame(1, (int) $this->db->scalar("SELECT COUNT(*) FROM rug_tour_stops WHERE order_id = :o AND kind = 'pickup' AND status = 'planned'", ['o' => $order]));

        // Dépôt à l'atelier : jamais de tournée.
        $atelier = $this->newOrder('atelier', [[200, 140]]);
        try {
            $this->rugs->schedulePickup($atelier, $other, 1, true);
            self::fail('Tournée pour un dépôt à l\'atelier.');
        } catch (ValidationException) {
        }

        // Tapis déjà pris : pas de nouvel enlèvement.
        $order2 = $this->newOrder();
        $this->rugs->collect($order2, [(int) $this->rugs->rugs($order2)[0]['id'] => []], [], [], 1);
        try {
            $this->rugs->schedulePickup($order2, $other, 1, true);
            self::fail('Enlèvement de tapis déjà pris.');
        } catch (ValidationException) {
        }

        // Supprimer une tournée : ses clients passent « à rappeler ».
        $this->rugs->deleteTour($other, 1);
        self::assertNull($this->tours->find($other));
        self::assertNull($this->rugs->find($order)['dropoff_on']);
        self::assertSame(['Choisir une date'], $this->toDo($order));
    }

    // --- 9. Dépôt et retrait à l'atelier ---------------------------------------------

    public function testAtelierDropoffFlow(): void
    {
        $date = $this->today(5);
        $order = $this->rugs->create([
            'mode' => 'atelier', 'source' => 'phone',
            'rugs' => [['length' => 200, 'width' => 140]],
            'customer' => ['first_name' => 'Léa', 'last_name' => 'A' . bin2hex(random_bytes(3)), 'phone' => '0471' . random_int(100000, 999999)],
            'slot' => ['date' => $date, 'from' => '10:00', 'to' => '11:30'],
        ], 1, true);
        $o = $this->rugs->find($order);
        self::assertSame($date, $o['dropoff_on']);
        self::assertNull($o['address_id']);
        self::assertSame(2000, $this->rugs->priceDetail($order)['discount']);

        // Reçu au bureau : directement à l'atelier, pas de camionnette.
        $rug = (int) $this->rugs->rugs($order)[0]['id'];
        $this->rugs->collect($order, [$rug => []], [], [], 1);
        $r = $this->rugs->rug($rug);
        self::assertSame('atelier', $r['status']);
        self::assertNull($r['taken_by']);
        self::assertStringContainsString('Reçu à l\'atelier', implode(' | ', array_column($this->rugs->events($order), 'note')));

        $lot = $this->rugs->sendToPartner([$rug], 1);
        $this->rugs->lotReturn($lot, [$rug], 1);
        $this->rugs->controlOk($rug, 1);
        $this->rugs->chooseReturn($order, null, ['date' => $this->today(9), 'from' => '16:00', 'to' => '18:00'], 1, true);
        self::assertSame($this->today(9), $this->rugs->find($order)['return_on']);
        // Pas de tournée de retour pour un retrait à l'atelier.
        self::assertNull($this->rugs->stop($order, 'return'));

        $due = $this->rugs->priceDetail($order)['due'];
        $bookingId = $this->rugs->completeReturn($order, 'cash', 1);
        self::assertSame($due, (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :b', ['b' => $bookingId]));
        self::assertSame('workshop', (string) $this->db->scalar('SELECT mode FROM jobs WHERE booking_id = :b', ['b' => $bookingId]));
        self::assertNotNull($this->db->scalar("SELECT id FROM bookings WHERE id = :b AND discount_cents > 0", ['b' => $bookingId]));
    }

    // --- 10. Tapis pris pendant un rendez-vous ----------------------------------------

    public function testRugsTakenDuringAVisit(): void
    {
        $bookingId = $this->newVisitBooking();
        $order = $this->rugs->create([
            'mode' => 'home', 'source' => 'site', 'visit_booking_id' => $bookingId,
            'rugs' => [['length' => 200, 'width' => 140]],
            'customer' => ['first_name' => 'Léa', 'last_name' => 'V' . bin2hex(random_bytes(3)), 'phone' => '0471' . random_int(100000, 999999)],
            'address' => ['street' => 'Rue Saint-Gilles', 'number' => '10', 'postal_code' => '4000', 'city' => 'Liège'],
        ], 1);
        // Pas d'e-mail séparé ni de tournée : la confirmation du RDV suffit.
        self::assertNotContains('rug_received', $this->events($order));
        self::assertNull($this->rugs->stop($order, 'pickup'));

        // « Pas emporté » : alerte pour le placer dans une tournée.
        $this->rugs->notTaken($order, 'Pas de place', '', 1, $this->tech['id']);
        self::assertSame(['Choisir une date'], $this->toDo($order));

        // Emporté : camionnette, puis dépôt. L'alerte disparaît.
        $rug = (int) $this->rugs->rugs($order)[0]['id'];
        $this->rugs->collect($order, [$rug => []], [], [], $this->tech['user_id'], $this->tech['id'], true);
        self::assertSame('taken', $this->rugs->rug($rug)['status']);
        self::assertNull($this->rugs->find($order)['not_taken_reason']);
        self::assertSame([], $this->toDo($order));

        // Plus de 24 h sans dépôt : alerte.
        $this->db->run('UPDATE rugs SET taken_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 HOUR) WHERE id = :id', ['id' => $rug]);
        self::assertSame(['Déposé à l\'atelier'], $this->toDo($order));

        // RDV annulé après coup : les tapis pris ne sont pas annulés.
        $this->rugs->cancelForVisit($bookingId, 1);
        self::assertSame('open', $this->rugs->find($order)['status']);

        $this->rugs->deposit([$rug], $this->tech['user_id'], $this->tech['id']);
        self::assertSame('atelier', $this->rugs->rug($rug)['status']);

        // RDV annulé avant : la commande de tapis est annulée avec lui.
        $booking2 = $this->newVisitBooking();
        $order2 = $this->rugs->create([
            'mode' => 'home', 'source' => 'site', 'visit_booking_id' => $booking2,
            'rugs' => [['length' => 200, 'width' => 140]],
            'customer' => ['first_name' => 'Léa', 'last_name' => 'W' . bin2hex(random_bytes(3)), 'phone' => '0471' . random_int(100000, 999999)],
            'address' => ['street' => 'Rue Saint-Gilles', 'number' => '10', 'postal_code' => '4000', 'city' => 'Liège'],
        ], 1);
        $this->rugs->cancelForVisit($booking2, 1);
        self::assertSame('cancelled', $this->rugs->find($order2)['status']);
        self::assertNull($this->rugs->forVisit($booking2));
    }

    private function newVisitBooking(): int
    {
        $customer = (int) $this->db->scalar('SELECT id FROM customers WHERE anonymized_at IS NULL ORDER BY id LIMIT 1');
        $id = $this->db->insert('bookings', [
            'reference' => 'TMP-' . bin2hex(random_bytes(6)),
            'customer_id' => $customer,
            'booking_mode' => 'instant',
            'status' => 'confirmed',
            'payment_status' => 'not_required',
            'subtotal_cents' => 0, 'discount_cents' => 0, 'vat_cents' => 0, 'total_cents' => 0, 'vat_rate_bp' => 2100,
            'manage_token' => bin2hex(random_bytes(24)),
            'notes' => 'Test tapis pendant le RDV',
        ]);

        return $id;
    }

    // --- 11. Le planning du technicien ----------------------------------------------

    public function testPlanningShowsTheTourStateAndTheVan(): void
    {
        $order = $this->newOrder();
        $tour = $this->newTour();
        $this->rugs->schedulePickup($order, $tour, 1, true);
        $row = $this->db->selectOne('SELECT status FROM rug_tours WHERE id = :id', ['id' => $tour]);
        self::assertSame('open', $row['status']);
        self::assertStringContainsString('à valider par le bureau', $this->renderPlanningCard($tour, true));
        self::assertStringNotContainsString('à valider', $this->renderPlanningCard($tour, false));
    }

    private function renderPlanningCard(int $tourId, bool $locked): string
    {
        $view = new View(dirname(__DIR__, 2) . '/views');

        return $view->render('tech/planning', [
            'csrf' => '', 'tech' => ['id' => $this->tech['id'], 'first_name' => 'Test', 'last_name' => 'Tech'],
            'date' => $this->today(), 'now' => '07:00', 'team_tab' => false, 'rating' => false,
            'stops' => [[
                'id' => $tourId, 'type' => 'tap', 'href' => '/tech/tapis/' . $tourId, 'status' => 'scheduled', 'locked' => $locked,
                'customer' => 'Tournée tapis', 'phone' => '', 'services' => '1 enlèvement', 'place' => '', 'address' => '', 'due' => 0, 'rugs' => 0,
                'start_local' => '08:00', 'end_local' => '12:00', 'notes' => '',
            ]],
            'tomorrow' => ['date' => $this->today(1), 'count' => 0],
            'flash' => null, 'flash_error' => null, 'rugs_taken' => [], 'work_day' => null,
            'now_ts' => time(), 'presence' => [], 'to_rate' => [], 'rugs_ready' => 0, 'cash' => false,
            'role' => 'technician', 'changes' => [],
        ])->body();
    }
}
