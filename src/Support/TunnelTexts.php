<?php

declare(strict_types=1);

namespace Keepnew\Support;

use Keepnew\Core\Database;

/**
 * Textes fixes des étapes du tunnel public (public/widget.js), éditables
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
            'title' => 'Bonjour ! Où pouvons-nous intervenir ?',
            'subtitle' => 'Deux minutes pour réserver. Nous nous occupons du reste.',
            'hero_badge' => '✦ Entreprise familiale liégeoise',
            'hero_alt' => 'Un technicien Keepnew nettoie un canapé chez un client',
            'onsite_title' => 'Chez moi',
            'onsite_subtitle' => 'Nous venons à votre adresse. Déplacement offert.',
            'workshop_title' => "À l'atelier de Visé",
            'workshop_subtitle' => 'Vous déposez le véhicule. Moins cher pour les voitures.',
            'postal_label' => 'Votre code postal',
            'postal_placeholder' => 'Ex. 4000',
            'continue_button' => 'Voir les prestations',
            'choose_hint' => 'Choisissez un lieu pour continuer',
            'postal_hint' => 'Indiquez votre code postal pour continuer',
            'zone_ok' => 'Nous intervenons chez vous, déplacement offert.',
            'locality_label' => 'Votre localité',
            'out_of_zone_title' => 'Nous ne venons pas encore à cette adresse.',
            'out_of_zone_workshop_button' => "Choisir l'atelier de Visé",
            'trust_price' => 'Prix ferme et sans surprise',
            'trust_payment' => "Vous payez seulement après l'intervention",
            'zone_check_error' => 'Impossible de vérifier votre zone pour le moment.',
        ],
        'what' => [
            'title' => 'Que souhaitez-vous nettoyer ?',
            'back_link' => '← Toutes les catégories',
            'edit_link' => 'Modifier',
            'in_cart_label' => '✓ dans le panier',
            'cart_button' => 'Voir mon panier',
        ],
        'details' => [
            'title' => 'Configurez votre prestation',
            'variants_heading' => 'Votre modèle',
            'extras_heading' => 'Options',
            'price_reassurance' => 'Prix ferme. Aucun supplément le jour de l\'intervention.',
            'add_to_cart_button' => 'Ajouter au panier',
            'footer_label' => 'Cette prestation',
            'unavailable_mode_error' => 'Indisponible dans ce mode.',
            'add_to_cart_error' => 'Impossible d\'ajouter cette prestation au panier.',
            'quote_reassurance' => 'Prix indicatif, confirmé dans votre devis gratuit et sans engagement.',
        ],
        'utilities' => [
            'yes_button' => 'Oui, j\'ai les deux',
            'no_button' => 'Non, il me manque l\'un ou l\'autre',
            'tap_label' => 'Un robinet',
            'socket_label' => 'Une prise électrique',
            'workshop_title' => 'Venez plutôt à notre atelier',
            'workshop_suffix' => ' à l\'atelier',
            'workshop_same' => 'Même nettoyage. Vous déposez le véhicule et le reprenez une fois prêt.',
            'workshop_button' => 'Passer à l\'atelier',
            'finally_button' => 'J\'ai finalement les deux',
            'skip_button' => 'Ne pas ajouter ce nettoyage',
            'remove_button' => 'Retirer ce nettoyage',
            'skipped_notice' => 'Le nettoyage du véhicule n\'a pas été ajouté.',
            'added_workshop_suffix' => ' ajouté, à l\'atelier de Visé',
            'impossible_title' => 'Pas possible à domicile',
            'impossible_text' => 'Sans eau ni électricité, nous ne pouvons pas nettoyer ce véhicule chez vous, et cette prestation ne se fait pas à l\'atelier.',
            'prep_label' => 'À prévoir chez vous',
            'prep_title' => 'Un robinet et une prise électrique',
            'prep_text' => 'Près du véhicule. Sans eux, le nettoyage est impossible.',
            'two_places' => 'Deux lieux : vous choisirez un rendez-vous pour chacun.',
            'link_help' => 'Appelez-nous : nous trouvons une solution ensemble.',
        ],
        'cart' => [
            'title' => 'Votre panier',
            'added_suffix' => ' ajouté',
            'close_label' => 'Fermer le panier',
            'expired_notice' => 'Votre panier a expiré : vos prestations ont été retirées.',
            'open_label' => 'Ouvrir le panier',
            'footnote' => "Déplacement offert · vous payez après l'intervention",
            'remove_label' => 'Retirer',
            'empty_message' => 'Votre panier est vide. Ajoutez une prestation pour commencer.',
            'empty_button' => 'Choisir une prestation',
            'discount_label' => 'Remise groupée',
            'total_label' => 'Total TVAC',
            'add_another_button' => 'Ajouter une autre prestation',
            'multi_hint' => '−{percent} % sur la 2ᵉ prestation et les suivantes',
            'checkout_button' => 'Choisir mon rendez-vous',
            'checkout_quote_button' => 'Demander mon devis',
            'quote_notice' => 'Votre sélection contient une prestation sur devis : nous confirmons le prix et la date avec vous, avant toute intervention.',
        ],
        'intake' => [
            'title' => 'Quelques précisions',
            'reassurance' => "Si l'état diffère, on vous prévient avant de commencer. Vous restez libre de refuser.",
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
            'continue_button' => 'Continuer',
            'consent_error' => 'Merci d\'accepter les conditions pour continuer.',
            'continue_quote_button' => 'Vérifier ma demande',
        ],
        'slot' => [
            'title' => 'Votre rendez-vous',
            'duration_prefix' => 'durée estimée ',
            'empty_onsite' => 'Aucun créneau à domicile ce mois-ci.',
            'empty_workshop' => 'Aucun créneau atelier ce mois-ci.',
            'onsite_heading' => 'À domicile',
            'workshop_heading' => "À l'atelier",
            'continue_button' => 'Continuer',
            'select_required_error' => 'Merci de choisir un créneau.',
            'no_slot_heading' => 'Aucune disponibilité ce mois-ci',
            'month_previous_label' => 'Mois précédent',
            'month_next_label' => 'Mois suivant',
            'month_hint' => 'Utilisez les flèches pour voir les mois suivants.',
            'kept_choice_prefix' => 'Créneau retenu : ',
            'choice_expired' => "Le créneau que vous aviez choisi n'est plus disponible. Choisissez-en un autre.",
            'callback_hint' => 'Aucun créneau ne vous convient ? Laissez votre demande, nous vous appelons pour fixer une date ensemble.',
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
            'callback_button' => 'Envoyer ma demande',
            'slot_taken_error' => "Ce créneau vient d'être réservé. Merci d'en choisir un autre.",
            'quote_title' => 'Votre demande de devis',
            'quote_button' => 'Envoyer ma demande de devis',
            'quote_reassurance' => 'Gratuit et sans engagement · réponse personnelle sous 24 h ouvrées.',
            'quote_total_label' => 'Estimation TVAC',
            'when_label' => 'Quand',
            'where_label' => 'Où',
            'who_label' => 'Vos coordonnées',
            'date_to_agree' => 'Date à convenir avec vous',
            'en_route_sms' => 'Vous recevrez un SMS quand le technicien partira chez vous.',
            'workshop_pickup_prefix' => 'Reprise vers ',
            'promo_toggle' => "J'ai un code promo",
            'edit_link' => 'Modifier',
        ],
        'done' => [
            'title' => 'C\'est confirmé !',
            'message_prefix' => 'Référence ',
            'message_suffix' => '. Un e-mail de confirmation vient de partir.',
            'subtext' => "Vous recevez un email de confirmation. Vous payez après l'intervention.",
            'pending_subtext' => "Nous vous appelons très vite pour fixer une date ensemble. Vous payez après l'intervention.",
            'contact_prefix' => 'Une question ? Appelez-nous au ',
            'contact_fallback_phone' => '+32 (0)4 55 13 84 19',
            'restart_button' => 'Réserver une autre prestation',
            'quote_title' => 'Demande envoyée !',
            'quote_subtext' => 'Nous revenons vers vous sous 24 h ouvrées avec votre devis. Aucun paiement en ligne.',
            'when_label' => 'Quand',
            'where_label' => 'Où',
            'what_label' => 'Quoi',
            'pay_label' => 'À payer après l\'intervention',
            'agenda_button' => 'Ajouter à mon agenda',
            'agenda_hint' => 'Apple, Google, Outlook',
            'manage_button' => 'Gérer mon rendez-vous',
            'manage_hint' => 'Déplacer ou annuler en 2 clics',
            'next_title' => 'Et maintenant ?',
            'next_now_title' => 'Maintenant',
            'next_now_text' => 'E-mail de confirmation avec tous les détails et le lien pour gérer votre rendez-vous.',
            'next_eve_title' => 'La veille',
            'next_eve_text' => 'SMS de rappel.',
            'next_day_title' => 'Le jour J',
            'next_day_text' => 'SMS quand votre technicien est en route.',
            'next_day_workshop_text' => 'Vous déposez votre véhicule à l\'atelier.',
            'next_after_title' => 'Après l\'intervention',
            'next_after_text' => 'Vous payez sur place : QR code, virement ou cash.',
            'prep_title' => 'Pour préparer notre venue',
            'social_title' => 'En attendant, suivez nos aventures !',
            'social_text' => 'Des avant/après, des conseils d\'entretien et les coulisses de l\'équipe.',
            'home_button' => 'Retour au site',
            'quote_next_title' => 'La suite, étape par étape',
            'quote_step1_title' => 'Maintenant',
            'quote_step1_text' => 'E-mail récapitulatif de votre demande.',
            'quote_step2_title' => 'Nous étudions votre demande',
            'quote_step2_text' => 'Si besoin, nous vous appelons pour une précision.',
            'quote_step3_title' => 'Vous recevez votre devis',
            'quote_step3_text' => 'Par e-mail. Vous l\'acceptez en un clic, sans engagement avant.',
            'quote_step4_title' => 'On fixe la date ensemble',
            'quote_step4_text' => 'Puis e-mail et SMS de confirmation, comme pour un rendez-vous.',
        ],
        'link' => [
            'header_label' => 'Votre rendez-vous',
            'greeting' => 'Bonjour',
            'title' => 'Choisissez votre rendez-vous',
            'subtitle' => "Votre prestation est prête. Il ne reste qu'à choisir le jour et l'heure.",
            'summary_heading' => 'Votre prestation',
            'confirm_button' => 'Confirmer ce rendez-vous',
            'select_hint' => 'Choisissez un jour et une heure',
            'no_slot' => 'Aucun créneau libre sur cette période. Appelez-nous, nous trouvons une date ensemble.',
            'taken_error' => "Ce créneau vient d'être réservé. Choisissez-en un autre.",
            'done_title' => "C'est confirmé !",
            'done_text' => "Vous recevez la confirmation par e-mail. Vous payez après l'intervention.",
            'already_title' => 'Votre rendez-vous est déjà fixé',
            'manage_button' => 'Voir ou modifier mon rendez-vous',
            'cancelled_title' => 'Cette prestation a été annulée',
            'invalid_title' => "Ce lien n'est plus valable",
            'invalid_text' => 'Appelez-nous, nous vous aidons à fixer une date.',
        ],
        'shared' => [
            'loading' => 'Chargement…',
            'resume_welcome' => 'Bon retour ! Votre panier :',
            'resume_view' => 'Voir',
            'generic_error' => 'Une erreur est survenue.',
            'cart_start_error' => 'Impossible de continuer pour le moment. Réessayez dans un instant ou appelez-nous au +32 (0)4 55 13 84 19.',
            'field_required' => 'Ce champ est nécessaire.',
            'email_invalid' => 'Cette adresse e-mail semble incorrecte.',
            'phone_invalid' => 'Ce numéro semble incomplet.',
            'fix_fields' => 'Merci de corriger les champs signalés.',
            'out_of_zone_message' => "Nous n'intervenons pas encore automatiquement à cette adresse. Contactez-nous pour un devis sur mesure :",
            'out_of_zone_fallback' => 'Contactez-nous depuis notre site.',
            'step_prefix' => 'Étape',
            'trust_rating' => '4,9/5 · 162 avis Google',
            'back_label' => 'Étape précédente',
            'exit_label' => 'Quitter et revenir au site',
            'step_of' => 'sur',
            'from_prefix' => 'dès ',
            'on_quote' => 'Sur devis',
            'help_prefix' => 'Une question ? ',
            'whatsapp_label' => 'WhatsApp',
            'review_quote' => 'Exceptionnel et professionnel ! Absolument rien à redire.',
            'review_author' => 'France Degryse · avis Google',
            'mode_onsite' => 'À domicile',
            'mode_workshop' => "À l'atelier de Visé",
        ],
    ];

    /**
     * Anciens textes par défaut remplacés depuis (refonte du formulaire,
     * décembre 2026). L'écran d'édition enregistrait TOUS les champs, défauts
     * compris : une valeur stockée identique à l'ancien défaut n'est pas un
     * choix de l'équipe, elle laisse donc place au nouveau défaut.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const RETIRED = [
        'where' => [
            'title' => ["À domicile ou à l'atelier ?", 'Où souhaitez-vous être nettoyé ?'],
            'onsite_title' => ["Je veux qu'on vienne chez moi"],
            'onsite_subtitle' => ['Un technicien vient chez vous. Déplacement offert.', 'Un technicien se déplace à votre adresse.'],
            'workshop_title' => ["Je viens à l'atelier"],
            'workshop_subtitle' => ['À notre atelier de Visé. Moins cher pour les véhicules.', 'Vous déposez, nous nettoyons. Souvent moins cher.'],
            'continue_button' => ['Continuer'],
        ],
        'what' => ['back_link' => ['← Revenir'], 'title' => ['Quelle prestation ?']],
        'cart' => ['title' => ['Votre sélection', 'Votre devis'], 'checkout_button' => ['Finaliser ma réservation']],
        'contact' => [
            'continue_button' => ['Choisir un créneau'],
            'email_label' => ['Email'],
            'privacy_reassurance' => ['Vos données servent uniquement à organiser votre rendez-vous. Conservées le temps légal. Voir notre politique de confidentialité.'],
        ],
        'slot' => [
            'title' => ['Choisissez votre créneau'],
            'empty_onsite' => ['Aucun créneau à domicile disponible sur la période.'],
            'empty_workshop' => ['Aucun créneau atelier disponible sur la période.'],
            'no_slot_heading' => ['Aucune disponibilité sur cette période'],
        ],
        'recap' => ['title' => ['Récapitulatif'], 'confirm_button' => ['Confirmer la demande']],
        'done' => [
            'title' => ["C'est confirmé", "C'est réservé !"],
            'contact_fallback_phone' => ['+32 4 000 00 00'],
            'message_prefix' => ['Votre demande'],
            'message_suffix' => ['est bien enregistrée.'],
        ],
    ];

    /**
     * @return array<string, array<string, string>>
     */
    public static function resolve(Database $db): array
    {
        $raw = $db->scalar("SELECT `value` FROM settings WHERE `key` = 'widget.tunnel_texts'");
        $stored = $raw !== null ? (json_decode((string) $raw, true) ?: []) : [];

        return self::merge(is_array($stored) ? $stored : []);
    }

    /**
     * Textes stockés + défauts : les anciens défauts et les valeurs égales au
     * défaut actuel sont ignorés.
     *
     * @param array<mixed> $stored
     * @return array<string, array<string, string>>
     */
    public static function merge(array $stored): array
    {
        foreach (self::RETIRED as $step => $keys) {
            foreach ($keys as $key => $olds) {
                $value = $stored[$step][$key] ?? null;
                if (is_string($value) && in_array(trim($value), $olds, true)) {
                    unset($stored[$step][$key]);
                }
            }
        }
        // Valeurs identiques au défaut aux espaces près (l'ancien écran
        // d'admin enregistrait tout, espaces de bord retirés) : le défaut
        // reprend la main. Les autres retrouvent les espaces de bord du défaut.
        foreach ($stored as $step => $keys) {
            if (!is_array($keys)) {
                unset($stored[$step]);
                continue;
            }
            foreach ($keys as $key => $value) {
                $default = self::DEFAULTS[$step][$key] ?? null;
                if ($default === null || !is_string($value)) {
                    continue;
                }
                if (trim($value) === trim($default)) {
                    unset($stored[$step][$key]);
                } else {
                    $stored[$step][$key] = self::padLike($value, $default);
                }
            }
        }

        return array_replace_recursive(self::DEFAULTS, $stored);
    }

    /**
     * Ce qu'il faut stocker : seulement ce qui diffère du texte par défaut,
     * pour qu'une évolution future des défauts s'applique d'elle-même.
     *
     * @param array<string, array<string, string>> $submitted
     * @return array<string, array<string, string>>
     */
    public static function overrides(array $submitted): array
    {
        $out = [];
        foreach ($submitted as $step => $keys) {
            foreach ($keys as $key => $value) {
                $default = self::DEFAULTS[$step][$key] ?? null;
                if ($default === null || trim($value) === '' || trim($value) === trim($default)) {
                    continue;
                }
                $out[$step][$key] = self::padLike($value, $default);
            }
        }

        return $out;
    }

    /**
     * Certains textes sont des morceaux de phrase (« Votre demande » + n°) :
     * le formulaire d'admin retire les espaces de bord, on remet ceux du défaut.
     */
    private static function padLike(string $value, string $default): string
    {
        $value = trim($value);
        $lead = strlen($default) - strlen(ltrim($default));
        $tail = strlen($default) - strlen(rtrim($default));

        return substr($default, 0, $lead) . $value . ($tail > 0 ? substr($default, -$tail) : '');
    }

    /** Image livrée avec l'application, tant qu'aucune autre n'est envoyée. */
    public const HERO_DEFAULT = '/assets/formulaire-accueil.jpg';

    /** Chemin enregistré (relatif à public/uploads), ou '' pour l'image d'origine. */
    public static function heroImagePath(Database $db): string
    {
        return trim((string) $db->scalar("SELECT `value` FROM settings WHERE `key` = 'widget.hero_image'"));
    }

    /** Adresse de l'image, relative à la racine du site. */
    public static function heroImageUrl(Database $db): string
    {
        $path = self::heroImagePath($db);

        return $path === '' ? self::HERO_DEFAULT : '/uploads/' . ltrim($path, '/');
    }
}
