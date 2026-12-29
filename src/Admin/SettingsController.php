<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Core\Csrf;
use Keepnew\Core\Database;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Core\View;
use Keepnew\Invoice\FullInvoiceRule;
use Keepnew\Receipts\ReceiptJournal;

/**
 * Réglages de l'application.
 *
 * La page n'exposait que six champs alors que la table `settings` en compte
 * vingt-neuf : changer le taux de TVA, la remise groupée, le seuil de facture
 * simplifiée ou même la raison sociale qui figure sur les factures imposait
 * d'ouvrir phpMyAdmin. Sans git en production, c'est disproportionné pour un
 * pourcentage de remise.
 *
 * Les champs sont décrits ici une fois (clé, libellé, unité, bornes) et la vue
 * se contente de les rendre : ajouter un réglage, c'est ajouter une ligne.
 *
 * Deux principes :
 *
 * 1. ON N'EXPOSE QUE CE QUI AGIT. Dix clés de la table ne sont lues par aucun
 *    code (`display.timezone`, les quatre `geo.*` autres que la clé ORS,
 *    `booking.default_mode`, `booking.auto_advance`,
 *    `badge.most_requested_min_volume`). Les afficher ferait croire qu'on les
 *    règle — le même piège que le champ « Icône » de la fiche catégorie. Elles
 *    restent en base, invisibles, jusqu'à ce qu'un code les lise.
 * 2. ON PARLE LA LANGUE DU MÉTIER, pas celle de la base : un taux de TVA se
 *    saisit en pour cent et non en points de base, un seuil de facture en
 *    euros et non en centimes. La conversion est faite ici.
 */
