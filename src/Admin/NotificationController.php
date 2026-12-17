<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Notification\NotificationService;
use Keepnew\Support\SchemaStatus;

/**
 * Personnalisation des notifications email/SMS : texte, délai et
 * activation/désactivation par canal, pour chaque événement déclenché par
 * NotificationService. Le moteur (notification_events/notification_templates)
 * existe déjà et est déjà DB-piloté — cet écran n'ajoute qu'une interface
 * d'édition, aucune nouvelle logique de déclenchement.
 */
final class NotificationController
{
    /** Variables disponibles dans les corps de message (NotificationService::context()). */
    public const VARIABLES = [
        'customer.first_name', 'customer.last_name', 'customer.email', 'customer.phone', 'customer.company',
        'booking.reference', 'booking.total', 'booking.short_link', 'booking.manage_url', 'booking.schedule_url',
        'job.when_label', 'job.weekday', 'job.day_short', 'job.sms_slot', 'job.sms_when',
        'job.day', 'job.date', 'job.services', 'job.address',
        'technician.first_name', 'technician.who',
        'company.name', 'company.phone', 'company.email',
        'review.url',
        'invoice.number', 'invoice.kind', 'invoice.kind_cap', 'invoice.total', 'invoice.date', 'invoice.payment',
        'credit_note.number', 'credit_note.total', 'credit_note.date', 'credit_note.invoice_number', 'credit_note.reason',
    ];

    /** Variables des relances (entretien, longue durée), en plus des précédentes. */
    public const FOLLOWUP_VARIABLES = [
        'followup.elapsed', 'followup.elapsed_cap', 'followup.last_date', 'followup.short_link', 'customer.stop_link',
        'offer.text', 'offer.code', 'offer.until',
    ];

    /** Variables propres à la relance de panier (NotificationService::cartContext()). */
    public const CART_VARIABLES = [
        'customer.first_name', 'customer.email', 'cart.services', 'cart.total', 'cart.resume_url',
        'company.name', 'company.phone', 'company.email',
    ];

    /**
     * Quand chaque événement part, et dans quel sens se lit son délai :
     *   before    → « N heures AVANT le rendez-vous » ;
     *   after     → « N minutes APRÈS l'événement » ;
     *   immediate → pas de délai (le message répond à une action en cours).
     *
     * @var array<string, array{timing:string, help:string}>
     */
    public const EVENTS = [
        'booking_created' => ['timing' => 'immediate', 'help' => 'Demande reçue sans créneau (devis, « être rappelé »).'],
        'booking_confirmed' => ['timing' => 'immediate', 'help' => 'Réservation avec créneau, ou demande que vous venez de planifier.'],
        'appointment_reminder' => ['timing' => 'before', 'help' => 'Recalculé automatiquement si le rendez-vous est déplacé ; jamais envoyé pour un rendez-vous annulé. Délai propre à chaque canal.'],
        'booking_rescheduled' => ['timing' => 'after', 'help' => 'Quand l\'horaire d\'un rendez-vous confirmé change (planning, fiche du rendez-vous, client). Depuis le planning admin, plusieurs déplacements rapprochés ne donnent qu\'un message (envoyé après le délai) ; quand le client change lui-même sa date, il part tout de suite.'],
        'technician_en_route' => ['timing' => 'immediate', 'help' => 'Quand le technicien appuie sur « En route » dans l\'app terrain.'],
        'job_completed' => ['timing' => 'after', 'help' => 'Quand le technicien marque l\'intervention terminée. Désactivé conseillé : la facture et la demande d\'avis suivent déjà.'],
        'invoice_issued' => ['timing' => 'immediate', 'help' => 'Dès que la facture est créée (automatiquement après la prestation, ou depuis Finances → Factures). Le PDF est joint : ticket simplifié pour un particulier sans n° de TVA sous 250 €, facture complète sinon. {{invoice.payment}} dit « payée le… » ou donne l\'IBAN et la communication.'],
        'credit_note_issued' => ['timing' => 'immediate', 'help' => 'Quand une facture est corrigée (fiche prestation → Paiement · Facture → « Corriger la facture »). Le PDF de la note de crédit est joint. {{credit_note.invoice_number}} est la facture annulée, {{credit_note.reason}} le motif saisi (« Motif : … »), vide sinon.'],
        'review_request' => ['timing' => 'after', 'help' => 'Part toute seule après la fin de la prestation (le lendemain par défaut), une seule fois par commande. Le bouton « Envoyer une demande d\'avis » d\'une prestation terminée l\'envoie tout de suite. Le lien se règle dans Réglages → Entreprise.'],
        'maintenance_reminder' => ['timing' => 'category', 'help' => 'Une seule relance par client et par catégorie, quand sa dernière prestation date du délai de la catégorie (canapé 12 mois, voiture 4 mois… : Réglages → Brevo → Catégories). Pas de relance si un rendez-vous est déjà prévu. Le lien remet la même prestation dans le panier. Lien de désinscription inclus.'],
        'winback' => ['timing' => 'after', 'help' => 'Une seule fois par client, quand sa dernière prestation date du délai choisi et qu\'aucun rendez-vous n\'est prévu. Le code promo (Services → Codes promo) est déjà appliqué dans le lien. Lien de désinscription inclus.'],
        'cart_abandoned' => ['timing' => 'after', 'help' => 'Une seule relance, si la personne a saisi ses coordonnées sans terminer sa réservation. Délai compté depuis la saisie.'],
        'booking_cancelled' => ['timing' => 'immediate', 'help' => 'Annulation par le client ou depuis l\'admin.'],
        'booking_link' => ['timing' => 'immediate', 'help' => 'Prestation préparée dans l\'admin : bouton « Envoyer le lien au client ». Le lien {{booking.schedule_url}} ouvre le formulaire directement sur le choix de la date.'],
        'booking_link_reminder' => ['timing' => 'after', 'help' => 'Une seule relance, si le client n\'a toujours pas choisi de date. Délai compté depuis l\'envoi du lien.'],
    ];

