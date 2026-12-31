<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\Utilities;
use Keepnew\Catalog\CatalogRepository;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Customer\BillingProfile;
use Keepnew\Customer\CustomerRepository;
use Keepnew\Geo\NominatimGeocoder;
use Keepnew\Invoice\AccountableBridge;
use Keepnew\Invoice\InvoiceDispatcher;
use Keepnew\Invoice\FullInvoiceRule;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationService;
use Keepnew\Review\SatisfactionService;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;
use Keepnew\Technician\Leave;

/**
 * Fiche job : client, prestations, réponses au formulaire, photos avant/après,
 * historique de statut, notes internes, et replanification (date/heure +
 * technicien) réutilisant la détection de conflit/trajet du dispatch.
 */
final class JobController
{
    private const STATUSES = ['scheduled', 'en_route', 'in_progress', 'completed', 'cancelled', 'no_show'];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly DispatchService $dispatch,
        private readonly RescheduleAvailabilityService $availability,
        private readonly NominatimGeocoder $geocoder,
        private readonly BookingService $bookings,
        private readonly NotificationService $notifications,
        private readonly BookingEditService $edits,
        private readonly CatalogRepository $catalog,
        private readonly FinanceService $finance,
        private readonly InvoiceService $invoices,
        private readonly BillingProfile $billing,
        private readonly AccountableBridge $accountable,
        private readonly InvoiceDispatcher $dispatcher,
        private readonly ?\Keepnew\Subscription\SubscriptionService $subscriptions = null,
        private readonly ?\Keepnew\Coupon\BookingCouponService $bookingCoupons = null,
        private readonly ?\Keepnew\Booking\SeriesService $series = null,
        private readonly ?\Keepnew\Invoice\PaymentCorrection $paymentFix = null,
    ) {
    }

    /**
     * GET /admin/job/{id}[?partial=1] — la fiche job. En partiel (appelée en
     * fetch() depuis le panneau coulissant du calendrier/dispatch), ne rend
     * que le contenu (admin/job/_panel), sans le châssis de page — même
     * template que la page complète, réutilisé aux deux endroits pour ne rien
     * dupliquer. Repli naturel sans JS ou sur mobile : la page complète.
     */
    public function show(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $data = $this->jobData($id);
        // Prestation tout juste créée « pour la planifier moi-même » : le
        // sélecteur de créneaux s'ouvre directement.
        $data['autoopen_schedule'] = $request->bool('planifier');
        // Accueil → « Non » : les deux choix (atelier, annuler) sont ouverts.
        $data['utilities_open'] = $request->string('eau') === 'non';

        if ($request->bool('partial')) {
            return Response::html($this->view->capture('admin/job/_panel', $data));
        }

        return $this->view->render('admin/job', $data);
    }

    /**
     * @return array<string, mixed>
     */
    private function jobData(int $id): array
    {
        $job = $this->db->selectOne(
            'SELECT j.*, b.reference, b.id AS booking_id, b.created_at AS booking_created_at, b.notes AS booking_notes,
                    b.payment_status, b.status AS booking_status, b.total_cents AS booking_total_cents, c.id AS customer_id, c.first_name, c.last_name, c.phone, c.email, c.email_status,
                    a.street, a.number, a.postal_code, a.city, a.access_notes, a.lat, a.lng,
                    t.first_name AS tech_first, t.last_name AS tech_last
             FROM jobs j
             JOIN bookings b ON b.id = j.booking_id
             JOIN customers c ON c.id = b.customer_id
             LEFT JOIN addresses a ON a.id = j.address_id
             LEFT JOIN technicians t ON t.id = j.technician_id
             WHERE j.id = :id',
            ['id' => $id],
        );
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }

        // Comble a posteriori les coordonnées manquantes (adresse créée avant
        // l'ajout du géocodage) — ponctuel, jamais bloquant : la fiche s'affiche
        // normalement même si le géocodage échoue.
        if ($job['mode'] === 'onsite' && $job['lat'] === null && $job['address_id'] !== null && ($job['street'] ?? '') !== '') {
            $coords = $this->geocoder->geocode(
                (string) $job['street'],
                (string) ($job['number'] ?? ''),
                (string) $job['postal_code'],
                (string) $job['city'],
            );
            if ($coords !== null) {
                $this->db->run(
                    'UPDATE addresses SET lat = :lat, lng = :lng WHERE id = :id',
                    ['lat' => $coords['lat'], 'lng' => $coords['lng'], 'id' => (int) $job['address_id']],
                );
                $job['lat'] = $coords['lat'];
                $job['lng'] = $coords['lng'];
            }
        }

        $bookingId = (int) $job['booking_id'];

        // Pré-remplissage du formulaire de replanification (heure belge).
        $scheduledLocal = $job['scheduled_start'] !== null
            ? Clock::format(new \DateTimeImmutable((string) $job['scheduled_start'] . ' UTC'), 'Y-m-d\TH:i')
            : '';

        // Lien « choisissez votre rendez-vous » : tant que la prestation
        // attend sa date, l'équipe peut l'envoyer ou le renvoyer.
        $linkRow = $this->db->selectOne(
            'SELECT status, manage_token, link_sent_at, link_reminded_at FROM bookings WHERE id = :id',
            ['id' => $bookingId],
        );
        $link = null;
        if ($linkRow !== null && $linkRow['status'] === 'pending' && $job['status'] === 'unscheduled') {
            $delay = $this->notifications->bookingLinkReminderDelay();
            $link = [
                'url' => $this->notifications->scheduleUrl((string) $linkRow['manage_token']),
                'sent_at' => $linkRow['link_sent_at'],
                'reminded_at' => $linkRow['link_reminded_at'],
                'reminder_due' => $linkRow['link_sent_at'] !== null && $linkRow['link_reminded_at'] === null && $delay !== null
                    ? (new \DateTimeImmutable((string) $linkRow['link_sent_at'], new \DateTimeZone('UTC')))->modify("+{$delay} minutes")->format('Y-m-d H:i:s')
                    : null,
            ];
        }

        return [
            'csrf' => $this->csrf->field(),
            'csrf_token' => $this->csrf->token(),
            // Notifications au client coupées pour ce rendez-vous (choix du bureau).
            'can_mute' => ClientMute::enabled($this->db),
            'muted' => ClientMute::booking($this->db, $bookingId),
            'passage' => $this->subscriptions?->passageInfo((int) $job['booking_id']),
            // Rendez-vous récurrent : repère, et « celui-ci et les suivants ».
            'series' => $this->series?->infoFor((int) $job['booking_id']),
            'link' => $link,
            'job' => $job,
            'statuses' => self::STATUSES,
            'technicians' => $this->dispatch->activeTechnicians(),
            'active_bays' => $this->dispatch->activeBays(),
            'customer_addresses' => $this->db->select(
                'SELECT id, label, street, number, postal_code, city FROM addresses WHERE customer_id = :c ORDER BY id',
                ['c' => (int) $job['customer_id']],
            ),
            'scheduled_local' => $scheduledLocal,
            // Une commande = un mode = un rendez-vous (BookingService::assertSingleMode).
            // Seules les commandes antérieures à cette règle en comptent
            // plusieurs ; c'est le seul cas où annuler un rendez-vous isolé a
            // un sens distinct d'annuler la commande.
            'booking_job_count' => (int) $this->db->scalar(
                'SELECT COUNT(*) FROM jobs WHERE booking_id = :b',
                ['b' => $bookingId],
            ),
            'review_sent_at' => $this->reviewRequestSentAt($bookingId),
            'satisfaction' => $job['status'] === 'completed' ? (new SatisfactionService($this->db, $this->notifications))->officeCard($bookingId) : null,
            // Encadré client : depuis quand, combien de prestations faites.
            'payment' => $this->db->selectOne(
                'SELECT * FROM payments WHERE booking_id = :b ORDER BY id DESC LIMIT 1',
                ['b' => (int) $job['booking_id']],
            ),
            'payment_trace' => \Keepnew\Invoice\PaymentCorrection::traceSentence(\Keepnew\Invoice\PaymentCorrection::trace($this->db, $bookingId)),
            'customer_stats' => $this->db->selectOne(
                "SELECT MIN(b.created_at) AS since,
                        COALESCE(SUM(j.status = 'completed'), 0) AS done
                   FROM bookings b LEFT JOIN jobs j ON j.booking_id = b.id
                  WHERE b.customer_id = :c AND b.status <> 'draft'",
                ['c' => (int) $job['customer_id']],
            ) ?? ['since' => null, 'done' => 0],
            'tech_day_count' => $this->techDayCount($job),
            // Messages au client et leur sort (retours de Brevo : délivré, ouvert, rebond…).
            'messages' => $this->db->select(
                "SELECT event_key, channel, recipient, status, delivery_status, error, scheduled_at, sent_at
                   FROM notifications_log
                  WHERE booking_id = :b AND event_key NOT LIKE 'tracking_%'
                    AND (status <> 'skipped' OR error = :smsOff)
                  ORDER BY COALESCE(sent_at, scheduled_at, created_at) DESC, id DESC LIMIT 20",
                ['b' => $bookingId, 'smsOff' => \Keepnew\Notification\NotificationService::SMS_DISABLED],
            ),
            // Chaque ligne porte ses extras posés et ceux encore rattachables :
            // les extras font partie du prix de la ligne, ils doivent se lire et
            // se modifier au même endroit.
            'items' => array_map(
                fn (array $it): array => $it + [
                    'extras' => $this->edits->extrasOf((int) $it['id']),
                    'attachable_extras' => $this->edits->attachableExtras($it),
                    'sizes' => $this->sizesOf($it),
                    'minutes' => $this->edits->lineMinutes((int) $it['id']),
                ],
                $this->db->select(
                    'SELECT id, service_id, variant_id, mode, label_snapshot, quantity, unit_price_cents, unit_duration_min, line_total_cents
                       FROM booking_items WHERE job_id = :j ORDER BY id',
                    ['j' => $id],
                ),
            ),
            // Totaux de la commande : c'est eux que la retouche fait bouger.
            'booking' => $this->db->selectOne(
                'SELECT b.subtotal_cents, b.discount_cents, b.travel_surcharge_cents, b.vat_cents, b.total_cents, b.vat_rate_bp,
                        (SELECT c.code FROM coupons c WHERE c.id = b.coupon_id) AS coupon_code
                   FROM bookings b WHERE b.id = :b',
                ['b' => $bookingId],
            ),
            'edit_block' => $this->editBlockReason($bookingId),
            'utilities' => $this->utilitiesData($job),
            'utilities_ask' => $this->asksUtilities((int) $job['id']),
            'answers' => $this->db->select('SELECT field_key, value_text FROM booking_answers WHERE booking_id = :b', ['b' => $bookingId]),
            'photos' => $this->db->select('SELECT kind, file_path FROM booking_photos WHERE job_id = :j', ['j' => $id]),
            'history' => $this->db->select('SELECT old_status, new_status, note, created_at FROM booking_status_history WHERE booking_id = :b ORDER BY id DESC', ['b' => $bookingId]),
            'notes' => CustomerRepository::notes($this->db, (int) $job['customer_id'], $bookingId),
            'cash_holders' => \Keepnew\Cash\CashService::holderChoices($this->db),
            'can_fix_payment' => $this->paymentFix !== null,
            'ticket_max' => InvoiceService::threshold($this->db),
            'always_invoice' => FullInvoiceRule::forBooking($this->db, $bookingId),
            'user_name' => $this->session->get('user_name'),
            'flash' => $this->session->pullFlash('job_ok'),
            'error' => $this->session->pullFlash('job_error'),
            // « Facturer à » tel qu'il figurera sur la prochaine facture.
            'bill' => $this->billing->forBooking($bookingId) + ['customer_email' => (string) ($job['email'] ?? '')],
            // Facture de la commande, et date de son envoi au client.
            'invoice' => $this->db->selectOne(
                "SELECT i.id, i.number, i.invoice_type, i.status, i.total_cents, i.edited_at, i.bill_name, i.bill_company, i.bill_vat, i.bill_address, i.bill_email,
                        i.to_accountable, i.client_via_accountable, i.accountable_sent_at, i.accountable_error,
                        (SELECT MAX(n.sent_at) FROM notifications_log n
                          WHERE n.booking_id = i.booking_id AND n.event_key = 'invoice_issued' AND n.status = 'sent' AND n.sent_at >= i.issued_at) AS emailed_at
                   FROM invoices i WHERE i.booking_id = :b AND i.status NOT IN ('cancelled', 'credited') AND i.invoice_type <> 'credit_note' ORDER BY i.id DESC LIMIT 1",
                ['b' => $bookingId],
            ),
            // Factures annulées et leurs notes de crédit, la plus récente d'abord.
            'credit_notes' => $this->db->select(
                "SELECT nc.id, nc.number, nc.issued_at, nc.total_cents, nc.note, o.id AS invoice_id, o.number AS invoice_number
                   FROM invoices nc JOIN invoices o ON o.id = nc.credits_invoice_id
                  WHERE nc.booking_id = :b AND nc.invoice_type = 'credit_note' ORDER BY nc.id DESC",
                ['b' => $bookingId],
            ),
        ];
    }

    /**
     * Autres rendez-vous du même technicien le même jour (heure belge).
     *
     * @param array<string,mixed> $job
     */
    private function techDayCount(array $job): int
    {
        if ($job['technician_id'] === null || $job['scheduled_start'] === null) {
            return 0;
        }
        $day = Clock::format(new \DateTimeImmutable((string) $job['scheduled_start'] . ' UTC'), 'Y-m-d');
        $tz = new \DateTimeZone('Europe/Brussels');
        $from = (new \DateTimeImmutable($day . ' 00:00', $tz))->setTimezone(new \DateTimeZone('UTC'));
        $to = $from->modify('+1 day');

        return (int) $this->db->scalar(
            "SELECT COUNT(*) FROM jobs WHERE technician_id = :t AND id <> :id
                AND status NOT IN ('cancelled','no_show')
                AND scheduled_start >= :f AND scheduled_start < :u",
            ['t' => (int) $job['technician_id'], 'id' => (int) $job['id'], 'f' => $from->format('Y-m-d H:i:s'), 'u' => $to->format('Y-m-d H:i:s')],
        );
    }

    /**
     * GET /admin/job/{id}/creneaux/mois?month=YYYY-MM — dates du mois ayant au
     * moins un créneau réellement libre (JSON, pour griser le mini-calendrier).
     */
    public function slotDates(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $month = $request->string('month');
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = Clock::format(Clock::nowUtc(), 'Y-m');
        }
        [$mode, $addressId] = $this->slotModeParams($request);

        return Response::json(['dates' => $this->availability->datesWithSlots($id, $month, $mode, $addressId)])
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * GET /admin/job/{id}/creneaux?date=YYYY-MM-DD — créneaux réellement
     * libres de ce jour, groupés par heure avec les techniciens disponibles.
     */
    public function slotsForDate(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $date = $request->string('date');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            return Response::json(['error' => 'Date invalide.'], 422);
        }
        [$mode, $addressId] = $this->slotModeParams($request);

        return Response::json([
            'slots' => $this->availability->slotsForDate($id, $date, $mode, $addressId),
            // Pour comprendre pourquoi quelqu'un n'est pas proposé.
            'absent' => $this->dispatch->absent($date),
        ])
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Lit les surcharges optionnelles de mode/adresse de la bascule
     * Domicile/Atelier du sélecteur (Phase Y) — absentes = mode actuel du job.
     *
     * @return array{0:?string, 1:?int}
     */
    private function slotModeParams(Request $request): array
    {
        $mode = $request->string('mode');
        $mode = in_array($mode, ['onsite', 'workshop'], true) ? $mode : null;
        $addressId = $request->int('address_id');

        return [$mode, $addressId > 0 ? $addressId : null];
    }

    public function updateStatus(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $status = $request->string('status');
        if (!in_array($status, self::STATUSES, true)) {
            $this->session->flash('job_ok', 'Statut invalide.');

            return $this->finish($request, $id);
        }
        $message = $this->applyStatus($id, $status);
        if ($status === 'completed') {
            $bookingId = (int) $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]);
            $message = trim($message . ' ' . InvoiceDispatcher::officeSentence($this->dispatcher->settle($bookingId)));
        }
        $this->session->flash('job_ok', $message);

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/terminer — « Marquer terminée » depuis l'admin, avec
     * le paiement (QR code, virement, cash, sur facture, ou rien encore) et,
     * au choix, la facture créée et envoyée au client dans la foulée.
     */
    public function complete(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $job = $this->db->selectOne(
            'SELECT j.status, j.booking_id, b.total_cents FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE j.id = :id',
            ['id' => $id],
        );
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }
        $bookingId = (int) $job['booking_id'];
        // « Facturer à » d'abord : une erreur ne clôture rien.
        $billError = $this->saveBilling($request, $bookingId);
        if ($billError !== null) {
            $this->session->flash('job_error', $billError . ' La prestation n\'est pas encore terminée.');

            return $this->finish($request, $id);
        }
        // Passage d'abonnement : les voitures nettoyées sont décomptées du
        // solde ; seules celles au-delà se paient.
        $passage = $this->subscriptions?->passageInfo($bookingId);
        $cars = $passage !== null ? max(0, min(50, $request->int('cars', $passage['planned']))) : null;
        $messages = [str_replace('Statut mis à jour.', 'Prestation terminée.', $this->applyStatus($id, 'completed', $cars))];
        if ($passage !== null) {
            $job['total_cents'] = (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :id', ['id' => $bookingId]);
        }

        $method = $request->string('method');
        if ($method !== '' && $method !== 'none' && ($passage === null || (int) $job['total_cents'] > 0)) {
            $outcome = $this->finance->recordPayment($bookingId, $method, $passage !== null ? (int) $job['total_cents'] : $this->amountFrom($request, (int) $job['total_cents']), $this->session->userId(), null, $this->cashHolder($request));
            $messages[] = $this->paymentMessage($outcome, $method);
        }
        // Ticket TVA : numéroté et envoyé tout de suite. Facture complète :
        // un brouillon, relu avant d'être émis et envoyé.
        $doc = $this->dispatcher->settle($bookingId);
        $messages[] = InvoiceDispatcher::officeSentence($doc);
        if ($doc['kind'] === 'draft' && !$request->bool('ajax')) {
            $this->session->flash('inv_ok', implode(' ', array_filter($messages)));

            return Response::redirect('/admin/factures/' . $doc['invoice_id'] . '/brouillon');
        }
        $this->session->flash('job_ok', implode(' ', array_filter($messages)));

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/paiement — note (ou corrige) le paiement ; avec
     * `received=1`, le paiement attendu est reçu.
     */
    public function recordPayment(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $job = $this->db->selectOne(
            'SELECT j.booking_id, b.total_cents FROM jobs j JOIN bookings b ON b.id = j.booking_id WHERE j.id = :id',
            ['id' => $id],
        );
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }
        $method = $request->string('method');
        $received = $request->bool('received') ? true : null;
        $outcome = $this->finance->recordPayment((int) $job['booking_id'], $method, $this->amountFrom($request, (int) $job['total_cents']), $this->session->userId(), $received, $this->cashHolder($request));
        $this->session->flash('job_ok', $this->paymentMessage($outcome, $method));

        return $this->finish($request, $id);
    }

    /** GET /admin/job/{id}/paiement/corriger — la fenêtre « Corriger le paiement ». */
    public function paymentFixForm(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]);
        $fix = $bookingId !== null ? $this->paymentFix?->screen((int) $bookingId) : null;
        if ($fix === null) {
            throw new NotFoundException('Aucun paiement à corriger.');
        }

        return Response::html($this->view->capture('admin/_payment_fix', [
            'fix' => $fix, 'action' => "/admin/job/{$id}/paiement/corriger", 'back' => '', 'csrf' => $this->csrf->field(),
        ]));
    }

    /** POST /admin/job/{id}/paiement/corriger */
    public function paymentFix(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]);
        if ($bookingId === null || $this->paymentFix === null) {
            throw new NotFoundException('Job introuvable.');
        }
        try {
            $r = $this->paymentFix->apply((int) $bookingId, null, \Keepnew\Invoice\PaymentCorrection::read($request), $this->session->userId());
            $this->session->flash('job_ok', $r['message']);
        } catch (\DomainException $e) {
            $this->session->flash('job_error', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/facture — crée la facture (prestation terminée) et
     * l'envoie au client ; si elle existe déjà, la renvoie.
     */
    public function invoice(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        if ($bookingId === 0) {
            throw new NotFoundException('Job introuvable.');
        }
        if ($request->bool('resend')) {
            $this->session->flash('job_ok', $this->resendInvoice($bookingId));

            return $this->finish($request, $id);
        }
        $status = $this->db->scalar('SELECT status FROM bookings WHERE id = :id', ['id' => $bookingId]);
        if ($status !== 'completed') {
            $this->session->flash('job_error', 'La facture se prépare quand la prestation est terminée.');

            return $this->finish($request, $id);
        }
        $invoice = $this->invoices->draftFromBooking($bookingId);
        if ($invoice['status'] === InvoiceService::NOT_NEEDED) {
            $this->session->flash('job_ok', 'Passage inclus dans l\'abonnement : rien à facturer.');

            return $this->finish($request, $id);
        }
        if ($invoice['status'] !== 'draft') {
            $this->session->flash('job_ok', 'Facture ' . $invoice['number'] . ' déjà émise.');

            return $this->finish($request, $id);
        }

        return Response::redirect('/admin/factures/' . (int) $invoice['id'] . '/brouillon');
    }

    /**
     * POST /admin/job/{id}/facturation — « Facturer à » (particulier ou
     * entreprise, TVA, adresse, e-mail de facturation).
     */
    public function billing(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        if ($bookingId === 0) {
            throw new NotFoundException('Job introuvable.');
        }
        $error = $this->saveBilling($request, $bookingId);
        $this->session->flash($error !== null ? 'job_error' : 'job_ok', $error ?? 'Informations de facturation enregistrées. Elles figureront sur la facture.');

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/note-de-credit — « Corriger la facture » : la
     * facture en vigueur est annulée par une note de crédit (envoyée au
     * client), « Facturer à » est enregistré, et la facture corrigée est
     * émise tout de suite si `reissue` (sinon : corriger les prestations
     * d'abord, puis « Créer et envoyer »).
     */
    public function creditNote(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        if ($bookingId === 0) {
            throw new NotFoundException('Job introuvable.');
        }
        $invoiceId = (int) ($this->db->scalar(
            'SELECT id FROM invoices WHERE booking_id = :b AND ' . InvoiceService::ACTIVE . ' ORDER BY id DESC LIMIT 1',
            ['b' => $bookingId],
        ) ?? 0);
        if ($invoiceId === 0) {
            $this->session->flash('job_error', 'Aucune facture en vigueur à corriger.');

            return $this->finish($request, $id);
        }
        // « Facturer à » d'abord : une erreur n'annule rien.
        $billError = $this->saveBilling($request, $bookingId);
        if ($billError !== null) {
            $this->session->flash('job_error', $billError . ' La facture n\'est pas annulée.');

            return $this->finish($request, $id);
        }
        try {
            $credit = $this->invoices->creditNote($invoiceId, $request->string('reason'));
        } catch (\DomainException $e) {
            $this->session->flash('job_error', $e->getMessage());

            return $this->finish($request, $id);
        }

        $messages = ['Note de crédit ' . $credit['number'] . ' créée : la facture est annulée'
            . ((int) ($credit['client_via_accountable'] ?? 0) === 1
                ? '.'
                : $this->sendOutcome($bookingId, NotificationService::CREDIT_NOTE_ISSUED, 'la note de crédit'))
            . $this->accountable->afterIssue($credit)];
        if ($request->bool('reissue')) {
            // La facture corrigée naît en brouillon : relue avant d'être émise.
            $draft = $this->invoices->draftFromBooking($bookingId);
            $messages[] = 'Relisez la facture corrigée, puis émettez-la.';
            $this->session->flash('inv_ok', implode(' ', $messages));

            return Response::redirect('/admin/factures/' . (int) $draft['id'] . '/brouillon');
        }
        $messages[] = 'Corrigez les prestations si besoin, puis « Préparer la facture ».';
        $this->session->flash('job_ok', implode(' ', $messages));

        return $this->finish($request, $id);
    }

    /** Déclenche un e-mail et dit, en fin de phrase, s'il est parti. */
    private function sendOutcome(int $bookingId, string $event, string $what): string
    {
        $before = (int) ($this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log') ?? 0);
        $this->notifications->trigger($event, $bookingId);
        $log = $this->db->selectOne(
            "SELECT status, recipient, error FROM notifications_log
              WHERE id > :before AND booking_id = :b AND event_key = :k AND channel = 'email' ORDER BY id DESC LIMIT 1",
            ['before' => $before, 'b' => $bookingId, 'k' => $event],
        );
        if ($log !== null && $log['status'] === 'sent') {
            return ', et ' . $what . ' est envoyée à ' . $log['recipient'] . '.';
        }
        $why = match (true) {
            $log !== null => (string) ($log['error'] ?? ''),
            ClientMute::booking($this->db, $bookingId) => 'notifications coupées pour ce rendez-vous',
            default => 'client sans e-mail, ou message coupé dans Messages aux clients',
        };

        return ' ; ' . $what . ' n\'est pas envoyée' . ($why !== '' ? ' (' . $why . ')' : '') . '.';
    }

    private function saveBilling(Request $request, int $bookingId): ?string
    {
        $in = [];
        foreach (BillingProfile::FIELDS as $k) {
            $in[$k] = $request->string($k);
        }

        return $this->billing->changed($bookingId, $in) ? $this->billing->save($bookingId, $in) : null;
    }

    /** Met à jour le statut du rendez-vous et renvoie le message à afficher. */
    private function applyStatus(int $id, string $status, ?int $cars = null): string
    {
        $job = $this->db->selectOne('SELECT status, booking_id FROM jobs WHERE id = :id', ['id' => $id]);
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }
        // Passage d'abonnement terminé : décompte AVANT le statut, pour que la
        // commande (et une éventuelle facture des voitures en plus) soit juste.
        $passage = $status === 'completed' && $status !== $job['status'] ? $this->subscriptions?->passageInfo((int) $job['booking_id']) : null;
        $decompte = null;
        if ($passage !== null) {
            $decompte = $this->subscriptions->recordPassage((int) $job['booking_id'], $cars ?? $passage['planned'], $this->session->userId());
        }

        $this->db->transaction(function (Database $db) use ($id, $status, $job): void {
            $db->run('UPDATE jobs SET status = :s WHERE id = :id', ['s' => $status, 'id' => $id]);
            $db->insert('booking_status_history', [
                'booking_id' => (int) $job['booking_id'],
                'job_id' => $id,
                'old_status' => $job['status'],
                'new_status' => $status,
                'changed_by' => $this->session->userId(),
                'note' => 'Statut du job mis à jour',
            ]);
        });

        // Le statut de la commande se déduit de ses rendez-vous : sans ça,
        // aucune commande n'atteignait « terminée » et la facturation
        // automatique du cron ne trouvait jamais rien à facturer.
        $this->bookings->syncStatusFromJobs((int) $job['booking_id'], $this->session->userId());
        // Rendez-vous annulé, client absent, terminé : les rappels suivent.
        $this->notifications->reconcileReminders((int) $job['booking_id']);

        // Mêmes messages au client que depuis l'app terrain : passer un
        // rendez-vous « en route » ou « terminé » depuis l'admin prévient
        // aussi le client. Seulement sur un vrai changement, pour qu'un
        // second clic n'envoie pas un second SMS.
        $message = 'Statut mis à jour.';
        $muted = ClientMute::booking($this->db, (int) $job['booking_id']);
        if ($status !== $job['status']) {
            $event = ['en_route' => 'technician_en_route', 'completed' => 'job_completed'][$status] ?? null;
            if ($event !== null) {
                $this->notifications->trigger($event, (int) $job['booking_id']);
                $message .= $muted ? ' Le client n\'est pas prévenu (notifications coupées).' : ' Le client est prévenu (voir « Messages au client »).';
            }
        }
        if ($passage !== null && $decompte !== null) {
            $this->subscriptions->notifyAfterPassage($this->notifications, (int) $job['booking_id']);
            $message .= ' Abonnement : ' . \Keepnew\Subscription\SubscriptionService::cleanings((int) $decompte['included']) . ' décompté'
                . ((int) $decompte['included'] > 1 ? 's' : '') . ', solde ' . (int) $decompte['balance_after'] . '.'
                . ((int) $decompte['extra'] > 0 ? ' ' . \Keepnew\Subscription\SubscriptionService::cars((int) $decompte['extra']) . ' hors abonnement à facturer.' : '')
                . ($muted ? ' Le client n\'est pas prévenu.' : ' Le décompte est envoyé au client.');
        }

        return $message;
    }

    /** Paiement en cash noté au bureau : qui a l'argent ? (null = le bureau) */
    private function cashHolder(Request $request): ?int
    {
        $id = $request->int('cash_holder');

        return $id > 0 ? $id : null;
    }

    /** Montant saisi (« 125,50 »), ou le total de la commande. */
    private function amountFrom(Request $request, int $default): int
    {
        $raw = str_replace([' ', '€', ','], ['', '', '.'], $request->string('amount'));
        $amount = $raw !== '' && is_numeric($raw) ? (int) round((float) $raw * 100) : $default;

        return $amount > 0 && $amount <= 10_000_000 ? $amount : $default;
    }

    private function paymentMessage(string $outcome, string $method): string
    {
        $label = FinanceService::RECORD_METHODS[$method] ?? '';

        return match ($outcome) {
            'paid' => 'Paiement reçu (' . ($method === 'qr' ? $label : mb_strtolower($label)) . ').',
            'pending' => $method === 'invoice' ? 'Paiement noté : sur facture.' : 'Paiement noté : virement attendu.',
            'already' => 'Cette prestation est déjà payée.',
            default => $label !== '' ? 'Montant à 0 € : paiement non noté.' : 'Choisissez un mode de paiement.',
        };
    }

    /** Renvoie au client la facture émise de la commande. */
    private function resendInvoice(int $bookingId): string
    {
        $invoice = $this->db->selectOne(
            'SELECT number, client_via_accountable FROM invoices WHERE booking_id = :b AND ' . InvoiceService::ISSUED . ' ORDER BY id DESC LIMIT 1',
            ['b' => $bookingId],
        );
        if ($invoice === null) {
            return 'Aucune facture émise à renvoyer.';
        }
        if ((int) $invoice['client_via_accountable'] === 1) {
            return 'La facture ' . $invoice['number'] . ' s\'envoie au client depuis Accountable.';
        }
        $outcome = $this->dispatcher->sendToClient($bookingId);

        return 'Facture ' . $invoice['number'] . ($outcome['status'] === 'sent'
            ? ' envoyée à ' . $outcome['recipient'] . '.'
            : ' non envoyée' . ($outcome['error'] !== '' ? ' : ' . $outcome['error'] : '') . '.');
    }

    /**
     * POST /admin/job/{id}/ligne — ajoute une prestation, du catalogue ou sur
     * mesure, au rendez-vous.
     */
    public function addLine(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = $this->bookingIdOf($id);

        try {
            $custom = $request->string('kind') === 'custom';
            $vehicle = $custom ? $request->string('vehicle') === '1' : $this->utilities()->serviceNeeds($request->int('service_id'));
            // « Oui » à l'eau et l'électricité donné en ajoutant le véhicule.
            $yes = $vehicle && $request->string('utilities') === 'yes' && $this->asksUtilities($id);
            $this->db->transaction(function () use ($request, $bookingId, $id, $custom, $vehicle, $yes): void {
                if ($yes) {
                    $this->utilities()->confirm($bookingId, 'office');
                }
                if ($custom) {
                    $this->edits->addCustomLine(
                        $bookingId,
                        $id,
                        mb_substr($request->string('label'), 0, 160),
                        $this->tvacToHtCents($bookingId, $request->string('price')),
                        $request->int('quantity', 1),
                        $request->int('duration_min'),
                        $vehicle,
                    );

                    return;
                }
                $variantId = $request->int('variant_id');
                $itemId = $this->edits->addCatalogLine(
                    $bookingId,
                    $id,
                    $request->int('service_id'),
                    $variantId > 0 ? $variantId : null,
                    $request->int('quantity', 1),
                );
                foreach (array_unique(array_map('intval', $request->array('extra_ids'))) as $extraId) {
                    $this->edits->addExtra($bookingId, $itemId, $extraId);
                }
            });
            $message = $custom ? 'Prestation sur mesure ajoutée.' : 'Prestation ajoutée.';
            $this->session->flash('job_ok', $message . $this->overlapWarning($id));
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('job_ok', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/ligne/{itemId} — corrige une prestation : prix et
     * quantité, taille du catalogue, ou nom et durée d'une prestation sur mesure.
     */
    public function updateLine(Request $request): Response
    {
        $id = (int) $request->attribute('id');

        try {
            $bookingId = $this->bookingIdOf($id);
            $itemId = (int) $request->attribute('itemId');
            $price = $this->tvacToHtCents($bookingId, $request->string('price'));
            $this->db->transaction(function () use ($request, $bookingId, $itemId, $price): void {
                $before = $this->db->scalar('SELECT unit_price_cents FROM booking_items WHERE id = :id AND booking_id = :b', ['id' => $itemId, 'b' => $bookingId]);
                if ($request->int('variant_id') > 0 && $this->edits->changeVariant($bookingId, $itemId, $request->int('variant_id')) && $price === (int) $before) {
                    // Nouvelle taille, prix pas retouché : celui du catalogue.
                    $price = (int) $this->db->scalar('SELECT unit_price_cents FROM booking_items WHERE id = :id', ['id' => $itemId]);
                }
                $this->edits->updateLine(
                    $bookingId,
                    $itemId,
                    $price,
                    $request->int('quantity', 1),
                    $request->has('label') ? mb_substr($request->string('label'), 0, 160) : null,
                    $request->has('hours') ? max(0, min(24, $request->int('hours'))) * 60 + max(0, min(59, $request->int('minutes'))) : null,
                );
            });
            $this->session->flash('job_ok', 'Prestation mise à jour.' . $this->overlapWarning($id));
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('job_ok', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * Tailles proposées pour une ligne du catalogue, avec leur prix HTVA dans
     * le mode de la ligne. Vide pour une ligne sur mesure ou sans taille.
     *
     * @param array<string, mixed> $it
     * @return list<array{id:int, label:string, price:int}>
     */
    private function sizesOf(array $it): array
    {
        if ($it['service_id'] === null) {
            return [];
        }
        $out = [];
        foreach ($this->db->select('SELECT id, label FROM service_variants WHERE service_id = :s AND is_active = 1 ORDER BY sort_order, label', ['s' => (int) $it['service_id']]) as $v) {
            try {
                $out[] = ['id' => (int) $v['id'], 'label' => (string) $v['label'], 'price' => $this->edits->catalogUnit((int) $it['service_id'], (int) $v['id'], (string) $it['mode'])[0]];
            } catch (\Throwable) {
                return [];
            }
        }

        return $out;
    }

    /**
     * POST /admin/job/{id}/ligne/{itemId}/supprimer
     */
    public function removeLine(Request $request): Response
    {
        $id = (int) $request->attribute('id');

        try {
            $this->edits->removeLine($this->bookingIdOf($id), (int) $request->attribute('itemId'));
            $this->session->flash('job_ok', 'Ligne retirée.');
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('job_ok', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/ligne/{itemId}/extra — rattache un extra à la ligne.
     */
    public function addExtra(Request $request): Response
    {
        $id = (int) $request->attribute('id');

        try {
            $this->edits->addExtra(
                $this->bookingIdOf($id),
                (int) $request->attribute('itemId'),
                $request->int('extra_id'),
            );
            $this->session->flash('job_ok', 'Extra ajouté.' . $this->overlapWarning($id));
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('job_ok', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/ligne/{itemId}/extra/{extraRowId}/supprimer
     */
    public function removeExtra(Request $request): Response
    {
        $id = (int) $request->attribute('id');

        try {
            $this->edits->removeExtra(
                $this->bookingIdOf($id),
                (int) $request->attribute('itemId'),
                (int) $request->attribute('extraRowId'),
            );
            $this->session->flash('job_ok', 'Extra retiré.');
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('job_ok', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/remise — remise sur la commande, en € ou en %.
     */
    public function setDiscount(Request $request): Response
    {
        $id = (int) $request->attribute('id');

        try {
            $bookingId = $this->bookingIdOf($id);
            // La remise saisie remplace tout, code promo compris : on retire
            // d'abord le code pour que l'utilisation soit rendue.
            $coupon = $this->bookingCoupons?->current($bookingId);
            if ($coupon !== null) {
                $this->bookingCoupons->remove($bookingId, $this->session->userId());
            }
            if ($request->string('unit') === 'percent') {
                $percent = (float) str_replace(',', '.', $request->string('value'));
                $this->edits->setDiscountPercent($bookingId, (int) round($percent * 100));
            } else {
                // Une remise saisie en euros est une remise sur le prix client :
                // elle se convertit comme un prix.
                $this->edits->setDiscount($bookingId, $this->tvacToHtCents($bookingId, $request->string('value')));
            }
            $this->session->flash('job_ok', $coupon !== null ? 'Remise appliquée. Le code ' . $coupon['code'] . ' est retiré.' : 'Remise appliquée.');
        } catch (HttpException | NotFoundException $e) {
            $this->session->flash('job_ok', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * Convertit un montant saisi en euros (« 12,50 », « 12.5 ») en centimes.
     * Passer par des flottants n'est acceptable QUE pour cette conversion de
     * saisie ; tout le reste du projet raisonne en entiers.
     */
    private function cents(string $input): int
    {
        $normalised = str_replace([' ', ','], ['', '.'], trim($input));

        return (int) round(((float) $normalised) * 100);
    }

    /**
     * Convertit un montant saisi en euros TVAC vers des centimes HT.
     *
     * L'admin raisonne en prix client, TVA comprise — comme dans le catalogue
     * (CatalogController fait la même conversion). Le stockage et le moteur de
     * facturation restent en HT : c'est le HT qui porte la TVA à l'UBL.
     *
     * Le taux utilisé est celui FIGÉ SUR LA COMMANDE, pas le réglage courant :
     * une commande passée sous un taux donné doit rester cohérente si le taux
     * change ensuite.
     */
    private function tvacToHtCents(int $bookingId, string $euros): int
    {
        return Money::removeVat($this->cents($euros), $this->bookingVatRateBp($bookingId));
    }

    private function bookingVatRateBp(int $bookingId): int
    {
        return (int) ($this->db->scalar('SELECT vat_rate_bp FROM bookings WHERE id = :id', ['id' => $bookingId]) ?? 2100);
    }

    /**
     * Raison pour laquelle la commande n'est plus retouchable, ou null.
     * Affiché en clair plutôt que de masquer les champs sans explication.
     */
    private function editBlockReason(int $bookingId): ?string
    {
        try {
            $this->edits->assertEditable($bookingId);

            return null;
        } catch (HttpException | NotFoundException $e) {
            return $e->getMessage();
        }
    }

    private function bookingIdOf(int $jobId): int
    {
        $bookingId = $this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $jobId]);
        if ($bookingId === null) {
            throw new NotFoundException('Job introuvable.');
        }

        return (int) $bookingId;
    }

    private function overlapWarning(int $jobId): string
    {
        return $this->edits->overlapsAnotherJob($jobId)
            ? ' Attention : la durée a changé et le rendez-vous chevauche désormais une autre intervention du même technicien — replanifiez.'
            : '';
    }

    /**
     * POST /admin/job/{id}/demande-avis — envoie la demande d'avis au client.
     *
     * Réservée aux rendez-vous terminés, et une seule fois par commande. Sert
     * aux passages d'abonnement, et tant que la migration 033 n'est pas
     * importée ; sinon, la carte « Satisfaction » (SatisfactionController).
     */
    public function requestReview(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $job = $this->db->selectOne('SELECT status, booking_id FROM jobs WHERE id = :id', ['id' => $id]);
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }

        if ($job['status'] !== 'completed') {
            $this->session->flash('job_ok', 'La demande d\'avis n\'est possible qu\'une fois la prestation terminée.');

            return $this->finish($request, $id);
        }

        if ($this->reviewRequestSentAt((int) $job['booking_id']) !== null) {
            $this->session->flash('job_ok', 'Une demande d\'avis a déjà été envoyée pour cette commande.');

            return $this->finish($request, $id);
        }

        // Tout de suite, en avançant la demande programmée (le lendemain de la
        // prestation) s'il y en a une : jamais deux demandes.
        $this->notifications->sendReviewRequestNow((int) $job['booking_id']);

        // Rien ne part si l'événement est désactivé ou sans modèle : on le
        // dit plutôt que d'annoncer un envoi imaginaire.
        $this->session->flash(
            'job_ok',
            $this->reviewRequestSentAt((int) $job['booking_id']) !== null
                ? 'Demande d\'avis envoyée au client.'
                : 'Aucune demande envoyée : vérifiez que l\'événement « Demande d\'avis » est actif et que le client a un e-mail (/admin/notifications).',
        );

        return $this->finish($request, $id);
    }

    /**
     * Date d'envoi de la demande d'avis pour cette commande, ou null.
     */
    private function reviewRequestSentAt(int $bookingId): ?string
    {
        $value = $this->db->scalar(
            "SELECT sent_at FROM notifications_log
              WHERE booking_id = :b AND event_key = 'review_request' AND status = 'sent'
              ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId],
        );

        return $value !== null ? (string) $value : null;
    }

    /**
     * POST /admin/job/{id}/annuler-commande — annule toute la commande de ce
     * job (cascade sur toutes ses prestations non terminées), même logique
     * que l'annulation client (BookingService::cancelById, partagée).
     */
    public function cancelBooking(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $job = $this->db->selectOne('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]);
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }

        // « Prévenir le client ? » : non seulement si le bureau l'a choisi.
        $notify = $request->string('notify') !== '0' && !ClientMute::booking($this->db, (int) $job['booking_id']);
        try {
            if ($request->string('scope') === 'following' && $this->series !== null && ($series = $this->series->seriesOf((int) $job['booking_id'])) !== null) {
                $n = $this->series->cancelWithFollowing((int) $job['booking_id'], $this->session->userId());
                $event = $this->series->upcomingIds((int) $series['id']) !== [] ? 'series_updated' : 'series_stopped';
                $this->session->flash('job_ok', $n . ' rendez-vous annulé' . ($n > 1 ? 's' : '') . ', la série s\'arrête là.'
                    . ($notify ? SeriesController::told($this->series, $event, (int) $series['id']) : ' Le client n\'a rien reçu.'));

                return $this->finish($request, $id);
            }
            $before = (int) ($this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log') ?? 0);
            $this->bookings->cancelById((int) $job['booking_id'], $this->session->userId(), $notify);
            $this->session->flash('job_ok', $notify ? $this->cancelOutcome((int) $job['booking_id'], $before) : 'Prestation annulée. Le client n\'a rien reçu.');
        } catch (HttpException $e) {
            $this->session->flash('job_error', $e->getMessage());
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/serie-appliquer — prestations, prix et adresse de
     * ce rendez-vous récurrent repris par les dates suivantes.
     */
    public function applyToSeries(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        $series = $this->series?->seriesOf($bookingId);
        if ($series === null) {
            throw new NotFoundException('Ce rendez-vous ne fait pas partie d\'une série.');
        }
        $r = $this->series->applyToFollowing($bookingId, $this->session->userId());
        $this->session->flash('job_ok', 'Changement appliqué aux ' . $r['count'] . ' rendez-vous suivants.'
            . ($r['tight'] > 0 ? ' Attention : ' . $r['tight'] . ' déborde' . ($r['tight'] > 1 ? 'nt' : '') . ' sur un autre rendez-vous, vérifiez le planning.' : '')
            . ($request->bool('send_email') ? SeriesController::told($this->series, 'series_updated', (int) $series['id']) : ''));

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/notifications — coupe ou réactive les messages au
     * client, pour ce rendez-vous ou pour toute sa série (ou son abonnement).
     */
    public function notifications(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        if ($bookingId === 0) {
            throw new NotFoundException('Job introuvable.');
        }
        $notify = $request->string('notify') === '1';
        $where = ' pour ce rendez-vous';
        $all = $request->string('scope') === 'all';
        $series = $all ? $this->series?->seriesOf($bookingId) : null;
        $passage = $all && $series === null ? $this->subscriptions?->passageInfo($bookingId) : null;
        if ($series !== null) {
            $this->series->setNotify((int) $series['id'], $notify);
            $where = ' pour toute la série';
        } elseif ($passage !== null) {
            $this->notifications->clientMuteChanged(ClientMute::setAll($this->db, 'subscriptions', (int) $passage['id'], $notify), $notify, null, (int) $passage['id']);
            $where = ' pour tout l\'abonnement';
        } else {
            ClientMute::setBooking($this->db, $bookingId, $notify);
            $this->notifications->clientMuteChanged([$bookingId], $notify);
        }
        $this->session->flash('job_ok', 'Notifications au client ' . ($notify ? 'réactivées' : 'coupées') . $where . '.');

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/planifier — replanifie (date/heure + technicien).
     * Réutilise DispatchService::reassign (chevauchement et heure trop juste
     * pour la route refusés : rien n'est enregistré, le client n'est pas prévenu).
     */
    public function updateSchedule(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $job = $this->db->selectOne('SELECT mode, booking_id FROM jobs WHERE id = :id', ['id' => $id]);
        if ($job === null) {
            throw new NotFoundException('Job introuvable.');
        }
        $bookingId = (int) $job['booking_id'];
        $previousStart = $this->bookings->nextAppointmentStart($bookingId);

        $technicianId = $request->int('technician_id');
        $local = $request->string('scheduled_start'); // "Y-m-dTH:i" (heure belge)
        if ($technicianId <= 0 || $local === '') {
            $this->session->flash('job_ok', 'Indiquez une date/heure et un technicien.');

            return $this->finish($request, $id);
        }

        // Heure belge saisie → instant UTC non ambigu (offset explicite).
        $startUtc = Clock::fromDisplay(str_replace('T', ' ', $local))->format('c');
        $userId = $this->session->userId();

        $targetMode = $request->string('mode');
        if (!in_array($targetMode, ['onsite', 'workshop'], true)) {
            $targetMode = (string) $job['mode'];
        }

        // Autre lieu : la réponse « eau et électricité » et le prix de l'atelier
        // s'enregistrent avec la nouvelle date, ou pas du tout.
        $placeChanged = $targetMode !== (string) $job['mode'];
        $toWorkshop = $placeChanged && $targetMode === 'workshop' && $request->bool('workshop_price');
        $answered = $targetMode === 'onsite' && $request->string('utilities') === 'yes' && $this->utilities()->bookingNeeds($bookingId, 'onsite');
        $before = function () use ($id, $bookingId, $toWorkshop, $answered): void {
            if ($answered) {
                $this->utilities()->confirm($bookingId, 'office');
            }
            if ($toWorkshop) {
                // « Client absent » faute d'eau : le rendez-vous repart, à l'atelier.
                $this->db->run("UPDATE jobs SET status = 'unscheduled' WHERE id = :id AND status = 'no_show'", ['id' => $id]);
                if ($this->editBlockReason($bookingId) === null) {
                    $this->edits->reprice($bookingId, 'workshop');
                }
            }
        };

        // Rendez-vous récurrent, « celui-ci et les suivants » : le rythme
        // repart de la nouvelle date, un seul e-mail pour toutes les dates.
        if ($request->string('scope') === 'following' && $this->series !== null && ($series = $this->series->seriesOf($bookingId)) !== null) {
            $bay = $request->int('bay_id');
            $address = $request->int('address_id');
            if ($placeChanged && (($targetMode === 'workshop' && $bay <= 0) || ($targetMode === 'onsite' && $address <= 0))) {
                $this->session->flash('job_ok', $targetMode === 'workshop' ? 'Passage en atelier : choisissez un poste de travail.' : 'Passage à domicile : choisissez une adresse.');

                return $this->finish($request, $id);
            }
            $r = $this->series->moveWithFollowing($bookingId, function () use ($before, $placeChanged, $id, $technicianId, $targetMode, $bay, $address, $startUtc, $userId): array {
                $before();

                return $placeChanged
                    ? $this->dispatch->reschedule($id, $technicianId, $targetMode, $targetMode === 'workshop' ? $bay : null, $targetMode === 'onsite' ? $address : null, $startUtc, $userId)
                    : $this->dispatch->reassign($id, $technicianId, $startUtc, $userId);
            }, $userId, $toWorkshop ? $this->edits : null);
            if (!($r['result']['ok'] ?? false)) {
                $this->session->flash('job_error', match (true) {
                    !empty($r['result']['utilities']) => Utilities::refusal() . ' Rien n\'a changé.',
                    !empty($r['result']['off']) => Leave::sentence($r['result']['off']) . '. Rien n\'a changé, ni ce rendez-vous ni les suivants.',
                    !empty($r['result']['unsupported_mode']) => 'Une prestation de ce rendez-vous n\'est pas proposée dans ce lieu. Rien n\'a changé.',
                    !empty($r['result']['too_tight']) => self::tooTight($r['result']),
                    default => 'Ce créneau n\'est pas libre. Rien n\'a changé, ni ce rendez-vous ni les suivants.',
                });

                return $this->finish($request, $id);
            }
            if ($toWorkshop) {
                $this->edits->noteWorkshop($bookingId, $userId);
            }
            $this->session->flash('job_ok', ($toWorkshop ? 'Passé à l\'atelier' : 'Rendez-vous déplacé') . ', avec les ' . $r['count'] . ' suivants.'
                . SeriesController::adapted($r['adapted'])
                . SeriesController::told($this->series, 'series_updated', (int) $series['id']));

            return $this->finish($request, $id);
        }

        // Mode inchangé → simple réassignation (conserve poste/adresse).
        if (!$placeChanged) {
            $result = $this->dispatch->orNothing($before, fn (): array => $this->dispatch->reassign($id, $technicianId, $startUtc, $userId));
            if ($result['ok']) {
                $this->bookings->afterScheduleChange($bookingId, $previousStart, $userId);
            }

            if (!empty($result['utilities'])) {
                $this->session->flash('job_error', Utilities::refusal() . ' Rien n\'a changé.');
            } elseif ($result['off'] !== null) {
                $this->session->flash('job_error', Leave::sentence($result['off']) . '. Rien n\'a changé.');
            } elseif ($result['conflict']) {
                $this->session->flash('job_error', 'Conflit : ce technicien est déjà pris sur ce créneau (rendez-vous ou tournée tapis). Rien n\'a changé.');
            } elseif ($result['too_tight']) {
                $this->session->flash('job_error', self::tooTight($result));
            } else {
                $this->session->flash('job_ok', $previousStart === null ? 'Rendez-vous planifié.' : 'Rendez-vous déplacé.');
            }

            return $this->finish($request, $id);
        }

        // Changement de mode : garde-fous ressources.
        $bayId = $request->int('bay_id');
        $addressId = $request->int('address_id');
        if ($targetMode === 'workshop' && $bayId <= 0) {
            $this->session->flash('job_ok', 'Passage en atelier : choisissez un poste de travail.');

            return $this->finish($request, $id);
        }
        if ($targetMode === 'onsite' && $addressId <= 0) {
            $this->session->flash('job_ok', 'Passage à domicile : choisissez une adresse (ajoutez-en une sur la fiche client si besoin).');

            return $this->finish($request, $id);
        }

        $result = $this->dispatch->orNothing($before, fn (): array => $this->dispatch->reschedule(
            $id,
            $technicianId,
            $targetMode,
            $bayId > 0 ? $bayId : null,
            $addressId > 0 ? $addressId : null,
            $startUtc,
            $userId,
        ));
        if ($result['ok'] ?? false) {
            if ($toWorkshop) {
                $this->edits->noteWorkshop($bookingId, $userId);
            }
            // La même heure ailleurs : le client doit connaître l'adresse.
            $this->bookings->afterScheduleChange($bookingId, $previousStart, $userId, true, true);
        }

        if (!empty($result['utilities'])) {
            $this->session->flash('job_error', Utilities::refusal() . ' Rien n\'a changé.');
        } elseif ($result['off'] !== null) {
            $this->session->flash('job_error', Leave::sentence($result['off']) . '. Rien n\'a changé.');
        } elseif ($result['unsupported_mode']) {
            $this->session->flash('job_ok', 'Une prestation de ce rendez-vous n\'est pas proposée en ' . ($targetMode === 'workshop' ? 'atelier' : 'domicile') . '. Changement refusé.');
        } elseif ($result['invalid']) {
            $this->session->flash('job_ok', 'Données de replanification invalides.');
        } elseif ($result['conflict']) {
            $this->session->flash('job_error', 'Conflit : ce technicien est déjà pris sur ce créneau (rendez-vous ou tournée tapis). Rien n\'a changé.');
        } elseif ($result['bay_conflict']) {
            $this->session->flash('job_ok', 'Conflit : ce poste d\'atelier est déjà occupé sur ce créneau. Aucune modification.');
        } elseif ($result['too_tight']) {
            $this->session->flash('job_error', self::tooTight($result));
        } else {
            $total = (int) $this->db->scalar('SELECT total_cents FROM bookings WHERE id = :b', ['b' => $bookingId]);
            $this->session->flash('job_ok', $toWorkshop
                ? 'Passée à l\'atelier de Visé, au prix de ' . Money::format($total) . (ClientMute::booking($this->db, $bookingId) ? '. Le client n\'est pas prévenu (notifications coupées).' : '. Le client est prévenu de la nouvelle adresse.')
                : 'Mode changé (' . ($targetMode === 'workshop' ? 'atelier' : 'domicile') . ') et rendez-vous replanifié. Prix inchangé.');
        }

        return $this->finish($request, $id);
    }

    /**
     * Pourquoi l'heure choisie ne tient pas, en une phrase.
     *
     * @param array<string, mixed> $result voir DispatchService::reassign
     */
    private static function tooTight(array $result): string
    {
        $r = $result['route'];
        $min = $r['late_in'] > 0 ? $r['before'] : $r['after'];

        return 'Trop juste pour la route : il faut ' . $min . ' min ' . ($r['late_in'] > 0 ? 'depuis le rendez-vous précédent' : 'jusqu\'au rendez-vous suivant')
            . '. Rien n\'a changé.'
            . ($r['suggest'] !== null ? ' Heure possible ce jour-là : ' . RouteCheck::hhmm($r['suggest']) . '.' : '');
    }

    public function addNote(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $customerId = $request->int('customer_id');
        $body = $request->string('body');
        if ($body !== '' && $customerId > 0) {
            $this->db->insert('customer_notes', [
                'customer_id' => $customerId,
                'author_id' => $this->session->userId(),
                'body' => $body,
            ]);
            $this->session->flash('job_ok', 'Note ajoutée.');
        }

        return $this->finish($request, $id);
    }

    /**
     * POST /admin/job/{id}/lien — (r)envoie au client le lien qui lui fait
     * choisir la date de sa prestation.
     */
    public function sendLink(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        if ($bookingId === 0) {
            throw new NotFoundException('Job introuvable.');
        }
        $channels = array_values(array_intersect(['email', 'sms'], array_map('strval', $request->array('channels'))));
        if ($channels === []) {
            $this->session->flash('job_ok', 'Cochez au moins un moyen d\'envoi (e-mail ou SMS).');
        } else {
            $outcome = $this->notifications->sendBookingLink($bookingId, $channels);
            $this->session->flash('job_ok', JobCreateController::linkOutcome($outcome));
        }

        return $this->finish($request, $id);
    }

    /**
     * Après une mutation (statut, replanification, note) : si la requête vient
     * du panneau coulissant (`ajax=1`), renvoie le panneau fraîchement rendu
     * (le flash qu'on vient de poser y est déjà inclus) pour un rafraîchissement
     * en place ; sinon repli classique POST-redirect-GET sur la page complète.
     */
    /** Ce que le client a vraiment reçu : lu dans le journal des envois, pas supposé. */
    private function cancelOutcome(int $bookingId, int $before): string
    {
        $sent = $queued = [];
        $error = '';
        foreach ($this->db->select(
            "SELECT channel, status, error FROM notifications_log WHERE id > :before AND booking_id = :b AND event_key = 'booking_cancelled' ORDER BY id",
            ['before' => $before, 'b' => $bookingId],
        ) as $l) {
            $what = $l['channel'] === 'sms' ? 'SMS' : 'e-mail';
            if ($l['status'] === 'sent') {
                $sent[] = $what;
            } elseif ($l['status'] === 'queued') {
                $queued[] = $what;
            } else {
                $error = trim((string) $l['error']);
            }
        }

        return match (true) {
            $sent !== [] => 'Prestation annulée, ' . implode(' et ', $sent) . ' envoyé' . (count($sent) > 1 ? 's' : '') . '.',
            $queued !== [] => 'Prestation annulée. ' . ucfirst(implode(' et ', $queued)) . ' en attente d\'envoi.',
            default => 'Prestation annulée, mais le client n\'a rien reçu' . ($error !== '' ? ' (' . $error . ')' : '') . ' : prévenez-le par téléphone.',
        };
    }

    /**
     * Eau et électricité : la réponse du client, et ce que donnerait l'atelier.
     *
     * @param array<string, mixed> $job
     * @return array{needed:bool, status:string, detail:string, offer:array<string, mixed>|null}
     */
    private function utilitiesData(array $job): array
    {
        $bookingId = (int) $job['booking_id'];
        $utilities = $this->utilities();
        $none = ['needed' => false, 'status' => '', 'detail' => '', 'offer' => null];
        if (!$utilities->bookingNeeds($bookingId, 'onsite') || in_array($job['status'], ['completed', 'cancelled'], true)) {
            return $none;
        }
        $state = $job['mode'] === 'onsite' ? $utilities->state($bookingId) : null;
        $offer = $job['mode'] === 'onsite' ? $this->edits->workshopOffer($bookingId) : null;
        if ($offer !== null && $this->editBlockReason($bookingId) !== null) {
            $offer['then_cents'] = $offer['now_cents'];
        }

        return ['needed' => true, 'offer' => $offer] + ($state ?? ['status' => 'unknown', 'detail' => '']);
    }

    /**
     * POST /admin/job/{id}/eau — « Oui, sur place », dit par le bureau.
     */
    public function utilitiesYes(Request $request): Response
    {
        $id = (int) $request->attribute('id');
        $bookingId = (int) ($this->db->scalar('SELECT booking_id FROM jobs WHERE id = :id', ['id' => $id]) ?? 0);
        if ($bookingId === 0) {
            throw new NotFoundException('Job introuvable.');
        }
        $this->utilities()->confirm($bookingId, 'office');
        if ($request->string('retour') === 'accueil') {
            $left = count($this->utilities()->toCheck());
            $this->session->flash('home_ok', $left === 0 ? 'Tout est vérifié. Ce bloc ne reviendra plus.' : 'Eau et électricité confirmées.');

            return Response::redirect('/admin/accueil');
        }
        $this->session->flash('job_ok', 'Eau et électricité confirmées.');

        return $this->finish($request, $id);
    }

    /** Un véhicule ajouté à ce rendez-vous déjà daté demande-t-il d'abord « Oui » à l'eau et l'électricité ? */
    private function asksUtilities(int $jobId): bool
    {
        $j = $this->db->selectOne('SELECT booking_id, mode, status FROM jobs WHERE id = :id', ['id' => $jobId]);
        if ($j === null || $j['mode'] !== 'onsite' || !in_array($j['status'], ['scheduled', 'en_route'], true)
            || $this->utilities()->bookingNeeds((int) $j['booking_id'])
            || !Utilities::enabled($this->db)
            || $this->db->scalar('SELECT utilities_at FROM bookings WHERE id = :b', ['b' => (int) $j['booking_id']]) !== null) {
            return false;
        }

        return true;
    }

    private function utilities(): Utilities
    {
        return new Utilities($this->db);
    }

    private function finish(Request $request, int $id): Response
    {
        if ($request->bool('ajax')) {
            return Response::html($this->view->capture('admin/job/_panel', $this->jobData($id)));
        }

        return Response::redirect("/admin/job/{$id}");
    }
}