final class SettingsController
{
    /**
     * Description des réglages exposés.
     *
     * type : text | url | email | int | money | percent | textarea | secret | image | date
     *        | services (cases à cocher, enregistrées dans la fiche des services)
     * `min`/`max` bornent les entiers ; `suffix` est l'unité affichée.
     *
     * @var list<array{page:string, section:string, key:string, name:string, label:string, type:string, help?:string, min?:int, max?:int, suffix?:string, default?:string, options?:array<string,string>}>
     */
    private const FIELDS = [
        // ===== Entreprise =====
        ['page' => 'entreprise', 'section' => 'Votre entreprise', 'key' => 'company.name', 'name' => 'company_name', 'label' => 'Raison sociale', 'type' => 'text',
            'help' => 'Sur les factures et dans les e-mails.'],
        ['page' => 'entreprise', 'section' => 'Votre entreprise', 'key' => 'company.vat', 'name' => 'company_vat', 'label' => 'Numéro de TVA', 'type' => 'text',
            'help' => 'BE suivi de 10 chiffres.'],
        ['page' => 'entreprise', 'section' => 'Votre entreprise', 'key' => 'company.address', 'name' => 'company_address', 'label' => 'Adresse du siège', 'type' => 'textarea',
            'help' => 'Imprimée en haut des factures. Ex. Rue de la Station 12, 4600 Visé.'],
        ['page' => 'entreprise', 'section' => 'Votre entreprise', 'key' => 'company.phone', 'name' => 'company_phone', 'label' => 'Téléphone', 'type' => 'text',
            'help' => 'Donné au client à la fin de la réservation et dans les e-mails.'],
        ['page' => 'entreprise', 'section' => 'Votre entreprise', 'key' => 'company.email', 'name' => 'company_email', 'label' => 'E-mail', 'type' => 'email',
            'help' => 'Adresse de réponse des e-mails envoyés aux clients.'],
        ['page' => 'entreprise', 'section' => 'Nouvelles demandes', 'key' => 'request.team_alert', 'name' => 'request_team_alert', 'label' => 'Prévenir l\'équipe par e-mail', 'type' => 'select', 'min' => 0, 'max' => 1, 'default' => '1',
            'options' => ['1' => 'Oui', '0' => 'Non'],
            'help' => 'Un e-mail « Nouvelle demande » à chaque demande de devis, de rappel ou message reçu du site, avec le devis déjà prérempli.'],
        ['page' => 'entreprise', 'section' => 'Nouvelles demandes', 'key' => 'request.team_email', 'name' => 'request_team_email', 'label' => 'Adresse de l\'équipe', 'type' => 'email',
            'help' => 'Vide : l\'e-mail de l\'entreprise ci-dessus.'],
        ['page' => 'entreprise', 'section' => 'Paiement sur place', 'key' => 'company.iban', 'name' => 'company_iban', 'label' => 'IBAN', 'type' => 'iban',
            'help' => 'Pour le QR code que le technicien montre au client. Ex. BE68 5390 0754 7034.'],
        ['page' => 'entreprise', 'section' => 'Paiement sur place', 'key' => 'company.bic', 'name' => 'company_bic', 'label' => 'BIC', 'type' => 'text',
            'help' => 'Facultatif pour un compte belge. Ex. GKCCBEBB.'],
        ['page' => 'entreprise', 'section' => 'Liens montrés au client', 'key' => 'company.booking_page_url', 'name' => 'company_booking_page_url', 'label' => 'Page de réservation', 'type' => 'url',
            'help' => 'La page de votre site qui contient le formulaire. Indispensable pour la relance de panier et le lien « choisir mon créneau ».'],
        ['page' => 'entreprise', 'section' => 'Liens montrés au client', 'key' => 'company.terms_url', 'name' => 'company_terms_url', 'label' => 'Conditions générales', 'type' => 'url',
            'help' => 'Ouvertes depuis la case à cocher du formulaire.'],
        ['page' => 'entreprise', 'section' => 'Liens montrés au client', 'key' => 'company.review_url', 'name' => 'company_review_url', 'label' => 'Page pour laisser un avis', 'type' => 'url',
            'help' => 'Envoyée dans le message « demande d\'avis » après la prestation.'],
        // Réservé aux clients « Ravi » (migration 033, SatisfactionService::HOURS).
        ['page' => 'entreprise', 'section' => 'Demande d\'avis aux clients ravis', 'key' => 'review.before_hour', 'name' => 'review_before_hour', 'label' => 'Le soir même si terminé avant', 'type' => 'select', 'min' => 10, 'max' => 16, 'default' => '13',
            'options' => ['10' => '10 h', '11' => '11 h', '12' => '12 h', '13' => '13 h', '14' => '14 h', '15' => '15 h', '16' => '16 h'],
            'help' => 'La demande d\'avis part seulement quand le technicien choisit « Ravi » à la fin. Plus tard dans la journée, elle attend le lendemain : le tissu a eu le temps de sécher.'],
        ['page' => 'entreprise', 'section' => 'Demande d\'avis aux clients ravis', 'key' => 'review.evening_hour', 'name' => 'review_evening_hour', 'label' => 'Envoi le soir même à', 'type' => 'select', 'min' => 17, 'max' => 21, 'default' => '19',
            'options' => ['17' => '17 h', '18' => '18 h', '19' => '19 h', '20' => '20 h', '21' => '21 h']],
        ['page' => 'entreprise', 'section' => 'Demande d\'avis aux clients ravis', 'key' => 'review.morning_hour', 'name' => 'review_morning_hour', 'label' => 'Envoi le lendemain à', 'type' => 'select', 'min' => 8, 'max' => 12, 'default' => '10',
            'options' => ['8' => '8 h', '9' => '9 h', '10' => '10 h', '11' => '11 h', '12' => '12 h']],
        ['page' => 'entreprise', 'section' => 'Liens montrés au client', 'key' => 'company.short_link_base', 'name' => 'company_short_link_base', 'label' => 'Domaine des liens courts (SMS)', 'type' => 'text',
            'help' => 'Ex. rdv.keepnew.be, un sous-domaine qui pointe vers cette application. Vide : l\'adresse de l\'application suivie de /r. Les e-mails sont signés « L\'équipe Keepnew ».'],

        ['page' => 'entreprise', 'section' => 'Écran de fin du formulaire', 'key' => 'company.instagram_url', 'name' => 'company_instagram_url', 'label' => 'Page Instagram', 'type' => 'url',
            'help' => 'Bouton « Instagram » après la réservation. Vide : pas de bouton.'],
        ['page' => 'entreprise', 'section' => 'Écran de fin du formulaire', 'key' => 'company.facebook_url', 'name' => 'company_facebook_url', 'label' => 'Page Facebook', 'type' => 'url',
            'help' => 'Bouton « Facebook » après la réservation. Vide : pas de bouton.'],
        ['page' => 'entreprise', 'section' => 'Écran de fin du formulaire', 'key' => \Keepnew\Social\InstagramFeed::KEY_TOKEN, 'name' => 'instagram_access_token', 'label' => 'Clé d\'accès Instagram', 'type' => 'secret',
            'help' => 'Affiche automatiquement vos 3 derniers posts Instagram (mis à jour toutes les 6 h). Sans clé, ce sont les photos ci-dessous.'],
        ['page' => 'entreprise', 'section' => 'Écran de fin du formulaire', 'key' => 'confirm.photo_1', 'name' => 'confirm_photo_1', 'label' => 'Photo avant/après 1', 'type' => 'image',
            'help' => 'Jusqu\'à 3 photos au-dessus des boutons des réseaux, si Instagram n\'est pas branché ou ne répond pas. JPG, PNG ou WebP.'],
        ['page' => 'entreprise', 'section' => 'Écran de fin du formulaire', 'key' => 'confirm.photo_2', 'name' => 'confirm_photo_2', 'label' => 'Photo avant/après 2', 'type' => 'image'],
        ['page' => 'entreprise', 'section' => 'Écran de fin du formulaire', 'key' => 'confirm.photo_3', 'name' => 'confirm_photo_3', 'label' => 'Photo avant/après 3', 'type' => 'image'],

        // ===== Réservation en ligne =====
        ['page' => 'reservation', 'section' => 'Quand peut-on réserver ?', 'key' => 'availability.horizon_days', 'name' => 'availability_horizon_days', 'label' => 'Réservation possible jusqu\'à', 'type' => 'int', 'min' => 7, 'max' => 365, 'suffix' => 'jours à l\'avance',
            'help' => 'Au-delà, le calendrier du formulaire est vide.'],
        ['page' => 'reservation', 'section' => 'Quand peut-on réserver ?', 'key' => 'availability.min_lead_hours', 'name' => 'availability_min_lead_hours', 'label' => 'Délai minimum avant une intervention', 'type' => 'int', 'min' => 0, 'max' => 720, 'suffix' => 'heures',
            'help' => 'Évite les réservations pour dans une heure.'],
        ['page' => 'reservation', 'section' => 'Quand peut-on réserver ?', 'key' => 'availability.slot_step_min', 'name' => 'availability_slot_step_min', 'label' => 'Heures proposées toutes les', 'type' => 'select', 'min' => 5, 'max' => 240,
            'options' => ['15' => '15 minutes', '30' => '30 minutes', '60' => '1 heure'],
            'help' => '30 minutes : 8:00, 8:30, 9:00…'],
        ['page' => 'reservation', 'section' => 'Quand peut-on réserver ?', 'key' => 'availability.setup_buffer_min', 'name' => 'availability_setup_buffer_min', 'label' => 'Temps ajouté à chaque rendez-vous', 'type' => 'int', 'min' => 0, 'max' => 240, 'suffix' => 'minutes',
            'help' => 'Pour s\'installer et ranger. Le client ne le voit pas.'],
        ['page' => 'reservation', 'section' => 'Quand peut-on réserver ?', 'key' => 'availability.max_job_duration_min', 'name' => 'availability_max_job_duration_min', 'label' => 'Durée maximale d\'un rendez-vous', 'type' => 'int', 'min' => 30, 'max' => 1440, 'suffix' => 'minutes',
            'help' => 'Au-delà, la commande est répartie sur plusieurs rendez-vous.'],
        ['page' => 'reservation', 'section' => 'Modification par le client', 'key' => 'booking.self_service_deadline_hours', 'name' => 'booking_self_service_deadline_hours', 'label' => 'Le client peut déplacer ou annuler jusqu\'à', 'type' => 'int', 'min' => 1, 'max' => 720, 'default' => '48', 'suffix' => 'heures avant',
            'help' => 'Avec le lien de son e-mail de confirmation. Plus tard, il doit vous appeler.'],
        ['page' => 'reservation', 'section' => 'Réservation en cours', 'key' => 'booking.hold_minutes', 'name' => 'booking_hold_minutes', 'label' => 'Créneau gardé pendant la réservation', 'type' => 'int', 'min' => 1, 'max' => 120, 'suffix' => 'minutes',
            'help' => 'Le temps que le client remplisse ses coordonnées, personne d\'autre ne peut prendre son créneau.'],
        ['page' => 'reservation', 'section' => 'Réservation en cours', 'key' => 'cart.expiry_days', 'name' => 'cart_expiry_days', 'label' => 'Panier abandonné effacé après', 'type' => 'int', 'min' => 1, 'max' => 90, 'suffix' => 'jours',
            'help' => 'Les coordonnées laissées sans réservation sont supprimées ensuite (RGPD).'],
        ['page' => 'reservation', 'section' => 'Abonnements', 'key' => 'subscription.low_threshold', 'name' => 'subscription_low_threshold', 'label' => 'E-mail « bientôt épuisé » quand il reste', 'type' => 'int', 'min' => 0, 'max' => 50, 'default' => '4', 'suffix' => 'nettoyages ou moins',
            'help' => 'Envoyé une seule fois par abonnement, avec un bouton pour renouveler. 0 = jamais.'],
        ['page' => 'reservation', 'section' => 'Trajets entre rendez-vous', 'key' => 'geo.ors_api_key', 'name' => 'geo_ors_api_key', 'label' => 'Clé OpenRouteService', 'type' => 'secret',
            'help' => 'Calcule le temps de route entre deux rendez-vous. Laisser vide garde la clé actuelle.'],
        ['page' => 'reservation', 'section' => 'Tests du formulaire', 'key' => \Keepnew\Security\AbuseGuard::WHITELIST_KEY, 'name' => 'security_test_whitelist', 'label' => 'Appareils et e-mails de test', 'type' => 'textarea',
            'help' => 'Une adresse IP ou un e-mail par ligne. Les réservations venant de ces adresses ne sont pas limitées (10 par jour par appareil, 3 par client, 20 secondes minimum). Les vrais clients restent protégés.'],

        // ===== Pointage des techniciens =====
        ['page' => 'pointage', 'section' => 'Pause de midi', 'key' => 'timeclock.min_break_min', 'name' => 'timeclock_min_break_min', 'label' => 'Pause minimum déduite', 'type' => 'int', 'min' => 0, 'max' => 120, 'default' => '30', 'suffix' => 'minutes',
            'help' => 'Si le technicien prend moins de pause (ou pas du tout), la différence est retirée de ses heures. 0 = rien n\'est retiré.'],
        ['page' => 'pointage', 'section' => 'Pause de midi', 'key' => 'timeclock.min_break_after_hours', 'name' => 'timeclock_min_break_after_hours', 'label' => 'Seulement pour les journées de plus de', 'type' => 'int', 'min' => 0, 'max' => 12, 'default' => '0', 'suffix' => 'heures',
            'help' => '0 = toutes les journées. Ex. 6 : une demi-journée de 4 h n\'a pas de pause retirée.'],
        ['page' => 'pointage', 'section' => 'Heures de contrat', 'key' => 'timeclock.tolerance_pct', 'name' => 'timeclock_tolerance_pct', 'label' => 'Tolérance autour des heures dues', 'type' => 'int', 'min' => 0, 'max' => 20, 'default' => '3', 'suffix' => '%',
            'help' => 'Dans Statistiques, « Au-dessus » ou « En dessous » au-delà de cet écart. Les heures par semaine (37 h) se changent sur la fiche de chaque technicien.'],

        // ===== Prix et facturation =====
        ['page' => 'prix', 'section' => 'Remise quand on réserve plusieurs services', 'key' => 'discount.multi_item_percent_bp', 'name' => 'discount_multi_item_percent', 'label' => 'Remise sur les prestations suivantes', 'type' => 'percent', 'suffix' => '%',
            'help' => 'La 1ʳᵉ prestation reste au plein tarif ; la remise s\'applique à chaque prestation suivante (chaque tapis ou canapé compte). Exemple : canapé 150 € + matelas 100 € = 150 + 90 €. 0 pour aucune remise.'],
        ['page' => 'prix', 'section' => 'Remise quand on réserve plusieurs services', 'key' => 'discount.multi_item_min_items', 'name' => 'discount_multi_item_min_items', 'label' => 'À partir de', 'type' => 'int', 'min' => 2, 'max' => 20, 'suffix' => 'services dans le panier'],
        ['page' => 'prix', 'section' => 'TVA', 'key' => 'finance.vat_rate_bp', 'name' => 'finance_vat_rate', 'label' => 'Taux de TVA', 'type' => 'percent', 'suffix' => '%',
            'help' => 'Appliqué à tout le catalogue. 21 % en Belgique pour ces prestations.'],
        ['page' => 'prix', 'section' => 'Ticket ou facture', 'key' => 'finance.simplified_invoice_max_cents', 'name' => 'finance_simplified_invoice_max', 'label' => 'Ticket pour un particulier en dessous de', 'type' => 'money', 'suffix' => '€ TVAC',
            'help' => 'À partir de ce montant : facture complète.'],
        ['page' => 'prix', 'section' => 'Ticket ou facture', 'key' => self::ALWAYS_INVOICE, 'name' => 'always_invoice', 'label' => 'Toujours une facture complète pour', 'type' => 'services',
            'help' => 'Un service coché dans une commande suffit : toute la commande passe en facture.'],
        ['page' => 'prix', 'section' => 'Journal des recettes', 'key' => ReceiptJournal::START_KEY, 'name' => 'receipts_start_date', 'label' => 'Tenu dans Accountable depuis le', 'type' => 'date',
            'help' => 'Les tickets émis avant restent dans le récap mensuel : rien n\'est compté deux fois.'],
        ['page' => 'prix', 'section' => 'Journal des recettes', 'key' => ReceiptJournal::HOUR_KEY, 'name' => 'receipts_reminder_hour', 'label' => 'Rappel du soir', 'type' => 'select', 'min' => 17, 'max' => 20, 'default' => '19',
            'options' => ['17' => '17:00', '18' => '18:00', '19' => '19:00', '20' => '20:00'],
            'help' => 'Sur le téléphone et dans la cloche. Chacun peut le couper dans « Mes notifications ».'],

        // — Comptabilité : Accountable et numérotation
        ['page' => 'comptabilite', 'section' => 'Envoi vers Accountable', 'key' => 'accountable.enabled', 'name' => 'accountable_enabled', 'label' => 'Envoyer les factures à Accountable', 'type' => 'select', 'min' => 0, 'max' => 1, 'default' => '0',
            'options' => ['0' => 'Non', '1' => 'Oui'],
            'help' => 'Chaque facture complète et chaque note de crédit part en PDF vers Accountable, dans « Factures à valider ». Une facture « sur facture » n\'est pas envoyée au client par Keepnew : vous l\'envoyez depuis Accountable. Les tickets restent dans Keepnew : leur total de chaque jour est dans Finances → Recettes.'],
        ['page' => 'comptabilite', 'section' => 'Envoi vers Accountable', 'key' => 'accountable.address', 'name' => 'accountable_address', 'label' => 'Adresse d\'import d\'Accountable', 'type' => 'email', 'default' => 'revenue@accountable.eu',
            'help' => 'L\'adresse qui reçoit vos factures de vente.'],
        ['page' => 'comptabilite', 'section' => 'Envoi vers Accountable', 'key' => 'accountable.from', 'name' => 'accountable_from', 'label' => 'Envoyé depuis', 'type' => 'email', 'default' => 'info@keepnew.be',
            'help' => 'Doit être l\'adresse avec laquelle vous vous connectez à Accountable, sinon la facture est ignorée. Les autres e-mails partent toujours de l\'adresse habituelle.'],
        ['page' => 'comptabilite', 'section' => 'Numérotation des factures', 'key' => 'finance.number_format_F', 'name' => 'finance_number_format_F', 'label' => 'Factures complètes', 'type' => 'numformat', 'default' => 'INV / {AAAA} / {00000}',
            'help' => '{AAAA} = l\'année, {00000} = le numéro sur 5 chiffres. Exemple : INV / 2027 / 00001. La numérotation repart à 1 chaque année. Ne changez le format qu\'en début d\'année.'],
        ['page' => 'comptabilite', 'section' => 'Numérotation des factures', 'key' => 'finance.number_format_T', 'name' => 'finance_number_format_T', 'label' => 'Tickets TVA', 'type' => 'numformat', 'default' => 'T{AAAA}-{00000}',
            'help' => 'Exemple : T2027-00001.'],
        ['page' => 'comptabilite', 'section' => 'Numérotation des factures', 'key' => 'finance.number_format_NC', 'name' => 'finance_number_format_NC', 'label' => 'Notes de crédit', 'type' => 'numformat', 'default' => 'NC{AAAA}-{00000}',
            'help' => 'Exemple : NC2027-00001.'],
    ];

