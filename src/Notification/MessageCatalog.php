<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Ce que l'écran « Messages aux clients » sait des messages : leur groupe,
 * quand ils partent (en une phrase), et les variables qu'on peut y insérer,
 * avec un nom en français (« Prénom » pour {{customer.first_name}}).
 */
final class MessageCatalog
{
    /**
     * Groupes de la liste, dans l'ordre du parcours. Les deux premiers sont
     * dépliés, les autres repliés.
     *
     * @var array<string, array{summary:string, events:list<string>}>
     */
    public const GROUPS = [
        'Réservation' => ['summary' => 'Demande, confirmation, lien de rendez-vous, panier', 'events' => ['booking_created', 'booking_confirmed', 'booking_link', 'booking_link_reminder', 'cart_abandoned']],
        'Avant et pendant le rendez-vous' => ['summary' => 'Rappel, en route, déplacé, annulé', 'events' => ['appointment_reminder', 'technician_en_route', 'booking_rescheduled', 'booking_cancelled']],
        'Après la prestation' => ['summary' => 'Terminé, avis, entretien conseillé, relance 18 mois', 'events' => ['job_completed', 'review_request', 'maintenance_reminder', 'winback']],
        'Factures' => ['summary' => 'Facture, note de crédit', 'events' => ['invoice_issued', 'credit_note_issued']],
        'Rendez-vous récurrents' => ['summary' => 'Toutes les dates, dates modifiées, série arrêtée', 'events' => ['series_confirmed', 'series_updated', 'series_stopped']],
        'Abonnements' => ['summary' => 'Bienvenue, nouvelles dates, décompte, bientôt la fin, terminé', 'events' => ['subscription_welcome', 'subscription_updated', 'subscription_usage', 'subscription_low', 'subscription_ended']],
        'Lancement' => ['summary' => 'Bienvenue sur la nouvelle plateforme', 'events' => ['launch_booking', 'launch_bookings', 'launch_subscription']],
        'Demandes et devis' => ['summary' => 'Reçue, réponse, devis, relances, accepté', 'events' => ['request_received', 'request_reply', 'quote_sent', 'quote_reminder', 'quote_reminder_last', 'quote_accepted']],
        'Tapis' => ['summary' => 'Reçue, passage, collectés, prêts, retour', 'events' => ['rug_received', 'rug_pickup_time', 'rug_collected', 'rug_ready', 'rug_return_reminder', 'rug_return_time']],
    ];

    /** Groupes dépliés d'office. */
    public const OPEN_GROUPS = ['Réservation', 'Avant et pendant le rendez-vous'];

    /**
     * Sens du délai : before (avant le rendez-vous), after (après
     * l'événement), immediate (aucun délai), category (réglé par catégorie).
     */
    public const TIMING = [
        'booking_created' => 'immediate', 'booking_confirmed' => 'immediate', 'booking_link' => 'immediate',
        'booking_link_reminder' => 'after', 'cart_abandoned' => 'after',
        'appointment_reminder' => 'before', 'technician_en_route' => 'immediate', 'booking_rescheduled' => 'after',
        'booking_cancelled' => 'immediate', 'job_completed' => 'after', 'review_request' => 'after',
        'maintenance_reminder' => 'category', 'winback' => 'after',
        'invoice_issued' => 'immediate', 'credit_note_issued' => 'immediate',
        'subscription_welcome' => 'immediate', 'subscription_updated' => 'immediate', 'subscription_usage' => 'immediate', 'subscription_low' => 'immediate',
        'subscription_ended' => 'after',
        'request_received' => 'immediate', 'request_reply' => 'immediate', 'quote_sent' => 'immediate',
        'quote_reminder' => 'immediate', 'quote_reminder_last' => 'immediate', 'quote_accepted' => 'immediate',
        'rug_received' => 'immediate', 'rug_pickup_time' => 'immediate', 'rug_collected' => 'immediate',
        'launch_booking' => 'immediate', 'launch_bookings' => 'immediate', 'launch_subscription' => 'immediate',
        'series_confirmed' => 'immediate', 'series_updated' => 'immediate', 'series_stopped' => 'immediate',
        'rug_ready' => 'immediate', 'rug_return_reminder' => 'immediate', 'rug_return_time' => 'immediate',
    ];

