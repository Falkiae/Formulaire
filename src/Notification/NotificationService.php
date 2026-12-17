<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;

/**
 * Moteur d'événements de notification.
 *
 * Chaque événement (booking_created, booking_confirmed, appointment_reminder,
 * booking_rescheduled, technician_en_route, job_completed, review_request,
 * cart_abandoned, booking_cancelled) a des modèles par canal (e-mail/SMS),
 * chacun avec son délai. Les envois immédiats partent tout de suite ; les
 * envois différés sont programmés (scheduled_at) puis expédiés par le cron
 * (dispatchDue()). Toutes les tentatives sont journalisées dans
 * notifications_log.
 *
 * LES RAPPELS AVANT RENDEZ-VOUS ne sont pas « déclenchés » une fois pour
 * toutes : ils sont RÉCONCILIÉS avec le planning réel (reconcileReminders(),
 * appelé par le cron et après chaque changement de planning). Programmer un
 * rappel au moment de la réservation, comme avant, laissait partir des
 * rappels pour des rendez-vous annulés, ou à l'ancienne heure d'un rendez-vous
 * déplacé, et n'en programmait aucun pour une demande planifiée plus tard par
 * l'équipe. Chaque rappel retient le modèle qui l'a produit et l'heure de
 * rendez-vous pour laquelle il a été calculé (`anchor_at`) ; un rappel dont
 * l'ancre ne correspond plus au planning est écarté, et le bon est recréé.
 */
final class NotificationService
{
    public const REMINDER = 'appointment_reminder';
    public const RESCHEDULED = 'booking_rescheduled';
    public const CART_ABANDONED = 'cart_abandoned';
    /** Lien « choisissez votre rendez-vous » (prestation créée dans l'admin). */
    public const BOOKING_LINK = 'booking_link';
    public const BOOKING_LINK_REMINDER = 'booking_link_reminder';
    /** Facture créée : l'e-mail part avec le PDF en pièce jointe. */
    public const INVOICE_ISSUED = 'invoice_issued';
    public const CREDIT_NOTE_ISSUED = 'credit_note_issued';

    /**
     * Événements « anti-rafale » : un nouveau déclenchement remplace celui qui
     * attend encore. Trois ajustements dans le planning en cinq minutes ne
     * doivent produire qu'un seul « votre rendez-vous est déplacé ».
     */
    private const DEBOUNCED = [self::RESCHEDULED];

    /** Statuts d'un rendez-vous encore « à venir » pour l'ancre des rappels. */
    /** Raison notée quand un SMS n'est pas parti faute de fournisseur. */
    public const SMS_DISABLED = 'SMS désactivés : SMS_PROVIDER=none dans .env';

    private const UPCOMING_JOB_STATUSES = "'scheduled','en_route','in_progress'";

    /** @var list<NotificationListener> */
    private array $listeners = [];

    private ?InvoicePdf $invoicePdf = null;

    public function __construct(
        private readonly Database $db,
        private readonly TemplateRenderer $renderer,
        private readonly MailerInterface $mailer,
        private readonly SmsProviderInterface $sms,
        private readonly Config $config,
    ) {
    }

    /** Compose le PDF joint à l'e-mail de facture (et la phrase de paiement). */
    public function setInvoicePdf(InvoicePdf $pdf): void
    {
        $this->invoicePdf = $pdf;
    }

    public function addListener(NotificationListener $listener): void
    {
        $this->listeners[] = $listener;
    }

    private function notifyListeners(callable $call): void
    {
        foreach ($this->listeners as $listener) {
            try {
                $call($listener);
            } catch (\Throwable) {
                // Un abonné (Brevo…) ne doit jamais faire échouer une réservation.
            }
        }
    }

    /**
     * Déclenche un événement pour une commande : programme (ou envoie) toutes
     * les notifications configurées.
     */
    public function trigger(string $eventKey, int $bookingId): void
    {
        if ($eventKey === self::REMINDER) {
            $this->reconcileReminders($bookingId);

            return;
        }
        $this->notifyListeners(static fn (NotificationListener $l) => $l->onBookingEvent($eventKey, $bookingId));

        $templates = $this->activeTemplates($eventKey);
        if ($templates === []) {
            return;
        }
        $context = $this->context($bookingId);
        if ($context === null) {
            return;
        }

        if (in_array($eventKey, self::DEBOUNCED, true)) {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', error = 'Remplacé par un déclenchement plus récent'
                  WHERE booking_id = :b AND event_key = :k AND status = 'queued'",
                ['b' => $bookingId, 'k' => $eventKey],
            );
        }

