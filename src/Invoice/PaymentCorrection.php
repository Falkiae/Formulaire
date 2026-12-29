<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Cash\CashService;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Customer\BillingProfile;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;

/**
 * « Corriger le paiement » : le mode, reçu ou pas, qui a le cash, la date.
 * Le montant, lui, se corrige avec la facture (note de crédit).
 *
 *  - QR code, virement ou cash : le ticket ou la facture garde son numéro,
 *    seule la mention de paiement change. Le cash suit la personne choisie.
 *  - Pas encore reçu : le document redevient « à encaisser ».
 *  - Vers « sur facture » : le ticket parti est annulé par une note de crédit,
 *    et une facture complète est préparée en brouillon.
 *  - « Sur facture » par erreur, facture pas encore émise : la règle normale
 *    reprend (InvoiceDispatcher::settle()), donc le ticket part si elle le permet.
 *
 * Les phrases « Ce qui change » viennent d'ici (screen()), pour l'admin et
 * l'app : public/assets/payment-fix.js ne fait que les afficher. Chaque
 * correction laisse une trace dans audit_log (payment.correct).
 */
final class PaymentCorrection
{
    public const ACTION = 'payment.correct';

    public const METHODS = ['qr' => 'QR code', 'cash' => 'cash', 'transfer' => 'virement', 'invoice' => 'sur facture'];

    /** Les quatre cartes de l'écran : libellé, précision, icône. */
    public const CHOICES = [
        'qr' => ['QR code', 'scanné par le client', 'qr'],
        'cash' => ['Cash', 'reçu en main', 'cash'],
        'transfer' => ['Virement', 'le client le fait', 'bank'],
        'invoice' => ['Sur facture', 'facture complète', 'doc'],
    ];

    private const OTHER_METHODS = ['bancontact' => 'Bancontact', 'card' => 'carte', 'online' => 'en ligne'];

    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    public function __construct(
        private readonly Database $db,
        private readonly InvoiceDispatcher $dispatcher,
        private readonly BillingProfile $billing,
    ) {
    }

    // ------------------------------------------------------------------
    // Ce que l'écran affiche
    // ------------------------------------------------------------------

    /** La commande d'une facture ; null pour une facture sans commande (abonnement). */
    public function bookingOf(int $invoiceId): ?int
    {
        $b = $this->db->scalar('SELECT booking_id FROM invoices WHERE id = :i', ['i' => $invoiceId]);

        return $b !== null ? (int) $b : null;
    }

    /**
     * Tout l'écran de correction, ou null s'il n'y a pas de paiement noté.
     *
     * @param int|null $bookingId la commande ; null : facture d'abonnement
     * @param int|null $invoiceId la facture, seulement sans commande
     * @param int $me l'ouvrier connecté, quand il corrige lui-même (0 = le bureau)
     * @return array<string, mixed>|null
     */
    public function screen(?int $bookingId, ?int $invoiceId = null, int $me = 0): ?array
    {
        $c = $this->current($bookingId, $invoiceId);
        if ($c === null) {
            return null;
        }
        // Qui a noté ce qui est à l'écran : la dernière correction, sinon la saisie.
        $trace = self::trace($this->db, $bookingId, $invoiceId);
        $notedAt = Clock::toDisplay(new \DateTimeImmutable($trace['at'] ?? $c['created_utc'], new \DateTimeZone('UTC')));
        $by = $trace['by'] ?? $c['by'];
        $holders = [];
        if ($me === 0) {
            foreach (CashService::holderChoices($this->db) as $id => $name) {
                $holders[$id] = $id === CashService::OFFICE ? 'Caisse du bureau' : $name;
            }
            if ($holders !== [] && $c['method'] === 'cash' && !isset($holders[$c['holder']])) {
                $holders = [$c['holder'] => $this->firstName($c['holder'])] + $holders;
            }
        }
        $states = [];
        foreach (['qr1', 'qr0', 'transfer1', 'transfer0', 'cash1', 'invoice0'] as $key) {
            $states[$key] = $this->lines($c, substr($key, 0, -1), $key[-1] === '1', $me);
        }
        $to = [];
        foreach ($me > 0 ? [$me => ''] : ($holders !== [] ? $holders : [CashService::OFFICE => '']) as $id => $_) {
            $to[$id] = $c['tracked'] ? $c['eur'] . ' s\'ajoutent ' . $this->to((int) $id, $me) . '.' : '';
        }
        $wasCash = $c['method'] === 'cash' && $c['paid'] && $c['tracked'];
        $short = $wasCash ? $this->shortAfter($c) : null;
        $month = $this->closedMonth($c);
        $sent = $c['doc']['emailed'] && $c['email'] !== '' && !$c['doc']['via_accountable'];

        $default = $c['method'] === 'cash' ? $c['holder'] : (int) ($this->db->scalar(
            'SELECT COALESCE((SELECT t.id FROM payments p JOIN technicians t ON t.user_id = p.collected_by WHERE p.id = :p LIMIT 1),
                             (SELECT j.technician_id FROM jobs j WHERE j.booking_id = :b ORDER BY j.id DESC LIMIT 1))',
            ['p' => $c['payment_id'], 'b' => (int) $bookingId],
        ) ?? CashService::OFFICE);