    /** Ce qui déclenche le message (« après … »). */
    private const AFTER_WHAT = [
        'cart_abandoned' => 'après la saisie des coordonnées',
        'booking_link_reminder' => 'après l\'envoi du lien',
        'review_request' => 'après la fin de la prestation',
        'job_completed' => 'après la fin de la prestation',
        'winback' => 'après la dernière prestation',
        'booking_rescheduled' => 'après un déplacement dans le planning',
        'subscription_ended' => 'après le dernier passage',
    ];

    /** Phrase « quand » des messages sans délai réglable. */
    private const WHEN = [
        'booking_created' => 'Tout de suite, quand le client demande un devis ou un rappel',
        'booking_confirmed' => 'Tout de suite, quand la date est confirmée',
        'booking_link' => 'Quand vous envoyez le lien depuis une prestation sans date',
        'technician_en_route' => 'Quand le technicien démarre sa route dans l\'app',
        'booking_cancelled' => 'Quand vous ou le client annulez',
        'invoice_issued' => 'Quand la facture est émise · PDF joint',
        'credit_note_issued' => 'Quand une facture est corrigée · PDF joint',
        'maintenance_reminder' => 'Selon la catégorie : 12 mois après un canapé, 4 mois après une voiture…',
        'subscription_welcome' => 'Quand vous créez l\'abonnement',
        'subscription_updated' => 'Quand vous modifiez tous les passages d\'un abonnement',
        'subscription_usage' => 'Après chaque passage de l\'abonnement',
        'subscription_low' => 'Quand il reste peu de nettoyages',
        'request_received' => 'Quand une demande arrive du site',
        'request_reply' => 'Quand vous répondez à un message depuis Demandes',
        'quote_sent' => 'Quand vous envoyez un devis',
        'quote_reminder' => '3 jours après le devis, s\'il n\'est pas accepté',
        'quote_reminder_last' => '10 jours après le devis, dernière relance',
        'quote_accepted' => 'Quand le client accepte le devis',
        'launch_booking' => 'Depuis Réglages → Lancement, une seule fois',
        'launch_bookings' => 'Depuis Réglages → Lancement, une seule fois',
        'launch_subscription' => 'Depuis Réglages → Lancement, une seule fois',
        'series_confirmed' => 'Quand vous créez des rendez-vous récurrents',
        'series_updated' => 'Quand vous changez plusieurs dates d\'une série',
        'series_stopped' => 'Quand vous arrêtez une série',
        'rug_received' => 'Quand la commande de tapis arrive',
        'rug_pickup_time' => 'Quand la tournée d\'enlèvement est validée',
        'rug_collected' => 'Quand les tapis sont enlevés',
        'rug_ready' => 'Quand les tapis sont prêts',
        'rug_return_reminder' => 'Avant le retour des tapis',
        'rug_return_time' => 'Quand la tournée de retour est validée',
    ];