        $now = Clock::nowUtc();
        foreach ($templates as $tpl) {
            $recipient = $this->recipientForEvent($eventKey, (string) $tpl['channel'], $context);
            if ($recipient === '') {
                continue;
            }
            $scheduledAt = $now->modify(sprintf('%+d minutes', (int) $tpl['offset_minutes']));
            $logId = $this->db->insert('notifications_log', [
                'booking_id' => $bookingId,
                'event_key' => $eventKey,
                'template_id' => (int) $tpl['id'],
                'channel' => $tpl['channel'],
                'recipient' => $recipient,
                'status' => 'queued',
                'scheduled_at' => $scheduledAt->format('Y-m-d H:i:s'),
            ]);
            if ($scheduledAt <= $now) {
                $this->deliver($logId);
            }
        }
    }

    /**
     * Programme la relance d'un panier abandonné (une seule par panier).
     * Appelée par le cron pour chaque panier dont les coordonnées ont été
     * saisies sans que la réservation soit terminée.
     */
    /**
     * Relance tout de suite un panier (bouton de test du Diagnostic), même
     * s'il a déjà été relancé ou si le délai n'est pas écoulé.
     *
     * @return array{sent:int, outcome:list<array<string, mixed>>}
     */
    public function remindCartNow(int $cartId): array
    {
        $this->db->run('UPDATE carts SET reminded_at = NULL WHERE id = :id', ['id' => $cartId]);
        $before = (int) $this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log');
        $sent = $this->triggerForCart($cartId);

        return [
            'sent' => $sent,
            'outcome' => $this->db->select(
                'SELECT channel, recipient, status, error FROM notifications_log WHERE cart_id = :c AND id > :b ORDER BY id',
                ['c' => $cartId, 'b' => $before],
            ),
        ];
    }

    public function triggerForCart(int $cartId): int
    {
        $templates = $this->activeTemplates(self::CART_ABANDONED);
        $context = $this->cartContext($cartId);
        $count = 0;
        if ($context !== null && $this->cartStaleReason($context) === null) {
            $this->notifyListeners(static fn (NotificationListener $l) => $l->onCartEvent(self::CART_ABANDONED, $cartId, $context));
        }
        if ($context !== null) {
            foreach ($templates as $tpl) {
                $recipient = $this->recipientFor((string) $tpl['channel'], $context['customer']);
                if ($recipient === '') {
                    continue;
                }
                $logId = $this->db->insert('notifications_log', [
                    'cart_id' => $cartId,
                    'event_key' => self::CART_ABANDONED,
                    'template_id' => (int) $tpl['id'],
                    'channel' => $tpl['channel'],
                    'recipient' => $recipient,
                    'status' => 'queued',
                    'scheduled_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
                ]);
                if ($this->deliver($logId)) {
                    $count++;
                }
            }
        }
        // Marqué même sans envoi (modèle désactivé, panier vide) : le cron ne
        // doit pas réexaminer ce panier toutes les cinq minutes.
        $this->db->run('UPDATE carts SET reminded_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $cartId]);

        return $count;
    }

    /**
     * Relance les paniers abandonnés dont le délai est écoulé (cron). Une seule
     * relance par panier, jamais pour un panier de plus de trois jours : un
     * rappel tardif ressemble à de la prospection, pas à un service.
     */
    public function remindAbandonedCarts(?\DateTimeImmutable $now = null): int
    {
        $delay = $this->cartReminderDelay();
        if ($delay === null) {
            return 0;
        }
        // Sans page de réservation, pas de lien de reprise : on attend qu'elle
        // soit renseignée plutôt que d'écarter les paniers pour de bon.
        $page = (string) ($this->db->scalar("SELECT `value` FROM settings WHERE `key` = 'company.booking_page_url'") ?? '');
        if (trim($page) === '') {
            return 0;
        }
        $now ??= Clock::nowUtc();
        $carts = $this->db->select(
            "SELECT c.id FROM carts c
              WHERE c.status = 'active' AND c.email IS NOT NULL AND c.reminded_at IS NULL
                AND c.contact_captured_at <= :due AND c.contact_captured_at >= :oldest
                AND EXISTS (SELECT 1 FROM cart_items ci WHERE ci.cart_id = c.id)
              ORDER BY c.contact_captured_at LIMIT 50",
            [
                'due' => $now->modify("-{$delay} minutes")->format('Y-m-d H:i:s'),
                'oldest' => $now->modify('-3 days')->format('Y-m-d H:i:s'),
            ],
        );
        $sent = 0;
        foreach ($carts as $cart) {
            $sent += $this->triggerForCart((int) $cart['id']);
        }

        return $sent;
    }

    /**
     * Délai (minutes) après la saisie des coordonnées au-delà duquel un panier
     * non converti est relancé. Null si la relance est désactivée.
     */
    public function cartReminderDelay(): ?int
    {
        $delays = array_map(static fn (array $t): int => (int) $t['offset_minutes'], $this->activeTemplates(self::CART_ABANDONED));

        return $delays === [] ? null : max(1, min($delays));
    }

    /**
     * Envoie au client le lien qui lui fait choisir la date d'une prestation
     * préparée dans l'admin, par les canaux cochés (e-mail, SMS).
     *
     * @param list<string> $channels
     * @return list<array<string, mixed>> une ligne par message tenté (canal, destinataire, statut, erreur)
     */
    public function sendBookingLink(int $bookingId, array $channels): array
    {
        $context = $this->context($bookingId);
        if ($context === null) {
            return [];
        }
        $before = (int) $this->db->scalar('SELECT COALESCE(MAX(id), 0) FROM notifications_log');
        $this->notifyListeners(static fn (NotificationListener $l) => $l->onBookingEvent(self::BOOKING_LINK, $bookingId));
        foreach ($this->activeTemplates(self::BOOKING_LINK) as $tpl) {
            if (!in_array($tpl['channel'], $channels, true)) {
                continue;
            }
            $this->queueAndDeliver($bookingId, self::BOOKING_LINK, $tpl, $context);
        }
        $sent = (int) $this->db->scalar(
            "SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND id > :before AND status = 'sent'",
            ['b' => $bookingId, 'before' => $before],
        );
        // Chaque envoi réussi relance le compte à rebours de la relance.
        if ($sent > 0) {
            $this->db->run(
                'UPDATE bookings SET link_sent_at = UTC_TIMESTAMP(), link_reminded_at = NULL WHERE id = :id',
                ['id' => $bookingId],
            );
        }

        return $this->db->select(
            'SELECT channel, recipient, status, error FROM notifications_log WHERE booking_id = :b AND id > :before ORDER BY id',
            ['b' => $bookingId, 'before' => $before],
        );
    }

    /**
     * Relance (une seule fois par envoi) les clients qui n'ont pas encore
     * choisi la date de leur prestation, une fois le délai écoulé (cron).
     */
    public function remindBookingLinks(?\DateTimeImmutable $now = null): int
    {
        $delay = $this->bookingLinkReminderDelay();
        if ($delay === null) {
            return 0;
        }
        $now ??= Clock::nowUtc();
        $bookings = $this->db->select(
            "SELECT b.id FROM bookings b
              WHERE b.status = 'pending' AND b.link_sent_at IS NOT NULL AND b.link_reminded_at IS NULL
                AND b.link_sent_at <= :due
                AND EXISTS (SELECT 1 FROM jobs j WHERE j.booking_id = b.id AND j.status = 'unscheduled')
              ORDER BY b.link_sent_at LIMIT 50",
            ['due' => $now->modify("-{$delay} minutes")->format('Y-m-d H:i:s')],
        );
        $sent = 0;
        foreach ($bookings as $row) {
            $bookingId = (int) $row['id'];
            // Marqué avant l'envoi : une erreur ne doit pas relancer le client
            // toutes les minutes.
            $this->db->run('UPDATE bookings SET link_reminded_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => $bookingId]);
            $context = $this->context($bookingId);
            if ($context === null) {
                continue;
            }
            foreach ($this->activeTemplates(self::BOOKING_LINK_REMINDER) as $tpl) {
                if ($this->queueAndDeliver($bookingId, self::BOOKING_LINK_REMINDER, $tpl, $context)) {
                    $sent++;
                }
            }
        }

        return $sent;
    }

    /**
     * Délai (minutes) après l'envoi du lien au-delà duquel le client qui n'a
     * pas choisi de date est relancé. Null si la relance est désactivée.
     */
    public function bookingLinkReminderDelay(): ?int
    {
        $delays = array_map(static fn (array $t): int => (int) $t['offset_minutes'], $this->activeTemplates(self::BOOKING_LINK_REMINDER));

        return $delays === [] ? null : max(1, min($delays));
    }

    /**
     * Adresse où le client choisit la date de sa prestation : le formulaire
     * du site (?kn_rdv=…), ou à défaut la page « Gérer mon rendez-vous ».
     */
    public function scheduleUrl(string $manageToken): string
    {
        $page = trim($this->setting('company.booking_page_url'));
        if ($page === '') {
            return rtrim((string) $this->config->get('app.url', ''), '/') . '/rdv/' . $manageToken;
        }

        return $page . (str_contains($page, '?') ? '&' : '?') . 'kn_rdv=' . rawurlencode($manageToken);
    }

    /**
     * @param array<string, mixed> $tpl
     * @param array<string, mixed> $context
     */
    private function queueAndDeliver(int $bookingId, string $eventKey, array $tpl, array $context): bool
    {
        $recipient = $this->recipientFor((string) $tpl['channel'], $context['customer']);
        $logId = $this->db->insert('notifications_log', [
            'booking_id' => $bookingId,
            'event_key' => $eventKey,
            'template_id' => (int) $tpl['id'],
            'channel' => $tpl['channel'],
            'recipient' => $recipient,
            'status' => 'queued',
            'scheduled_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ]);
        if ($recipient === '') {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', error = :e WHERE id = :id",
                ['e' => $tpl['channel'] === 'sms' ? 'Pas de numéro de téléphone sur la fiche client' : 'Pas d\'adresse e-mail sur la fiche client', 'id' => $logId],
            );

            return false;
        }

        return $this->deliver($logId);
    }

    /**
     * Aligne les rappels programmés sur le planning réel.
     *
     * Pour chaque commande confirmée dont le prochain rendez-vous approche,
     * chaque modèle de rappel actif (e-mail, SMS — délais indépendants) doit
     * avoir exactement un rappel calculé pour CET horaire :
     *   - absent            → créé (sauf si son heure d'envoi est déjà passée :
     *                          un « rappel » reçu après la confirmation n'apporte rien) ;
     *   - délai modifié      → reprogrammé ;
     *   - rendez-vous déplacé, annulé, ou modèle désactivé → écarté.
     *
     * @return array{created:int, updated:int, cancelled:int}
     */
    public function reconcileReminders(?int $bookingId = null, ?\DateTimeImmutable $now = null): array
    {
        $now ??= Clock::nowUtc();
        $nowStr = $now->format('Y-m-d H:i:s');
        $stats = ['created' => 0, 'updated' => 0, 'cancelled' => 0];

        $templates = $this->activeTemplates(self::REMINDER);
        $byTemplate = [];
        $maxLead = 0;
        foreach ($templates as $tpl) {
            $byTemplate[(int) $tpl['id']] = $tpl;
            $maxLead = max($maxLead, -(int) $tpl['offset_minutes']);
        }
        // Les rappels sont créés quelques jours avant leur heure d'envoi, pas
        // des mois à l'avance : le journal reste lisible et un rendez-vous a
        // le temps de bouger sans laisser de traces inutiles.
        $horizon = $now->modify('+' . ($maxLead + 3 * 24 * 60) . ' minutes')->format('Y-m-d H:i:s');

        $bookingFilter = $bookingId !== null ? ' AND b.id = :bid' : '';
        $params = ['now' => $nowStr, 'horizon' => $horizon];
        if ($bookingId !== null) {
            $params['bid'] = $bookingId;
        }

        // Rendez-vous à rappeler : prochain horaire de chaque commande confirmée.
        $upcoming = [];
        foreach ($this->db->select(
            'SELECT b.id, MIN(j.scheduled_start) AS start, c.email, c.phone
               FROM bookings b
               JOIN customers c ON c.id = b.customer_id
               JOIN jobs j ON j.booking_id = b.id AND j.status IN (' . self::UPCOMING_JOB_STATUSES . ')
                          AND j.scheduled_start > :now
              WHERE b.status = \'confirmed\' AND b.reference NOT LIKE \'KN-DEMO-%\'' . $bookingFilter . '
              GROUP BY b.id, c.email, c.phone
             HAVING MIN(j.scheduled_start) <= :horizon',
            $params,
        ) as $row) {
            $upcoming[(int) $row['id']] = $row;
        }

        // Rappels existants (tous statuts) pour ces rendez-vous et pour ceux
        // encore en attente : clé commande|modèle|horaire.
        $queuedParams = ['k' => self::REMINDER, 'since' => $now->modify('-1 day')->format('Y-m-d H:i:s')];
        $queuedFilter = '';
        if ($bookingId !== null) {
            $queuedFilter = ' AND booking_id = :bid';
            $queuedParams['bid'] = $bookingId;
        }
        $existing = [];
        $queued = [];
        foreach ($this->db->select(
            "SELECT id, booking_id, template_id, anchor_at, scheduled_at, status
               FROM notifications_log
              WHERE event_key = :k AND booking_id IS NOT NULL
                AND (status = 'queued' OR anchor_at > :since)" . $queuedFilter,
            $queuedParams,
        ) as $log) {
            $key = $log['booking_id'] . '|' . $log['template_id'] . '|' . $log['anchor_at'];
            $existing[$key] = $log;
            if ($log['status'] === 'queued') {
                $queued[(int) $log['id']] = $log;
            }
        }

        $wanted = [];
        foreach ($upcoming as $bid => $row) {
            $start = new \DateTimeImmutable((string) $row['start'], new \DateTimeZone('UTC'));
            foreach ($byTemplate as $tplId => $tpl) {
                $key = $bid . '|' . $tplId . '|' . $start->format('Y-m-d H:i:s');
                $expected = $start->modify(sprintf('%+d minutes', (int) $tpl['offset_minutes']));
                $wanted[$key] = true;

                if (isset($existing[$key])) {
                    $log = $existing[$key];
                    if ($log['status'] === 'queued' && $log['scheduled_at'] !== $expected->format('Y-m-d H:i:s')) {
                        $this->db->run(
                            'UPDATE notifications_log SET scheduled_at = :s WHERE id = :id',
                            ['s' => $expected->format('Y-m-d H:i:s'), 'id' => (int) $log['id']],
                        );
                        $stats['updated']++;
                    }
                    continue;
                }
                if ($expected <= $now) {
                    continue;
                }
                $recipient = $this->recipientFor((string) $tpl['channel'], ['email' => $row['email'], 'phone' => $row['phone']]);
                if ($recipient === '') {
                    continue;
                }
                $this->db->insert('notifications_log', [
                    'booking_id' => $bid,
                    'event_key' => self::REMINDER,
                    'template_id' => $tplId,
                    'channel' => $tpl['channel'],
                    'recipient' => $recipient,
                    'status' => 'queued',
                    'scheduled_at' => $expected->format('Y-m-d H:i:s'),
                    'anchor_at' => $start->format('Y-m-d H:i:s'),
                ]);
                $stats['created']++;
            }
        }

        foreach ($queued as $id => $log) {
            $key = $log['booking_id'] . '|' . $log['template_id'] . '|' . $log['anchor_at'];
            if (isset($wanted[$key])) {
                continue;
            }
            // Un rappel au-delà de l'horizon (délai raccourci depuis) n'est pas
            // périmé : il sera simplement recalculé plus tard. On ne l'écarte
            // que si la raison est réelle.
            $reason = $this->staleReminderReason($log, $byTemplate, $now);
            if ($reason === null) {
                continue;
            }
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', error = :e WHERE id = :id AND status = 'queued'",
                ['e' => $reason, 'id' => $id],
            );
            $stats['cancelled']++;
        }

        return $stats;
    }

    /**
     * Expédie les notifications dues (appelé par cron). Renvoie le nombre traité.
     */
    public function dispatchDue(int $limit = 100): int
    {
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $rows = $this->db->select(
            "SELECT id FROM notifications_log WHERE status = 'queued' AND scheduled_at <= :now ORDER BY scheduled_at LIMIT {$limit}",
            ['now' => $now],
        );
        $count = 0;
        foreach ($rows as $row) {
            if ($this->deliver((int) $row['id'])) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Rend et envoie une notification journalisée.
     */
    private function deliver(int $logId): bool
    {
        $log = $this->db->selectOne('SELECT * FROM notifications_log WHERE id = :id', ['id' => $logId]);
        if ($log === null || $log['status'] !== 'queued') {
            return false;
        }

        $tpl = $this->templateForLog($log);
        if ($log['cart_id'] !== null) {
            $context = $this->cartContext((int) $log['cart_id']);
            $reason = $context === null ? 'Panier introuvable' : $this->cartStaleReason($context);
        } else {
            $context = $log['booking_id'] !== null
                ? $this->context((int) $log['booking_id'], $log['anchor_at'] ?? null)
                : null;
            $reason = $context === null ? 'Réservation introuvable' : $this->bookingStaleReason($log, $context);
        }
        if ($tpl === null) {
            $reason = 'Modèle désactivé';
        }
        if ($reason !== null) {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', error = :e WHERE id = :id",
                ['e' => $reason, 'id' => $logId],
            );

            return false;
        }

        // Coordonnées lues au moment de l'envoi : un numéro corrigé sur la
        // fiche client entre la programmation et l'envoi doit être utilisé.
        $recipient = ($log['cart_id'] !== null
            ? $this->recipientFor((string) $log['channel'], $context['customer'])
            : $this->recipientForEvent((string) $log['event_key'], (string) $log['channel'], $context)) ?: (string) $log['recipient'];

        // Sans fournisseur SMS, rien ne part : le dire, au lieu de noter
        // « envoyé » un SMS que personne ne recevra.
        if ($log['channel'] === 'sms' && $this->sms->name() === 'null') {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', error = :e WHERE id = :id",
                ['e' => self::SMS_DISABLED, 'id' => $logId],
            );

            return false;
        }

        try {
            if ($log['channel'] === 'sms') {
                $body = $this->renderer->render((string) $tpl['body'], $context, false);
                $ref = $this->sms->send($recipient, $body);
            } else {
                $subject = $this->renderer->render((string) ($tpl['subject'] ?? ''), $context, false);
                $brevoTemplate = (int) ($tpl['brevo_template_id'] ?? 0);
                $ref = null;
                $attachments = [];
                if (in_array($log['event_key'], [self::INVOICE_ISSUED, self::CREDIT_NOTE_ISSUED], true)) {
                    // La facture (ou la note de crédit) voyage en pièce
                    // jointe : le texte de l'application part toujours (pas
                    // de modèle Brevo ici).
                    $attachments = $this->invoiceAttachments($context, $log['event_key'] === self::CREDIT_NOTE_ISSUED ? '_credit_id' : '_invoice_id');
                    $brevoTemplate = 0;
                }
                if ($brevoTemplate > 0 && $this->mailer instanceof TemplateMailerInterface && $this->mailer->supportsTemplates()) {
                    // Mise en forme confiée au modèle conçu dans Brevo : les
                    // variables y sont {{ params.customer.first_name }}, etc.
                    // En cas d'échec (modèle supprimé, Brevo indisponible), le
                    // texte de l'application part à la place.
                    try {
                        $ref = $this->mailer->sendTemplate($recipient, $brevoTemplate, self::publicContext($context), $subject);
                    } catch (\Throwable) {
                        $ref = null;
                    }
                }
                if ($ref === null) {
                    $body = $this->renderer->render((string) $tpl['body'], $context, true) . $this->emailSignature($context);
                    $ref = $attachments !== [] && $this->mailer instanceof AttachmentMailerInterface
                        ? $this->mailer->sendWithAttachments($recipient, $subject, $body, $attachments)
                        : $this->mailer->send($recipient, $subject, $body);
                }
            }
            $this->db->run(
                "UPDATE notifications_log SET status = 'sent', recipient = :r, provider_ref = :ref, sent_at = UTC_TIMESTAMP() WHERE id = :id",
                ['r' => $recipient, 'ref' => $ref, 'id' => $logId],
            );

            return true;
        } catch (\Throwable $e) {
            $this->db->run(
                "UPDATE notifications_log SET status = 'failed', error = :err WHERE id = :id",
                ['err' => substr($e->getMessage(), 0, 255), 'id' => $logId],
            );

            return false;
        }
    }

    /**
     * Contexte sans les clés internes (préfixées « _ »), pour un modèle Brevo.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function publicContext(array $context): array
    {
        return array_filter($context, static fn (string $k): bool => !str_starts_with($k, '_'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Raison d'écarter, au moment de l'envoi, une notification devenue fausse.
     *
     * @param array<string, mixed> $log
     * @param array<string, mixed> $context
     */
    private function bookingStaleReason(array $log, array $context): ?string
    {
        // Planning de démonstration (Diagnostic) : adresses en @demo.invalid
        // mais numéros au format réel — aucun SMS ne doit jamais y partir.
        if (str_starts_with((string) $context['booking']['reference'], 'KN-DEMO-')) {
            return 'Donnée de démonstration';
        }
        $status = $context['_booking_status'];
        if ($status === 'cancelled' && $log['event_key'] !== 'booking_cancelled') {
            return 'Réservation annulée';
        }
        if ($log['event_key'] === self::INVOICE_ISSUED && $context['_invoice_id'] === null) {
            return 'Pas de facture';
        }
        if ($log['event_key'] === self::CREDIT_NOTE_ISSUED && $context['_credit_id'] === null) {
            return 'Pas de note de crédit';
        }
        if (($log['event_key'] === self::INVOICE_ISSUED && $context['_invoice_via_accountable'])
            || ($log['event_key'] === self::CREDIT_NOTE_ISSUED && $context['_credit_via_accountable'])) {
            return 'Envoyée au client depuis Accountable';
        }
        if (in_array($log['event_key'], [self::BOOKING_LINK, self::BOOKING_LINK_REMINDER], true) && !$context['_awaiting_choice']) {
            return 'Date déjà choisie';
        }
        if ($log['event_key'] === self::RESCHEDULED && $status !== 'confirmed') {
            return 'Réservation plus confirmée';
        }
        if ($log['event_key'] === self::REMINDER) {
            if ($status !== 'confirmed') {
                return 'Réservation plus confirmée';
            }
            $start = $context['_job_start'];
            if ($start === null || $start !== $log['anchor_at']) {
                return 'Rendez-vous déplacé';
            }
            if ($start <= Clock::nowUtc()->format('Y-m-d H:i:s')) {
                return 'Rendez-vous déjà commencé';
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $log
     * @param array<int, array<string, mixed>> $activeTemplates
     */
    private function staleReminderReason(array $log, array $activeTemplates, \DateTimeImmutable $now): ?string
    {
        if (!isset($activeTemplates[(int) $log['template_id']])) {
            return 'Rappel désactivé';
        }
        $booking = $this->db->selectOne('SELECT status FROM bookings WHERE id = :id', ['id' => (int) $log['booking_id']]);
        if ($booking === null || $booking['status'] !== 'confirmed') {
            return 'Rendez-vous annulé ou plus confirmé';
        }
        $start = $this->db->scalar(
            'SELECT MIN(scheduled_start) FROM jobs WHERE booking_id = :b AND status IN (' . self::UPCOMING_JOB_STATUSES . ')
               AND scheduled_start > :now',
            ['b' => (int) $log['booking_id'], 'now' => $now->format('Y-m-d H:i:s')],
        );
        if ($start === null || (string) $start !== $log['anchor_at']) {
            return 'Rendez-vous déplacé';
        }

        return null; // seulement hors horizon : sera recalculé
    }

    /**
     * @param array<string, mixed> $context
     */
    private function cartStaleReason(array $context): ?string
    {
        if ($context['_cart_status'] !== 'active') {
            return 'Panier converti ou expiré';
        }
        if ($context['_item_count'] === 0) {
            return 'Panier vide';
        }
        if ($context['cart']['resume_url'] === '') {
            return 'Adresse de la page de réservation non renseignée (Réglages)';
        }
        // Réservation terminée depuis un autre appareil ou un autre panier.
        // created_at est à l'heure du serveur MySQL (Paris chez OVH), la
        // capture en UTC : on ramène la capture à l'heure du serveur.
        $booked = $this->db->scalar(
            'SELECT COUNT(*) FROM bookings b JOIN customers c ON c.id = b.customer_id
              WHERE c.email = :e
                AND b.created_at >= :since + INTERVAL TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) SECOND',
            ['e' => $context['customer']['email'], 'since' => $context['_captured_at']],
        );

        return (int) $booked > 0 ? 'Réservation terminée entre-temps' : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function activeTemplates(string $eventKey): array
    {
        return $this->db->select(
            'SELECT t.* FROM notification_templates t
               JOIN notification_events e ON e.id = t.event_id
              WHERE e.event_key = :k AND e.is_active = 1 AND t.is_active = 1
              ORDER BY t.id',
            ['k' => $eventKey],
        );
    }

    /**
     * @param array<string, mixed> $log
     * @return array<string, mixed>|null
     */
    private function templateForLog(array $log): ?array
    {
        $event = $this->db->selectOne(
            'SELECT id FROM notification_events WHERE event_key = :k AND is_active = 1',
            ['k' => $log['event_key']],
        );
        if ($event === null) {
            return null;
        }
        if ($log['template_id'] !== null) {
            return $this->db->selectOne(
                'SELECT * FROM notification_templates WHERE id = :id AND event_id = :e AND is_active = 1',
                ['id' => (int) $log['template_id'], 'e' => (int) $event['id']],
            );
        }

        return $this->db->selectOne(
            'SELECT * FROM notification_templates WHERE event_id = :e AND channel = :c AND is_active = 1 LIMIT 1',
            ['e' => (int) $event['id'], 'c' => $log['channel']],
        );
    }

    /**
     * Destinataire d'un message de commande : la facture part à l'e-mail de
     * facturation s'il y en a un, tout le reste au client.
     *
     * @param array<string, mixed> $context
     */
    private function recipientForEvent(string $eventKey, string $channel, array $context): string
    {
        if ($eventKey === self::INVOICE_ISSUED && $channel === 'email' && ($context['_invoice_email'] ?? '') !== '') {
            return (string) $context['_invoice_email'];
        }
        if ($eventKey === self::CREDIT_NOTE_ISSUED && $channel === 'email' && ($context['_credit_email'] ?? '') !== '') {
            return (string) $context['_credit_email'];
        }

        return $this->recipientFor($channel, $context['customer']);
    }

    /**
     * @param array<string, mixed> $customer
     */
    private function recipientFor(string $channel, array $customer): string
    {
        return trim((string) ($channel === 'sms' ? ($customer['phone'] ?? '') : ($customer['email'] ?? '')));
    }

    /**
     * Contexte de rendu d'une commande. `$anchor` désigne le rendez-vous visé
     * (rappel) ; à défaut, le prochain rendez-vous planifié.
     *
     * @return array<string, mixed>|null
     */
    public function context(int $bookingId, ?string $anchor = null): ?array
    {
        $booking = $this->db->selectOne(
            'SELECT b.*, c.first_name, c.last_name, c.email, c.phone, c.company_name
               FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE b.id = :id',
            ['id' => $bookingId],
        );
        if ($booking === null) {
            return null;
        }

        $jobSql = 'SELECT j.*, t.first_name AS tech_first,
                          a.street, a.number, a.box, a.postal_code, a.city,
                          l.name AS loc_name, l.address_line AS loc_address, l.postal_code AS loc_postal, l.city AS loc_city
                     FROM jobs j
                     LEFT JOIN technicians t ON t.id = j.technician_id
                     LEFT JOIN addresses a ON a.id = j.address_id
                     LEFT JOIN locations l ON l.id = j.location_id
                    WHERE j.booking_id = :b AND j.scheduled_start IS NOT NULL';
        $job = null;
        if ($anchor !== null) {
            $job = $this->db->selectOne($jobSql . " AND j.status <> 'cancelled' AND j.scheduled_start = :s LIMIT 1", ['b' => $bookingId, 's' => $anchor]);
        }
        $job ??= $this->db->selectOne(
            $jobSql . ' AND j.status IN (' . self::UPCOMING_JOB_STATUSES . ') ORDER BY j.scheduled_start LIMIT 1',
            ['b' => $bookingId],
        );
        // Annulation, intervention terminée : plus de rendez-vous « à venir »,
        // mais le message parle quand même du dernier rendez-vous connu.
        $job ??= $this->db->selectOne($jobSql . ' ORDER BY j.scheduled_start DESC LIMIT 1', ['b' => $bookingId]);

        $items = $this->db->select(
            "SELECT bi.label_snapshot, bi.quantity, s.name AS service_name, v.label AS variant_name
               FROM booking_items bi
               LEFT JOIN services s ON s.id = bi.service_id
               LEFT JOIN service_variants v ON v.id = bi.variant_id
              WHERE bi.booking_id = :b" . ($job !== null ? ' AND (bi.job_id = :j OR bi.job_id IS NULL)' : '') . '
              ORDER BY bi.id',
            $job !== null ? ['b' => $bookingId, 'j' => (int) $job['id']] : ['b' => $bookingId],
        );

        $utc = new \DateTimeZone('UTC');
        $start = $job !== null ? new \DateTimeImmutable((string) $job['scheduled_start'], $utc) : null;
        $arrivalFrom = $job !== null && $job['arrival_from'] !== null ? new \DateTimeImmutable((string) $job['arrival_from'], $utc) : $start;
        $arrivalTo = $job !== null && $job['arrival_to'] !== null ? new \DateTimeImmutable((string) $job['arrival_to'], $utc) : null;
        $isWorkshop = $job !== null && $job['mode'] === 'workshop';

        $address = '';
        if ($job !== null && !$isWorkshop && $job['street'] !== null) {
            $address = trim($job['street'] . ' ' . ($job['number'] ?? '') . ($job['box'] ? ' bte ' . $job['box'] : ''))
                . ', ' . $job['postal_code'] . ' ' . $job['city'];
        } elseif ($isWorkshop) {
            $address = trim(implode(', ', array_filter([
                $job['loc_name'] ?? '',
                $job['loc_address'] ?? '',
                trim(($job['loc_postal'] ?? '') . ' ' . ($job['loc_city'] ?? '')),
            ])));
        }

        $hour = static fn (?\DateTimeImmutable $d): string => $d !== null ? Clock::format($d, 'H:i') : '';
        $day = '';
        if ($start !== null) {
            $local = Clock::toDisplay($start);
            $sameYear = $local->format('Y') === Clock::toDisplay(Clock::nowUtc())->format('Y');
            $day = 'le ' . DateFmt::long($local, !$sameYear) . ' à ' . $hour($isWorkshop ? $start : $arrivalFrom);
        }

        $whereSentence = '';
        if ($start !== null) {
            $whereSentence = $isWorkshop
                ? 'Rendez-vous à l\'atelier' . ($address !== '' ? ' : ' . $address : '') . ', à ' . $hour($start) . '.'
                : 'Le technicien arrivera entre ' . $hour($arrivalFrom) . ' et ' . $hour($arrivalTo ?? $arrivalFrom?->modify('+120 minutes'))
                    . ($address !== '' ? ', à l\'adresse ' . $address : '') . '.';
        }

        $manageUrl = rtrim((string) $this->config->get('app.url', ''), '/') . '/rdv/' . $booking['manage_token'];

        // Dernière facture valable de la commande ({{invoice.*}}).
        $invoice = $this->db->selectOne(
            "SELECT * FROM invoices
              WHERE booking_id = :b AND status NOT IN ('draft', 'cancelled', 'credited') AND invoice_type <> 'credit_note' ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId],
        );
        // Dernière note de crédit ({{credit_note.*}}).
        $credit = $this->db->selectOne(
            "SELECT nc.*, o.number AS invoice_number
               FROM invoices nc LEFT JOIN invoices o ON o.id = nc.credits_invoice_id
              WHERE nc.booking_id = :b AND nc.invoice_type = 'credit_note' ORDER BY nc.id DESC LIMIT 1",
            ['b' => $bookingId],
        );
        $invoicePayment = '';
        if ($invoice !== null && $this->invoicePdf !== null) {
            $data = $this->invoicePdf->data((int) $invoice['id']);
            $invoicePayment = $data !== null ? $this->invoicePdf->paymentSentence($data) : '';
        }

        return [
            '_job_start' => $job['scheduled_start'] ?? null,
            '_booking_status' => $booking['status'],
            '_invoice_id' => $invoice !== null ? (int) $invoice['id'] : null,
            // E-mail de facturation (comptabilité de l'entreprise…), s'il y en a un.
            '_invoice_email' => trim((string) ($invoice['bill_email'] ?? '')),
            '_credit_id' => $credit !== null ? (int) $credit['id'] : null,
            '_credit_email' => trim((string) ($credit['bill_email'] ?? '')),
            // Facture « sur facture » transmise à Accountable : c'est
            // Accountable qui l'envoie au client.
            '_invoice_via_accountable' => (int) ($invoice['client_via_accountable'] ?? 0) === 1,
            '_credit_via_accountable' => (int) ($credit['client_via_accountable'] ?? 0) === 1,
            // Le client a-t-il encore une date à choisir ? (lien de prise de rendez-vous)
            '_awaiting_choice' => $booking['status'] === 'pending'
                && (int) $this->db->scalar(
                    "SELECT COUNT(*) FROM jobs WHERE booking_id = :b AND status = 'unscheduled'",
                    ['b' => $bookingId],
                ) > 0,
            'booking' => [
                'reference' => $booking['reference'],
                'total' => $this->money((int) $booking['total_cents']),
                'manage_url' => $manageUrl,
                'schedule_url' => $this->scheduleUrl((string) $booking['manage_token']),
            ],
            'customer' => [
                'first_name' => $booking['first_name'],
                'last_name' => $booking['last_name'],
                'email' => $booking['email'],
                'phone' => $booking['phone'],
                'company' => $booking['company_name'] ?? '',
            ],
            'job' => [
                'date' => $start !== null ? Clock::format($start, 'd/m/Y à H:i') : '',
                'day' => $day,
                'arrival_from' => $hour($arrivalFrom),
                'arrival_to' => $hour($arrivalTo ?? $arrivalFrom?->modify('+120 minutes')),
                'services' => $this->servicesLabel($items),
                'mode' => $job === null ? '' : ($isWorkshop ? 'à l\'atelier' : 'à domicile'),
                'address' => $address,
                'where_sentence' => $whereSentence,
                // Court, pour le SMS : « arrivée entre 09:00 et 11:00 » ou « dépôt à l'atelier ».
                'slot_label' => $start === null ? '' : ($isWorkshop
                    ? 'dépôt à l\'atelier' . (!empty($job['loc_city']) ? ' de ' . $job['loc_city'] : '')
                    : 'arrivée entre ' . $hour($arrivalFrom) . ' et ' . $hour($arrivalTo ?? $arrivalFrom?->modify('+120 minutes'))),
            ],
            'technician' => [
                'first_name' => $job['tech_first'] ?? '',
            ],
            'invoice' => [
                'number' => $invoice['number'] ?? '',
                'total' => $invoice !== null ? $this->money((int) $invoice['total_cents']) : '',
                'date' => $invoice !== null && $invoice['issued_at'] !== null ? DateFmt::eu($invoice['issued_at']) : '',
                // « Payée le 12/12/2026 par QR code. » ou « À régler par virement… »
                'payment' => $invoicePayment,
            ],
            'credit_note' => [
                'number' => $credit['number'] ?? '',
                'total' => $credit !== null ? $this->money((int) $credit['total_cents']) : '',
                'date' => $credit !== null && $credit['issued_at'] !== null ? DateFmt::eu($credit['issued_at']) : '',
                'invoice_number' => (string) ($credit['invoice_number'] ?? ''),
                // « Motif : … » si un motif a été saisi, sinon rien.
                'reason' => $credit !== null && trim((string) ($credit['note'] ?? '')) !== '' ? 'Motif : ' . rtrim(trim((string) $credit['note']), '.') . '.' : '',
            ],
            'company' => $this->companyContext(),
            // Lien public où déposer un avis (Google, Trustpilot…), réglé une
            // fois dans /admin/reglages.
            'review' => [
                'url' => $this->setting('company.review_url'),
            ],
        ];
    }

    /**
     * Contexte de rendu d'un panier (relance de panier abandonné).
     *
     * @return array<string, mixed>|null
     */
    public function cartContext(int $cartId): ?array
    {
        $cart = $this->db->selectOne('SELECT * FROM carts WHERE id = :id', ['id' => $cartId]);
        if ($cart === null || $cart['email'] === null) {
            return null;
        }
        $items = $this->db->select(
            'SELECT ci.label_snapshot, ci.quantity, ci.unit_price_cents, s.name AS service_name, v.label AS variant_name
               FROM cart_items ci
               LEFT JOIN services s ON s.id = ci.service_id
               LEFT JOIN service_variants v ON v.id = ci.variant_id
              WHERE ci.cart_id = :c ORDER BY ci.sort_order, ci.id',
            ['c' => $cartId],
        );
        $totalHt = 0;
        foreach ($items as $it) {
            $totalHt += (int) $it['unit_price_cents'] * (int) $it['quantity'];
        }
        $vatBp = (int) ($this->setting('finance.vat_rate_bp') ?: 2100);

        // Le formulaire vit sur le site (page qui intègre widget.js), pas sur
        // l'application : sans cette adresse, aucun lien de reprise possible.
        $page = trim($this->setting('company.booking_page_url'));
        $resume = $page === '' ? '' : $page . (str_contains($page, '?') ? '&' : '?') . 'kn_cart=' . rawurlencode((string) $cart['token']);

        return [
            '_cart_status' => $cart['status'],
            '_item_count' => count($items),
            '_captured_at' => $cart['contact_captured_at'],
            'customer' => [
                'first_name' => (string) ($cart['first_name'] ?? ''),
                'last_name' => '',
                'email' => (string) $cart['email'],
                'phone' => (string) ($cart['phone'] ?? ''),
            ],
            'cart' => [
                'services' => $this->servicesLabel($items),
                'total' => $this->money((int) round($totalHt * (10000 + $vatBp) / 10000)),
                'resume_url' => $resume,
            ],
            'company' => $this->companyContext(),
        ];
    }

    /**
     * « Nettoyage de canapé (3 places), Nettoyage de matelas ».
     *
     * @param list<array<string, mixed>> $items
     */
    private function servicesLabel(array $items): string
    {
        $labels = [];
        foreach ($items as $it) {
            $label = (string) ($it['label_snapshot'] ?? '');
            if ($label === '') {
                $label = trim((string) ($it['service_name'] ?? ''));
                if (!empty($it['variant_name'])) {
                    $label .= ' (' . $it['variant_name'] . ')';
                }
            }
            if ($label === '') {
                continue;
            }
            $qty = (int) ($it['quantity'] ?? 1);
            $labels[] = $qty > 1 ? $qty . ' × ' . $label : $label;
        }

        return implode(', ', $labels);
    }

    /**
     * Le PDF de la facture, à joindre à l'e-mail. Sans PDF, l'e-mail ne part
     * pas : un message « votre facture en pièce jointe » sans pièce jointe
     * serait pire que rien.
     *
     * @param array<string, mixed> $context
     * @return list<array{name: string, content: string}>
     */
    private function invoiceAttachments(array $context, string $idKey = '_invoice_id'): array
    {
        if (!$this->mailer instanceof AttachmentMailerInterface) {
            throw new \RuntimeException('L\'envoi de pièces jointes n\'est pas disponible avec ce mode d\'envoi.');
        }
        $pdf = $this->invoicePdf?->render((int) $context[$idKey]);
        if ($pdf === null) {
            throw new \RuntimeException('PDF de la facture impossible à composer.');
        }

        return [$pdf];
    }

    /**
     * @return array<string, string>
     */
    private function companyContext(): array
    {
        return [
            'name' => $this->setting('company.name') ?: 'Keepnew',
            'phone' => $this->setting('company.phone'),
            'email' => $this->setting('company.email'),
        ];
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ') . ' €';
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    /**
     * Signature HTML commune ajoutée en fin de chaque email (réglage
     * `company.email_signature_html`, éditée une seule fois dans
     * /admin/reglages plutôt que dupliquée dans chacun des modèles).
     * Rendue avec le même contexte que le corps du message ; vide si non
     * configurée.
     */
    private function emailSignature(array $context): string
    {
        $html = $this->setting('company.email_signature_html');

        return $html === '' ? '' : "\n" . $this->renderer->render($html, $context, true);
    }
}