    /** Pas une clé de la table settings : la case de chaque service (FullInvoiceRule). */
    private const ALWAYS_INVOICE = 'services.always_invoice';

    /** Rubriques gérées par cette page : slug → titre. */
    public const PAGES = [
        'entreprise' => 'Coordonnées et paiement',
        'reservation' => 'Réservation en ligne',
        'prix' => 'Prix et TVA',
        'comptabilite' => 'Comptabilité',
        'pointage' => 'Pointage',
    ];

    public function __construct(
        private readonly View $view,
        private readonly Session $session,
        private readonly Csrf $csrf,
        private readonly Database $db,
        // Photos publiques (public/uploads) des réglages de type « image ».
        private readonly ?\Keepnew\Support\ImageUpload $images = null,
        private readonly ?\Keepnew\Social\InstagramFeed $instagram = null,
    ) {
    }

    /**
     * GET /admin/reglages
     */
    public function index(Request $request): Response
    {
        $page = $this->page($request);
        $values = $this->currentValues();

        // Regroupe pour la vue en conservant l'ordre de déclaration.
        $sections = [];
        foreach ($this->fields($page) as $f) {
            // Valeur par défaut du code quand le réglage n'a jamais été saisi.
            $f['value'] = $this->toDisplay($f, $values[$f['key']] ?? ($f['default'] ?? ''));
            $f['is_set'] = ($values[$f['key']] ?? '') !== '';
            if ($f['key'] === \Keepnew\Security\AbuseGuard::WHITELIST_KEY) {
                $f['help'] .= ' Adresse IP de cet ordinateur en ce moment : ' . $request->ip() . '.';
            }
            if ($f['key'] === \Keepnew\Social\InstagramFeed::KEY_TOKEN && $this->instagram !== null) {
                $f['status'] = $this->instagram->status();
            }
            if ($f['type'] === 'services') {
                $f['services'] = FullInvoiceRule::services($this->db);
            }
            $sections[$f['section']][] = $f;
        }

        return $this->view->render('admin/settings/index', [
            'csrf' => $this->csrf->field(),
            'sections' => $sections,
            'page' => $page,
            'page_title' => self::PAGES[$page],
            'flash' => $this->session->pullFlash('settings_ok'),
            'error' => $this->session->pullFlash('settings_error'),
            'user_name' => $this->session->get('user_name'),
        ]);
    }