    /**
     * Toutes les variables connues : clé => [nom, rubrique, court pour SMS].
     *
     * @var array<string, array{0:string, 1:string, 2?:bool}>
     */
    public const VARIABLES = [
        'customer.first_name' => ['Prénom', 'Client', true],
        'customer.last_name' => ['Nom', 'Client'],
        'customer.phone' => ['Téléphone', 'Client'],
        'customer.email' => ['E-mail', 'Client'],
        'customer.company' => ['Société', 'Client'],

        'job.weekday' => ['Jour', 'Rendez-vous', true],
        'job.when_label' => ['Date et heure', 'Rendez-vous'],
        'job.day_short' => ['Date courte', 'Rendez-vous', true],
        'job.slot_label' => ['Heure d\'arrivée', 'Rendez-vous'],
        'job.sms_slot' => ['Heure d\'arrivée (SMS)', 'Rendez-vous', true],
        'job.sms_when' => ['Quand (SMS)', 'Rendez-vous', true],
        'job.day' => ['Date complète', 'Rendez-vous'],
        'job.date' => ['Date (jj/mm/aaaa)', 'Rendez-vous'],
        'job.address' => ['Adresse', 'Rendez-vous'],
        'job.services' => ['Prestations', 'Rendez-vous'],
        'technician.who' => ['Technicien', 'Rendez-vous', true],
        'technician.first_name' => ['Prénom du technicien', 'Rendez-vous'],
        'booking.total' => ['Total', 'Rendez-vous'],
        'booking.reference' => ['Référence', 'Rendez-vous'],

        'booking.manage_url' => ['Gérer mon rendez-vous', 'Liens'],
        'booking.short_link' => ['Lien court', 'Liens', true],
        'booking.schedule_url' => ['Choisir ma date', 'Liens'],
        'booking.calendar_url' => ['Ajouter à mon agenda', 'Liens'],
        'booking.rebook_url' => ['Reprendre rendez-vous', 'Liens'],
        'review.url' => ['Lien d\'avis Google', 'Liens', true],

        'company.name' => ['Nom de l\'entreprise', 'Entreprise'],
        'company.phone' => ['Téléphone de l\'entreprise', 'Entreprise'],
        'company.email' => ['E-mail de l\'entreprise', 'Entreprise'],

        'invoice.number' => ['N° de facture', 'Facture'],
        'invoice.kind' => ['« facture » ou « ticket »', 'Facture'],
        'invoice.kind_cap' => ['« Facture » ou « Ticket »', 'Facture'],
        'invoice.total' => ['Montant', 'Facture'],
        'invoice.date' => ['Date de facture', 'Facture'],
        'invoice.payment' => ['Phrase de paiement', 'Facture'],
        'credit_note.number' => ['N° de note de crédit', 'Note de crédit'],
        'credit_note.total' => ['Montant', 'Note de crédit'],
        'credit_note.date' => ['Date', 'Note de crédit'],
        'credit_note.invoice_number' => ['Facture annulée', 'Note de crédit'],
        'credit_note.reason' => ['Motif', 'Note de crédit'],

        'followup.elapsed' => ['Temps écoulé', 'Relance'],
        'followup.elapsed_cap' => ['Temps écoulé (majuscule)', 'Relance'],
        'followup.last_date' => ['Dernière prestation', 'Relance'],
        'followup.short_link' => ['Lien court (relance)', 'Relance', true],
        'customer.stop_link' => ['Lien STOP', 'Relance', true],
        'offer.text' => ['Offre', 'Relance'],
        'offer.code' => ['Code promo', 'Relance'],
        'offer.until' => ['Offre valable jusqu\'au', 'Relance'],

        'cart.services' => ['Prestations du panier', 'Panier'],
        'rugs.sms' => ['Tapis emportés (SMS)', 'Rendez-vous', true],
        'cart.total' => ['Total du panier', 'Panier'],
        'cart.resume_url' => ['Reprendre ma réservation', 'Panier'],

        'subscription.label' => ['Formule', 'Abonnement'],
        'subscription.total_label' => ['Nettoyages achetés', 'Abonnement'],
        'subscription.balance_label' => ['Solde', 'Abonnement'],
        'subscription.cars_done_label' => ['Voitures de ce passage', 'Abonnement'],
        'subscription.planned_label' => ['Passages planifiés', 'Abonnement'],
        'subscription.next_label' => ['Prochain passage', 'Abonnement'],
        'subscription.sms_note' => ['Note abonnement (SMS)', 'Abonnement', true],
        'subscription.manage_url' => ['Gérer mon abonnement', 'Abonnement'],
        'subscription.renew_url' => ['Renouveler', 'Abonnement'],

        'request.title' => ['Objet de la demande', 'Demande'],
        'request.next_step' => ['Prochaine étape', 'Demande'],
        'request.reference' => ['Référence', 'Demande'],
        'request.manage_url' => ['Suivre ma demande', 'Demande'],
        'request.short_link' => ['Lien court', 'Demande', true],
        'reply.body' => ['Votre réponse', 'Demande'],
        'quote.number' => ['N° de devis', 'Devis'],
        'quote.total' => ['Montant du devis', 'Devis'],
        'quote.valid_until' => ['Valable jusqu\'au', 'Devis'],
        'quote.note' => ['Note du devis', 'Devis'],
        'quote.url' => ['Voir le devis', 'Devis'],

        'series.fixed_label' => ['« Vos 6 rendez-vous sont fixés »', 'Série'],
        'series.count' => ['Nombre de dates à venir', 'Série'],
        'series.services' => ['Prestations', 'Série'],
        'series.rhythm' => ['Rythme', 'Série'],
        'series.place' => ['Lieu', 'Série'],
        'series.price' => ['Prix par rendez-vous', 'Série'],
        'series.url' => ['Gérer mes rendez-vous', 'Série'],

        'launch.count' => ['Nombre de rendez-vous', 'Lancement'],
        'launch.when' => ['Premier rendez-vous', 'Lancement'],
        'launch.url' => ['Page du client', 'Lancement'],

        'rug.count' => ['Nombre de tapis', 'Tapis'],
        'rug.numbers' => ['N° des tapis', 'Tapis'],
        'rug.total' => ['Montant', 'Tapis'],
        'rug.when_label' => ['Passage', 'Tapis'],
        'rug.place' => ['Enlèvement ou dépôt', 'Tapis'],
        'rug.sms_when' => ['Passage (SMS)', 'Tapis', true],
        'rug.sms_amount' => ['Montant (SMS)', 'Tapis', true],
        'rug.short_link' => ['Lien court', 'Tapis', true],
        'rug.url' => ['Suivre ma commande', 'Tapis'],
    ];

