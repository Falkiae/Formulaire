<?php
/**
 * Vue : textes fixes des 9 étapes du tunnel public (titres, sous-titres,
 * boutons, aide, erreurs). Édition libre, effet immédiat côté client dès
 * l'enregistrement — pas de cycle brouillon/publication.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
$texts = $data['texts'];

// Libellé humain + type de champ (text|textarea) pour chaque clé — texte
// long (aide/réassurance/messages) en textarea, le reste en input court.
$stepLabels = [
    'where' => '1. Lieu',
    'what' => '2. Prestation',
    'details' => '3. Configuration',
    'utilities' => 'Eau et électricité (véhicule à domicile)',
    'cart' => 'Panier (tiroir)',
    'slot' => '4. Rendez-vous',
    'contact' => '5. Coordonnées',
    'intake' => '5. Coordonnées : questions sur la prestation',
    'recap' => '6. Récapitulatif',
    'done' => 'Confirmation',
    'link' => 'Lien « choisissez votre rendez-vous » (prestation préparée par l\'équipe)',
    'shared' => 'Textes partagés',
];

$fieldMeta = [
    'where' => [
        'title' => ['Titre principal', 'text'],
        'subtitle' => ['Phrase sous le titre', 'text'],
        'hero_badge' => ['Étiquette posée sur la photo', 'text'],
        'hero_alt' => ['Description de la photo (lecteurs d\'écran)', 'text'],
        'onsite_title' => ['Titre du choix « domicile »', 'text'],
        'onsite_subtitle' => ['Sous-titre du choix « domicile »', 'text'],
        'workshop_title' => ['Titre du choix « atelier »', 'text'],
        'workshop_subtitle' => ['Sous-titre du choix « atelier »', 'text'],
        'postal_label' => ['Libellé du champ code postal', 'text'],
        'postal_placeholder' => ['Exemple affiché dans le champ code postal', 'text'],
        'continue_button' => ['Texte du bouton du bas', 'text'],
        'choose_hint' => ['Aide au-dessus du bouton grisé (aucun lieu choisi)', 'text'],
        'postal_hint' => ['Aide au-dessus du bouton grisé (code postal manquant)', 'text'],
        'zone_ok' => ['Message quand le code postal est desservi', 'text'],
        'locality_label' => ['Titre au-dessus des localités du code postal', 'text'],
        'out_of_zone_title' => ['Titre du message hors zone', 'text'],
        'out_of_zone_workshop_button' => ['Bouton hors zone vers l\'atelier', 'text'],
        'trust_price' => ['Engagement n° 1 (coche verte)', 'text'],
        'trust_payment' => ['Engagement n° 2 (coche verte)', 'text'],
        'zone_check_error' => ['Message si la vérification de zone échoue', 'textarea'],
    ],
    'what' => [
        'title' => ['Titre principal', 'text'],
        'back_link' => ['Lien de retour vers les catégories', 'text'],
        'edit_link' => ['Lien « Modifier » le lieu', 'text'],
        'in_cart_label' => ['Mention sur une catégorie déjà dans le panier', 'text'],
        'cart_button' => ['Bouton du bas quand le panier n\'est pas vide', 'text'],
    ],
    'details' => [
        'title' => ['Titre principal', 'text'],
        'variants_heading' => ['Titre de la section modèles/variantes', 'text'],
        'extras_heading' => ['Titre de la section options', 'text'],
        'price_reassurance' => ['Texte de réassurance sur le prix', 'textarea'],
        'add_to_cart_button' => ['Texte du bouton Ajouter au panier', 'text'],
        'footer_label' => ['Libellé du prix en bas (« Cette prestation »)', 'text'],
        'unavailable_mode_error' => ['Message si la prestation est indisponible dans ce mode', 'textarea'],
        'add_to_cart_error' => ["Message si l'ajout au panier échoue", 'textarea'],
    ],
    'cart' => [
        'title' => ['Titre principal', 'text'],
        'empty_message' => ['Message panier vide', 'textarea'],
        'empty_button' => ['Bouton panier vide', 'text'],
        'discount_label' => ['Libellé de la remise groupée', 'text'],
        'total_label' => ['Libellé du total', 'text'],
        'add_another_button' => ['Bouton Ajouter une autre prestation', 'text'],
        'multi_hint' => ['Mention de la remise sous ce bouton ({percent} = le pourcentage)', 'text'],
        'checkout_button' => ['Bouton principal du panier', 'text'],
        'footnote' => ['Phrase sous le total', 'text'],
    ],
    // La question, l'explication, la réponse au « non » et « À prévoir » se
    // modifient dans Services, sur la fiche du service.
    'utilities' => [
        'yes_button' => ['Bouton « Oui »', 'text'],
        'no_button' => ['Bouton « Non »', 'text'],
        'tap_label' => ['Première chose à fournir', 'text'],
        'socket_label' => ['Deuxième chose à fournir', 'text'],
        'workshop_title' => ['Après « Non » : titre de la carte atelier', 'text'],
        'workshop_suffix' => ['Suffixe après le nom du nettoyage, à l\'atelier', 'text'],
        'workshop_same' => ['Phrase de la carte atelier', 'text'],
        'workshop_button' => ['Bouton « Passer à l\'atelier »', 'text'],
        'finally_button' => ['Lien pour revenir à « Oui »', 'text'],
        'skip_button' => ['Bouton pour ne pas ajouter', 'text'],
        'remove_button' => ['Bouton pour retirer du panier', 'text'],
        'skipped_notice' => ['Message quand rien n\'est ajouté', 'text'],
        'added_workshop_suffix' => ['Fin du message d\'ajout, à l\'atelier', 'text'],
        'impossible_title' => ['Service sans atelier : titre', 'text'],
        'impossible_text' => ['Service sans atelier : explication', 'textarea'],
        'prep_label' => ['Récapitulatif : petit titre', 'text'],
        'prep_title' => ['Récapitulatif : titre', 'text'],
        'prep_text' => ['Récapitulatif : phrase', 'text'],
        'two_places' => ['Panier à deux lieux : message', 'text'],
        'link_help' => ['Lien envoyé au client : phrase après « Non »', 'text'],
    ],
    'intake' => [
        'title' => ['Titre principal', 'text'],
        'reassurance' => ['Texte de réassurance sous les questions', 'textarea'],
    ],
    'contact' => [
        'title' => ['Titre principal', 'text'],
        'first_name_label' => ['Libellé « Prénom »', 'text'],
        'last_name_label' => ['Libellé « Nom »', 'text'],
        'email_label' => ['Libellé « Email »', 'text'],
        'phone_label' => ['Libellé « Téléphone »', 'text'],
        'address_heading' => ["Titre de la section adresse", 'text'],
        'street_label' => ['Libellé « Rue »', 'text'],
        'number_label' => ['Libellé « Numéro »', 'text'],
        'postal_label' => ['Libellé « Code postal »', 'text'],
        'city_label' => ['Libellé « Ville »', 'text'],
        'privacy_reassurance' => ['Texte de confidentialité', 'textarea'],
        'consent_label' => ['Texte de la case à cocher CGV', 'textarea'],
        'continue_button' => ['Texte du bouton Choisir un créneau', 'text'],
        'consent_error' => ['Message si la case CGV non cochée', 'textarea'],
    ],
    'slot' => [
        'title' => ['Titre principal', 'text'],
        'empty_onsite' => ['Message si aucun créneau à domicile', 'textarea'],
        'empty_workshop' => ['Message si aucun créneau atelier', 'textarea'],
        'onsite_heading' => ['Titre de la section domicile', 'text'],
        'workshop_heading' => ['Titre de la section atelier', 'text'],
        'continue_button' => ['Texte du bouton Continuer', 'text'],
        'select_required_error' => ['Message si aucun créneau choisi', 'textarea'],
        'load_error' => ['Message si le chargement des disponibilités échoue', 'textarea'],
        'retry_button' => ['Bouton Réessayer', 'text'],
        'morning_label' => ['Libellé « Matin »', 'text'],
        'afternoon_label' => ['Libellé « Après-midi »', 'text'],
        'evening_label' => ['Libellé « Soir »', 'text'],
        'workshop_slot_prefix' => ['Texte avant l\'heure de dépôt (créneau atelier)', 'text'],
        'workshop_slot_reprise' => ['Texte avant l\'heure de reprise (créneau atelier)', 'text'],
    ],
    'recap' => [
        'title' => ['Titre principal', 'text'],
        'discount_label' => ['Libellé de la remise groupée', 'text'],
        'total_label' => ['Libellé du total', 'text'],
        'promo_label' => ['Libellé du code promo', 'text'],
        'promo_button' => ['Bouton Appliquer le code', 'text'],
        'cancellation_reassurance' => ["Texte de réassurance annulation/paiement", 'textarea'],
        'confirm_button' => ['Bouton Confirmer la demande', 'text'],
        'slot_taken_error' => ['Message si le créneau vient d\'être pris', 'textarea'],
    ],
    'done' => [
        'title' => ['Titre principal (le prénom est ajouté avant « ! »)', 'text'],
        'message_prefix' => ['Texte avant la référence', 'text'],
        'message_suffix' => ['Texte après la référence', 'text'],
        'subtext' => ['Sous-texte (email/paiement)', 'textarea'],
        'contact_prefix' => ['Texte avant le numéro de téléphone de contact', 'text'],
        'contact_fallback_phone' => ['Numéro affiché si aucun téléphone en Réglages', 'text'],
        'restart_button' => ['Bouton Réserver une autre prestation', 'text'],
        'when_label' => ['Libellé « Quand »', 'text'],
        'where_label' => ['Libellé « Où »', 'text'],
        'what_label' => ['Libellé « Quoi »', 'text'],
        'pay_label' => ['Libellé du montant', 'text'],
        'agenda_button' => ['Bouton agenda', 'text'],
        'agenda_hint' => ['Petit texte sous le bouton agenda', 'text'],
        'manage_button' => ['Bouton gérer le rendez-vous', 'text'],
        'manage_hint' => ['Petit texte sous le bouton gérer', 'text'],
        'next_title' => ['Titre « Et maintenant ? »', 'text'],
        'next_now_title' => ['Étape 1 : titre', 'text'],
        'next_now_text' => ['Étape 1 : texte', 'textarea'],
        'next_eve_title' => ['Étape 2 : titre', 'text'],
        'next_eve_text' => ['Étape 2 : texte', 'textarea'],
        'next_day_title' => ['Étape 3 : titre', 'text'],
        'next_day_text' => ['Étape 3 : texte (à domicile)', 'textarea'],
        'next_day_workshop_text' => ['Étape 3 : texte (atelier)', 'textarea'],
        'next_after_title' => ['Étape 4 : titre', 'text'],
        'next_after_text' => ['Étape 4 : texte', 'textarea'],
        'prep_title' => ['Titre des conseils de préparation', 'text'],
        'social_title' => ['Titre du bloc réseaux sociaux', 'text'],
        'social_text' => ['Texte du bloc réseaux sociaux', 'textarea'],
        'home_button' => ['Bouton retour au site', 'text'],
        'quote_next_title' => ['Devis : titre des étapes', 'text'],
        'quote_step1_title' => ['Devis étape 1 : titre', 'text'],
        'quote_step1_text' => ['Devis étape 1 : texte', 'textarea'],
        'quote_step2_title' => ['Devis étape 2 : titre', 'text'],
        'quote_step2_text' => ['Devis étape 2 : texte', 'textarea'],
        'quote_step3_title' => ['Devis étape 3 : titre', 'text'],
        'quote_step3_text' => ['Devis étape 3 : texte', 'textarea'],
        'quote_step4_title' => ['Devis étape 4 : titre', 'text'],
        'quote_step4_text' => ['Devis étape 4 : texte', 'textarea'],
    ],
    'link' => [
        'greeting' => ['Salutation (suivie du prénom)', 'text'],
        'title' => ['Titre', 'text'],
        'subtitle' => ['Phrase sous le titre', 'textarea'],
        'summary_heading' => ['Titre du récapitulatif', 'text'],
        'confirm_button' => ['Bouton de confirmation', 'text'],
        'select_hint' => ['Aide tant qu\'aucun créneau n\'est choisi', 'text'],
        'no_slot' => ['Message sans créneau libre', 'textarea'],
        'done_title' => ['Titre après confirmation', 'text'],
        'done_text' => ['Texte après confirmation', 'textarea'],
        'already_title' => ['Titre si la date est déjà fixée', 'text'],
        'manage_button' => ['Bouton vers « Gérer mon rendez-vous »', 'text'],
        'cancelled_title' => ['Titre si la prestation est annulée', 'text'],
        'invalid_title' => ['Titre si le lien est invalide', 'text'],
        'invalid_text' => ['Texte si le lien est invalide ou annulé', 'textarea'],
    ],
    'shared' => [
        'loading' => ['Texte de chargement', 'text'],
        'generic_error' => ['Message d\'erreur générique', 'text'],
        'cart_start_error' => ['Erreur au passage à l\'étape « Prestation »', 'text'],
        'out_of_zone_message' => ['Message hors zone de service', 'textarea'],
        'out_of_zone_fallback' => ['Repli si aucun contact configuré', 'text'],
    ],
];
?>
<!doctype html>
<html lang="fr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Textes du tunnel — Keepnew</title>
    <link rel="stylesheet" href="/assets/design-tokens.css">
    <link rel="stylesheet" href="/assets/admin.css">
</head>
<body>
    <?php include dirname(__DIR__) . '/_nav.php'; ?>

    <main class="kn-wrap">
        <p><a href="/admin/formulaire">← Formulaire</a></p>
        <?php if (!empty($data['flash'])): ?><p class="kn-alert kn-alert-ok"><?= $e($data['flash']) ?></p><?php endif; ?>

        <h1>Textes des étapes du tunnel</h1>
        <p class="kn-muted">
            Ces textes sont visibles immédiatement dans le tunnel de réservation dès l'enregistrement —
            laisser un champ vide revient au texte par défaut.
        </p>

        <form method="post" action="/admin/formulaire/textes" enctype="multipart/form-data">
            <?= $data['csrf'] ?>

            <section class="kn-card" style="margin-top:16px;">
                <h2>Photo du premier écran</h2>
                <p class="kn-muted">Affichée en haut de l'étape « Lieu ». Format paysage conseillé (au moins 1200 × 600 pixels), JPEG, PNG ou WebP.</p>
                <img src="<?= $e($data['hero_image']) ?>" alt="Photo actuelle du premier écran"
                     style="display:block;width:100%;max-width:420px;aspect-ratio:3/1;object-fit:cover;border-radius:10px;margin:10px 0;">
                <div class="kn-field">
                    <label for="hero_image">Remplacer la photo</label>
                    <input type="file" id="hero_image" name="hero_image" accept="image/jpeg,image/png,image/webp">
                </div>
                <?php if (!$data['hero_is_default']): ?>
                    <label class="kn-check"><input type="checkbox" name="hero_reset" value="1"> Revenir à la photo d'origine</label>
                <?php endif; ?>
            </section>

            <?php foreach (array_keys($stepLabels) as $step): ?>
                <?php $fields = $fieldMeta[$step] ?? null; if ($fields === null) { continue; } ?>
                <section class="kn-card" style="margin-top:16px;">
                    <details<?= $step === 'where' ? ' open' : '' ?>>
                        <summary><h2 style="display:inline;"><?= $e($stepLabels[$step] ?? $step) ?></h2></summary>
                        <div style="margin-top:12px;">
                            <?php foreach ($fields as $key => [$label, $type]): ?>
                                <div class="kn-field">
                                    <label for="<?= $step ?>__<?= $key ?>"><?= $e($label) ?></label>
                                    <?php if ($type === 'textarea'): ?>
                                        <textarea id="<?= $step ?>__<?= $key ?>" name="<?= $step ?>__<?= $key ?>" rows="2"
                                                  style="width:100%;padding:8px;border:1px solid var(--kn-line);border-radius:4px;font:inherit;"><?= $e($texts[$step][$key] ?? '') ?></textarea>
                                    <?php else: ?>
                                        <input type="text" id="<?= $step ?>__<?= $key ?>" name="<?= $step ?>__<?= $key ?>"
                                               value="<?= $e($texts[$step][$key] ?? '') ?>" style="width:100%;">
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </details>
                </section>
            <?php endforeach; ?>

            <button type="submit" class="kn-btn kn-btn-primary" style="margin-top:16px;">Enregistrer</button>
        </form>
    </main>
</body>
</html>
