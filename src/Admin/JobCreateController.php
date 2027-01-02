<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Booking\BookingEditService;
use Keepnew\Booking\BookingService;
use Keepnew\Booking\DiscountInput;
use Keepnew\Booking\SeriesService;
use Keepnew\Booking\Utilities;
use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Exception\HttpException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\ClientMute;
use Keepnew\Notification\NotificationService;

/**
 * « Nouvelle prestation » : l'équipe prépare une commande complète (client,
 * adresse, prestations) au téléphone ou après un devis, puis la planifie
 * elle-même ou envoie au client le lien qui lui fait choisir sa date.
 */
final class JobCreateController
{
    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly BookingService $bookings,
        private readonly NotificationService $notifications,
        private readonly SeriesService $series,
        private readonly DispatchService $dispatch,
        private readonly BookingEditService $edits,
    ) {
    }

    /**
     * GET /admin/prestations/nouvelle[?client=ID]
     */
    public function createForm(Request $request): Response
    {
        $customer = null;
        $clientId = $request->int('client');
        if ($clientId > 0) {
            $customer = $this->customerPayload($clientId);
        }

        return $this->render([
            'customer' => $customer,
            'old' => [],
            'errors' => [],
            'repeat' => $request->bool('repeter') && SeriesService::enabled($this->db),
        ]);
    }

    /**
     * GET /admin/clients/recherche?q=… — suggestions pour le choix du client.
     */
    public function searchCustomers(Request $request): Response
    {
        $q = trim($request->string('q'));
        if (mb_strlen($q) < 2) {
            return Response::json(['customers' => []]);
        }

        $where = ['c.anonymized_at IS NULL'];
        $params = [];
        foreach (array_slice(preg_split('/\s+/', $q) ?: [], 0, 4) as $i => $word) {
            $like = '%' . addcslashes($word, '%_\\') . '%';
            $digits = preg_replace('/\D/', '', $word) ?? '';
            $clause = "(c.first_name LIKE :w{$i} OR c.last_name LIKE :w{$i} OR c.company_name LIKE :w{$i} OR c.email LIKE :w{$i}";
            $params["w{$i}"] = $like;
            if (strlen($digits) >= 3) {
                // « 0470 12 34 56 » trouve « +32 470/12.34.56 ».
                $clause .= " OR REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(c.phone, ' ', ''), '.', ''), '/', ''), '-', ''), '+32', '0') LIKE :d{$i}";
                $params["d{$i}"] = '%' . ltrim($digits, '0') . '%';
            }
            $where[] = $clause . ')';
        }

        $rows = $this->db->select(
            'SELECT c.id FROM customers c WHERE ' . implode(' AND ', $where) . ' ORDER BY c.updated_at DESC LIMIT 8',
            $params,
        );

        return Response::json([
            'customers' => array_values(array_filter(array_map(fn (array $r): ?array => $this->customerPayload((int) $r['id']), $rows))),
        ]);
    }

    /**
     * POST /admin/prestations/nouvelle
     */
    public function create(Request $request): Response
    {
        $old = [
            'customer_id' => $request->int('customer_id'),
            'customer' => [
                'first_name' => $request->string('customer_first_name'),
                'last_name' => $request->string('customer_last_name'),
                'company_name' => $request->string('customer_company'),
                'vat_number' => $request->string('customer_vat'),
                'email' => $request->string('customer_email'),
                'phone' => $request->string('customer_phone'),
            ],
            'mode' => $request->string('mode') === 'workshop' ? 'workshop' : 'onsite',
            'address_id' => $request->int('address_id'),
            'address' => [
                'street' => $request->string('address_street'),
                'number' => $request->string('address_number'),
                'postal_code' => $request->string('address_postal_code'),
                'city' => $request->string('address_city'),
                'access_notes' => $request->string('address_access_notes'),
            ],
            'lines_json' => $request->string('lines_json'),
            // Remise en prix client, en plus de la remise groupée éventuelle.
            'discount_value' => trim($request->string('discount_value')),
            'discount_unit' => $request->string('discount_unit') === 'percent' ? 'percent' : 'amount',
            'note' => trim($request->string('note')),
            'action' => match (true) {
                $request->string('action') === 'link' => 'link',
                $request->string('action') === 'repeat' && SeriesService::enabled($this->db) => 'repeat',
                default => 'plan',
            },
            'series' => SeriesController::ruleInput($request),
            // « Le client peut-il fournir l'eau et l'électricité ? »
            'utilities' => in_array($request->string('utilities'), ['yes', 'no'], true) ? $request->string('utilities') : '',
            'rows_json' => $request->string('rows_json'),
            'channels' => array_values(array_intersect(['email', 'sms'], array_map('strval', $request->array('channels')))),
        ];
        // Avec le lien, le client doit recevoir ses messages : toujours activées.
        $old['notify'] = $old['action'] === 'link' || $request->string('notify', '1') !== '0' || !ClientMute::enabled($this->db);

        $lines = json_decode($old['lines_json'], true);
        $lines = is_array($lines) ? array_values(array_filter($lines, 'is_array')) : [];

        $extraErrors = [];
        if ($old['action'] === 'link' && $old['channels'] === []) {
            $extraErrors = ['channels' => 'Cochez au moins un moyen d\'envoi du lien (e-mail ou SMS), ou choisissez « Je fixe la date moi-même ».'];
        }
        $rule = null;
        if ($old['action'] === 'repeat') {
            try {
                $rule = $this->series->validate($old['series']);
            } catch (ValidationException $e) {
                $extraErrors = $e->errors();
            }
        }
        // Un véhicule à domicile ne reçoit une date qu'après « Oui ». Avec le
        // lien, c'est le client qui répond, avant de voir le calendrier.
        $utilities = new Utilities($this->db);
        $asks = $old['action'] !== 'link' && $utilities->linesNeed(array_map(
            static fn (array $l): array => [
                'service_id' => (int) ($l['service_id'] ?? 0), 'mode' => $old['mode'],
                'utilities' => BookingService::customLine($l, $old['mode'])['utilities'] ?? false,
            ],
            $lines,
        ));
        if ($asks && $old['utilities'] !== 'yes') {
            $extraErrors['utilities'] = $old['utilities'] === 'no'
                ? 'Sans eau ni électricité, pas de rendez-vous à domicile : passez à l\'atelier, ou annulez.'
                : 'Demandez au client s\'il peut fournir l\'eau et l\'électricité.';
        }

        if (($problem = DiscountInput::problem($old['discount_value'], $old['discount_unit'])) !== null) {
            $extraErrors['discount'] = $problem;
        }

        $created = null;
        try {
            // Rendez-vous récurrents : la première commande et toutes ses
            // copies sont créées ensemble, ou pas du tout.
            $result = $this->db->transaction(function () use ($old, $lines, $extraErrors, $rule, $asks, $utilities, &$created): array {
                $result = $this->bookings->createByAdmin(
                    $old['customer_id'] > 0 ? $old['customer_id'] : null,
                    $old['customer'],
                    $old['mode'],
                    $old['address_id'] > 0 ? $old['address_id'] : null,
                    $old['address'],
                    $lines,
                    $extraErrors,
                    $old['notify'],
                );
                // Avant les copies et avant tout message : chaque date et chaque
                // e-mail portent le bon prix.
                $discount = DiscountInput::tvac($old['discount_value'], $old['discount_unit'], $result['total_cents']);
                if ($discount > 0) {
                    $this->edits->setDiscountTvac($result['booking_id'], $discount, true);
                }
                if ($asks) {
                    $utilities->confirm($result['booking_id'], 'office');
                }
                if ($rule !== null) {
                    $created = $this->series->createFrom(
                        $result['booking_id'],
                        $rule,
                        SeriesService::rowsFrom($old['rows_json'], SeriesService::datesFor($rule)),
                        $this->session->userId(),
                    );
                }

                return $result;
            });
        } catch (ValidationException $e) {
            return $this->render([
                'customer' => $old['customer_id'] > 0 ? $this->customerPayload($old['customer_id']) : null,
                'old' => $old,
                'errors' => $e->errors(),
            ], 422);
        } catch (HttpException $e) {
            return $this->render([
                'customer' => $old['customer_id'] > 0 ? $this->customerPayload($old['customer_id']) : null,
                'old' => $old,
                'errors' => ['form' => $e->getMessage()],
            ], 422);
        }

        if ($old['note'] !== '') {
            $this->db->insert('customer_notes', [
                'customer_id' => $result['customer_id'],
                'author_id' => $this->session->userId(),
                'body' => $old['note'],
            ]);
        }

        if ($created !== null) {
            foreach ($this->series->upcomingIds($created['id']) as $bookingId) {
                $this->notifications->reconcileReminders($bookingId);
            }
            $n = $created['count'];
            $this->session->flash('series_ok', ($n > 1 ? $n . ' rendez-vous créés.' : 'Rendez-vous créé.')
                . SeriesController::adapted($created['adapted'])
                . ($result['reused_customer'] ? ' Cet e-mail correspondait à un client existant : la série lui a été rattachée.' : '')
                . ($request->bool('send_email') || !$old['notify'] ? SeriesController::told($this->series, 'series_confirmed', $created['id']) : ''));

            return Response::redirect('/admin/serie/' . $created['id']);
        }

        $message = 'Prestation ' . $result['reference'] . ' créée.';
        if ($result['reused_customer']) {
            $message .= ' Cet e-mail correspondait à un client existant : la prestation lui a été rattachée.';
        }

        if ($old['action'] === 'link') {
            $outcome = $this->notifications->sendBookingLink($result['booking_id'], $old['channels']);
            $this->session->flash('job_ok', $message . ' ' . self::linkOutcome($outcome));

            return Response::redirect('/admin/job/' . $result['job_id']);
        }

        $this->session->flash('job_ok', $message . ' Choisissez maintenant la date ci-dessous.' . ($old['notify'] ? '' : ' Le client n\'est pas prévenu (notifications coupées).'));

        return Response::redirect('/admin/job/' . $result['job_id'] . '?planifier=1');
    }

    /**
     * Phrase de compte rendu d'un envoi de lien, pour le message de l'admin.
     *
     * @param list<array<string, mixed>> $outcome
     */
    public static function linkOutcome(array $outcome): string
    {
        if ($outcome === []) {
            return 'Aucun message n\'est parti : les modèles « Lien pour choisir son rendez-vous » sont désactivés (Notifications).';
        }
        $parts = [];
        foreach ($outcome as $o) {
            $channel = $o['channel'] === 'sms' ? 'SMS' : 'E-mail';
            $parts[] = $o['status'] === 'sent'
                ? $channel . ' envoyé à ' . $o['recipient'] . '.'
                : $channel . ' non envoyé (' . ($o['error'] ?: $o['status']) . ').';
        }

        return 'Lien de rendez-vous : ' . implode(' ', $parts);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function customerPayload(int $id): ?array
    {
        $c = $this->db->selectOne(
            'SELECT id, type, first_name, last_name, company_name, email, phone FROM customers WHERE id = :id AND anonymized_at IS NULL',
            ['id' => $id],
        );
        if ($c === null) {
            return null;
        }
        $name = $c['type'] === 'b2b' && $c['company_name'] ? (string) $c['company_name'] : trim(($c['first_name'] ?? '') . ' ' . ($c['last_name'] ?? ''));

        return [
            'id' => (int) $c['id'],
            'name' => $name !== '' ? $name : (string) $c['email'],
            'email' => (string) $c['email'],
            'phone' => (string) ($c['phone'] ?? ''),
            'addresses' => array_map(static fn (array $a): array => [
                'id' => (int) $a['id'],
                'label' => trim((($a['label'] ?? '') !== '' ? $a['label'] . ' · ' : '') . trim($a['street'] . ' ' . ($a['number'] ?? '')) . ', ' . $a['postal_code'] . ' ' . $a['city']),
                'postal_code' => (string) $a['postal_code'],
            ], $this->db->select('SELECT id, label, street, number, postal_code, city FROM addresses WHERE customer_id = :c ORDER BY id DESC', ['c' => $id])),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(array $data, int $status = 200): Response
    {
        return $this->view->render('admin/job/new', $data + [
            'series_enabled' => SeriesService::enabled($this->db),
            'can_mute' => ClientMute::enabled($this->db),
            'technicians' => $this->dispatch->activeTechnicians(),
            'csrf' => $this->csrf->field(),
            'user_name' => $this->session->get('user_name'),
        ], $status);
    }
}