    /** Rubriques de variables proposées, par type de message. */
    private const SCOPE_GROUPS = [
        'booking' => ['Client', 'Rendez-vous', 'Liens', 'Entreprise'],
        'cart' => ['Client', 'Panier', 'Entreprise'],
        'subscription' => ['Client', 'Abonnement', 'Rendez-vous', 'Entreprise'],
        'request' => ['Client', 'Demande', 'Devis', 'Entreprise'],
        'rug' => ['Client', 'Tapis', 'Entreprise'],
        'series' => ['Client', 'Série', 'Entreprise'],
        'launch' => ['Client', 'Lancement', 'Entreprise'],
    ];

    /** Longueur maximale prise en compte pour le compteur des SMS. */
    public const SMS_WORST = [
        'customer.first_name' => 12, 'job.weekday' => 8, 'job.day_short' => 14, 'job.sms_slot' => 28,
        'job.sms_when' => 44, 'technician.who' => 16, 'subscription.sms_note' => 44, 'rug.sms_when' => 40,
        'rug.sms_amount' => 12, 'rugs.sms' => 30,
    ];

    /** booking | cart | subscription | request | rug | series | launch */
    public static function scope(string $event): string
    {
        return match (true) {
            $event === 'cart_abandoned' => 'cart',
            str_starts_with($event, 'subscription_') => 'subscription',
            str_starts_with($event, 'request_'), str_starts_with($event, 'quote_') => 'request',
            str_starts_with($event, 'rug_') => 'rug',
            str_starts_with($event, 'series_') => 'series',
            str_starts_with($event, 'launch_') => 'launch',
            default => 'booking',
        };
    }

    public static function groupOf(string $event): string
    {
        foreach (self::GROUPS as $name => $g) {
            if (in_array($event, $g['events'], true)) {
                return $name;
            }
        }

        return 'Autres messages';
    }