    /**
     * POST /admin/reglages
     */
    public function update(Request $request): Response
    {
        $page = $this->page($request);
        $back = '/admin/reglages' . ($page === 'entreprise' ? '' : '/' . $page);
        $errors = [];
        $toWrite = [];
        $services = null;

        // Seuls les champs de la rubrique affichée sont envoyés : les autres
        // ne doivent surtout pas être écrasés par une valeur vide.
        foreach ($this->fields($page) as $f) {
            // Photo : retrait coché, nouveau fichier, ou on garde l'actuelle.
            if ($f['type'] === 'image') {
                if ($request->bool($f['name'] . '_remove')) {
                    $toWrite[$f['key']] = '';
                }
                $file = $request->file($f['name']);
                if ($file !== null && $this->images !== null) {
                    try {
                        $toWrite[$f['key']] = $this->images->store($file, 'confirmation');
                    } catch (\RuntimeException $ex) {
                        $errors[] = $f['label'] . ' : ' . $ex->getMessage();
                    }
                }
                continue;
            }
            if ($f['type'] === 'services') {
                $services = [
                    array_map('intval', $request->array($f['name'] . '_shown')),
                    array_map('intval', $request->array($f['name'])),
                ];
                continue;
            }
            $raw = trim($request->string($f['name']));

            // Un secret laissé vide n'efface pas la clé en place : sinon, tout
            // enregistrement de la page ferait perdre la clé API.
            if ($f['type'] === 'secret' && $raw === '') {
                continue;
            }
            // Un nombre laissé vide garde la valeur en place (ou celle du code)
            // au lieu de bloquer tout l'enregistrement de la page.
            if ($raw === '' && in_array($f['type'], ['int', 'money', 'percent', 'select', 'numformat'], true)) {
                continue;
            }

            $stored = $this->toStorage($f, $raw, $errors);
            if ($stored === null) {
                continue;
            }
            $toWrite[$f['key']] = $stored;
        }

        if ($errors !== []) {
            $this->session->flash('settings_error', implode(' ', $errors));

            return Response::redirect($back);
        }

        foreach ($toWrite as $key => $value) {
            $this->set($key, $value);
        }
        if ($services !== null) {
            FullInvoiceRule::save($this->db, ...$services);
        }

        // Nouvelle clé Instagram : on va chercher les posts tout de suite,
        // pour voir sans attendre si la clé fonctionne.
        $ok = 'Réglages enregistrés.';
        if (isset($toWrite[\Keepnew\Social\InstagramFeed::KEY_TOKEN]) && $this->instagram !== null) {
            $this->instagram->tokenSaved();
            $ig = $this->instagram->sync();
            if ($ig['error'] !== null) {
                $this->session->flash('settings_error', 'Réglages enregistrés, mais Instagram : ' . $ig['error']);

                return Response::redirect($back);
            }
            $ok .= " Instagram branché : {$ig['posts']} post(s) récupéré(s).";
        }

        $this->session->flash('settings_ok', $ok);

        return Response::redirect($back);
    }

