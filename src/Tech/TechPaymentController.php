<?php

declare(strict_types=1);

namespace Keepnew\Tech;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Customer\BillingProfile;
use Keepnew\Invoice\FullInvoiceRule;
use Keepnew\Invoice\PaymentCorrection;
use Keepnew\Support\Clock;

/**
 * App technicien, « Corriger le paiement » : ses propres prestations et ses
 * retours de tapis, le jour même. Ensuite, c'est le bureau (PaymentCorrection).
 * « Sur facture » passe par un deuxième écran : le nom et l'adresse.
 */
final class TechPaymentController
{
    private const TOO_LATE = 'Le lendemain, seul le bureau peut corriger un paiement : appelez-le.';

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly PaymentCorrection $fix,
        private readonly BillingProfile $billing,
    ) {
    }

    /** GET /tech/job/{id}/paiement */
    public function form(Request $request): Response
    {
        return $this->show($request, $this->jobTarget($request));
    }

    /** POST /tech/job/{id}/paiement */
    public function save(Request $request): Response
    {
        return $this->apply($request, $this->jobTarget($request));
    }

    /** GET /tech/tapis/arret/{id}/paiement */
    public function rugForm(Request $request): Response
    {
        return $this->show($request, $this->rugTarget($request));
    }

    /** POST /tech/tapis/arret/{id}/paiement */
    public function rugSave(Request $request): Response
    {
        return $this->apply($request, $this->rugTarget($request));
    }

    /** @param array{tech:int, booking:int, back:string, url:string, today:bool} $t */
    private function show(Request $request, array $t): Response
    {
        $screen = $t['today'] ? $this->fix->screen($t['booking'], null, $t['tech']) : null;
        if ($screen === null) {
            return $this->back($t, $t['today'] ? 'Aucun paiement à corriger.' : self::TOO_LATE);
        }
        $billing = $request->string('etape') === 'facture' && $screen['needs_bill'];

        return $this->view->render('tech/payment-fix', [
            'csrf' => $this->csrf->field(),
            'fix' => $screen,
            'back' => $t['back'],
            'url' => $t['url'],
            'doc' => $billing ? $this->documentView($t['booking']) : null,
            'old' => (array) $this->session->pullFlash('tech_old', []),
            'flash_error' => $this->session->pullFlash('tech_error'),
        ]);
    }

    /** @param array{tech:int, booking:int, back:string, url:string, today:bool} $t */
    private function apply(Request $request, array $t): Response
    {
        $screen = $t['today'] ? $this->fix->screen($t['booking'], null, $t['tech']) : null;
        if ($screen === null) {
            return $this->back($t, $t['today'] ? 'Aucun paiement à corriger.' : self::TOO_LATE);
        }
        $in = PaymentCorrection::read($request);
        $toInvoice = $in['method'] === 'invoice' && $screen['method'] !== 'invoice' && $screen['needs_bill'];
        if ($toInvoice) {
            if ($request->string('etape') !== 'facture') {
                return Response::redirect($t['url'] . '?etape=facture');
            }
            $document = new EndDocument($this->db, $this->billing);
            $view = $this->documentView($t['booking']);
            $bill = EndDocument::read($request);
            $error = EndDocument::missing($bill, $view, true) ?? $document->save($t['booking'], $bill, $view, true);
            if ($error !== null) {
                $this->session->flash('tech_error', $error);
                $this->session->flash('tech_old', $bill);

                return Response::redirect($t['url'] . '?etape=facture');
            }
        }
        try {
            $r = $this->fix->apply($t['booking'], null, $in, $this->session->userId(), $t['tech'], 'app');
        } catch (\DomainException $e) {
            $this->session->flash('tech_error', $e->getMessage());

            return Response::redirect($t['url']);
        }
        $this->session->flash('tech_ok', 'Paiement corrigé : ' . $r['label'] . '.');

        return Response::redirect($t['back']);
    }

    /** @param array{back:string} $t */
    private function back(array $t, string $error): Response
    {
        $this->session->flash('tech_error', $error);

        return Response::redirect($t['back']);
    }

    /** @return array<string, mixed> « Facturer à », avec l'adresse du rendez-vous à défaut */
    private function documentView(int $bookingId): array
    {
        $bill = $this->billing->forBooking($bookingId);
        $customer = (int) $this->db->scalar('SELECT customer_id FROM bookings WHERE id = :b', ['b' => $bookingId]);

        return ['bill' => $bill] + (new EndDocument($this->db, $this->billing))->view($customer, null, $bill['full'], FullInvoiceRule::forBooking($this->db, $bookingId));
    }

    /** @return array{tech:int, booking:int, back:string, url:string, today:bool} */
    private function jobTarget(Request $request): array
    {
        $tech = $this->technicianId();
        $job = $this->db->selectOne(
            "SELECT j.id, j.booking_id FROM jobs j JOIN bookings b ON b.id = j.booking_id
              WHERE j.id = :id AND j.technician_id = :t AND j.status = 'completed' AND b.subscription_id IS NULL",
            ['id' => (int) $request->attribute('id'), 't' => $tech],
        );
        if ($job === null) {
            throw new NotFoundException('Rendez-vous introuvable.');
        }
        $url = '/tech/job/' . (int) $job['id'];

        return ['tech' => $tech, 'booking' => (int) $job['booking_id'], 'back' => $url, 'url' => $url . '/paiement', 'today' => PaymentCorrection::closedToday($this->db, (int) $job['id'])];
    }

    /** @return array{tech:int, booking:int, back:string, url:string, today:bool} */
    private function rugTarget(Request $request): array
    {
        $tech = $this->technicianId();
        $stop = $this->db->selectOne(
            "SELECT s.id, s.done_at, o.booking_id FROM rug_tour_stops s
               JOIN rug_tours t ON t.id = s.tour_id
               JOIN rug_orders o ON o.id = s.order_id
              WHERE s.id = :id AND t.technician_id = :t AND s.kind = 'return' AND s.status IN ('done', 'cancelled')
                AND s.done_at IS NOT NULL AND o.booking_id IS NOT NULL",
            ['id' => (int) $request->attribute('id'), 't' => $tech],
        );
        if ($stop === null) {
            throw new NotFoundException('Arrêt introuvable.');
        }
        $url = '/tech/tapis/arret/' . (int) $stop['id'];

        return ['tech' => $tech, 'booking' => (int) $stop['booking_id'], 'back' => $url, 'url' => $url . '/paiement', 'today' => self::isToday($stop['done_at'])];
    }

    /** Un instant stocké en UTC tombe-t-il aujourd'hui, à l'heure belge ? */
    public static function isToday(?string $utc): bool
    {
        return $utc !== null && Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), 'Y-m-d') === Clock::format(Clock::nowUtc(), 'Y-m-d');
    }

    private function technicianId(): int
    {
        $userId = $this->session->userId();
        $id = $userId !== null ? $this->db->scalar('SELECT id FROM technicians WHERE user_id = :u', ['u' => $userId]) : null;
        if ($id === null) {
            throw new HttpException(403, "Votre compte n'est rattaché à aucune fiche technicien.");
        }

        return (int) $id;
    }
}