    public static function timing(string $event): string
    {
        return self::TIMING[$event] ?? 'immediate';
    }

    /**
     * Variables à proposer pour ce message, par rubrique.
     *
     * @return array<string, list<array{key:string, label:string, sms:bool}>>
     */
    public static function variablesFor(string $event): array
    {
        $groups = self::SCOPE_GROUPS[self::scope($event)];
        if (in_array($event, ['invoice_issued'], true)) {
            $groups[] = 'Facture';
        }
        if ($event === 'credit_note_issued') {
            $groups[] = 'Note de crédit';
        }
        if (in_array($event, EmailComposer::MARKETING, true)) {
            $groups[] = 'Relance';
        }
        $out = [];
        foreach ($groups as $g) {
            foreach (self::VARIABLES as $key => $v) {
                if ($v[1] === $g) {
                    $out[$g][] = ['key' => $key, 'label' => $v[0], 'sms' => (bool) ($v[2] ?? false)];
                }
            }
        }

        return $out;
    }

    /** « après la fin de la prestation », pour le champ de délai. */
    public static function afterWhat(string $event): string
    {
        return self::AFTER_WHAT[$event] ?? 'après';
    }

    /** Nom français d'une variable, ou la clé elle-même. */
    public static function label(string $key): string
    {
        return self::VARIABLES[$key][0] ?? $key;
    }

    /**
     * Variables inconnues d'un texte ({{prenon}}, {prénom}) avec, si possible,
     * la variable proche.
     *
     * @return list<array{raw:string, suggestion:?string}>
     */
    public static function unknownVariables(string $text): array
    {
        $found = [];
        if (preg_match_all('/\{\{\s*([^{}]*?)\s*\}\}|(?<!\{)\{([^{}\n]{1,40})\}(?!\})/u', $text, $m, PREG_SET_ORDER) > 0) {
            foreach ($m as $hit) {
                $key = trim($hit[1] !== '' ? $hit[1] : ($hit[2] ?? ''));
                if ($hit[1] !== '' && isset(self::VARIABLES[$key])) {
                    continue;
                }
                if ($hit[1] !== '' && self::isExtraKnown($key)) {
                    continue;
                }
                $found[$hit[0]] = ['raw' => $hit[0], 'suggestion' => self::suggest($key)];
            }
        }

        return array_values($found);
    }

    /** Clés hors catalogue mais réellement fournies (anciens textes). */
    private static function isExtraKnown(string $key): bool
    {
        return preg_match('/^(customer|job|booking|technician|company|invoice|credit_note|followup|offer|cart|subscription|request|reply|quote|rug|review|estimate)\.[a-z_]+$/', $key) === 1
            && in_array($key, self::EXTRA_KEYS, true);
    }

    /** Fournies par les contextes, pas proposées dans les pastilles. */
    private const EXTRA_KEYS = [
        'job.arrival_from', 'job.arrival_to', 'job.mode', 'job.where_sentence', 'job.days_until',
        'customer.unsubscribe_url', 'credit_note.reason_text', 'company.city', 'company.website',
        'subscription.total', 'subscription.balance', 'subscription.balance_after', 'subscription.balance_after_label',
        'subscription.cars', 'subscription.cars_label', 'subscription.to_plan', 'subscription.to_plan_label', 'subscription.address',
        'request.kind', 'request.place', 'request.estimate', 'rug.reference', 'rug.manage_url', 'followup.rebook_url',
    ];

    /** Variable la plus proche d'une saisie (clé ou nom français). */
    public static function suggest(string $typed): ?string
    {
        $t = mb_strtolower(trim($typed));
        if ($t === '') {
            return null;
        }
        $best = null;
        $score = PHP_INT_MAX;
        foreach (self::VARIABLES as $key => $v) {
            $last = substr((string) strrchr('.' . $key, '.'), 1);
            foreach ([$key, $last, mb_strtolower($v[0])] as $candidate) {
                $d = levenshtein(self::ascii($t), self::ascii($candidate));
                if ($d < $score) {
                    $score = $d;
                    $best = $key;
                }
            }
        }

        return $score <= max(2, intdiv(mb_strlen($t), 3)) ? $best : null;
    }