    /** Ordre d'affichage : le parcours du client, pas l'ordre de création. */
    private const ORDER = [
        'cart_abandoned', 'booking_created', 'booking_confirmed', 'appointment_reminder', 'booking_rescheduled',
        'booking_link', 'booking_link_reminder',
        'technician_en_route', 'job_completed', 'invoice_issued', 'credit_note_issued', 'review_request', 'booking_cancelled',
        'maintenance_reminder', 'winback',
    ];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        private readonly NotificationService $notifications,
    ) {
    }

    /**
     * GET /admin/notifications — liste des événements, chacun avec ses
     * templates par canal.
     */
    public function index(Request $request): Response
    {
        $events = $this->db->select('SELECT * FROM notification_events ORDER BY id');
        usort($events, static function (array $a, array $b): int {
            $ia = array_search($a['event_key'], self::ORDER, true);
            $ib = array_search($b['event_key'], self::ORDER, true);

            return ($ia === false ? 99 : $ia) <=> ($ib === false ? 99 : $ib);
        });
        foreach ($events as &$event) {
            $event['timing'] = self::EVENTS[$event['event_key']]['timing'] ?? 'after';
            $event['help'] = self::EVENTS[$event['event_key']]['help'] ?? '';
            $event['templates'] = $this->db->select(
                'SELECT * FROM notification_templates WHERE event_id = :e ORDER BY channel',
                ['e' => (int) $event['id']],
            );
        }
        unset($event);

        return $this->view->render('admin/notifications/index', [
            'csrf' => $this->csrf->field(),
            'events' => $events,
            'variables' => self::VARIABLES,
            'cart_variables' => self::CART_VARIABLES,
            'followup_variables' => self::FOLLOWUP_VARIABLES,
            'has_headline' => SchemaStatus::hasColumn($this->db, 'notification_templates', 'headline'),
            'offer' => [
                'text' => $this->setting('winback.offer'),
                'code' => $this->setting('winback.coupon_code'),
                'days' => $this->setting('winback.valid_days') ?: '30',
            ],
            'coupons' => $this->db->select("SELECT code, label FROM coupons WHERE is_active = 1 ORDER BY code"),
            'cron' => $this->cronState(),
            'flash' => $this->session->pullFlash('notif_ok'),
            'open' => $request->int('ouvert'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * Tâche planifiée : dernier passage et messages en retard. Sans elle,
     * tout message différé (rappels, déplacement, demande d'avis, relances)
     * reste « en attente ».
     *
     * @return array{last:?string, minutes:?int, late:int}
     */
    private function cronState(): array
    {
        $last = $this->setting('cron.last_run_at');
        $late = (int) ($this->db->scalar(
            "SELECT COUNT(*) FROM notifications_log WHERE status = 'queued' AND scheduled_at < :t",
            ['t' => \Keepnew\Support\Clock::nowUtc()->modify('-15 minutes')->format('Y-m-d H:i:s')],
        ) ?? 0);
        $minutes = null;
        if ($last !== '') {
            try {
                $minutes = (int) floor((\Keepnew\Support\Clock::nowUtc()->getTimestamp() - (new \DateTimeImmutable($last, new \DateTimeZone('UTC')))->getTimestamp()) / 60);
            } catch (\Exception) {
                $minutes = null;
            }
        }

        return [
            'last' => $last !== '' ? \Keepnew\Support\Clock::format(new \DateTimeImmutable($last, new \DateTimeZone('UTC')), 'd/m/Y H:i') : null,
            'minutes' => $minutes,
            'late' => $late,
        ];
    }

    /**
     * POST /admin/notifications/{id} — met à jour l'événement (actif/inactif)
     * et chacun de ses templates par canal (sujet/corps/délai/actif).
     */
    public function update(Request $request): Response
    {
        $eventId = (int) $request->attribute('id');
        $event = $this->db->selectOne('SELECT id FROM notification_events WHERE id = :id', ['id' => $eventId]);
        if ($event === null) {
            $this->session->flash('notif_ok', 'Événement introuvable.');

            return Response::redirect('/admin/notifications');
        }

        $this->db->run(
            'UPDATE notification_events SET is_active = :a WHERE id = :id',
            ['a' => $request->bool('event_active') ? 1 : 0, 'id' => $eventId],
        );

        $timing = self::EVENTS[(string) $this->db->scalar('SELECT event_key FROM notification_events WHERE id = :id', ['id' => $eventId])]['timing'] ?? 'after';
        $templates = $this->db->select('SELECT id, channel, offset_minutes FROM notification_templates WHERE event_id = :e', ['e' => $eventId]);
        $hasHeadline = SchemaStatus::hasColumn($this->db, 'notification_templates', 'headline');
        foreach ($templates as $tpl) {
            $tplId = (int) $tpl['id'];
            $prefix = 'tpl_' . $tplId . '_';
            $offset = self::offsetFromForm($timing, $request->int($prefix . 'delay'), $request->string($prefix . 'unit'));
            $this->db->run(
                'UPDATE notification_templates SET subject = :subject, body = :body, offset_minutes = :offset, is_active = :active, brevo_template_id = :brevo WHERE id = :id',
                [
                    'subject' => $tpl['channel'] === 'email' ? $request->string($prefix . 'subject') : null,
                    'brevo' => $tpl['channel'] === 'email' && $request->int($prefix . 'brevo') > 0 ? $request->int($prefix . 'brevo') : null,
                    'body' => $request->string($prefix . 'body'),
                    'offset' => $offset,
                    'active' => $request->bool($prefix . 'active') ? 1 : 0,
                    'id' => $tplId,
                ],
            );
            if ($hasHeadline && $tpl['channel'] === 'email') {
                $this->db->run(
                    'UPDATE notification_templates SET headline = :h, preheader = :p WHERE id = :id',
                    ['h' => $request->string($prefix . 'headline'), 'p' => $request->string($prefix . 'preheader'), 'id' => $tplId],
                );
            }
        }

        // Offre de la relance longue durée.
        $eventKey = (string) $this->db->scalar('SELECT event_key FROM notification_events WHERE id = :id', ['id' => $eventId]);
        if ($eventKey === 'winback') {
            foreach (['winback.offer' => $request->string('offer_text'), 'winback.coupon_code' => $request->string('offer_code'), 'winback.valid_days' => (string) max(1, $request->int('offer_days') ?: 30)] as $key => $value) {
                $this->db->run(
                    'INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)',
                    ['k' => $key, 'v' => trim($value)],
                );
            }
        }

        $label = (string) $this->db->scalar('SELECT label FROM notification_events WHERE id = :id', ['id' => $eventId]);
        $this->session->flash('notif_ok', '« ' . $label . ' » enregistré.');

        // Revient sur le message modifié, ouvert.
        return Response::redirect('/admin/notifications?ouvert=' . $eventId . '#ev-' . $eventId);
    }

    /**
     * GET /admin/notifications/apercu/{id} — l'e-mail tel que le client le
     * recevra (gabarit, récapitulatif, bouton), avec la commande la plus
     * récente qui s'y prête. Rien n'est envoyé.
     */
    public function preview(Request $request): Response
    {
        $preview = $this->notifications->preview((int) $request->attribute('id'));
        if ($preview === null) {
            return Response::html('<p style="font-family:sans-serif;padding:24px;">Aucune réservation pour faire un aperçu.</p>');
        }
        if ($preview['html'] === '') {
            return Response::html('<p style="font-family:sans-serif;padding:24px;">' . htmlspecialchars($preview['text'], ENT_QUOTES, 'UTF-8') . '</p>');
        }
        $banner = '<div style="font-family:Arial,sans-serif;font-size:13px;background:#24355C;color:#fff;padding:10px 16px;">'
            . 'Aperçu (' . htmlspecialchars($preview['booking'], ENT_QUOTES, 'UTF-8') . ') · Objet : <b>' . htmlspecialchars($preview['subject'], ENT_QUOTES, 'UTF-8') . '</b></div>';

        return Response::html((string) preg_replace('/<body([^>]*)>/', '<body$1>' . $banner, $preview['html'], 1));
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }

    /**
     * Délai saisi (« 2 jours avant », « 30 minutes après ») → minutes signées
     * (négatif = avant le rendez-vous).
     */
    public static function offsetFromForm(string $timing, int $value, string $unit): int
    {
        if ($timing === 'immediate' || $timing === 'category') {
            return 0;
        }
        $factor = match ($unit) {
            'days' => 1440,
            'hours' => 60,
            default => 1,
        };
        $minutes = max(0, $value) * $factor;

        return $timing === 'before' ? -$minutes : $minutes;
    }

    /**
     * Minutes signées → [valeur, unité] la plus lisible (2880 → 2 jours).
     *
     * @return array{0:int, 1:string}
     */
    public static function offsetForForm(int $offset): array
    {
        $abs = abs($offset);
        if ($abs !== 0 && $abs % 1440 === 0) {
            return [intdiv($abs, 1440), 'days'];
        }
        if ($abs !== 0 && $abs % 60 === 0) {
            return [intdiv($abs, 60), 'hours'];
        }

        return [$abs, 'minutes'];
    }
}
