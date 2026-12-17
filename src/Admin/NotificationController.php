<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;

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
        'booking.reference', 'booking.total', 'booking.manage_url', 'booking.schedule_url',
        'job.day', 'job.date', 'job.arrival_from', 'job.arrival_to', 'job.services', 'job.mode', 'job.address', 'job.where_sentence', 'job.slot_label',
        'technician.first_name',
        'company.name', 'company.phone', 'company.email',
        'review.url',
        'invoice.number', 'invoice.total', 'invoice.date', 'invoice.payment',
        'credit_note.number', 'credit_note.total', 'credit_note.date', 'credit_note.invoice_number', 'credit_note.reason',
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
        'booking_rescheduled' => ['timing' => 'after', 'help' => 'Quand l\'horaire d\'un rendez-vous confirmé change (planning, fiche du rendez-vous, client). Plusieurs déplacements rapprochés ne donnent qu\'un message.'],
        'technician_en_route' => ['timing' => 'immediate', 'help' => 'Quand le technicien appuie sur « En route » dans l\'app terrain.'],
        'job_completed' => ['timing' => 'after', 'help' => 'Quand le technicien marque l\'intervention terminée.'],
        'invoice_issued' => ['timing' => 'immediate', 'help' => 'Dès que la facture est créée (automatiquement après la prestation, ou depuis Finances → Factures). Le PDF est joint : ticket simplifié pour un particulier sans n° de TVA sous 250 €, facture complète sinon. {{invoice.payment}} dit « payée le… » ou donne l\'IBAN et la communication.'],
        'credit_note_issued' => ['timing' => 'immediate', 'help' => 'Quand une facture est corrigée (fiche prestation → Paiement · Facture → « Corriger la facture »). Le PDF de la note de crédit est joint. {{credit_note.invoice_number}} est la facture annulée, {{credit_note.reason}} le motif saisi (« Motif : … »), vide sinon.'],
        'review_request' => ['timing' => 'after', 'help' => 'Bouton « Envoyer une demande d\'avis » sur un rendez-vous terminé.'],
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
    ];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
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
            'flash' => $this->session->pullFlash('notif_ok'),
            'open' => $request->int('ouvert'),
            'user_name' => $this->session->get('user_name'),
        ]);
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
        }

        $label = (string) $this->db->scalar('SELECT label FROM notification_events WHERE id = :id', ['id' => $eventId]);
        $this->session->flash('notif_ok', '« ' . $label . ' » enregistré.');

        // Revient sur le message modifié, ouvert.
        return Response::redirect('/admin/notifications?ouvert=' . $eventId . '#ev-' . $eventId);
    }

    /**
     * Délai saisi (« 2 jours avant », « 30 minutes après ») → minutes signées
     * (négatif = avant le rendez-vous).
     */
    public static function offsetFromForm(string $timing, int $value, string $unit): int
    {
        if ($timing === 'immediate') {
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
