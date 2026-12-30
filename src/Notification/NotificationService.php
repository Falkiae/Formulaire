<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Config;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoicePdf;
use Keepnew\Review\SatisfactionService;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;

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
    /** Motif noté dans l'historique quand un SMS vers un numéro non belge est écarté. */
    public const SMS_NOT_BELGIAN = 'Numéro non belge : SMS non envoyé (protection anti-fraude)';
    /** Lien « choisissez votre rendez-vous » (prestation créée dans l'admin). */
    public const BOOKING_LINK = 'booking_link';
    public const BOOKING_LINK_REMINDER = 'booking_link_reminder';
    /** Facture créée : l'e-mail part avec le PDF en pièce jointe. */
    public const INVOICE_ISSUED = 'invoice_issued';
    public const CREDIT_NOTE_ISSUED = 'credit_note_issued';
    public const REVIEW_REQUEST = 'review_request';
    /** Entretien conseillé : N jours après la dernière prestation d'une catégorie. */
    public const MAINTENANCE = 'maintenance_reminder';
    /** Client sans rendez-vous depuis longtemps (offre de retour). */
    public const WINBACK = 'winback';
    /** Abonnements auto prépayés. */
    public const SUB_WELCOME = 'subscription_welcome';
    public const SUB_USAGE = 'subscription_usage';
    public const SUB_LOW = 'subscription_low';
    public const SUB_ENDED = 'subscription_ended';
    /** Une relance n'est envoyée que si son échéance date de moins de 30 jours. */
    private const FOLLOWUP_WINDOW_DAYS = 30;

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

    /** Demande d'avis envoyée par le bureau, quel que soit le visage. */
    private bool $reviewByHand = false;

    private ?InvoicePdf $invoicePdf = null;

    private ?SlotSuggestions $slotSuggestions = null;

    private ?\Keepnew\Subscription\SubscriptionService $subscriptions = null;

    /** Colonnes de notifications_log par type d'objet (demandes, tapis). */
    private const ENTITY_COLUMNS = ['request' => 'request_id', 'rug' => 'rug_order_id', 'series' => 'series_id'];

    /** @var array<string, EntityNotifier> */
    private array $entityNotifiers = [];

    private readonly ShortLinks $links;

    private readonly EmailComposer $composer;

    public function __construct(
        private readonly Database $db,
        private readonly TemplateRenderer $renderer,
        private readonly MailerInterface $mailer,
        private readonly SmsProviderInterface $sms,
        private readonly Config $config,
    ) {
        $this->links = new ShortLinks($db, $config);
        $this->composer = new EmailComposer($renderer);
    }

    public function links(): ShortLinks
    {
        return $this->links;
    }

    /** Compose le PDF joint à l'e-mail de facture (et la phrase de paiement). */
    public function setInvoicePdf(InvoicePdf $pdf): void
    {
        $this->invoicePdf = $pdf;
    }

    /** Abonnements : solde et passages dans les messages ({{subscription.*}}). */
    public function setSubscriptions(\Keepnew\Subscription\SubscriptionService $subscriptions): void
    {
        $this->subscriptions = $subscriptions;
    }

    /** Demandes et devis (« request »), commandes de tapis (« rug »). */
    public function registerEntityNotifier(string $kind, EntityNotifier $notifier): void
    {
        $this->entityNotifiers[$kind] = $notifier;
    }

    /**
     * Message d'une demande, d'un devis ou d'une commande de tapis.
     *
     * @return int nombre de messages programmés ou partis
     */
    public function triggerEntity(string $kind, string $eventKey, int $id): int
    {
        $column = self::ENTITY_COLUMNS[$kind] ?? null;
        $notifier = $this->entityNotifiers[$kind] ?? null;
        if ($column === null || $notifier === null || !SchemaStatus::hasColumn($this->db, 'notifications_log', $column)) {
            return 0;
        }
        $templates = $this->activeTemplates($eventKey);
        if ($templates === []) {
            return 0;
        }
        $context = $notifier->context($id, $eventKey);
        if ($context === null) {
            return 0;
        }
        $now = Clock::nowUtc();
        $n = 0;
        foreach ($templates as $tpl) {
            $recipient = $this->recipientFor((string) $tpl['channel'], $context['customer']);
            if ($recipient === '') {
                continue;
            }
            $scheduledAt = $now->modify(sprintf('%+d minutes', (int) $tpl['offset_minutes']));
            $logId = $this->db->insert('notifications_log', [
                $column => $id,
                'event_key' => $eventKey,
                'template_id' => (int) $tpl['id'],
                'channel' => $tpl['channel'],
                'recipient' => $recipient,
                'status' => 'queued',
                'scheduled_at' => $scheduledAt->format('Y-m-d H:i:s'),
            ]);
            $n++;
            if ($scheduledAt <= $now) {
                $this->deliver($logId);
            }
        }

        return $n;
    }

    /**
     * Messages d'un objet (pour l'historique d'une demande ou d'un tapis).
     *
     * @return list<array<string, mixed>>
     */
    public function entityLog(string $kind, int $id): array
    {
        $column = self::ENTITY_COLUMNS[$kind] ?? null;
        if ($column === null || !SchemaStatus::hasColumn($this->db, 'notifications_log', $column)) {
            return [];
        }

        return $this->db->select(
            "SELECT event_key, channel, recipient, status, error, scheduled_at, sent_at FROM notifications_log WHERE {$column} = :id ORDER BY id DESC",
            ['id' => $id],
        );
    }

    /**
     * @param array<string, mixed> $log
     * @return array{0: string, 1: EntityNotifier}|null
     */
    private function entityOf(array $log): ?array
    {
        foreach (self::ENTITY_COLUMNS as $kind => $column) {
            if (!empty($log[$column]) && isset($this->entityNotifiers[$kind])) {
                return [$column, $this->entityNotifiers[$kind]];
            }
        }

        return null;
    }

    /** Créneaux libres proposés dans l'e-mail « choisissez votre date ». */
    public function setSlotSuggestions(SlotSuggestions $suggestions): void
    {
        $this->slotSuggestions = $suggestions;
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function withSlots(string $event, ?int $bookingId, array $context): array
    {
        if ($this->slotSuggestions === null || $bookingId === null || $bookingId <= 0
            || !in_array($event, [self::BOOKING_LINK, self::BOOKING_LINK_REMINDER], true)) {
            return $context;
        }
        $context['_slots'] = $this->slotSuggestions->forBooking($bookingId);

        return $context;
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
    /**
     * $immediate : le client vient de faire le changement lui-même (page
     * « Mon rendez-vous », lien « choisissez votre date ») ; le message part
     * tout de suite, sans le délai de regroupement prévu pour le planning admin.
     */
    public function trigger(string $eventKey, int $bookingId, bool $immediate = false): void
    {
        if ($eventKey === self::REMINDER) {
            $this->reconcileReminders($bookingId);

            return;
        }
        $this->notifyListeners(static fn (NotificationListener $l) => $l->onBookingEvent($eventKey, $bookingId));
        // Passage d'abonnement terminé : le client reçoit son décompte
        // (subscription_usage, envoyé par l'abonnement), pas le « c'est
        // terminé » ni la demande d'avis à chaque passage.
        if ($eventKey === 'job_completed' && $this->subscriptionIdOf($bookingId) !== null) {
            return;
        }
        if ($eventKey === 'job_completed') {
            $this->scheduleReviewRequest($bookingId);
        }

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
            $offset = (int) $tpl['offset_minutes'];
            if ($immediate && in_array($eventKey, self::DEBOUNCED, true)) {
                $offset = 0;
            }
            $scheduledAt = $now->modify(sprintf('%+d minutes', $offset));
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
     * Message d'un abonnement (bienvenue, décompte, « plus que N », fin).
     * `$bookingId` : le passage concerné, pour le décompte.
     */
    public function triggerSubscription(string $eventKey, int $subscriptionId, ?int $bookingId = null): void
    {
        if (!SchemaStatus::hasColumn($this->db, 'notifications_log', 'subscription_id')) {
            return;
        }
        $templates = $this->activeTemplates($eventKey);
        if ($templates === []) {
            return;
        }
        $context = $this->subscriptionOnlyContext($subscriptionId, $bookingId);
        if ($context === null) {
            return;
        }
        $now = Clock::nowUtc();
        foreach ($templates as $tpl) {
            $recipient = $this->recipientFor((string) $tpl['channel'], $context['customer']);
            if ($recipient === '') {
                continue;
            }
            $scheduledAt = $now->modify(sprintf('%+d minutes', (int) $tpl['offset_minutes']));
            $logId = $this->db->insert('notifications_log', [
                'booking_id' => $bookingId,
                'subscription_id' => $subscriptionId,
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

    private function subscriptionIdOf(int $bookingId): ?int
    {
        if (!SchemaStatus::hasColumn($this->db, 'bookings', 'subscription_id')) {
            return null;
        }
        $id = $this->db->scalar('SELECT subscription_id FROM bookings WHERE id = :id', ['id' => $bookingId]);

        return $id !== null ? (int) $id : null;
    }

    /**
     * Intervention terminée. La demande d'avis ne part que pour un client noté
     * « Ravi » (SatisfactionService). Tant que la migration 033 n'est pas
     * importée : pour tous, au délai du modèle, une seule par commande.
     */
    private function scheduleReviewRequest(int $bookingId): void
    {
        if (SatisfactionService::enabled($this->db)) {
            (new SatisfactionService($this->db, $this))->planIfDelighted($bookingId);

            return;
        }
        $already = $this->db->scalar(
            "SELECT COUNT(*) FROM notifications_log WHERE booking_id = :b AND event_key = :k AND status IN ('queued', 'sent')",
            ['b' => $bookingId, 'k' => self::REVIEW_REQUEST],
        );
        // Rendez-vous récurrents : un seul avis demandé pour toute la série.
        if ((int) $already === 0 && SchemaStatus::hasColumn($this->db, 'bookings', 'series_id')) {
            $already = $this->db->scalar(
                "SELECT COUNT(*) FROM notifications_log n JOIN bookings o ON o.id = n.booking_id JOIN bookings b ON b.series_id = o.series_id
                  WHERE b.id = :b AND n.event_key = :k AND n.status IN ('queued', 'sent')",
                ['b' => $bookingId, 'k' => self::REVIEW_REQUEST],
            );
        }
        if ((int) $already === 0) {
            $this->trigger(self::REVIEW_REQUEST, $bookingId);
        }
    }

    /**
     * Programme la demande d'avis à l'heure donnée, sur les canaux actifs où
     * le client est joignable.
     */
    public function queueReviewRequest(int $bookingId, \DateTimeImmutable $at): void
    {
        $context = $this->context($bookingId);
        if ($context === null || $this->reviewRequestReach($bookingId, $context) !== null) {
            return;
        }
        $this->notifyListeners(static fn (NotificationListener $l) => $l->onBookingEvent(self::REVIEW_REQUEST, $bookingId));
        foreach ($this->activeTemplates(self::REVIEW_REQUEST) as $tpl) {
            $recipient = $this->recipientFor((string) $tpl['channel'], $context['customer']);
            if ($recipient !== '') {
                $this->db->insert('notifications_log', [
                    'booking_id' => $bookingId, 'event_key' => self::REVIEW_REQUEST, 'template_id' => (int) $tpl['id'],
                    'channel' => $tpl['channel'], 'recipient' => $recipient, 'status' => 'queued', 'scheduled_at' => $at->format('Y-m-d H:i:s'),
                ]);
            }
        }
    }

    /**
     * La demande d'avis peut-elle atteindre ce client ? null : oui ; « off » :
     * message coupé ; « no_contact » : aucune adresse sur les canaux actifs.
     *
     * @param array<string, mixed>|null $context
     */
    public function reviewRequestReach(int $bookingId, ?array $context = null): ?string
    {
        $templates = $this->activeTemplates(self::REVIEW_REQUEST);
        if ($templates === []) {
            return 'off';
        }
        $context ??= $this->context($bookingId);
        foreach ($templates as $tpl) {
            if ($context !== null && $this->recipientFor((string) $tpl['channel'], $context['customer']) !== '') {
                return null;
            }
        }

        return 'no_contact';
    }

    /**
     * Bouton « Envoyer une demande d'avis » : tout de suite, en avançant la
     * demande programmée s'il y en a une (jamais deux demandes).
     *
     * @return bool au moins un message parti
     */
    public function sendReviewRequestNow(int $bookingId): bool
    {
        // Choisi à la main au bureau : le visage du technicien ne compte plus.
        $this->reviewByHand = true;
        try {
            return $this->advanceReviewRequest($bookingId);
        } finally {
            $this->reviewByHand = false;
        }
    }

    private function advanceReviewRequest(int $bookingId): bool
    {
        $queued = $this->db->select(
            "SELECT id FROM notifications_log WHERE booking_id = :b AND event_key = :k AND status = 'queued'",
            ['b' => $bookingId, 'k' => self::REVIEW_REQUEST],
        );
        $sent = false;
        if ($queued !== []) {
            foreach ($queued as $row) {
                $this->db->run('UPDATE notifications_log SET scheduled_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $row['id']]);
                $sent = $this->deliver((int) $row['id']) || $sent;
            }

            return $sent;
        }
        $context = $this->context($bookingId);
        if ($context === null) {
            return false;
        }
        foreach ($this->activeTemplates(self::REVIEW_REQUEST) as $tpl) {
            $sent = $this->queueAndDeliver($bookingId, self::REVIEW_REQUEST, $tpl, $context) || $sent;
        }

        return $sent;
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
        // RGPD : la relance était la seule raison de garder les coordonnées.
        // Elles sont effacées dès maintenant ; le lien de reprise ne rouvre
        // plus que le panier (prestations, code postal), qui ne permet plus
        // de savoir à qui il appartient.
        $this->db->run(
            'UPDATE carts SET reminded_at = UTC_TIMESTAMP(), email = NULL, first_name = NULL, phone = NULL WHERE id = :id',
            ['id' => $cartId],
        );
        $this->db->run(
            "UPDATE notifications_log SET recipient = 'effacé (RGPD)' WHERE cart_id = :id AND booking_id IS NULL",
            ['id' => $cartId],
        );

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
            "SELECT c.id, c.email, c.phone FROM carts c
              WHERE c.status = 'active' AND c.email IS NOT NULL AND c.reminded_at IS NULL
                AND c.contact_captured_at <= :due AND c.contact_captured_at >= :oldest
                AND EXISTS (SELECT 1 FROM cart_items ci WHERE ci.cart_id = c.id)
              ORDER BY c.contact_captured_at LIMIT 50",
            [
                'due' => $now->modify("-{$delay} minutes")->format('Y-m-d H:i:s'),
                // Rien d'antérieur à la reprise des envois n'est rattrapé.
                'oldest' => SendingPause::notBefore($this->db, $now->modify('-3 days')->format('Y-m-d H:i:s')),
            ],
        );
        $sent = 0;
        $guard = new \Keepnew\Security\AbuseGuard($this->db);
        foreach ($carts as $cart) {
            // Une seule relance par personne sur 7 jours, même si elle (ou un
            // robot qui utilise son adresse) a laissé plusieurs paniers.
            if ($guard->recentlyReminded($cart['email'], $cart['phone'], $now)) {
                $this->db->run(
                    'UPDATE carts SET reminded_at = UTC_TIMESTAMP(), email = NULL, first_name = NULL, phone = NULL WHERE id = :id',
                    ['id' => (int) $cart['id']],
                );
                continue;
            }
            $n = $this->triggerForCart((int) $cart['id']);
            if ($n > 0) {
                $guard->markReminded($cart['email'], $cart['phone'], $now);
            }
            $sent += $n;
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
                AND b.link_sent_at <= :due AND b.link_sent_at >= :since
                AND EXISTS (SELECT 1 FROM jobs j WHERE j.booking_id = b.id AND j.status = 'unscheduled')
              ORDER BY b.link_sent_at LIMIT 50",
            ['due' => $now->modify("-{$delay} minutes")->format('Y-m-d H:i:s'), 'since' => SendingPause::sentNotBefore($this->db, $delay . ' minutes')],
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
            // Heure fixe (« la veille à 18:00 ») : jusqu'à un jour de plus.
            $maxLead = max($maxLead, -(int) $tpl['offset_minutes'] + (self::sendTime($tpl) !== null ? 1440 : 0));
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
                $expected = self::reminderAt($start, $tpl);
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
     * Heure d'envoi d'un rappel pour un rendez-vous (UTC).
     *
     * Sans heure fixe : début − délai. Avec une heure fixe (send_time) : le
     * jour du rendez-vous moins N jours (N = délai arrondi au jour), à cette
     * heure-là, heure belge. « La veille à 18:00 » = délai −1440 + 18:00.
     * Une heure qui tomberait après le début (rendez-vous à 8 h, « le jour
     * même à 9:00 ») recule à une heure avant le rendez-vous.
     *
     * @param array<string, mixed> $tpl
     */
    public static function reminderAt(\DateTimeImmutable $startUtc, array $tpl): \DateTimeImmutable
    {
        $offset = (int) ($tpl['offset_minutes'] ?? 0);
        $time = self::sendTime($tpl);
        if ($time === null) {
            return $startUtc->modify(sprintf('%+d minutes', $offset));
        }
        $days = max(0, (int) round(-$offset / 1440));
        $local = Clock::toDisplay($startUtc)->setTime((int) $time[0], (int) $time[1])->modify('-' . $days . ' days');
        $at = Clock::toUtc($local);

        return $at < $startUtc ? $at : $startUtc->modify('-60 minutes');
    }

    /**
     * @param array<string, mixed> $tpl
     * @return array{0:int, 1:int}|null heure, minute
     */
    public static function sendTime(array $tpl): ?array
    {
        $raw = trim((string) ($tpl['send_time'] ?? ''));
        if (preg_match('/^(\d{1,2}):(\d{2})/', $raw, $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return [(int) $m[1], (int) $m[2]];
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
        $entity = $this->entityOf($log);
        if ($entity !== null) {
            $context = $entity[1]->context((int) $log[$entity[0]], (string) $log['event_key']);
            $reason = $context === null ? 'Demande introuvable' : $entity[1]->staleReason((string) $log['event_key'], $context);
            if ($context !== null) {
                $context['company'] ??= $this->companyContext();
            }
        } elseif ($log['cart_id'] !== null) {
            $context = $this->cartContext((int) $log['cart_id']);
            $reason = $context === null ? 'Panier introuvable' : $this->cartStaleReason($context);
        } elseif (!empty($log['subscription_id'])) {
            $context = $this->subscriptionOnlyContext((int) $log['subscription_id'], $log['booking_id'] !== null ? (int) $log['booking_id'] : null);
            $reason = $context === null ? 'Abonnement introuvable' : $this->subscriptionStaleReason((string) $log['event_key'], $context);
        } else {
            $context = $log['booking_id'] !== null
                ? $this->context((int) $log['booking_id'], $log['anchor_at'] ?? null)
                : null;
            $reason = $context === null ? 'Réservation introuvable' : $this->bookingStaleReason($log, $context);
            if ($context !== null && $reason === null && !empty($log['followup_id'])) {
                $context = $this->followupContext($context, (int) $log['followup_id']);
                $reason = $context === null ? 'Relance introuvable' : null;
            }
            if ($context !== null && $reason === null && in_array($log['event_key'], EmailComposer::MARKETING, true) && $context['_unsubscribed']) {
                $reason = 'Client désinscrit des relances';
            }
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
        $recipient = ($entity !== null || $log['cart_id'] !== null || !empty($log['subscription_id'])
            ? $this->recipientFor((string) $log['channel'], $context['customer'])
            : $this->recipientForEvent((string) $log['event_key'], (string) $log['channel'], $context)) ?: (string) $log['recipient'];

        // SMS d'avis sans lien d'avis : il n'aurait aucun sens.
        if ($log['channel'] === 'sms' && $log['event_key'] === self::REVIEW_REQUEST && trim((string) ($context['review']['url'] ?? '')) === '') {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', error = :e WHERE id = :id",
                ['e' => 'Lien d\'avis non renseigné (Réglages → Entreprise)', 'id' => $logId],
            );

            return false;
        }

        // Mode test : aucun SMS ne part, l'historique le dit.
        if ($log['channel'] === 'sms' && TestMode::isActive($this->db)) {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', recipient = :r, error = :e WHERE id = :id",
                ['r' => $recipient, 'e' => TestMode::SMS_REASON, 'id' => $logId],
            );

            return false;
        }

        // Anti-fraude : SMS seulement vers un mobile belge (04xx). Un robot
        // pourrait sinon réserver avec des numéros étrangers surtaxés.
        if ($log['channel'] === 'sms' && !\Keepnew\Support\Phone::isBelgianMobile($recipient)) {
            $this->db->run(
                "UPDATE notifications_log SET status = 'skipped', recipient = :r, error = :e WHERE id = :id",
                ['r' => $recipient, 'e' => self::SMS_NOT_BELGIAN, 'id' => $logId],
            );

            return false;
        }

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
                $body = EmailComposer::tidy($this->renderer->render((string) $tpl['body'], $context, false));
                $ref = $this->sms->send($recipient, $body);
            } else {
                $subject = EmailComposer::tidy($this->renderer->render((string) ($tpl['subject'] ?? ''), $context, false));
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
                if ($entity !== null) {
                    $attachments = $entity[1]->attachments((string) $log['event_key'], $context);
                    if ($attachments !== []) {
                        if (!$this->mailer instanceof AttachmentMailerInterface) {
                            throw new \RuntimeException('L\'envoi de pièces jointes n\'est pas disponible avec ce mode d\'envoi.');
                        }
                        $brevoTemplate = 0;
                    }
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
                    // Gabarit commun : titre, texte, récapitulatif, bouton.
                    $context = $this->withSlots((string) $log['event_key'], $log['booking_id'] !== null ? (int) $log['booking_id'] : null, $context);
                    $this->applyTheme();
                    $mail = $this->composer->compose((string) $log['event_key'], $tpl, $context);
                    $subject = $mail['subject'];
                    $body = $mail['html'];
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
        if ($log['event_key'] === self::REVIEW_REQUEST && !$this->reviewByHand) {
            return SatisfactionService::refusal($this->db, (int) $log['booking_id']);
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
            'SELECT b.*, c.first_name, c.last_name, c.email, c.phone, c.company_name, c.unsubscribed_at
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
            "SELECT bi.label_snapshot, bi.quantity, bi.service_id, bi.mode, s.name AS service_name, v.label AS variant_name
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
        // Rendez-vous à domicile : l'heure choisie, sans fourchette (le client
        // reçoit un SMS au départ du technicien). Les passages d'abonnement
        // gardent leur plage d'arrivée.
        $window = !$isWorkshop && !empty($booking['subscription_id']);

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
            $day = 'le ' . DateFmt::long($local, !$sameYear) . ' à ' . $hour($window ? $arrivalFrom : $start);
        }

        $whereSentence = '';
        if ($start !== null) {
            $whereSentence = $isWorkshop
                ? 'Rendez-vous à l\'atelier' . ($address !== '' ? ' : ' . $address : '') . ', à ' . $hour($start) . '.'
                : ($window
                    ? 'Le technicien arrivera entre ' . $hour($arrivalFrom) . ' et ' . $hour($arrivalTo ?? $arrivalFrom?->modify('+120 minutes'))
                    : 'Le technicien viendra à ' . $hour($start))
                    . ($address !== '' ? ', à l\'adresse ' . $address : '') . '.';
        }

        $appUrl = rtrim((string) $this->config->get('app.url', ''), '/');
        $manageUrl = $appUrl . '/rdv/' . $booking['manage_token'];

        // Textes de date des messages : « mardi 12 janvier à 9 h » (e-mail),
        // « mardi 12/01 », « à 9h » (SMS). Abonnement : « entre 9 h et 11 h ».
        $when = $this->whenTexts($start, $arrivalFrom, $arrivalTo ?? $arrivalFrom?->modify('+120 minutes'), $isWorkshop, $window);

        // Liens courts (SMS) et reprise de rendez-vous. Sans la migration 020,
        // les messages partent avec les liens longs.
        $shortManage = '';
        $rebookUrl = '';
        try {
            $shortManage = $this->links->display($this->links->code(ShortLinks::MANAGE, $bookingId));
            $hasCatalogItems = array_filter($items, static fn (array $it): bool => $it['service_id'] !== null) !== [];
            if ($hasCatalogItems) {
                $rebookUrl = $this->links->url($this->links->code(ShortLinks::REBOOK, $bookingId));
            }
        } catch (\Throwable) {
            $shortManage = $manageUrl;
        }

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
            '_customer_id' => (int) $booking['customer_id'],
            '_unsubscribed' => $booking['unsubscribed_at'] !== null,
            '_prep_tips' => $this->prepTips($items),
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
                // « rdv.keepnew.be/7KQ2M » : gérer ou choisir la date, pour les SMS.
                'short_link' => $shortManage,
                'calendar_url' => $start !== null ? $manageUrl . '/agenda' : '',
                // Panier déjà rempli avec les mêmes prestations.
                'rebook_url' => $rebookUrl,
            ],
            'customer' => [
                'first_name' => $booking['first_name'],
                'last_name' => $booking['last_name'],
                'email' => $booking['email'],
                'phone' => $booking['phone'],
                'company' => $booking['company_name'] ?? '',
                'unsubscribe_url' => '',
                'stop_link' => '',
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
                // Court, pour le SMS : « à 09:00 », « arrivée entre 09:00 et 11:00 »
                // (abonnement) ou « dépôt à l'atelier ».
                'slot_label' => $start === null ? '' : ($isWorkshop
                    ? 'dépôt à l\'atelier' . (!empty($job['loc_city']) ? ' de ' . $job['loc_city'] : '')
                    : ($window
                        ? 'arrivée entre ' . $hour($arrivalFrom) . ' et ' . $hour($arrivalTo ?? $arrivalFrom?->modify('+120 minutes'))
                        : 'à ' . $hour($start))),
                'is_workshop' => $isWorkshop,
                // Pour l'e-mail : la phrase « SMS au départ du technicien ».
                'en_route_sms' => $start !== null && !$isWorkshop && !$window,
            ] + $when,
            'technician' => [
                'first_name' => $job['tech_first'] ?? '',
                // « Karim », ou « notre technicien » s'il n'est pas encore choisi.
                'who' => trim((string) ($job['tech_first'] ?? '')) !== '' ? trim((string) $job['tech_first']) : 'notre technicien',
            ],
            'invoice' => [
                'number' => $invoice['number'] ?? '',
                'total' => $invoice !== null ? $this->money((int) $invoice['total_cents']) : '',
                'date' => $invoice !== null && $invoice['issued_at'] !== null ? DateFmt::eu($invoice['issued_at']) : '',
                // « Payée le 12/12/2026 par QR code. » ou « À régler par virement… »
                'payment' => $invoicePayment,
                // « ticket » (facture simplifiée) ou « facture ».
                'kind' => ($invoice['invoice_type'] ?? '') === 'simplified' ? 'ticket' : 'facture',
                'kind_cap' => ($invoice['invoice_type'] ?? '') === 'simplified' ? 'Ticket' : 'Facture',
            ],
            'credit_note' => [
                'number' => $credit['number'] ?? '',
                'total' => $credit !== null ? $this->money((int) $credit['total_cents']) : '',
                'date' => $credit !== null && $credit['issued_at'] !== null ? DateFmt::eu($credit['issued_at']) : '',
                'invoice_number' => (string) ($credit['invoice_number'] ?? ''),
                // « Motif : … » si un motif a été saisi, sinon rien.
                'reason' => $credit !== null && trim((string) ($credit['note'] ?? '')) !== '' ? 'Motif : ' . rtrim(trim((string) $credit['note']), '.') . '.' : '',
                'reason_text' => trim((string) ($credit['note'] ?? '')),
            ],
            'company' => $this->companyContext(),
            // Passage d'abonnement : solde, « inclus dans votre abonnement ».
            'subscription' => $this->subscriptionBlock(
                !empty($booking['subscription_id']) ? (int) $booking['subscription_id'] : null,
                $bookingId,
            ),
            // Lien public où déposer un avis (Google, Trustpilot…), réglé une
            // fois dans /admin/reglages.
            'review' => [
                'url' => $this->setting('company.review_url'),
            ],
            // Tapis emportés pendant ce rendez-vous ({{rugs.sms}} : « Nous emporterons vos 2 tapis. », avec l'espace devant).
            'rugs' => $this->visitRugs($bookingId),
        ];
    }

    /**
     * Tapis liés au rendez-vous : nombre, lignes avec le prix estimé, remise,
     * phrase pour le SMS.
     *
     * @return array<string, mixed>
     */
    private function visitRugs(int $bookingId): array
    {
        $empty = ['count' => 0, 'lines' => [], 'total' => '', 'multi' => 0, 'multi_percent' => '', 'sms' => ''];
        if (!SchemaStatus::hasColumn($this->db, 'rug_orders', 'visit_booking_id')) {
            return $empty;
        }
        $o = $this->db->selectOne("SELECT id, total_cents, multi_bp, multi_discount_cents FROM rug_orders WHERE visit_booking_id = :b AND status <> 'cancelled' ORDER BY id DESC LIMIT 1", ['b' => $bookingId]);
        if ($o === null) {
            return $empty;
        }
        $rugs = $this->db->select("SELECT * FROM rugs WHERE order_id = :o AND status <> 'cancelled' ORDER BY position", ['o' => (int) $o['id']]);
        if ($rugs === []) {
            return $empty;
        }
        $lines = [];
        foreach ($rugs as $r) {
            $l = (int) ($r['length_cm'] ?: $r['announced_length_cm']);
            $w = (int) ($r['width_cm'] ?: $r['announced_width_cm']);
            $lines[] = ['label' => 'Tapis ' . (int) $r['position'] . ' · ' . $l . ' × ' . $w . ' cm', 'price' => '± ' . $this->money((int) $r['price_cents'])];
        }
        $n = count($rugs);
        $multi = (int) $o['multi_discount_cents'];
        if ($multi > 0) {
            $lines[] = ['label' => 'Remise prestations suivantes', 'price' => '− ' . $this->money($multi)];
        }
        $lines[] = ['label' => 'Estimation, payée au retour', 'price' => '± ' . $this->money((int) $o['total_cents'])];
        $bp = (int) $o['multi_bp'];

        return [
            'count' => $n,
            'lines' => $lines,
            'total' => $this->money((int) $o['total_cents']),
            'multi' => $multi,
            'multi_percent' => rtrim(rtrim(number_format($bp / 100, 1, ',', ''), '0'), ','),
            'sms' => $n === 1 ? ' Nous emporterons votre tapis.' : ' Nous emporterons vos ' . $n . ' tapis.',
        ];
    }

    /**
     * {{subscription.*}} : vide (mais présent) hors abonnement, pour que le
     * SMS de rappel commun rende « RDV mardi 12/05 entre 8h30 et 9h30. ».
     *
     * @return array<string, mixed>
     */
    private function subscriptionBlock(?int $subscriptionId, ?int $bookingId): array
    {
        $empty = [
            'active' => false, 'label' => '', 'total' => 0, 'address' => '', 'total_label' => '', 'balance' => 0, 'balance_label' => '',
            'balance_after' => 0, 'balance_after_label' => '', 'cars' => 0, 'cars_label' => '',
            'cars_done_label' => '', 'planned_label' => '', 'to_plan' => 0, 'to_plan_label' => '',
            'sms_note' => '', 'manage_url' => '', 'renew_url' => '', 'next_label' => '', 'dates' => [],
            'renewal_requested' => false, 'status' => '',
        ];
        if ($subscriptionId === null || $this->subscriptions === null) {
            return $empty;
        }
        try {
            $s = $this->subscriptions->summary($subscriptionId);
        } catch (\Throwable) {
            return $empty;
        }
        $S = \Keepnew\Subscription\SubscriptionService::class;
        $cars = 0;
        $done = 0;
        foreach ($s['passages'] as $p) {
            if ($p['booking_id'] === $bookingId) {
                $cars = $p['cars'];
                $done = $p['debited'];
            }
        }
        $upcoming = array_values(array_filter($s['passages'], static fn (array $p): bool => $p['upcoming'] && $p['start'] !== null));
        $dated = count($upcoming);
        $appUrl = rtrim((string) $this->config->get('app.url', ''), '/');
        $portal = $appUrl . '/abonnement/' . $s['sub']['manage_token'];
        $next = $upcoming[0] ?? null;
        // Solde après ce passage : seulement si le passage n'est pas encore décompté.
        $after = $done > 0 ? $s['balance'] : max(0, $s['balance'] - $cars);

        return [
            'active' => true,
            'label' => (string) $s['sub']['label'],
            'total' => (int) $s['credited'],
            'address' => (string) $s['address_line'],
            'total_label' => $S::cleanings((int) $s['credited']),
            'balance' => (int) $s['balance'],
            'balance_label' => $S::cleanings((int) $s['balance']),
            'balance_after' => $after,
            'balance_after_label' => $S::cleanings($after),
            'cars' => $cars,
            'cars_label' => $cars > 0 ? $S::cars($cars) : '',
            'cars_done_label' => $S::cars($done > 0 ? $done : $cars),
            'planned_label' => $dated . ' passage' . ($dated > 1 ? 's' : '') . ' planifié' . ($dated > 1 ? 's' : ''),
            'to_plan' => (int) $s['to_plan'],
            'to_plan_label' => $S::cleanings((int) $s['to_plan']),
            // SMS : « , 2 voitures, inclus dans votre abonnement »
            'sms_note' => $cars > 0 ? ', ' . $S::cars($cars) . ', inclus dans votre abonnement' : '',
            'manage_url' => $portal,
            'renew_url' => $portal . '/renouveler',
            'next_label' => $next !== null ? $next['date_label'] . ($next['window'] !== '' ? ', entre ' . str_replace('–', ' et ', $next['window']) : '') : '',
            'dates' => array_map(static fn (array $p): array => [
                'date' => $p['date_label'], 'window' => $p['window'], 'cars' => $S::cars($p['cars']),
            ], array_slice($upcoming, 0, 24)),
            'renewal_requested' => $s['sub']['renewal_requested_at'] !== null,
            'status' => (string) $s['sub']['status'],
        ];
    }

    /**
     * Contexte d'un message d'abonnement : celui du passage s'il y en a un,
     * sinon client + entreprise + abonnement.
     *
     * @return array<string, mixed>|null
     */
    private function subscriptionOnlyContext(int $subscriptionId, ?int $bookingId): ?array
    {
        if ($this->subscriptions === null) {
            return null;
        }
        $sub = $this->subscriptions->find($subscriptionId);
        if ($sub === null) {
            return null;
        }
        if ($bookingId !== null) {
            $ctx = $this->context($bookingId);
            if ($ctx !== null) {
                $ctx['subscription'] = $this->subscriptionBlock($subscriptionId, $bookingId);

                return $ctx;
            }
        }
        $c = $this->db->selectOne('SELECT * FROM customers WHERE id = :id', ['id' => (int) $sub['customer_id']]);
        if ($c === null) {
            return null;
        }
        $block = $this->subscriptionBlock($subscriptionId, null);

        return [
            '_customer_id' => (int) $c['id'],
            '_unsubscribed' => $c['unsubscribed_at'] !== null,
            '_prep_tips' => [],
            'booking' => ['reference' => '', 'total' => '', 'manage_url' => $block['manage_url'], 'schedule_url' => '', 'short_link' => '', 'calendar_url' => '', 'rebook_url' => ''],
            'customer' => [
                'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => $c['phone'],
                'company' => $c['company_name'] ?? '', 'unsubscribe_url' => '', 'stop_link' => '',
            ],
            'job' => ['date' => '', 'day' => '', 'services' => '', 'address' => '', 'when_label' => '', 'is_workshop' => false],
            'technician' => ['first_name' => '', 'who' => 'notre technicien'],
            'company' => $this->companyContext(),
            'subscription' => $block,
            'review' => ['url' => $this->setting('company.review_url')],
        ];
    }

    /** @param array<string, mixed> $context */
    private function subscriptionStaleReason(string $eventKey, array $context): ?string
    {
        $sub = $context['subscription'];
        if (!$sub['active'] || $sub['status'] === 'cancelled') {
            return 'Abonnement arrêté';
        }
        if (in_array($eventKey, [self::SUB_LOW, self::SUB_ENDED], true) && $sub['renewal_requested']) {
            return 'Renouvellement déjà demandé';
        }
        if ($eventKey === self::SUB_ENDED && ($sub['balance'] > 0 || $sub['status'] !== 'finished')) {
            return 'Abonnement rechargé entre-temps';
        }

        return null;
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
     * Textes de date des messages. Les heures « 9 h » / « 9 h 30 » (e-mail)
     * et « 9h » / « 9h30 » (SMS, plus court).
     *
     * @return array<string, mixed>
     */
    private function whenTexts(?\DateTimeImmutable $start, ?\DateTimeImmutable $from, ?\DateTimeImmutable $to, bool $workshop, bool $window = false): array
    {
        $empty = ['when_label' => '', 'weekday' => '', 'day_short' => '', 'sms_slot' => '', 'sms_when' => '', 'days_until' => null];
        if ($start === null) {
            return $empty;
        }
        $hour = static function (?\DateTimeImmutable $d, string $sep): string {
            if ($d === null) {
                return '';
            }
            $l = Clock::toDisplay($d);
            $m = (int) $l->format('i');

            return (int) $l->format('G') . $sep . ($m > 0 ? sprintf('%02d', $m) : '');
        };
        $local = Clock::toDisplay($start);
        $today = Clock::toDisplay(Clock::nowUtc());
        $sameYear = $local->format('Y') === $today->format('Y');
        $long = DateFmt::long($local, !$sameYear);
        $weekday = (string) strtok($long, ' ');
        $dayShort = $weekday . ' ' . $local->format('d/m');
        $daysUntil = (int) $today->setTime(0, 0)->diff($local->setTime(0, 0))->format('%r%a');

        if ($workshop) {
            $label = $long . ' à ' . trim($hour($start, ' h ')) . ', à l\'atelier';
            $slot = 'à ' . $hour($start, 'h') . ' à l\'atelier';
        } elseif ($window) {
            $label = $long . ', entre ' . trim($hour($from, ' h ')) . ' et ' . trim($hour($to, ' h '));
            $slot = 'arrivée entre ' . $hour($from, 'h') . ' et ' . $hour($to, 'h');
        } else {
            $label = $long . ' à ' . trim($hour($start, ' h '));
            $slot = 'à ' . $hour($start, 'h');
        }
        $rel = match ($daysUntil) {
            0 => 'aujourd\'hui',
            1 => 'demain',
            default => 'le ' . $dayShort,
        };

        return [
            'when_label' => $label,
            'weekday' => $weekday,
            'day_short' => $dayShort,
            'sms_slot' => $slot,
            'sms_when' => $rel . ($workshop ? ' ' : ', ') . $slot,
            'days_until' => $daysUntil,
        ];
    }

    /**
     * Conseils de préparation des services de la commande (un par ligne dans
     * la fiche du service), groupés par prestation dans l'ordre de la
     * commande. Avec plusieurs prestations, les conseils communs à toutes
     * sont regroupés une seule fois à la fin (« Pour les deux »…). Une seule
     * prestation, ou des conseils tous identiques : un groupe sans titre.
     *
     * @param list<array<string, mixed>> $items
     * @return list<array{title: string, tips: list<string>}>
     */
    public function prepTips(array $items): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (array $it): int => (int) ($it['service_id'] ?? 0), $items))));
        if ($ids === [] || !SchemaStatus::hasColumn($this->db, 'services', 'prep_tips')) {
            return [];
        }
        $rows = [];
        foreach ($this->db->select('SELECT id, name, prep_tips FROM services WHERE id IN (' . implode(',', $ids) . ')') as $row) {
            $rows[(int) $row['id']] = $row;
        }
        // Véhicule à domicile : un robinet et une prise, avant tout le reste.
        $utilities = new \Keepnew\Booking\Utilities($this->db);
        $prep = null;
        $atHome = [];
        foreach ($items as $it) {
            if (($it['mode'] ?? '') === 'onsite' && $utilities->serviceNeeds((int) ($it['service_id'] ?? 0))) {
                $atHome[(int) $it['service_id']] = true;
                $prep ??= $utilities->texts()['prep'];
            }
        }
        $byService = [];
        foreach ($ids as $id) {
            $tips = isset($atHome[$id]) ? [(string) $prep] : [];
            foreach (preg_split('/\R/', (string) ($rows[$id]['prep_tips'] ?? '')) ?: [] as $line) {
                $line = trim(ltrim(trim($line), '-•✦* '));
                if ($line !== '' && !in_array($line, $tips, true)) {
                    $tips[] = $line;
                }
            }
            if ($tips !== []) {
                $byService[] = ['title' => trim((string) ($rows[$id]['name'] ?? '')), 'tips' => $tips];
            }
        }
        if (count($byService) <= 1) {
            return array_map(static fn (array $g): array => ['title' => '', 'tips' => array_slice($g['tips'], 0, 6)], $byService);
        }

        $common = array_values(array_intersect(...array_map(static fn (array $g): array => $g['tips'], $byService)));
        $groups = [];
        foreach ($byService as $g) {
            $own = array_values(array_diff($g['tips'], $common));
            if ($own !== []) {
                $groups[] = ['title' => $g['title'], 'tips' => array_slice($own, 0, 4)];
            }
        }
        if ($common !== []) {
            $groups[] = [
                'title' => $groups === [] ? '' : (count($byService) === 2 ? 'Pour les deux' : 'Pour toutes les prestations'),
                'tips' => array_slice($common, 0, 4),
            ];
        }

        return $groups;
    }

    /**
     * Relances « Entretien conseillé » (cron) : un client dont la dernière
     * prestation d'une catégorie date du délai de cette catégorie
     * (Brevo → catégories, ex. 365 jours pour un canapé) reçoit une seule
     * relance, sauf s'il a déjà un rendez-vous prévu dans cette catégorie.
     *
     * Seules les échéances des 30 derniers jours comptent : activer la
     * relance ne réveille pas d'un coup tous les anciens clients.
     */
    public function remindMaintenance(?\DateTimeImmutable $now = null): int
    {
        $templates = $this->activeTemplates(self::MAINTENANCE);
        if ($templates === [] || !SchemaStatus::hasColumn($this->db, 'notifications_log', 'followup_id')) {
            return 0;
        }
        $now ??= Clock::nowUtc();
        $rows = $this->db->select(
            "SELECT b.customer_id, s.category_id, MAX(j.scheduled_start) AS last_start, sc.rebook_after_days
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               JOIN booking_items bi ON bi.job_id = j.id
               JOIN services s ON s.id = bi.service_id
               JOIN service_categories sc ON sc.id = s.category_id
              WHERE j.status = 'completed' AND sc.rebook_after_days > 0
                AND c.anonymized_at IS NULL AND c.unsubscribed_at IS NULL AND b.reference NOT LIKE 'KN-DEMO-%'
              GROUP BY b.customer_id, s.category_id, sc.rebook_after_days
             HAVING DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days DAY) <= :now
                AND DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days + :win DAY) > :now2
                AND DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days DAY) >= :since
              LIMIT 200",
            [
                'now' => $now->format('Y-m-d H:i:s'), 'now2' => $now->format('Y-m-d H:i:s'), 'win' => self::FOLLOWUP_WINDOW_DAYS,
                // Échéance tombée avant la reprise des envois : pas rattrapée.
                'since' => SendingPause::notBefore($this->db, '1970-01-01 00:00:00'),
            ],
        );
        $sent = 0;
        foreach ($rows as $row) {
            $customerId = (int) $row['customer_id'];
            $categoryId = (int) $row['category_id'];
            $lastDay = substr((string) $row['last_start'], 0, 10);
            $upcoming = $this->db->scalar(
                "SELECT COUNT(*) FROM bookings b
                   JOIN booking_items bi ON bi.booking_id = b.id
                   JOIN services s ON s.id = bi.service_id
                  WHERE b.customer_id = :c AND s.category_id = :k AND b.status IN ('pending', 'confirmed', 'in_progress')",
                ['c' => $customerId, 'k' => $categoryId],
            );
            $bookingId = (int) $this->db->scalar(
                "SELECT j.booking_id FROM jobs j
                   JOIN bookings b ON b.id = j.booking_id
                   JOIN booking_items bi ON bi.job_id = j.id
                   JOIN services s ON s.id = bi.service_id
                  WHERE b.customer_id = :c AND s.category_id = :k AND j.status = 'completed'
                  ORDER BY j.scheduled_start DESC LIMIT 1",
                ['c' => $customerId, 'k' => $categoryId],
            );
            $followupId = $this->recordFollowup($customerId, 'maintenance', $categoryId, $lastDay, $bookingId);
            if ($followupId === null || (int) $upcoming > 0 || $bookingId === 0) {
                continue;
            }
            $sent += $this->sendFollowup(self::MAINTENANCE, $templates, $bookingId, $followupId);
        }

        return $sent;
    }

    /** Envois du rattrapage par passage de la tâche planifiée (étale la journée). */
    private const CATCHUP_PER_RUN = 5;

    /**
     * Rattrapage étalé de la relance « Entretien conseillé » (choisi à la
     * reprise des envois) : les anciens clients dont l'échéance est tombée
     * AVANT la reprise sont relancés peu à peu, au plus N par jour (réglage
     * `messages.catchup_per_day`), du lundi au samedi entre 9 h et 19 h
     * (heure de Bruxelles). Un seul e-mail par client (sa catégorie la plus
     * récente), jamais s'il a un rendez-vous prévu ou s'est désinscrit, et
     * les plus récents d'abord. S'arrête de lui-même quand tous sont passés.
     */
    public function catchUpMaintenance(?\DateTimeImmutable $now = null): int
    {
        $perDay = SendingPause::catchupPerDay($this->db);
        $since = SendingPause::activeSince($this->db);
        if ($perDay === 0 || $since === null || SendingPause::isPaused($this->db)) {
            return 0;
        }
        $templates = $this->activeTemplates(self::MAINTENANCE);
        if ($templates === [] || !SchemaStatus::hasColumn($this->db, 'notifications_log', 'followup_id')) {
            return 0;
        }
        $now ??= Clock::nowUtc();
        $local = $now->setTimezone(new \DateTimeZone(Clock::DISPLAY_TZ));
        $hour = (int) $local->format('G');
        if ((int) $local->format('N') === 7 || $hour < 9 || $hour >= 19) {
            return 0;
        }
        $dayStart = $local->setTime(0, 0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $doneToday = (int) $this->db->scalar(
            "SELECT COUNT(DISTINCT followup_id) FROM notifications_log
              WHERE event_key = :e AND followup_id IS NOT NULL AND scheduled_at >= :d",
            ['e' => self::MAINTENANCE, 'd' => $dayStart],
        );
        $quota = min(self::CATCHUP_PER_RUN, $perDay - $doneToday);
        if ($quota <= 0) {
            return 0;
        }

        $sent = 0;
        foreach ($this->maintenanceCatchupCandidates($since) as $row) {
            if ($quota <= 0) {
                break;
            }
            $customerId = (int) $row['customer_id'];
            $categoryId = (int) $row['category_id'];
            $upcoming = (int) $this->db->scalar(
                "SELECT COUNT(*) FROM bookings WHERE customer_id = :c AND status IN ('pending', 'confirmed', 'in_progress')",
                ['c' => $customerId],
            );
            $bookingId = (int) $this->db->scalar(
                "SELECT j.booking_id FROM jobs j
                   JOIN bookings b ON b.id = j.booking_id
                   JOIN booking_items bi ON bi.job_id = j.id
                   JOIN services s ON s.id = bi.service_id
                  WHERE b.customer_id = :c AND s.category_id = :k AND j.status = 'completed'
                  ORDER BY j.scheduled_start DESC LIMIT 1",
                ['c' => $customerId, 'k' => $categoryId],
            );
            $followupId = $this->recordFollowup($customerId, 'maintenance', $categoryId, substr((string) $row['last_start'], 0, 10), $bookingId);
            if ($followupId === null || $upcoming > 0 || $bookingId === 0) {
                continue; // noté : ne sera plus proposé
            }
            $n = $this->sendFollowup(self::MAINTENANCE, $templates, $bookingId, $followupId);
            if ($n > 0) {
                $sent += $n;
                $quota--;
            }
        }
        if ($this->maintenanceCatchupCandidates($since, true) === []) {
            SendingPause::setCatchup($this->db, 0); // tout le monde est passé
        }

        return $sent;
    }

    /**
     * Clients à rattraper : échéance d'entretien tombée avant la reprise, pas
     * encore relancés depuis. Une ligne par client (catégorie la plus récente),
     * les échéances les plus récentes d'abord.
     *
     * @return list<array{customer_id:int|string, category_id:int|string, last_start:string, due:string}>
     */
    public function maintenanceCatchupCandidates(string $before, bool $firstOnly = false): array
    {
        $rows = $this->db->select(
            "SELECT b.customer_id, s.category_id, MAX(j.scheduled_start) AS last_start,
                    DATE_ADD(MAX(j.scheduled_start), INTERVAL sc.rebook_after_days DAY) AS due
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               JOIN booking_items bi ON bi.job_id = j.id
               JOIN services s ON s.id = bi.service_id
               JOIN service_categories sc ON sc.id = s.category_id
              WHERE j.status = 'completed' AND sc.rebook_after_days > 0
                AND c.anonymized_at IS NULL AND c.unsubscribed_at IS NULL AND b.reference NOT LIKE 'KN-DEMO-%'
                AND NOT EXISTS (SELECT 1 FROM customer_followups f
                                 WHERE f.customer_id = b.customer_id AND f.kind = 'maintenance' AND f.created_at >= :since)
              GROUP BY b.customer_id, s.category_id, sc.rebook_after_days
             HAVING due < :before
              ORDER BY due DESC",
            // Une relance déjà faite (rattrapage ou relance normale) depuis la
            // reprise suffit : marge d'un jour pour l'horloge de la base.
            ['before' => $before, 'since' => (new \DateTimeImmutable($before, new \DateTimeZone('UTC')))->modify('-1 day')->format('Y-m-d H:i:s')],
        );
        // Déjà relancé autrefois pour cette même prestation : jamais deux fois.
        $done = [];
        foreach ($this->db->select("SELECT customer_id, category_id, last_service_on FROM customer_followups WHERE kind = 'maintenance'") as $f) {
            $done[$f['customer_id'] . ':' . $f['category_id'] . ':' . $f['last_service_on']] = true;
        }
        $out = [];
        foreach ($rows as $row) {
            $c = (int) $row['customer_id'];
            if (isset($done[$c . ':' . $row['category_id'] . ':' . substr((string) $row['last_start'], 0, 10)])) {
                continue;
            }
            if (isset($out[$c])) {
                continue; // une seule relance par client : la catégorie la plus récente
            }
            $out[$c] = $row;
            if ($firstOnly) {
                break;
            }
        }

        return array_values($out);
    }

    /**
     * Relance « On ne s'est pas vus depuis longtemps » (cron) : une seule fois
     * par client, quand sa dernière prestation date du délai du modèle
     * (18 mois par défaut) et qu'aucun rendez-vous n'est prévu.
     */
    public function remindWinback(?\DateTimeImmutable $now = null): int
    {
        $templates = $this->activeTemplates(self::WINBACK);
        if ($templates === [] || !SchemaStatus::hasColumn($this->db, 'notifications_log', 'followup_id')) {
            return 0;
        }
        $days = max(30, intdiv(max(array_map(static fn (array $t): int => (int) $t['offset_minutes'], $templates)), 1440));
        $now ??= Clock::nowUtc();
        $rows = $this->db->select(
            "SELECT b.customer_id, MAX(j.scheduled_start) AS last_start
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
              WHERE j.status = 'completed'
                AND c.anonymized_at IS NULL AND c.unsubscribed_at IS NULL AND b.reference NOT LIKE 'KN-DEMO-%'
              GROUP BY b.customer_id
             HAVING MAX(j.scheduled_start) <= :due AND MAX(j.scheduled_start) > :oldest
              LIMIT 200",
            [
                'due' => $now->modify("-{$days} days")->format('Y-m-d H:i:s'),
                // Échéance (dernière prestation + délai) tombée avant la reprise
                // des envois : pas rattrapée.
                'oldest' => self::laterOf(
                    $now->modify('-' . ($days + self::FOLLOWUP_WINDOW_DAYS) . ' days')->format('Y-m-d H:i:s'),
                    ($since = SendingPause::activeSince($this->db)) !== null
                        ? (new \DateTimeImmutable($since))->modify("-{$days} days")->format('Y-m-d H:i:s') : null,
                ),
            ],
        );
        $sent = 0;
        foreach ($rows as $row) {
            $customerId = (int) $row['customer_id'];
            $upcoming = $this->db->scalar(
                "SELECT COUNT(*) FROM bookings WHERE customer_id = :c AND status IN ('pending', 'confirmed', 'in_progress')",
                ['c' => $customerId],
            );
            $bookingId = (int) $this->db->scalar(
                "SELECT j.booking_id FROM jobs j JOIN bookings b ON b.id = j.booking_id
                  WHERE b.customer_id = :c AND j.status = 'completed' ORDER BY j.scheduled_start DESC LIMIT 1",
                ['c' => $customerId],
            );
            $followupId = $this->recordFollowup($customerId, 'winback', 0, substr((string) $row['last_start'], 0, 10), $bookingId);
            if ($followupId === null || (int) $upcoming > 0 || $bookingId === 0) {
                continue;
            }
            $sent += $this->sendFollowup(self::WINBACK, $templates, $bookingId, $followupId);
        }

        return $sent;
    }

    /** Note la relance ; null si elle a déjà été faite. */
    private function recordFollowup(int $customerId, string $kind, int $categoryId, string $lastDay, int $bookingId): ?int
    {
        try {
            return $this->db->insert('customer_followups', [
                'customer_id' => $customerId,
                'kind' => $kind,
                'category_id' => $categoryId,
                'last_service_on' => $lastDay,
                'booking_id' => $bookingId > 0 ? $bookingId : null,
            ]);
        } catch (\PDOException $e) {
            if (($e->errorInfo[1] ?? null) === 1062) {
                return null; // déjà relancé pour cette prestation
            }
            throw $e;
        }
    }

    /**
     * @param list<array<string, mixed>> $templates
     */
    private function sendFollowup(string $event, array $templates, int $bookingId, int $followupId): int
    {
        $context = $this->context($bookingId);
        if ($context === null) {
            return 0;
        }
        $sent = 0;
        foreach ($templates as $tpl) {
            $recipient = $this->recipientFor((string) $tpl['channel'], $context['customer']);
            if ($recipient === '') {
                continue;
            }
            $logId = $this->db->insert('notifications_log', [
                'booking_id' => $bookingId,
                'followup_id' => $followupId,
                'event_key' => $event,
                'template_id' => (int) $tpl['id'],
                'channel' => $tpl['channel'],
                'recipient' => $recipient,
                'status' => 'queued',
                'scheduled_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
            ]);
            if ($this->deliver($logId)) {
                $sent++;
            }
        }

        return $sent;
    }

    /**
     * Ajoute au contexte ce qui est propre à une relance : depuis quand,
     * lien de reprise (avec le code promo de l'offre), désinscription.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>|null
     */
    private function followupContext(array $context, int $followupId): ?array
    {
        $f = $this->db->selectOne(
            'SELECT f.*, sc.name AS category_name FROM customer_followups f
               LEFT JOIN service_categories sc ON sc.id = f.category_id WHERE f.id = :id',
            ['id' => $followupId],
        );
        if ($f === null) {
            return null;
        }

        return $this->withFollowup($context, (string) $f['kind'], (string) $f['last_service_on'], (string) ($f['category_name'] ?? ''), (int) ($f['booking_id'] ?? 0));
    }

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    private function withFollowup(array $context, string $kind, string $lastDay, string $category, int $bookingId): array
    {
        $now = Clock::toDisplay(Clock::nowUtc());
        $last = new \DateTimeImmutable($lastDay);
        $diff = $last->diff($now);
        $months = $diff->y * 12 + $diff->m + ($diff->d >= 15 ? 1 : 0);
        if ($months >= 12) {
            $years = max(1, (int) round($months / 12));
            $elapsed = $years === 1 ? '1 an' : $years . ' ans';
            $elapsedCap = $years === 1 ? 'Un an' : $years . ' ans';
        } else {
            $elapsed = max(1, $months) . ' mois';
            $elapsedCap = $elapsed;
        }
        $coupon = $kind === 'winback' ? trim($this->setting('winback.coupon_code')) : '';
        $customerId = (int) $context['_customer_id'];
        try {
            $rebookCode = $this->links->code(ShortLinks::REBOOK, $bookingId > 0 ? $bookingId : null, null, $coupon !== '' ? $coupon : null);
            $stopCode = $this->links->code(ShortLinks::UNSUBSCRIBE, null, $customerId);
            $rebookUrl = $this->links->url($rebookCode);
            $rebookShort = $this->links->display($rebookCode);
            $unsubscribe = $this->links->url($stopCode);
            $stop = $this->links->display($stopCode);
        } catch (\Throwable) {
            $rebookUrl = $rebookShort = $unsubscribe = $stop = '';
        }
        $validDays = max(1, (int) ($this->setting('winback.valid_days') ?: 30));

        $context['followup'] = [
            'category' => $category,
            'last_date' => DateFmt::long($lastDay),
            'elapsed' => $elapsed,
            'elapsed_cap' => $elapsedCap,
            'services' => $context['job']['services'] ?? '',
            'rebook_url' => $rebookUrl,
            'short_link' => $rebookShort,
        ];
        $context['booking']['rebook_url'] = $rebookUrl;
        $context['customer']['unsubscribe_url'] = $unsubscribe;
        $context['customer']['stop_link'] = $stop;
        $context['offer'] = [
            'text' => trim($this->setting('winback.offer')),
            'code' => $coupon,
            'until' => DateFmt::long($now->modify("+{$validDays} days")->format('Y-m-d')),
        ];

        return $context;
    }

    /**
     * Aperçu d'un modèle (Messages aux clients) avec une vraie commande
     * d'exemple, sans rien envoyer.
     *
     * @param array<string, mixed> $override champs en cours de saisie (subject, headline, preheader, body)
     * @param int $sample exemple choisi (id de la commande, du panier, de la demande…), 0 = le plus récent
     * @param array<string, string>|null $appearance apparence à essayer (Apparence des e-mails)
     * @return array{subject:string, html:string, text:string, booking:string, samples:list<array{id:int, label:string}>, sample:int, values:array<string, string>}|null
     */
    public function preview(int $templateId, array $override = [], int $sample = 0, ?array $appearance = null): ?array
    {
        $tpl = $this->db->selectOne(
            'SELECT t.*, e.event_key FROM notification_templates t JOIN notification_events e ON e.id = t.event_id WHERE t.id = :id',
            ['id' => $templateId],
        );
        if ($tpl === null) {
            return null;
        }
        foreach (['subject', 'headline', 'preheader', 'body'] as $field) {
            if (array_key_exists($field, $override)) {
                $tpl[$field] = (string) $override[$field];
            }
        }
        $event = (string) $tpl['event_key'];
        $found = $this->previewContext($event, $sample);
        if ($found === null) {
            return null;
        }
        [$context, $label, $samples, $sampleId, $bookingId] = $found;
        $extra = ['booking' => $label, 'samples' => $samples, 'sample' => $sampleId, 'values' => self::flatValues($context)];
        if ($tpl['channel'] === 'sms') {
            $text = EmailComposer::tidy($this->renderer->render((string) $tpl['body'], $context, false));

            return ['subject' => '', 'html' => '', 'text' => $text] + $extra;
        }
        if (!isset($context['_parts'])) {
            $context = $this->withSlots($event, $bookingId, $context);
        }
        $this->applyTheme($appearance);
        $mail = $this->composer->compose($event, $tpl, $context);

        return $mail + ['text' => ''] + $extra;
    }

    /**
     * Envoie le modèle (tel qu'en cours de saisie) à l'adresse ou au numéro
     * donné, avec l'exemple choisi. Rien n'est journalisé chez le client.
     *
     * @param array<string, mixed> $override
     * @return array{ok:bool, message:string}
     */
    public function sendTest(int $templateId, array $override, int $sample, string $recipient, ?array $appearance = null): array
    {
        $preview = $this->preview($templateId, $override, $sample, $appearance);
        if ($preview === null) {
            return ['ok' => false, 'message' => 'Aucun exemple pour composer ce message.'];
        }
        $recipient = trim($recipient);
        if ($recipient === '') {
            return ['ok' => false, 'message' => 'Aucune adresse sur votre compte (Réglages → Comptes et accès).'];
        }
        try {
            if ($preview['html'] === '') {
                if ($this->sms->name() === 'null') {
                    return ['ok' => false, 'message' => 'SMS désactivés sur ce serveur (SMS_PROVIDER dans .env) : rien n\'est parti.'];
                }
                $this->sms->send($recipient, $preview['text']);
            } else {
                $this->mailer->send($recipient, '[Test] ' . $preview['subject'], $preview['html']);
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => 'Envoi refusé : ' . substr($e->getMessage(), 0, 200)];
        }

        return ['ok' => true, 'message' => ($preview['html'] === '' ? 'SMS de test envoyé au ' : 'E-mail de test envoyé à ') . $recipient . '.'];
    }

    /**
     * Apparence commune des e-mails, lue dans les réglages (ou essayée).
     *
     * @param array<string, string>|null $values
     */
    private function applyTheme(?array $values = null): void
    {
        $values = $values !== null ? $values + EmailAppearance::load($this->db) : EmailAppearance::load($this->db);
        $this->composer->setTheme(EmailAppearance::theme($values, (string) $this->config->get('app.url', '')));
    }

    /**
     * Contexte d'exemple d'un message, selon son type.
     *
     * @return array{0:array<string, mixed>, 1:string, 2:list<array{id:int, label:string}>, 3:int, 4:?int}|null
     */
    private function previewContext(string $event, int $sample): ?array
    {
        $scope = MessageCatalog::scope($event);
        $pick = static function (array $rows, int $sample): int {
            $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);

            return in_array($sample, $ids, true) ? $sample : ($ids[0] ?? 0);
        };
        $short = static fn (string $s, int $n = 38): string => mb_strlen($s) > $n ? rtrim(mb_substr($s, 0, $n - 1)) . '…' : $s;

        if ($scope === 'cart') {
            $rows = $this->db->select(
                "SELECT c.id, c.first_name FROM carts c WHERE c.email IS NOT NULL
                    AND EXISTS (SELECT 1 FROM cart_items ci WHERE ci.cart_id = c.id) ORDER BY c.id DESC LIMIT 6",
            );
            $samples = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'label' => 'Panier n° ' . $r['id'] . (($r['first_name'] ?? '') !== '' ? ' · ' . $r['first_name'] : '')], $rows);
            $id = $pick($rows, $sample);
            $context = $id > 0 ? $this->cartContext($id) : null;
            $context ??= [
                'customer' => ['first_name' => 'Julie', 'email' => '', 'phone' => ''],
                'cart' => ['services' => 'Canapé 3 places', 'total' => '150,00 €', 'resume_url' => '#'],
                'company' => $this->companyContext(),
            ];

            return [$context, $id > 0 ? 'Panier n° ' . $id : 'Exemple', $samples, $id, null];
        }

        if ($scope === 'subscription') {
            if ($this->subscriptions === null || !SchemaStatus::hasColumn($this->db, 'bookings', 'subscription_id')) {
                return null;
            }
            $rows = $this->db->select(
                'SELECT s.id, c.first_name, c.last_name FROM subscriptions s JOIN customers c ON c.id = s.customer_id ORDER BY s.id DESC LIMIT 6',
            );
            $samples = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'label' => 'Abonnement n° ' . $r['id'] . ' · ' . trim($r['first_name'] . ' ' . $r['last_name'])], $rows);
            $id = $pick($rows, $sample);
            if ($id === 0) {
                return null;
            }
            $bookingId = $event === 'subscription_welcome' ? null : ((int) $this->db->scalar(
                'SELECT id FROM bookings WHERE subscription_id = :s ORDER BY (status = \'completed\') DESC, id DESC LIMIT 1',
                ['s' => $id],
            ) ?: null);
            $context = $this->subscriptionOnlyContext($id, $bookingId);

            return $context === null ? null : [$context, 'Abonnement n° ' . $id, $samples, $id, $bookingId];
        }

        if ($scope === 'request' || $scope === 'rug' || $scope === 'series') {
            $notifier = $this->entityNotifiers[$scope] ?? null;
            if ($notifier === null) {
                return null;
            }
            if ($scope === 'request') {
                $where = str_starts_with($event, 'quote_') ? 'WHERE EXISTS (SELECT 1 FROM quotes q WHERE q.request_id = r.id)' : '';
                $rows = $this->db->select("SELECT r.id, r.title, c.first_name FROM requests r JOIN customers c ON c.id = r.customer_id {$where} ORDER BY r.id DESC LIMIT 6");
                if ($rows === []) {
                    $rows = $this->db->select('SELECT r.id, r.title, c.first_name FROM requests r JOIN customers c ON c.id = r.customer_id ORDER BY r.id DESC LIMIT 6');
                }
                $samples = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'label' => $short('Demande n° ' . $r['id'] . ' · ' . $r['title'] . ' · ' . $r['first_name'], 60)], $rows);
                $noun = 'Demande n° ';
            } elseif ($scope === 'series') {
                $rows = SchemaStatus::hasColumn($this->db, 'bookings', 'series_id')
                    ? $this->db->select("SELECT s.id, s.label, c.first_name FROM booking_series s JOIN customers c ON c.id = s.customer_id ORDER BY s.status = 'cancelled', s.id DESC LIMIT 6")
                    : [];
                $samples = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'label' => $short($r['first_name'] . ' · ' . $r['label'], 60)], $rows);
                $noun = 'Série n° ';
            } else {
                $rows = $this->db->select('SELECT o.id, c.first_name FROM rug_orders o JOIN customers c ON c.id = o.customer_id ORDER BY o.id DESC LIMIT 6');
                $samples = array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'label' => 'Tapis n° ' . $r['id'] . ' · ' . $r['first_name']], $rows);
                $noun = 'Tapis n° ';
            }
            $id = $pick($rows, $sample);
            $context = $id > 0 ? $notifier->context($id, $event) : null;
            if ($context === null) {
                return null;
            }
            $context['company'] ??= $this->companyContext();
            if ($event === 'request_reply' && trim((string) ($context['reply']['body'] ?? '')) === '') {
                $context['reply']['body'] = 'Bonjour, merci pour votre message. (Votre réponse s\'affichera ici.)';
            }

            return [$context, $noun . $id, $samples, $id, null];
        }

        $where = match ($event) {
            self::INVOICE_ISSUED => "EXISTS (SELECT 1 FROM invoices i WHERE i.booking_id = b.id AND i.status NOT IN ('draft','cancelled','credited') AND i.invoice_type <> 'credit_note')",
            self::CREDIT_NOTE_ISSUED => "EXISTS (SELECT 1 FROM invoices i WHERE i.booking_id = b.id AND i.invoice_type = 'credit_note')",
            self::BOOKING_LINK, self::BOOKING_LINK_REMINDER => "b.status = 'pending'",
            'review_request', 'job_completed', self::MAINTENANCE, self::WINBACK => "b.status = 'completed'",
            'booking_cancelled' => "b.status = 'cancelled'",
            default => "EXISTS (SELECT 1 FROM jobs j WHERE j.booking_id = b.id AND j.scheduled_start IS NOT NULL)",
        };
        $sql = 'SELECT b.id, b.reference, c.first_name FROM bookings b JOIN customers c ON c.id = b.customer_id WHERE %s ORDER BY b.id DESC LIMIT 6';
        $rows = $this->db->select(sprintf($sql, $where));
        if ($rows === []) {
            $rows = $this->db->select(sprintf($sql, '1 = 1'));
        }
        $id = $pick($rows, $sample);
        $context = $id > 0 ? $this->context($id) : null;
        if ($context === null) {
            return null;
        }
        $samples = [];
        foreach ($rows as $r) {
            $items = $this->db->select(
                'SELECT bi.quantity, bi.label_snapshot, s.name AS service_name, v.label AS variant_name FROM booking_items bi
                   LEFT JOIN services s ON s.id = bi.service_id LEFT JOIN service_variants v ON v.id = bi.variant_id
                  WHERE bi.booking_id = :b ORDER BY bi.id LIMIT 3',
                ['b' => (int) $r['id']],
            );
            $what = $this->servicesLabel($items);
            $samples[] = ['id' => (int) $r['id'], 'label' => $short(($what !== '' ? $what : $r['reference']) . ' · ' . $r['first_name'], 60)];
        }
        if (in_array($event, EmailComposer::MARKETING, true)) {
            $context = $this->withFollowup($context, $event === self::WINBACK ? 'winback' : 'maintenance', Clock::toDisplay(Clock::nowUtc())->modify('-12 months')->format('Y-m-d'), '', $id);
        }

        return [$context, 'Réservation ' . $context['booking']['reference'], $samples, $id, $id];
    }

    /**
     * Valeurs des variables d'un contexte (« customer.first_name » => « Marc »),
     * pour les exemples affichés au survol et le compteur des SMS.
     *
     * @param array<string, mixed> $context
     * @return array<string, string>
     */
    public static function flatValues(array $context, string $prefix = ''): array
    {
        $out = [];
        foreach ($context as $k => $v) {
            if (str_starts_with((string) $k, '_')) {
                continue;
            }
            if (is_array($v)) {
                if (!array_is_list($v)) {
                    $out += self::flatValues($v, $prefix . $k . '.');
                }
                continue;
            }
            if (is_scalar($v) || $v === null) {
                $out[$prefix . $k] = is_bool($v) ? ($v ? 'oui' : '') : (string) $v;
            }
        }

        return $out;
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
        // « Rue de la Station 12\n4600 Visé » → « Visé ».
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R|\\\\n/', $this->setting('company.address')) ?: [])));
        $city = $lines !== [] ? trim((string) preg_replace('/^\d{4,5}\s+/', '', (string) end($lines))) : '';
        // Site public : le domaine de la page de réservation.
        $host = strtolower((string) parse_url($this->setting('company.booking_page_url'), PHP_URL_HOST));
        $website = preg_match('/^(localhost|[\d.]+)$/', $host) === 1 ? '' : (string) preg_replace('/^www\./', '', $host);

        return [
            'name' => $this->setting('company.name') ?: 'Keepnew',
            'phone' => $this->setting('company.phone'),
            'email' => $this->setting('company.email'),
            'city' => $city,
            'website' => $website,
        ];
    }

    private function money(int $cents): string
    {
        return number_format($cents / 100, 2, ',', ' ') . ' €';
    }

    private static function laterOf(string $a, ?string $b): string
    {
        return $b !== null && $b > $a ? $b : $a;
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }
}