    private static function ascii(string $s): string
    {
        $a = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);

        return strtolower($a === false ? $s : $a);
    }

    /**
     * Quand part le message, en une phrase (liste et onglet Envoi).
     *
     * @param list<array<string, mixed>> $templates modèles actifs ou non de l'événement
     */
    public static function whenSentence(string $event, array $templates): string
    {
        $timing = self::timing($event);
        if ($timing === 'before') {
            $parts = [];
            foreach ($templates as $t) {
                $parts[] = ($t['channel'] === 'sms' ? 'SMS ' : 'E-mail ') . self::delayLabel($t);
            }

            return $parts !== [] ? implode(' · ', $parts) : 'Avant le rendez-vous';
        }
        if ($timing === 'after') {
            $first = $templates[0] ?? ['offset_minutes' => 0];
            $offset = (int) $first['offset_minutes'];
            $what = self::AFTER_WHAT[$event] ?? 'après l\'événement';
            $tail = match ($event) {
                'cart_abandoned' => ', si la réservation n\'est pas terminée',
                'booking_link_reminder' => ', si aucune date n\'est choisie',
                'review_request', 'winback' => ', une seule fois',
                default => '',
            };
            if ($event === 'booking_rescheduled') {
                return 'Quand la date ou l\'heure change' . ($offset > 0 ? ' (' . self::duration($offset) . ' après un déplacement dans le planning)' : '');
            }

            return $offset > 0 ? self::ucfirst(self::duration($offset)) . ' ' . $what . $tail : 'Tout de suite, ' . $what . $tail;
        }

        return self::WHEN[$event] ?? 'Tout de suite';
    }

    /**
     * « 48 h avant », « la veille à 18:00 », « le jour même à 9:00 ».
     *
     * @param array<string, mixed> $tpl
     */
    public static function delayLabel(array $tpl): string
    {
        $offset = (int) $tpl['offset_minutes'];
        $time = NotificationService::sendTime($tpl);
        if ($time !== null) {
            $days = max(0, (int) round(-$offset / 1440));
            $hm = sprintf('%d:%02d', $time[0], $time[1]);

            return match ($days) {
                0 => 'le jour même à ' . $hm,
                1 => 'la veille à ' . $hm,
                default => $days . ' jours avant à ' . $hm,
            };
        }

        return self::duration(abs($offset)) . ' avant';
    }

    /**
     * Délai lisible quel que soit le sens (« 48 h avant », « 10 min après »,
     * « tout de suite »).
     *
     * @param array<string, mixed> $tpl
     */
    public static function delayLabelFor(array $tpl): string
    {
        $offset = (int) ($tpl['offset_minutes'] ?? 0);
        if (NotificationService::sendTime($tpl) !== null || $offset < 0) {
            return self::delayLabel($tpl);
        }

        return $offset === 0 ? 'tout de suite' : self::duration($offset) . ' après';
    }

    /** 2880 → « 48 h », 1440 → « 1 jour », 90 → « 90 min ». */
    public static function duration(int $minutes): string
    {
        $m = abs($minutes);
        if ($m === 0) {
            return '0 min';
        }
        if ($m % 1440 === 0 && $m > 2880) {
            $d = intdiv($m, 1440);

            return $d . ' jours';
        }
        if ($m === 1440) {
            return '1 jour';
        }
        if ($m % 60 === 0) {
            $h = intdiv($m, 60);

            return $h === 1 ? '1 heure' : $h . ' h';
        }

        return $m . ' min';
    }

    private static function ucfirst(string $s): string
    {
        return mb_strtoupper(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }
}
