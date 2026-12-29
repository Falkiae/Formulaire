<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;
use Keepnew\Review\SatisfactionService;
use Keepnew\Tech\Ui;

/**
 * Ce que le bureau et les gérants apprennent tout de suite : réservation en
 * ligne, demande du site, devis accepté, client à rappeler, changement fait
 * par un client.
 *
 * Appelé par les services au moment où ça arrive. Une panne ici ne doit
 * jamais faire échouer une réservation : tout est attrapé et journalisé.
 */
final class OfficeNews
{
    /** Ajouté quand le rendez-vous est pour le gérant lui-même. */
    public const FOR_YOU = ' · pour vous';

    public function __construct(
        private readonly Database $db,
        private readonly PushDevices $devices,
        private readonly PushQueue $queue,
    ) {
    }

    /** Réservation (ou demande sans date) faite dans le formulaire en ligne. */
    public function booked(int $bookingId, bool $isQuote): void
    {
        $this->safely(function () use ($bookingId, $isQuote): void {
            $b = $this->booking($bookingId);
            if ($b === null) {
                return;
            }
            $who = Words::who($b['first_name'], $b['company_name'], $b['place']);
            $price = (int) $b['total_cents'] > 0 ? Ui::eur((int) $b['total_cents']) : '';
            $url = '/admin/job/' . (int) $b['job_id'];
            if ($isQuote) {
                $this->queue->add($this->devices->listeners('request'), 'request', 'Demande de devis', Words::line((string) $b['services'], $who), $url, 'commande-' . $bookingId);

                return;
            }
            $dated = $b['start'] !== null;
            $this->queue->add($this->devices->listeners('booking'), 'booking', $dated ? 'Nouvelle réservation' : 'Nouvelle réservation, sans date',
                Words::line($who, $dated ? Words::when((string) $b['start']) : 'à rappeler pour fixer la date', $price), $url, 'commande-' . $bookingId);
        });
    }

    /** Commande de tapis passée en ligne. */
    public function rugsOrdered(int $orderId): void
    {
        $this->safely(function () use ($orderId): void {
            $o = $this->db->selectOne(
                'SELECT o.mode, o.total_cents, c.first_name, c.company_name, a.city, (SELECT COUNT(*) FROM rugs r WHERE r.order_id = o.id) AS n
                   FROM rug_orders o JOIN customers c ON c.id = o.customer_id LEFT JOIN addresses a ON a.id = o.address_id WHERE o.id = :id',
                ['id' => $orderId],
            );
            if ($o !== null) {
                $n = max(1, (int) $o['n']);
                $this->queue->add($this->devices->listeners('booking'), 'booking', 'Nouvelle commande de tapis',
                    Words::line(Words::who($o['first_name'], $o['company_name'], Words::place($o['city'], $o['mode'] === 'atelier' ? 'workshop' : null)), $n . ' tapis', (int) $o['total_cents'] > 0 ? Ui::eur((int) $o['total_cents']) : ''),
                    '/admin/tapis/commande/' . $orderId, 'tapis-' . $orderId);
            }
        });
    }

    /** Demande de devis, de rappel ou message envoyé depuis le site. */
    public function asked(int $requestId): void
    {
        $this->safely(function () use ($requestId): void {
            $r = $this->db->selectOne(
                'SELECT r.kind, r.title, r.city, c.first_name, c.company_name, a.city AS address_city
                   FROM requests r JOIN customers c ON c.id = r.customer_id LEFT JOIN addresses a ON a.id = r.address_id WHERE r.id = :id',
                ['id' => $requestId],
            );
            if ($r === null) {
                return;
            }
            $who = Words::who($r['first_name'], $r['company_name'], Words::place($r['address_city'] ?? $r['city']));
            [$title, $body] = match ($r['kind']) {
                // Le sujet d'un message est écrit par le client : il n'a pas sa place sur un écran verrouillé.
                'message' => ['Nouveau message', $who],
                'callback' => ['Demande de rappel', $who],
                default => ['Demande de devis', Words::line((string) $r['title'], $who)],
            };
            $this->queue->add($this->devices->listeners('request'), 'request', $title, $body, '/admin/demande/' . $requestId, 'demande-' . $requestId);
        });
    }

    /** Devis accepté par le client, sur sa page. */
    public function quoteAccepted(int $quoteId): void
    {
        $this->safely(function () use ($quoteId): void {
            $q = $this->db->selectOne(
                'SELECT q.*, r.title, r.city, c.first_name, c.company_name, a.city AS address_city
                   FROM quotes q JOIN requests r ON r.id = q.request_id JOIN customers c ON c.id = r.customer_id LEFT JOIN addresses a ON a.id = r.address_id WHERE q.id = :id',
                ['id' => $quoteId],
            );
            if ($q === null) {
                return;
            }
            // Le montant tel que le client l'a lu : HTVA sur un devis pour professionnel.
            $ht = !empty($q['prices_ht']);
            $cents = (int) ($ht ? $q['subtotal_cents'] : $q['total_cents']);
            $this->queue->add($this->devices->listeners('quote'), 'quote_ok', 'Devis accepté',
                Words::line((string) $q['title'], Words::who($q['first_name'], $q['company_name'], Words::place($q['address_city'] ?? $q['city'])), $cents > 0 ? Ui::eur($cents) . ($ht ? ' HTVA' : '') : ''),
                '/admin/demande/' . (int) $q['request_id'], 'demande-' . (int) $q['request_id']);
        });
    }