    /**
     * @return array<string, string>
     */
    private function currentValues(): array
    {
        $keys = array_column(self::FIELDS, 'key');
        $rows = $this->db->select(
            'SELECT `key`, `value` FROM settings WHERE `key` IN (' . implode(',', array_fill(0, count($keys), '?')) . ')',
            $keys,
        );
        $values = [];
        foreach ($rows as $r) {
            $values[$r['key']] = (string) $r['value'];
        }

        return $values;
    }

    /**
     * Valeur stockée → valeur affichée dans le champ.
     *
     * @param array<string, mixed> $f
     */
    private function toDisplay(array $f, string $stored): string
    {
        return match ($f['type']) {
            // Points de base → pour cent : 2100 devient « 21 », 1050 « 10,5 ».
            'percent' => $stored === '' ? '' : rtrim(rtrim(number_format((int) $stored / 100, 2, ',', ''), '0'), ','),
            'money' => $stored === '' ? '' : number_format((int) $stored / 100, 2, ',', ''),
            // Un secret n'est jamais renvoyé au navigateur.
            'secret' => '',
            default => $stored,
        };
    }

    /**
     * Valeur saisie → valeur stockée. Renvoie null si le champ est à ignorer.
     *
     * @param array<string, mixed> $f
     * @param list<string> $errors
     */
    private function toStorage(array $f, string $raw, array &$errors): ?string
    {
        $num = static fn (string $v): float => (float) str_replace([' ', ','], ['', '.'], $v);

        switch ($f['type']) {
            case 'percent':
                $pct = $num($raw);
                if ($pct < 0 || $pct > 100) {
                    $errors[] = "« {$f['label']} » doit être compris entre 0 et 100 %.";

                    return null;
                }

                return (string) (int) round($pct * 100);

            case 'money':
                $eur = $num($raw);
                if ($eur < 0) {
                    $errors[] = "« {$f['label']} » ne peut pas être négatif.";

                    return null;
                }

                return (string) (int) round($eur * 100);

            case 'int':
                $n = (int) $num($raw);
                $min = $f['min'] ?? 0;
                $max = $f['max'] ?? PHP_INT_MAX;
                if ($n < $min || $n > $max) {
                    $errors[] = "« {$f['label']} » doit être compris entre {$min} et {$max}.";

                    return null;
                }

                return (string) $n;

            case 'url':
                if ($raw !== '' && !filter_var($raw, FILTER_VALIDATE_URL)) {
                    $errors[] = "« {$f['label']} » n'est pas une adresse valide.";

                    return null;
                }

                return $raw;

            case 'select':
                $n = (int) $num($raw);
                if ($n < ($f['min'] ?? 0) || $n > ($f['max'] ?? PHP_INT_MAX)) {
                    $errors[] = "« {$f['label']} » : valeur non valide.";

                    return null;
                }

                return (string) $n;

            case 'iban':
                $iban = strtoupper((string) preg_replace('/\s+/', '', $raw));
                if ($iban !== '' && !self::validIban($iban)) {
                    $errors[] = "« {$f['label']} » n'est pas un IBAN valide.";

                    return null;
                }

                return $iban;

            case 'date':
                $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
                if ($raw !== '' && ($d === false || $d->format('Y-m-d') !== $raw)) {
                    $errors[] = "« {$f['label']} » n'est pas une date valide.";

                    return null;
                }

                return $raw;

            case 'numformat':
                $raw = trim((string) preg_replace('/\s+/u', ' ', $raw));
                $why = \Keepnew\Invoice\InvoiceService::formatError($raw);
                if ($why !== null) {
                    $errors[] = "« {$f['label']} » : {$why}.";

                    return null;
                }

                return $raw;

            case 'email':
                if ($raw !== '' && !filter_var($raw, FILTER_VALIDATE_EMAIL)) {
                    $errors[] = "« {$f['label']} » n'est pas une adresse e-mail valide.";

                    return null;
                }

                return $raw;

            default:
                return $raw;
        }
    }

