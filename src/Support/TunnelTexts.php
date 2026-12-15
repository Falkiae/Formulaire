<?php

declare(strict_types=1);

namespace Keepnew\Support;

use Keepnew\Core\Database;

/**
 * Textes fixes des 9 étapes du tunnel public (public/widget.js), éditables
 * depuis /admin/formulaire/textes. Stockage : un seul enregistrement JSON
 * (`settings.key = 'widget.tunnel_texts'`) fusionné sur ces valeurs par
 * défaut — une clé absente du JSON stocké (nouveau texte ajouté au code
 * depuis, ou jamais personnalisé) retombe toujours sur le texte d'origine.
 */
final class TunnelTexts
{
    /** @var array<string, array<string, string>> */
    public const DEFAULTS = [
        'where' => [
            'title' => "À domicile ou à l'atelier ?",
            'onsite_title' => "Je veux qu'on vienne chez moi",
            'onsite_subtitle' => 'Un technicien vient chez vous. Déplacement offert.',
            'workshop_title' => "Je viens à l'atelier",
            'workshop_subtitle' => 'À notre atelier de Visé. Moins cher pour les véhicules.',
            'postal_label' => 'Votre code postal',
            'postal_placeholder' => 'Ex. 4000',
            'continue_button' => 'Continuer',
            'zone_reassurance' => "Déplacement offert dans toute notre zone d'intervention.",
            'postal_required_error' => "Indiquez d'abord votre code postal.",
            'zone_check_error' => 'Impossible de vérifier votre zone pour le moment.',
        ],
        'what' => [
            'title' => 'Que souhaitez-vous nettoyer ?',
            'back_link' => '← Revenir',
        ],
        'details' => [
            'title' => 'Configurez votre prestation',
            'variants_heading' => 'Votre modèle',
            'extras_heading' => 'Options',
            'price_reassurance' => 'Prix ferme. Aucun supplément le jour de l\'intervention.',
            'add_to_cart_button' => 'Ajouter au panier',
            'price_duration_label' => 'TVAC · durée estimée',
            'unavailable_mode_error' => 'Indisponible dans ce mode.',
            'add_to_cart_error' => 'Impossible d\'ajouter cette prestation au panier.',
            'quote_reassurance' => 'Prix indicatif, confirmé dans votre devis gratuit et sans engagement.',
        ],
        'cart' => [
            'title' => 'Votre sélection',
            'empty_message' => 'Votre panier est vide. Ajoutez une prestation pour commencer.',
            'empty_button' => 'Choisir une prestation',
            'onsite_badge' => 'À domicile',
            'workshop_badge' => 'Atelier',
            'discount_label' => 'Remise groupée',
            'total_label' => 'Total TVAC',
            'add_another_button' => 'Ajouter une autre prestation',
            'checkout_button' => 'Finaliser ma réservation',
            'checkout_quote_button' => 'Demander mon devis',
            'quote_notice' => 'Votre sélection contient une prestation sur devis : nous confirmons le prix et la date avec vous, avant toute intervention.',
        ],
        'intake' => [
            'title' => 'Quelques précisions',
            'reassurance' => "Si l'état diffère, on vous prévient avant de commencer. Vous restez libre de refuser.",
            'continue_button' => 'Continuer',
            'validation_error' => 'Merci de compléter les champs requis.',
        ],
        'contact' => [
            'title' => 'Vos coordonnées',
            'first_name_label' => 'Prénom',
            'last_name_label' => 'Nom',
            'email_label' => 'E-mail',
            'phone_label' => 'Téléphone',
            'address_heading' => "Adresse d'intervention",
            'street_label' => 'Rue',
            'number_label' => 'Numéro',
            'postal_label' => 'Code postal',
            'city_label' => 'Ville',
            'privacy_reassurance' => 'Vos données servent à organiser votre rendez-vous et à vous recontacter au sujet de nos services (désinscription en un clic). Si vous n\'allez pas au bout, un e-mail vous permettra de reprendre votre réservation.',
            'consent_label' => "J'accepte les conditions générales et la politique de confidentialité.",
            'consent_link_label' => 'Lire les conditions générales',
            'continue_button' => 'Choisir un créneau',
            'required_error' => "Merci d'indiquer au moins votre prénom et votre email.",
            'consent_error' => 'Merci d\'accepter les conditions pour continuer.',
            'continue_quote_button' => 'Vérifier ma demande',
        ],
        'slot' => [
            'title' => 'Choisissez votre créneau',
            'empty_onsite' => 'Aucun créneau à domicile ce mois-ci.',
            'empty_workshop' => 'Aucun créneau atelier ce mois-ci.',
            'onsite_heading' => 'À domicile',
            'workshop_heading' => "À l'atelier",
            'sms_reassurance' => 'Vous recevez un SMS quand le technicien part vers chez vous.',
            'continue_button' => 'Continuer',
            'select_required_error' => 'Merci de choisir un créneau.',
            'no_slot_heading' => 'Aucune disponibilité ce mois-ci',
            'month_previous_label' => 'Mois précédent',
            'month_next_label' => 'Mois suivant',
            'month_hint' => 'Utilisez les flèches pour voir les mois suivants.',
            'pick_a_day_hint' => 'Choisissez une date pour voir les heures disponibles.',
            'kept_choice_prefix' => 'Créneau retenu : ',
            'callback_hint' => "Vous préférez qu'on vous rappelle ? Nous vous proposons une date par e-mail, sans engagement.",
            'callback_button' => 'Être rappelé',
            'load_error' => 'Impossible de vérifier les disponibilités pour le moment.',
            'retry_button' => 'Réessayer',
            'morning_label' => 'Matin',
            'afternoon_label' => 'Après-midi',
            'evening_label' => 'Soir',
            'workshop_slot_prefix' => 'Dépôt ',
            'workshop_slot_reprise' => ' · reprise ~',
        ],
        'recap' => [
            'title' => 'Vérifiez votre rendez-vous',
            'discount_label' => 'Remise groupée',
            'total_label' => 'Total TVAC',
            'promo_label' => 'Code promo',
            'promo_button' => 'Appliquer le code',
            'cancellation_reassurance' => 'Annulation sans frais jusqu\'à 24 h avant. Vous payez après l\'intervention.',
            'confirm_button' => 'Confirmer mon rendez-vous',
            'slot_taken_error' => "Ce créneau vient d'être réservé. Merci d'en choisir un autre.",
            'quote_title' => 'Votre demande de devis',
            'quote_button' => 'Envoyer ma demande de devis',
            'quote_reassurance' => 'Gratuit et sans engagement · réponse personnelle sous 24 h ouvrées.',
            'quote_total_label' => 'Estimation TVAC',
            'when_label' => 'Quand',
            'where_label' => 'Où',
            'who_label' => 'Vos coordonnées',
            'date_to_agree' => 'Date à convenir avec vous',
            'arrival_window_prefix' => 'Arrivée entre ',
            'arrival_window_and' => ' et ',
            'workshop_pickup_prefix' => 'Reprise vers ',
            'promo_toggle' => "J'ai un code promo",
            'edit_link' => 'Modifier',
        ],
        'done' => [
            'title' => "C'est réservé !",
            'message_prefix' => 'Votre demande ',
            'message_suffix' => ' est bien enregistrée.',
            'subtext' => "Vous recevez un email de confirmation. Vous payez après l'intervention.",
            'pending_subtext' => "Nous revenons vers vous très vite avec une proposition de date. Vous payez après l'intervention.",
            'contact_prefix' => 'Une question ? Appelez-nous au ',
            'contact_fallback_phone' => '+32 (0)4 55 13 84 19',
            'restart_button' => 'Réserver une autre prestation',
            'quote_title' => 'Demande envoyée !',
            'quote_subtext' => 'Nous revenons vers vous sous 24 h ouvrées avec votre devis. Aucun paiement en ligne.',
        ],
        'shared' => [
            'loading' => 'Chargement…',
            'generic_error' => 'Une erreur est survenue.',
            'field_required' => 'Ce champ est nécessaire.',
            'email_invalid' => 'Cette adresse e-mail semble incorrecte.',
            'phone_invalid' => 'Ce numéro semble incomplet.',
            'fix_fields' => 'Merci de corriger les champs signalés.',
            'out_of_zone_message' => "Nous n'intervenons pas encore automatiquement à cette adresse. Contactez-nous pour un devis sur mesure :",
            'out_of_zone_fallback' => 'Contactez-nous depuis notre site.',
            'step_prefix' => 'Étape',
            'trust_rating' => '4,9/5 · 162 avis Google',
            'trust_travel' => 'Déplacement offert',
            'trust_payment' => 'Paiement après la prestation',
            'price_eyebrow' => 'Votre prix tout compris',
            'price_note' => 'TVA comprise · déplacement offert · paiement après la prestation',
            'from_prefix' => 'dès ',
            'on_quote' => 'Sur devis',
            'help_prefix' => 'Une question ? ',
            'whatsapp_label' => 'WhatsApp',
            'review_quote' => 'Exceptionnel et professionnel ! Absolument rien à redire.',
            'review_author' => 'France Degryse · avis Google',
            'eyebrow_where' => 'Réservation en ligne · 2 minutes',
            'mode_onsite' => 'À domicile',
            'mode_workshop' => "À l'atelier de Visé",
        ],
    ];

    /**
     * @return array<string, array<string, string>>
     */
    public static function resolve(Database $db): array
    {
        $raw = $db->scalar("SELECT `value` FROM settings WHERE `key` = 'widget.tunnel_texts'");
        $stored = $raw !== null ? (json_decode((string) $raw, true) ?: []) : [];
        if (!is_array($stored)) {
            $stored = [];
        }

        return array_replace_recursive(self::DEFAULTS, $stored);
    }
}