    /**
     * Le visage d'un client vient d'être choisi. « Un souci » prévient le
     * bureau : tout de suite si la raison est donnée, sinon après deux
     * minutes, le temps que le technicien la choisisse.
     */
    public function rated(int $bookingId, string $face, ?string $reason, ?int $userId): void
    {
        $this->safely(function () use ($bookingId, $face, $reason, $userId): void {
            $to = $this->devices->listeners('callback');
            $tag = 'souci-' . $bookingId;
            if ($face !== 'ko') {
                foreach (array_keys($to) as $id) {
                    $this->queue->drop($id, $tag); // Mauvais bouton, corrigé aussitôt.
                }

                return;
            }
            unset($to[(int) $userId]);
            $b = $this->booking($bookingId);
            if ($b !== null && $to !== []) {
                $by = $userId !== null ? trim((string) $this->db->scalar('SELECT first_name FROM users WHERE id = :u', ['u' => $userId])) : '';
                $this->queue->add($to, 'callback', 'Client à rappeler', Words::line(
                    Words::who($b['first_name'], $b['company_name'], $b['place']),
                    $reason !== null ? SatisfactionService::REASONS[$reason] ?? '' : '',
                    $by !== '' ? 'noté par ' . $by : '',
                ), '/admin/job/' . (int) $b['job_id'], $tag, ['delay' => $reason === null ? 120 : 0]);
            }
        });
    }

    /**
     * Le client a changé lui-même son rendez-vous, sur sa page.
     *
     * @param string $what cancel | move | pick (il n'y avait pas encore de date)
     */
    public function changedByCustomer(int $bookingId, string $what, ?string $previousStart = null): void
    {
        $this->safely(function () use ($bookingId, $what, $previousStart): void {
            $b = $this->booking($bookingId, $what === 'cancel' ? $previousStart : null);
            if ($b === null || ($what !== 'cancel' && ($b['start'] === null || $b['start'] === $previousStart))) {
                return;
            }
            $who = Words::who($b['first_name'], $b['company_name'], $b['place']);
            $tech = trim((string) $b['tech_first']);
            [$type, $title, $body] = match ($what) {
                'cancel' => ['cust_cancel', 'Rendez-vous annulé par le client', $previousStart !== null
                    ? Words::line($who, Words::when($previousStart), $tech !== '' ? 'place libre chez ' . $tech : '')
                    : Words::line($who, 'sans date')],
                'move' => ['cust_move', 'Rendez-vous déplacé par le client', $who . ' : ' . Words::moved((string) $previousStart, (string) $b['start']) . ($tech !== '' ? ' · chez ' . $tech : '')],
                default => ['cust_pick', 'Date choisie par le client', Words::line($who, Words::when((string) $b['start']), $tech !== '' ? 'chez ' . $tech : '')],
            };
            $this->queue->add($this->devices->listeners('customer'), $type, $title, $body, '/admin/job/' . (int) $b['job_id'], 'commande-' . $bookingId);
        });
    }

    /**
     * Le rendez-vous de cette commande : le prochain, ou celui de cette heure-là.
     *
     * @return array<string, mixed>|null
     */
    private function booking(int $bookingId, ?string $start = null): ?array
    {
        $b = $this->db->selectOne(
            "SELECT b.total_cents, j.id AS job_id, j.mode, j.scheduled_start AS start, c.first_name, c.company_name, a.city, t.first_name AS tech_first,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.booking_id = b.id) AS services
               FROM bookings b JOIN customers c ON c.id = b.customer_id
               JOIN jobs j ON j.booking_id = b.id
               LEFT JOIN addresses a ON a.id = j.address_id LEFT JOIN technicians t ON t.id = j.technician_id
              WHERE b.id = :b ORDER BY (j.scheduled_start <=> :s) DESC, j.scheduled_start IS NULL, j.scheduled_start, j.id LIMIT 1",
            ['b' => $bookingId, 's' => $start],
        );

        return $b === null ? null : $b + ['place' => Words::place($b['city'], $b['mode'])];
    }

    private function safely(callable $do): void
    {
        try {
            if ($this->devices->watching()) {
                $do();
            }
        } catch (\Throwable $e) {
            error_log('[keepnew] notification bureau : ' . $e->getMessage());
        }
    }
}
