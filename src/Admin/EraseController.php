<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\SeriesService;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\ClientMute;

/**
 * Fenêtres « Annuler » (tout le bureau) et « Supprimer définitivement »
 * (administrateurs). Chargées au clic par public/assets/admin-ask.js ; sans
 * JavaScript, la même question s'affiche sur une page.
 */
final class EraseController
{
    /** Page montrée après la suppression. */
    private const LISTS = ['prestation' => '/admin/prestations', 'client' => '/admin/clients', 'demande' => '/admin/demandes', 'tapis' => '/admin/tapis'];

    /** Fiche où l'on revient si la suppression est refusée. */
    private const PAGES = ['prestation' => '/admin/job/', 'client' => '/admin/client/', 'demande' => '/admin/demande/', 'tapis' => '/admin/tapis/commande/'];

    /** D'où l'on venait : seules des pages qui existent encore. */
    private const BACK = '~^/admin/(accueil|dispatch|calendrier(/semaine)?|prestations|clients|demandes|tapis|client/\d+)(\?[^\s"<>]*)?$~';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly EraseService $erase,
        private readonly SeriesService $series,
    ) {
    }

    /** GET /admin/annuler/prestation/{id} */
    public function cancelForm(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $j = $this->db->selectOne(
            'SELECT j.booking_id, j.scheduled_start, b.status, c.first_name, c.last_name, c.company_name, c.email, c.phone,
                    (SELECT GROUP_CONCAT(label_snapshot ORDER BY id SEPARATOR \' + \') FROM booking_items WHERE booking_id = b.id) AS services
               FROM jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id WHERE j.id = :id',
            ['id' => $id],
        );
        if ($j === null) {
            throw new NotFoundException('Prestation introuvable.');
        }
        $series = SeriesService::enabled($this->db) ? $this->series->seriesOf((int) $j['booking_id']) : null;
        $muted = ClientMute::booking($this->db, (int) $j['booking_id']);
        $when = EraseService::when($j['scheduled_start']);

        return $this->ask($request, 'admin/_ask_cancel', [
            'job_id' => $id,
            'over' => in_array($j['status'], ['cancelled', 'completed'], true),
            'who' => EraseService::of(EraseService::name($j)),
            'what' => implode(' · ', array_filter([mb_strimwidth((string) $j['services'], 0, 70, '…'), $when !== '' ? $when : 'date à fixer'])),
            'following' => $series !== null ? count($this->series->followingIds((int) $j['booking_id'])) : 0,
            'muted' => $muted,
            'channels' => $muted ? '' : $this->channels('booking_cancelled', $j),
            'channels_all' => $muted ? '' : $this->channels('series_stopped', $j),
            'phone' => trim((string) $j['phone']),
        ], self::PAGES['prestation'] . $id);
    }

    /** GET /admin/supprimer/{what}/{id} */
    public function form(Request $request): Response
    {
        [$what, $id] = $this->target($request);
        $card = match ($what) {
            'prestation' => $this->erase->bookingCard($this->bookingOf($id)),
            'client' => $this->erase->customerCard($id),
            'demande' => $this->erase->requestCard($id),
            'tapis' => $this->erase->rugCard($id),
        };
        if ($card === null) {
            throw new NotFoundException('Déjà supprimé.');
        }

        return $this->ask($request, 'admin/_ask_erase', ['card' => $card, 'action' => '/admin/supprimer/' . $what . '/' . $id], self::PAGES[$what] . $id);
    }

    /** POST /admin/supprimer/{what}/{id} */
    public function erase(Request $request): Response
    {
        [$what, $id] = $this->target($request);
        $withCustomer = $request->bool('with_customer');
        $back = $request->string('back');
        $to = preg_match(self::BACK, $back) === 1 ? $back : self::LISTS[$what];
        try {
            switch ($what) {
                case 'prestation':
                    $booking = $this->bookingOf($id);
                    $customer = (int) ($this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $booking]) ?? 0);
                    $following = $request->string('scope') === 'following' ? $this->erase->followingOf($booking) : [];
                    $this->erase->eraseBooking($booking, $following, $request->bool('with_request'), $withCustomer);
                    $n = 1 + count($following);
                    $done = $n > 1 ? $n . ' rendez-vous supprimés.' : ($this->gone($customer) ? 'Prestation et fiche client supprimées.' : 'Prestation supprimée.');
                    break;
                case 'client':
                    $customer = $id;
                    $this->erase->eraseCustomer($id);
                    $done = 'Client et dossier supprimés.';
                    break;
                case 'demande':
                    $customer = (int) ($this->db->scalar('SELECT customer_id FROM requests WHERE id = :r', ['r' => $id]) ?? 0);
                    $orphan = $this->gone($customer);
                    $this->erase->eraseRequest($id, $withCustomer);
                    $done = !$orphan && $this->gone($customer) ? 'Demande et fiche client supprimées.' : 'Demande supprimée.';
                    break;
                default:
                    $customer = 0;
                    $this->erase->eraseRugOrder($id);
                    $done = 'Commande de tapis supprimée.';
            }
        } catch (\DomainException $e) {
            // La situation a changé pendant que la fenêtre était ouverte.
            $this->session->flash('erase_error', $e->getMessage());

            return $this->go($request, self::PAGES[$what] . $id);
        }
        if ($customer > 0 && $this->gone($customer) && str_starts_with($to, '/admin/client/' . $customer)) {
            $to = self::LISTS['client'];
        }
        $this->session->flash('erase_ok', $done);

        return $this->go($request, $to);
    }

    /** @return array{0:string, 1:int} */
    private function target(Request $request): array
    {
        $what = (string) $request->attribute('what');
        if (!isset(self::LISTS[$what])) {
            throw new NotFoundException('Page introuvable.');
        }

        return [$what, (int) $request->attribute('id')];
    }

    /** Une prestation s'ouvre par son intervention : c'est la commande qui se supprime. */
    private function bookingOf(int $jobId): int
    {
        $b = $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $jobId]);
        if ($b === null) {
            throw new NotFoundException('Prestation introuvable.');
        }

        return (int) $b;
    }

    private function gone(int $customerId): bool
    {
        return $this->db->scalar('SELECT 1 FROM customers WHERE id = :c AND anonymized_at IS NULL', ['c' => $customerId]) === null;
    }

    /** Fenêtre seule (chargée par admin-ask.js) ou page complète. */
    private function ask(Request $request, string $partial, array $data, string $page): Response
    {
        $data += ['csrf' => $this->csrf->field(), 'page' => $page, 'standalone' => !$request->bool('partial')];

        return $data['standalone']
            ? $this->view->render('admin/ask', ['partial' => $partial] + $data)
            : Response::html($this->view->capture($partial, $data));
    }

    /** admin-ask.js remplace la page lui-même : « Retour » ne mène pas à une fiche effacée. */
    private function go(Request $request, string $to): Response
    {
        return $request->bool('ajax') ? Response::json(['to' => $to]) : Response::redirect($to);
    }

    /**
     * Par où ce message peut vraiment joindre ce client.
     *
     * @param array<string, mixed> $c
     */
    private function channels(string $event, array $c): string
    {
        $active = array_column($this->db->select(
            'SELECT DISTINCT t.channel FROM notification_templates t JOIN notification_events e ON e.id = t.event_id
              WHERE e.event_key = :k AND e.is_active = 1 AND t.is_active = 1',
            ['k' => $event],
        ), 'channel');
        $out = [];
        if (in_array('email', $active, true) && trim((string) $c['email']) !== '') {
            $out[] = 'e-mail';
        }
        if (in_array('sms', $active, true) && trim((string) $c['phone']) !== '') {
            $out[] = 'SMS';
        }

        return implode(' et ', $out);
    }
}