    /**
     * Contrôle modulo 97 de l'IBAN (ISO 13616).
     */
    private static function validIban(string $iban): bool
    {
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $iban)) {
            return false;
        }
        $moved = substr($iban, 4) . substr($iban, 0, 4);
        $digits = '';
        foreach (str_split($moved) as $ch) {
            $digits .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }
        $rest = 0;
        foreach (str_split($digits, 7) as $chunk) {
            $rest = (int) (($rest . $chunk)) % 97;
        }

        return $rest === 1;
    }

    /**
     * Les réglages d'une rubrique. Ceux de la migration 037 attendent qu'elle
     * soit importée.
     *
     * @return list<array<string, mixed>>
     */
    private function fields(string $page): array
    {
        $ready = ReceiptJournal::enabled($this->db) && FullInvoiceRule::enabled($this->db);

        return array_values(array_filter(self::FIELDS, static fn (array $f): bool => $f['page'] === $page
            && ($ready || !in_array($f['key'], [self::ALWAYS_INVOICE, ReceiptJournal::START_KEY, ReceiptJournal::HOUR_KEY], true))));
    }

    private function page(Request $request): string
    {
        $page = (string) ($request->attribute('page') ?? 'entreprise');
        if (!isset(self::PAGES[$page])) {
            throw new \Keepnew\Core\Exception\NotFoundException('Rubrique inconnue.');
        }

        return $page;
    }

    private function set(string $key, string $value): void
    {
        $exists = $this->db->scalar('SELECT `key` FROM settings WHERE `key` = :k', ['k' => $key]);
        if ($exists === null) {
            $label = '';
            foreach (self::FIELDS as $f) {
                if ($f['key'] === $key) {
                    $label = $f['label'];
                }
            }
            $this->db->insert('settings', ['key' => $key, 'value' => $value, 'group' => 'general', 'label' => $label]);

            return;
        }
        $this->db->run('UPDATE settings SET `value` = :v WHERE `key` = :k', ['v' => $value, 'k' => $key]);
    }
}