        return $c + [
            'seen' => self::seen($c),
            'holders' => $holders,
            'default_holder' => isset($holders[$default]) ? $default : CashService::OFFICE,
            'today' => Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'),
            'needs_bill' => $me > 0 && in_array($c['doc']['kind'], ['ticket', 'none'], true) && $c['completed'],
            'mail_label' => $me === 0 && $sent ? ($c['doc']['kind'] === 'ticket' ? 'Renvoyer le ticket corrigé au client' : 'Renvoyer la facture corrigée au client') : '',
            'label' => self::label($c['method'], $c['paid']),
            'noted' => ($trace !== null ? 'corrigé ' : '') . ($by !== '' ? 'par ' . $by . ', ' : '') . 'le ' . $notedAt->format('d/m/Y') . ' à ' . $notedAt->format('H:i'),
            'noted_time' => $notedAt->format('H:i'),
            'conf' => [
                'was' => ['method' => $c['method'], 'paid' => $c['paid'], 'holder' => $c['holder'], 'date' => $c['date']],
                'me' => $me,
                'today' => Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'),
                'states' => $states,
                'to' => $to,
                'out' => $wasCash ? $c['eur'] . ' sortent ' . $this->from($c['holder'], $me) . '.' : '',
                'moved' => $wasCash ? $c['eur'] . ' comptés au {date} dans ' . $this->in($c['holder'], $me) . '.' : '',
                'short' => $short === null ? '' : ucfirst($this->subject($c['holder'], $me)) . ' passera à ' . CashService::eur($short) . ' : une partie a sans doute déjà été remise. '
                    . ($me > 0 ? 'Prévenez le bureau.' : 'Corrigez aussi ' . ($c['holder'] === CashService::OFFICE ? 'le dépôt en banque' : 'la remise') . ' dans Finances › Cash.'),
                'month' => $me === 0 && $month !== '' ? $month : '',
                'next' => $me > 0 && in_array($c['doc']['kind'], ['ticket', 'none'], true) && $c['completed'],
            ],
        ];
    }

    /**
     * Le paiement noté, et tout ce dont une correction dépend.
     *
     * @return array<string, mixed>|null
     */
    private function current(?int $bookingId, ?int $invoiceId): ?array
    {
        [$where, $params] = self::target($bookingId, $invoiceId);
        // Les dates remplies par la base sont à l'heure du serveur : ramenées en UTC.
        $p = $this->db->selectOne(
            "SELECT p.*, TIMESTAMPADD(SECOND, TIMESTAMPDIFF(SECOND, NOW(), UTC_TIMESTAMP()), p.created_at) AS created_utc, u.first_name AS by_first
               FROM payments p LEFT JOIN users u ON u.id = p.collected_by
              WHERE {$where} AND p.status IN ('paid', 'pending') ORDER BY (p.status = 'paid') DESC, p.id DESC LIMIT 1",
            $params,
        );
        if ($p === null) {
            return null;
        }
        $booking = $bookingId !== null ? $this->db->selectOne('SELECT * FROM bookings WHERE id = :b', ['b' => $bookingId]) : null;
        $invoice = $bookingId !== null
            ? $this->db->selectOne('SELECT * FROM invoices WHERE booking_id = :b AND ' . InvoiceService::ACTIVE . ' ORDER BY id DESC LIMIT 1', ['b' => $bookingId])
            : $this->db->selectOne('SELECT * FROM invoices WHERE id = :i AND ' . InvoiceService::ISSUED, ['i' => $invoiceId]);
        $kind = match (true) {
            $invoice === null => 'none',
            $invoice['status'] === 'draft' => 'draft',
            $invoice['invoice_type'] === 'simplified' => 'ticket',
            default => 'full',
        };
        $bill = $bookingId !== null ? $this->billing->forBooking($bookingId) : null;
        $customerId = (int) ($booking['customer_id'] ?? $invoice['customer_id'] ?? 0);
        $customer = $this->db->selectOne('SELECT first_name, last_name, company_name, email FROM customers WHERE id = :c', ['c' => $customerId]) ?? [];
        $paidLocal = $p['paid_at'] !== null ? Clock::toDisplay(new \DateTimeImmutable((string) $p['paid_at'], new \DateTimeZone('UTC'))) : null;
        $company = trim((string) ($customer['company_name'] ?? ''));

        return [
            'booking_id' => $bookingId,
            'invoice_id' => $invoice !== null ? (int) $invoice['id'] : null,
            'payment_id' => (int) $p['id'],
            'job_id' => $bookingId !== null ? (int) ($this->db->scalar('SELECT MIN(id) FROM jobs WHERE booking_id = :b', ['b' => $bookingId]) ?? 0) : 0,
            'method' => (string) $p['method'],
            'paid' => $p['status'] === 'paid',
            'holder' => (int) ($p['cash_technician_id'] ?? 0),
            'paid_at' => $p['paid_at'] !== null ? (string) $p['paid_at'] : null,
            'date' => $p['status'] === 'paid' && $paidLocal !== null ? $paidLocal->format('Y-m-d') : '',
            'created_utc' => (string) $p['created_utc'],
            'by' => trim((string) ($p['by_first'] ?? '')),
            'amount' => (int) $p['amount_cents'],
            'eur' => self::eur((int) $p['amount_cents']),
            'customer' => $company !== '' ? $company : trim(($customer['first_name'] ?? '') . ' ' . ($customer['last_name'] ?? '')),
            'what' => $bookingId !== null
                ? mb_strimwidth((string) ($this->db->scalar("SELECT GROUP_CONCAT(label_snapshot ORDER BY id SEPARATOR ' + ') FROM booking_items WHERE booking_id = :b", ['b' => $bookingId]) ?? ''), 0, 70, '…')
                : 'Facture ' . (string) ($invoice['number'] ?? ''),
            'email' => $bill !== null ? trim((string) $bill['email']) : trim((string) ($customer['email'] ?? '')),
            'completed' => ($booking['status'] ?? '') === 'completed' && !str_starts_with((string) $booking['reference'], InvoiceService::HISTORY_PREFIX),
            'tracked' => CashService::enabled($this->db),
            'doc' => [
                'kind' => $kind,
                'number' => (string) ($invoice['number'] ?? ''),
                'issued_at' => $invoice['issued_at'] ?? null,
                'via_accountable' => (int) ($invoice['client_via_accountable'] ?? 0) === 1,
                'in_accountable' => ($invoice['accountable_sent_at'] ?? null) !== null,
                'emailed' => $bookingId !== null && in_array($kind, ['ticket', 'full'], true) && $this->db->scalar(
                    "SELECT 1 FROM notifications_log WHERE booking_id = :b AND event_key = :k AND status = 'sent' AND sent_at >= :at LIMIT 1",
                    ['b' => $bookingId, 'k' => NotificationService::INVOICE_ISSUED, 'at' => (string) $invoice['issued_at']],
                ) !== null,
            ],
            // « Sur facture » par erreur : le ticket peut-il encore partir ?
            'ticket_next' => $kind === 'draft' && $booking !== null && $booking['status'] === 'completed'
                && empty($booking['subscription_id']) && $invoice['edited_at'] === null && (int) $invoice['total_cents'] > 0
                && $bill['kind'] === 'particulier' && $bill['vat'] === ''
                && (int) $booking['total_cents'] < InvoiceService::threshold($this->db)
                && FullInvoiceRule::forBooking($this->db, (int) $booking['id']) === null
                && !$this->dispatcher->fullWantedByClient((int) $booking['id'])
                && $this->db->scalar("SELECT 1 FROM invoices WHERE booking_id = :b AND status = 'credited' LIMIT 1", ['b' => (int) $booking['id']]) === null,
        ];
    }

    /**
     * Les phrases d'un choix (mode, reçu ou pas), hors mouvements de cash.
     * `{date}` : la date de réception choisie à l'écran.
     *
     * @param array<string, mixed> $c
     * @return list<array{0:string, 1:string}> [icône, phrase]
     */
    private function lines(array $c, string $method, bool $paid, int $me): array
    {
        $out = [];
        $doc = $c['doc'];
        $f = $doc['kind'] === 'ticket' ? '' : 'e';
        $mention = $paid ? '« Payé' . $f . ' le {date} par ' . self::METHODS[$method] . ' »' : '« Pas encore payé' . $f . ' »';
        $number = ($doc['kind'] === 'ticket' ? 'Le ticket ' : 'La facture ') . $doc['number'];
        $backLater = false;

        if ($c['booking_id'] === null) {
            $out[] = ['doc', $paid ? $number . ' reste payée, par ' . self::METHODS[$method] . ', le {date}.' : $number . ' n\'est plus notée payée.'];
        } elseif ($method === 'invoice' && $doc['kind'] === 'ticket') {
            if ($me > 0) {
                $out[] = ['doc', $number . ' est annulé. Le bureau prépare la facture.'];
            } else {
                $out[] = ['doc', $number . ' est annulé par une note de crédit' . ($c['email'] !== '' ? ', envoyée au client.' : ' (client sans e-mail : à lui remettre).')];
                $out[] = ['edit', 'Une facture complète est préparée. Vous la relisez avant de l\'envoyer.'];
            }
            $backLater = true;
        } elseif ($method === 'invoice' && $doc['kind'] === 'none') {
            $out[] = ['edit', !$c['completed'] ? 'Une facture complète sera préparée à la fin de la prestation.'
                : ($me > 0 ? 'Le bureau prépare la facture.' : 'Une facture complète est préparée. Vous la relisez avant de l\'envoyer.')];
        } elseif ($doc['kind'] === 'draft') {
            $out[] = $c['method'] === 'invoice' && $method !== 'invoice' && $c['ticket_next']
                ? ['doc', ($me > 0 ? 'La facture n\'est plus préparée' : 'Le brouillon de facture est supprimé') . ' : un ticket TVA ' . ($c['email'] !== '' ? 'part au client par e-mail.' : 'est créé, sans e-mail.')]
                : ['edit', 'La facture, encore en brouillon' . ($me > 0 ? ' au bureau' : '') . ', indiquera ' . $mention . '.'];
        } elseif ($doc['kind'] !== 'none') {
            $out[] = ['doc', $number . ' garde son numéro et indique ' . $mention . '.'];
            if ($me === 0 && $doc['in_accountable']) {
                $out[] = ['edit', 'Elle est déjà dans Accountable : corrigez-y aussi le paiement.'];
            }
        }
        if ($c['paid'] && !$paid && ($backLater || in_array($doc['kind'], ['ticket', 'full'], true))) {
            $out[] = ['euro', $me > 0
                ? $c['eur'] . ' restent à encaisser : le bureau pointera le paiement à son arrivée.'
                : ($backLater
                    ? $c['eur'] . ' reviennent dans « À encaisser » dès que la facture est émise.'
                    : $c['eur'] . ' repassent dans « À encaisser », jusqu\'à l\'arrivée du paiement.')];
        }
        if ($out === []) {
            $out[] = ['euro', 'Le paiement est noté : ' . self::label($method, $paid) . '.'];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Corriger
    // ------------------------------------------------------------------

    /** @return array<string, string> le formulaire, tel que apply() l'attend */
    public static function read(Request $request): array
    {
        $in = [];
        foreach (['method', 'received', 'cash_holder', 'paid_on', 'resend', 'seen'] as $k) {
            $in[$k] = $request->string($k);
        }

        return $in;
    }

    /**
     * Enregistre la correction, puis envoie ce qui doit partir. Renvoie la
     * phrase à afficher.
     *
     * $in : method, received ('1'|'0'), cash_holder, paid_on (Y-m-d),
     * resend ('1'), seen (ce que l'écran montrait).
     *
     * @param array<string, string> $in
     * @param int $me l'ouvrier qui corrige lui-même (0 = le bureau, ou un gérant)
     * @param string $from 'office' ou 'app'
     * @return array{message:string, label:string}
     * @throws \DomainException correction refusée (phrase à montrer)
     */
    public function apply(?int $bookingId, ?int $invoiceId, array $in, ?int $userId, int $me = 0, string $from = 'office'): array
    {
        $method = (string) ($in['method'] ?? '');
        if (!isset(self::METHODS[$method]) || ($bookingId === null && $method === 'invoice')) {
            throw new \DomainException('Choisissez comment le client a payé.');
        }
        $paid = $method === 'cash' || ($method !== 'invoice' && ($in['received'] ?? '') === '1');
        $invoices = new InvoiceService($this->db);

        $done = $this->db->transaction(function (Database $db) use ($bookingId, $invoiceId, $in, $userId, $me, $from, $method, $paid, $invoices): array {
            [$where, $params] = self::target($bookingId, $invoiceId);
            $db->select("SELECT p.id FROM payments p WHERE {$where} FOR UPDATE", $params);
            $c = $this->current($bookingId, $invoiceId);
            if ($c === null) {
                throw new \DomainException('Aucun paiement à corriger.');
            }
            if (($in['seen'] ?? '') !== self::seen($c)) {
                throw new \DomainException('Le paiement a changé entre-temps : ' . self::label($c['method'], $c['paid']) . '. Vérifiez, puis corrigez encore si besoin.');
            }
            if ((int) $db->scalar("SELECT COUNT(*) FROM payments p WHERE {$where} AND p.status = 'paid'", $params) > 1) {
                throw new \DomainException('Cette commande a plusieurs paiements reçus : corrigez-la avec « Corriger la facture ».');
            }
            [$paidAt, $date] = $this->paidAt($c, $paid, $me > 0 ? '' : (string) ($in['paid_on'] ?? ''));
            $holder = $method !== 'cash' ? 0 : ($me > 0 ? ($c['method'] === 'cash' ? $c['holder'] : $me) : $this->holder($c, (int) ($in['cash_holder'] ?? 0)));
            $same = $method === $c['method'] && $paid === $c['paid'];
            if ($same && $date === $c['date'] && ($method !== 'cash' || $holder === $c['holder'])) {
                throw new \DomainException('Rien n\'a changé.');
            }

            // Vers « sur facture » avec un ticket déjà parti : il est annulé.
            $credit = $method === 'invoice' && $c['doc']['kind'] === 'ticket' ? $invoices->creditNote((int) $c['invoice_id'], 'Remplacé par une facture complète') : null;
            $fields = [
                'method' => $method,
                'status' => $paid ? 'paid' : 'pending',
                'paid_at' => $paidAt,
                'invoice_id' => $credit !== null || in_array($c['doc']['kind'], ['none', 'draft'], true) ? null : $c['invoice_id'],
            ] + CashService::holderColumn($db, $method, $holder > 0 ? $holder : null);
            $db->run('UPDATE payments SET ' . implode(', ', array_map(static fn (string $k): string => $k . ' = :' . $k, array_keys($fields))) . ' WHERE id = :id', $fields + ['id' => $c['payment_id']]);
            // Une attente notée en double ne compte plus.
            $db->run("DELETE p FROM payments p WHERE {$where} AND p.status = 'pending' AND p.id <> :keep", $params + ['keep' => $c['payment_id']]);
            if ($credit === null && in_array($c['doc']['kind'], ['ticket', 'full'], true)) {
                $db->run("UPDATE invoices SET status = :s WHERE id = :i AND status IN ('issued', 'paid')", ['s' => $paid ? 'paid' : 'issued', 'i' => $c['invoice_id']]);
            }
            if ($bookingId !== null) {
                $db->run('UPDATE bookings SET payment_status = :s WHERE id = :b', ['s' => $paid ? 'paid' : 'pending', 'b' => $bookingId]);
                // « Sur facture » par erreur : la facture complète n'est plus due.
                if ($c['method'] === 'invoice' && $method !== 'invoice' && $c['ticket_next'] && SchemaStatus::hasColumn($db, 'bookings', 'bill_full')) {
                    $db->run('UPDATE bookings SET bill_full = 0 WHERE id = :b', ['b' => $bookingId]);
                    $invoices->syncDraft($bookingId);
                }
                $this->noteRugs($db, $bookingId, $c, $method, $paid, $userId, $me);
            }

            [$before, $after] = $this->labels($c, $method, $paid, $holder, $date);
            $db->insert('audit_log', [
                'user_id' => $userId,
                'action' => self::ACTION,
                'entity_type' => $bookingId !== null ? 'booking' : 'invoice',
                'entity_id' => $bookingId ?? (int) $invoiceId,
                'old_values' => json_encode(['method' => $c['method'], 'paid' => $c['paid'], 'holder' => $c['holder'], 'date' => $c['date'], 'label' => $before], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'new_values' => json_encode([
                    'method' => $method, 'paid' => $paid, 'holder' => $holder, 'date' => $date, 'label' => $after,
                    'amount' => $c['amount'], 'from' => $from, 'effect' => $this->effect($c, $method, $paid, $holder, $me),
                    'credit_note' => $credit['number'] ?? null,
                ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
            ]);

            return ['c' => $c, 'credit' => $credit, 'after' => $after, 'same' => $same];
        });

        // Ce qui part au client, une fois tout enregistré.
        $c = $done['c'];
        $message = ['Paiement corrigé : ' . $done['after'] . '.'];
        if ($bookingId !== null) {
            if ($done['credit'] !== null) {
                $message[] = 'Ticket ' . $c['doc']['number'] . ' annulé par la note de crédit ' . $done['credit']['number']
                    . $this->sent($this->dispatcher->sendToClient($bookingId, NotificationService::CREDIT_NOTE_ISSUED), ', envoyée à ', ' (pas envoyée') . '.';
            }
            $toInvoice = $method === 'invoice' && $c['doc']['kind'] !== 'full' && $c['completed'];
            $fromInvoice = $c['method'] === 'invoice' && $method !== 'invoice' && $c['doc']['kind'] === 'draft' && $c['completed'];
            if ($toInvoice || $fromInvoice) {
                $message[] = InvoiceDispatcher::officeSentence($this->dispatcher->settle($bookingId));
            } elseif (($in['resend'] ?? '') === '1' && $done['credit'] === null && $c['doc']['emailed'] && !$c['doc']['via_accountable']) {
                $message[] = ($c['doc']['kind'] === 'ticket' ? 'Ticket ' : 'Facture ') . $c['doc']['number']
                    . $this->sent($this->dispatcher->sendToClient($bookingId), ' renvoyé' . ($c['doc']['kind'] === 'ticket' ? '' : 'e') . ' à ', ' pas renvoyé' . ($c['doc']['kind'] === 'ticket' ? '' : 'e') . ' (') . '.';
            }
        }

        return ['message' => implode(' ', array_filter($message)), 'label' => $done['after']];
    }

    /** @param array{status:string, recipient:string, error:string} $outcome */
    private function sent(array $outcome, string $ok, string $ko): string
    {
        return match ($outcome['status']) {
            'sent' => $ok . $outcome['recipient'],
            'queued' => ' : l\'e-mail part dans quelques minutes',
            default => $ko . ($outcome['error'] !== '' ? ' : ' . $outcome['error'] : '') . ')',
        };
    }

    /**
     * Date et heure de réception (UTC), et le jour belge. Même jour qu'avant :
     * l'heure d'origine reste. Autre jour choisi au bureau : midi.
     *
     * @param array<string, mixed> $c
     * @return array{0:?string, 1:string}
     */
    private function paidAt(array $c, bool $paid, string $day): array
    {
        if (!$paid) {
            return [null, ''];
        }
        $today = Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
        $day = $day !== '' ? $day : ($c['date'] !== '' ? $c['date'] : $today);
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($parsed === false || $parsed->format('Y-m-d') !== $day || $day < '2015-01-01') {
            throw new \DomainException('Date de réception invalide.');
        }
        if ($day > $today) {
            throw new \DomainException('La date de réception ne peut pas être dans le futur.');
        }
        if ($day === $c['date']) {
            return [$c['paid_at'], $day];
        }

        return [($day === $today ? Clock::nowUtc() : Clock::fromDisplay($day . ' 12:00:00'))->format('Y-m-d H:i:s'), $day];
    }

    /** @param array<string, mixed> $c */
    private function holder(array $c, int $holder): int
    {
        $choices = CashService::holderChoices($this->db);
        if ($choices !== [] && !isset($choices[$holder]) && !($c['method'] === 'cash' && $holder === $c['holder'])) {
            throw new \DomainException('Choisissez qui a l\'argent.');
        }

        return $holder;
    }

    /**
     * Tapis rendus : l'arrêt de la tournée et l'historique de la commande
     * disent la même chose que le paiement.
     *
     * @param array<string, mixed> $c
     */
    private function noteRugs(Database $db, int $bookingId, array $c, string $method, bool $paid, ?int $userId, int $me): void
    {
        if (!SchemaStatus::hasColumn($db, 'rug_orders', 'booking_id')) {
            return;
        }
        $order = $db->scalar('SELECT id FROM rug_orders WHERE booking_id = :b ORDER BY id DESC LIMIT 1', ['b' => $bookingId]);
        if ($order === null) {
            return;
        }
        $db->run("UPDATE rug_tour_stops SET payment_method = :m WHERE order_id = :o AND kind = 'return' AND status IN ('done', 'cancelled') AND done_at IS NOT NULL", ['m' => $method, 'o' => (int) $order]);
        $db->insert('rug_events', [
            'order_id' => (int) $order, 'rug_id' => null, 'kind' => 'payment_fixed',
            'note' => self::label($c['method'], $c['paid']) . ' → ' . self::label($method, $paid),
            'user_id' => $userId, 'technician_id' => $me > 0 ? $me : null,
        ]);
    }

    // ------------------------------------------------------------------
    // Traces
    // ------------------------------------------------------------------

    /**
     * La dernière correction : qui, quand, ce qui était noté avant.
     *
     * @return array{user_id:int, by:string, at:string, before:string}|null
     */
    public static function trace(Database $db, ?int $bookingId, ?int $invoiceId = null): ?array
    {
        $r = $db->selectOne(
            'SELECT al.user_id, al.old_values, al.created_at, u.first_name FROM audit_log al LEFT JOIN users u ON u.id = al.user_id
              WHERE al.entity_type = :t AND al.entity_id = :id AND al.action = :a ORDER BY al.id DESC LIMIT 1',
            ['t' => $bookingId !== null ? 'booking' : 'invoice', 'id' => $bookingId ?? (int) $invoiceId, 'a' => self::ACTION],
        );
        if ($r === null) {
            return null;
        }

        return [
            'user_id' => (int) $r['user_id'],
            'by' => trim((string) $r['first_name']) ?: 'l\'équipe',
            'at' => (string) $r['created_at'],
            'before' => (string) ((json_decode((string) $r['old_values'], true) ?: [])['label'] ?? ''),
        ];
    }

    /** « Corrigé par Antoine le 28/12/2026 à 14:05. Avant : QR code, payé. » */
    public static function traceSentence(?array $t): string
    {
        if ($t === null) {
            return '';
        }
        $at = Clock::toDisplay(new \DateTimeImmutable($t['at'], new \DateTimeZone('UTC')));

        return 'Corrigé par ' . $t['by'] . ' le ' . $at->format('d/m/Y') . ' à ' . $at->format('H:i') . '. Avant : ' . $t['before'] . '.';
    }

    /**
     * Paiements corrigés depuis l'app, depuis hier matin (accueil du bureau) :
     * la dernière correction de chacun.
     *
     * @return list<array{job_id:int, customer:string, amount:string, at:string, by:string, by_last:string, by_tech:int, before:string, after:string, effect:string}>
     */
    public static function recent(Database $db): array
    {
        $since = Clock::fromDisplay(Clock::toDisplay(Clock::nowUtc())->modify('-1 day')->format('Y-m-d') . ' 00:00:00');
        $rows = $db->select(
            "SELECT al.entity_id, al.old_values, al.new_values, al.created_at, u.first_name AS by_first, u.last_name AS by_last, bt.id AS by_tech,
                    c.first_name, c.last_name, c.company_name, (SELECT MIN(j.id) FROM jobs j WHERE j.booking_id = b.id) AS job_id
               FROM audit_log al
               JOIN bookings b ON b.id = al.entity_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN users u ON u.id = al.user_id
               LEFT JOIN technicians bt ON bt.user_id = u.id
              WHERE al.entity_type = 'booking' AND al.action = :a AND al.created_at >= :since
              ORDER BY al.id DESC LIMIT 200",
            ['a' => self::ACTION, 'since' => $since->format('Y-m-d H:i:s')],
        );
        $out = $seen = [];
        foreach ($rows as $r) {
            $old = json_decode((string) $r['old_values'], true) ?: [];
            $new = json_decode((string) $r['new_values'], true) ?: [];
            if (isset($seen[$r['entity_id']])) {
                continue;
            }
            $seen[$r['entity_id']] = true;
            // Corrigé (ou recorrigé) au bureau : rien à signaler au bureau.
            if (($new['from'] ?? '') !== 'app') {
                continue;
            }
            $company = trim((string) ($r['company_name'] ?? ''));
            $out[] = [
                'job_id' => (int) $r['job_id'],
                'customer' => $company !== '' ? $company : trim($r['first_name'] . ' ' . $r['last_name']),
                'amount' => self::eur((int) ($new['amount'] ?? 0)),
                'at' => (string) $r['created_at'],
                'by' => trim((string) $r['by_first']) ?: 'L\'équipe', 'by_last' => (string) $r['by_last'], 'by_tech' => (int) $r['by_tech'],
                'before' => (string) ($old['label'] ?? ''), 'after' => (string) ($new['label'] ?? ''),
                'effect' => (string) ($new['effect'] ?? ''),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Droits de l'app
    // ------------------------------------------------------------------

    /**
     * Le rendez-vous a-t-il été terminé aujourd'hui (jour belge) ? Le
     * technicien ne corrige que le jour même.
     */
    public static function closedToday(Database $db, int $jobId): bool
    {
        $at = $db->scalar(
            "SELECT TIMESTAMPADD(SECOND, TIMESTAMPDIFF(SECOND, NOW(), UTC_TIMESTAMP()), MAX(created_at)) FROM booking_status_history WHERE job_id = :j AND new_status = 'completed'",
            ['j' => $jobId],
        );

        return $at !== null && Clock::toDisplay(new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')))->format('Y-m-d') === Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
    }

    /**
     * Ce que l'app montre sous le paiement d'un travail terminé : le bouton
     * « Corriger le paiement » le jour même, le bureau dès le lendemain (un
     * gérant passe par la fiche complète). Null : rien à corriger.
     *
     * @param array<string, mixed>|null $payment
     * @return array{url:string, office:bool, phone:string, trace:string}|null
     */
    public static function techOffer(Database $db, int $bookingId, ?array $payment, string $url, int $jobId, bool $today, bool $manager, int $userId): ?array
    {
        if ($payment === null || !in_array($payment['status'], ['paid', 'pending'], true)) {
            return null;
        }
        $t = self::trace($db, $bookingId);
        $trace = self::traceSentence($t);
        if ($t !== null && $today && $t['user_id'] === $userId) {
            $trace = 'Corrigé à ' . Clock::format(new \DateTimeImmutable($t['at'], new \DateTimeZone('UTC')), 'H:i') . '. Avant : ' . $t['before'] . '.';
        }

        return [
            'url' => $today ? $url : ($manager ? '/admin/job/' . $jobId . '#paiement' : ''),
            'office' => !$today && !$manager,
            'phone' => trim((string) $db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.phone'")),
            'trace' => $trace,
        ];
    }

    // ------------------------------------------------------------------
    // Mots
    // ------------------------------------------------------------------

    /** « QR code, payé », « virement, pas encore payé », « sur facture ». */
    public static function label(string $method, bool $paid): string
    {
        $name = self::METHODS[$method] ?? self::OTHER_METHODS[$method] ?? $method;

        return $method === 'invoice' && !$paid ? $name : $name . ($paid ? ', payé' : ', pas encore payé');
    }

    /**
     * Avant et après, avec le détail qui les distingue quand le mode ne change pas.
     *
     * @param array<string, mixed> $c
     * @return array{0:string, 1:string}
     */
    private function labels(array $c, string $method, bool $paid, int $holder, string $date): array
    {
        $before = self::label($c['method'], $c['paid']);
        $after = self::label($method, $paid);
        if ($before !== $after) {
            return [$before, $after];
        }
        if ($method === 'cash' && $holder !== $c['holder']) {
            $before .= ', ' . $this->at($c['holder']);
            $after .= ', ' . $this->at($holder);
        }
        if ($date !== $c['date']) {
            $before .= ', reçu le ' . DateFmt::eu($c['date']);
            $after .= ', reçu le ' . DateFmt::eu($date);
        }

        return [$before, $after];
    }

    /** « chez Karim », « à la caisse du bureau ». */
    public function at(int $holder): string
    {
        return $holder === CashService::OFFICE ? 'à la caisse du bureau' : 'chez ' . $this->firstName($holder);
    }

    /**
     * En trois mots, pour l'accueil du bureau.
     *
     * @param array<string, mixed> $c
     */
    private function effect(array $c, string $method, bool $paid, int $holder, int $me): string
    {
        $parts = [];
        $left = $c['method'] === 'cash' && $c['paid'] && ($method !== 'cash' || $holder !== $c['holder']);
        if ($c['tracked'] && $method === 'cash' && ($c['method'] !== 'cash' || $holder !== $c['holder'])) {
            $parts[] = $c['eur'] . ' de plus dans ' . ($holder === $me && $me > 0 ? 'son cash' : $this->in($holder, 0));
        } elseif ($c['tracked'] && $left) {
            $parts[] = $c['eur'] . ' de moins dans ' . ($c['holder'] === $me && $me > 0 ? 'son cash' : $this->in($c['holder'], 0));
        }
        if ($method === 'invoice' && $c['doc']['kind'] !== 'full' && $c['completed']) {
            $parts[] = 'facture en brouillon à relire';
        } elseif ($c['paid'] && !$paid) {
            $parts[] = 'repasse dans « À encaisser »';
        } elseif ($c['method'] === 'invoice' && $c['doc']['kind'] === 'draft' && $c['ticket_next']) {
            $parts[] = 'un ticket remplace la facture';
        }

        return implode(' · ', $parts);
    }

    private function firstName(int $technicianId): string
    {
        return trim((string) $this->db->scalar('SELECT first_name FROM technicians WHERE id = :t', ['t' => $technicianId])) ?: 'l\'équipe';
    }

    /** « le cash de Karim », « votre cash », « la caisse du bureau ». */
    private function subject(int $holder, int $me): string
    {
        if ($me > 0 && $holder === $me) {
            return 'votre cash';
        }

        return $holder === CashService::OFFICE ? 'la caisse du bureau' : 'le cash ' . self::of($this->firstName($holder));
    }

    private function in(int $holder, int $me): string
    {
        return $this->subject($holder, $me);
    }

    private function to(int $holder, int $me): string
    {
        $s = $this->subject($holder, $me);

        return str_starts_with($s, 'le ') ? 'au ' . substr($s, 3) : 'à ' . $s;
    }

    private function from(int $holder, int $me): string
    {
        $s = $this->subject($holder, $me);

        return str_starts_with($s, 'le ') ? 'du ' . substr($s, 3) : 'de ' . $s;
    }

    /** « de Karim », « d'Elena ». */
    private static function of(string $name): string
    {
        return preg_match('/^(?:[aeiouàâäéèêëîïôöùûü]|y[^aeiou])/iu', $name) === 1 ? 'd\'' . $name : 'de ' . $name;
    }

    private static function eur(int $cents): string
    {
        return str_replace(',00', '', number_format($cents / 100, 2, ',', ' ')) . ' €';
    }

    // ------------------------------------------------------------------
    // Garde-fous
    // ------------------------------------------------------------------

    /**
     * Solde de celui qui a ce cash, une fois l'argent retiré, s'il passe sous
     * zéro ; null sinon, ou si ce paiement est d'avant le début du suivi.
     *
     * @param array<string, mixed> $c
     */
    private function shortAfter(array $c): ?int
    {
        $cash = new CashService($this->db);
        $start = $cash->startDate();
        if ($start === null || $c['date'] === '' || $c['date'] < $start) {
            return null;
        }
        $after = $cash->balance($c['holder']) - $c['amount'];

        return $after < 0 ? $after : null;
    }

    /**
     * « Novembre » quand le ticket ou le paiement est d'un mois terminé : le
     * récap du comptable est peut-être déjà parti.
     *
     * @param array<string, mixed> $c
     */
    private function closedMonth(array $c): string
    {
        $at = $c['doc']['issued_at'] ?? $c['paid_at'];
        if ($at === null) {
            return '';
        }
        $d = Clock::toDisplay(new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')));
        $now = Clock::toDisplay(Clock::nowUtc());
        if ($d->format('Y-m') >= $now->format('Y-m')) {
            return '';
        }

        return self::MONTHS[(int) $d->format('n') - 1] . ($d->format('Y') !== $now->format('Y') ? ' ' . $d->format('Y') : '');
    }

    /**
     * Ce que l'écran montrait : si le paiement a changé depuis, on ne corrige
     * pas à l'aveugle (deux personnes, ou un double envoi).
     *
     * @param array<string, mixed> $c
     */
    private static function seen(array $c): string
    {
        return implode('-', [$c['payment_id'], $c['method'], $c['paid'] ? 1 : 0, $c['holder'], $c['date'], (int) $c['invoice_id']]);
    }

    /** @return array{0:string, 1:array<string, int>} */
    private static function target(?int $bookingId, ?int $invoiceId): array
    {
        return $bookingId !== null
            ? ['p.booking_id = :t', ['t' => $bookingId]]
            : ['p.booking_id IS NULL AND p.invoice_id = :t', ['t' => (int) $invoiceId]];
    }
}
