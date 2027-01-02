/*!
 * Keepnew Booking — widget public autonome (vanilla JS, zéro dépendance).
 *
 * Embarquement :
 *   <div id="keepnew-booking" data-api="https://booking.keepnew.be"></div>
 *   <script src="https://booking.keepnew.be/widget.js" async></script>
 *
 * Rendu en Shadow DOM (styles isolés du site hôte). Consomme l'API REST
 * (/api/*). Tunnel mobile-first : Où · Quoi · Détails · Panier · Questions ·
 * Coordonnées · Rendez-vous · Récapitulatif · Confirmation. Devis « vivant »
 * collant. Reprise de session via localStorage.
 *
 * Navigation : chaque étape est un panneau plein écran (dans un conteneur de
 * défilement interne et autonome — pas le scroll de la page hôte) empilé au
 * fur et à mesure ; on avance en cliquant (comme avant) ou en faisant défiler
 * / glissant entre panneaux déjà atteints, avec un point d'ancrage par étape.
 *
 * Voix : vouvoiement chaleureux, libellés d'action explicites, jamais de jargon.
 */
(function () {
  "use strict";

  // --- Résolution de la base API --------------------------------------------
  var mount = document.getElementById("keepnew-booking");
  if (!mount) return;
  var current = document.currentScript;
  var apiBase =
    mount.getAttribute("data-api") ||
    (current && current.src ? new URL(current.src).origin : "") ||
    "";
  var API = apiBase.replace(/\/$/, "") + "/api";
  var STORAGE_KEY = "kn_booking_state";

  // --- Lien « choisissez votre rendez-vous » (?kn_rdv=<jeton>) ----------------
  // Prestation préparée par l'équipe : le formulaire s'ouvre directement sur
  // le calendrier. Rien n'est lu ni écrit dans la réservation en cours de ce
  // navigateur (localStorage), qui reste intacte pour plus tard.
  var LINK_TOKEN = (function () {
    try {
      var v = new URLSearchParams(window.location.search).get("kn_rdv");
      return v && /^[a-f0-9]{48}$/.test(v) ? v : null;
    } catch (e) {
      return null;
    }
  })();
  var linkMode = !!LINK_TOKEN;
  var VISIT_STEPS = ["where", "what", "details", "slot", "contact", "recap"];

  // --- Durées de conservation ------------------------------------------------
  // Après 2 h sans activité, le client revient au début : son panier est
  // gardé, mais la date choisie (sans doute prise ou passée) et l'écran où il
  // s'était arrêté sont oubliés. Après 7 jours sans activité, tout est
  // effacé de ce navigateur. Le serveur, lui, ferme le panier après
  // `cart.expiry_days` jours sans activité (7 par défaut).
  var IDLE_MS = 2 * 3600 * 1000;
  var FORGET_MS = 7 * 24 * 3600 * 1000;
  function freshen(s) {
    if (!s || typeof s !== "object") return null;
    // Réservation terminée restée en mémoire : on repart de zéro.
    if (s.step === "done") return null;
    var age = s._at ? Date.now() - s._at : Infinity;
    if (s._at && age > FORGET_MS) return null;
    if (age > IDLE_MS) {
      var items = s.cart && s.cart.item_count ? s.cart.item_count : 0;
      s.step = items > 0 ? "what" : "where";
      s._openCart = items > 0;
      forgetDate(s);
      forgetService(s);
      s.categoryId = null;
    }
    return s;
  }
  // Date retenue et tout ce qui en découle.
  function forgetDate(s) {
    s.slots = {};
    s.availability = null;
    s._slotMonth = null;
    s._slotMonthPicked = false;
    s._dateless = false;
  }
  // Prestation en cours de configuration (pas encore dans le panier).
  function forgetService(s) {
    s.serviceId = null;
    s.variantId = null;
    s.extraIds = [];
    s.quantity = 1;
    s._serviceConfig = null;
    s._rugDraft = null;
  }

  // --- État -----------------------------------------------------------------
  var state = (!linkMode && freshen(load())) || {
    step: "where",
    token: null,
    postal: "",
    mode: null, // onsite | workshop
    categoryId: null,
    serviceId: null,
    variantId: null,
    extraIds: [],
    quantity: 1,
    cart: null, // snapshot
    answers: {},
    customer: {},
    address: {},
    slots: {}, // { onsite:{...}, workshop:{...} }
    availability: null,
    booking: null,
  };

  // Purge d'une session déjà empoisonnée : la version précédente recopiait la
  // valeur du champ-piège dans l'état, donc dans localStorage. Plus personne
  // ne la lit, mais on l'efface pour que le client bloqué reparte vraiment
  // propre, sans vider son navigateur.
  if (state && state._hp !== undefined) delete state._hp;

  var catalog = null; // { categories, services }

  // --- Utilitaires ----------------------------------------------------------
  function save() {
    if (linkMode) return;
    // Réservation confirmée : plus rien à garder dans ce navigateur.
    if (state.step === "done") {
      reset();
      return;
    }
    state._at = Date.now();
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch (e) {}
  }
  function load() {
    try {
      return JSON.parse(localStorage.getItem(STORAGE_KEY));
    } catch (e) {
      return null;
    }
  }
  function reset() {
    try {
      localStorage.removeItem(STORAGE_KEY);
    } catch (e) {}
  }
  // --- Origine de la visite (UTM, identifiants de clic) ----------------------
  // Mémorisée à part de `state` (qui est effacé après chaque réservation) :
  // le visiteur arrivé d'une campagne lundi et qui réserve jeudi doit être
  // attribué à cette campagne. Une nouvelle arrivée par campagne remplace
  // l'ancienne ; une visite directe ne l'efface pas.
  var SOURCE_KEY = "kn_source";
  var CAMPAIGN_KEYS = ["utm_source", "utm_medium", "utm_campaign", "utm_term", "utm_content", "gclid", "fbclid", "msclkid"];
  function urlParam(name) {
    try {
      return new URLSearchParams(window.location.search).get(name);
    } catch (e) {
      return null;
    }
  }
  function captureSource() {
    var found = {};
    var any = false;
    CAMPAIGN_KEYS.forEach(function (k) {
      var v = urlParam(k);
      if (v) {
        found[k] = v.slice(0, 300);
        any = true;
      }
    });
    var stored = readSource();
    if (!any && stored) return;
    found.landing = (window.location.origin + window.location.pathname).slice(0, 300);
    if (document.referrer && document.referrer.indexOf(window.location.origin) !== 0) {
      found.referrer = document.referrer.slice(0, 300);
    }
    found.first_seen = new Date().toISOString();
    try {
      localStorage.setItem(SOURCE_KEY, JSON.stringify(found));
    } catch (e) {}
  }
  function readSource() {
    try {
      return JSON.parse(localStorage.getItem(SOURCE_KEY)) || null;
    } catch (e) {
      return null;
    }
  }

  function euro(cents) {
    return (cents / 100).toFixed(2).replace(".", ",") + " €";
  }
  // Convertit un montant HT (catalogue) en affichage TVAC — tous les prix
  // côté client sont TVAC, la ventilation HT/TVA reste interne (facturation).
  function tvac(centsHt) {
    var bp = (catalog && catalog.vat_rate_bp) || 2100;
    return euro(Math.round((centsHt * (10000 + bp)) / 10000));
  }
  // Remise HT → TVAC : un montant rond reste rond (comme Money::discountTvac).
  function tvacOff(centsHt) {
    var bp = (catalog && catalog.vat_rate_bp) || 2100;
    var t = Math.round((centsHt * (10000 + bp)) / 10000);
    for (var d = 1; d >= -1; d -= 2) {
      if ((t + d) % 5 === 0 && Math.round(((t + d) * 10000) / (10000 + bp)) === centsHt) return euro(t + d);
    }
    return euro(t);
  }
  // Construit l'URL publique d'une image du catalogue (servie sous /uploads).
  function imgUrl(p) {
    return p ? apiBase.replace(/\/$/, "") + "/uploads/" + p : null;
  }
  function api(path, opts) {
    opts = opts || {};
    opts.headers = Object.assign({ "Content-Type": "application/json", Accept: "application/json" }, opts.headers || {});
    if (opts.body && typeof opts.body !== "string") opts.body = JSON.stringify(opts.body);
    return fetch(API + path, opts).then(function (r) {
      return r.json().then(function (d) {
        if (!r.ok) throw Object.assign(new Error(d.error || "Erreur"), { data: d, status: r.status });
        return d;
      });
    });
  }
  function el(html) {
    var t = document.createElement("template");
    t.innerHTML = html.trim();
    return t.content.firstElementChild;
  }
  function esc(s) {
    var d = document.createElement("div");
    d.textContent = s == null ? "" : String(s);
    return d.innerHTML;
  }
  function prefersReducedMotion() {
    return !!(window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches);
  }

  // --- Shadow DOM & styles ---------------------------------------------------
  // Polices : déclarées dans la PAGE, pas dans le Shadow DOM. Les navigateurs
  // ignorent les @font-face d'un shadow root : l'ancien @import placé dans le
  // style du widget ne chargeait rien, et le tunnel s'affichait en Georgia et
  // Century Gothic (les polices de secours). Une police déclarée dans la page
  // est utilisable par son nom à l'intérieur du shadow root.
  var FONTS_URL = "https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,600;0,700;1,500&family=Jost:ital,wght@0,400..700;1,400&display=swap";
  if (!document.querySelector('link[data-kn-fonts]')) {
    ["https://fonts.googleapis.com", "https://fonts.gstatic.com"].forEach(function (origin) {
      var pc = document.createElement("link");
      pc.rel = "preconnect";
      pc.href = origin;
      if (origin.indexOf("gstatic") >= 0) pc.crossOrigin = "anonymous";
      document.head.appendChild(pc);
    });
    var fontLink = document.createElement("link");
    fontLink.rel = "stylesheet";
    fontLink.href = FONTS_URL;
    fontLink.setAttribute("data-kn-fonts", "");
    document.head.appendChild(fontLink);
  }
  var shadow = mount.attachShadow ? mount.attachShadow({ mode: "open" }) : mount;
  var root = document.createElement("div");
  root.className = "kn";
  var style = document.createElement("style");
  style.textContent = CSS();
  shadow.appendChild(style);
  shadow.appendChild(root);

  // Étapes du parcours, une par écran. Le panier n'est pas une étape : c'est
  // un tiroir qui s'ouvre par-dessus (bouton rose en haut, ou après un ajout).
  // Les questions sur la prestation vivent sur l'écran des coordonnées.
  var STEPS = [
    { key: "where", label: "Lieu" },
    { key: "what", label: "Prestation" },
    { key: "details", label: "Configuration" },
    { key: "slot", label: "Rendez-vous" },
    { key: "contact", label: "Coordonnées" },
    { key: "recap", label: "Récapitulatif" },
    { key: "done", label: "Confirmé" },
  ];

  // Textes fixes par défaut, éditables depuis /admin/formulaire/textes.
  // Filet de secours uniquement (si /api/catalog échoue totalement) — la
  // source de vérité normale est catalog.texts, fusionnée côté serveur sur
  // les mêmes valeurs par défaut (src/Support/TunnelTexts.php).
  var TEXT_DEFAULTS = {
    where: {
      title: "Bonjour ! Où pouvons-nous intervenir ?",
      subtitle: "Deux minutes pour réserver. Nous nous occupons du reste.",
      hero_badge: "✦ Entreprise familiale liégeoise",
      hero_alt: "Un technicien Keepnew nettoie un canapé chez un client",
      onsite_title: "Chez moi",
      onsite_subtitle: "Nous venons à votre adresse. Déplacement offert.",
      workshop_title: "À l'atelier de Visé",
      workshop_subtitle: "Vous déposez le véhicule. Moins cher pour les voitures.",
      postal_label: "Votre code postal",
      postal_placeholder: "Ex. 4000",
      continue_button: "Voir les prestations",
      choose_hint: "Choisissez un lieu pour continuer",
      postal_hint: "Indiquez votre code postal pour continuer",
      zone_ok: "Nous intervenons chez vous, déplacement offert.",
      locality_label: "Votre localité",
      out_of_zone_title: "Nous ne venons pas encore à cette adresse.",
      out_of_zone_workshop_button: "Choisir l'atelier de Visé",
      trust_price: "Prix ferme et sans surprise",
      trust_payment: "Vous payez seulement après l'intervention",
      zone_check_error: "Impossible de vérifier votre zone pour le moment.",
    },
    what: {
      title: "Que souhaitez-vous nettoyer ?",
      back_link: "← Toutes les catégories",
      edit_link: "Modifier",
      in_cart_label: "✓ dans le panier",
      cart_button: "Voir mon panier",
    },
    details: {
      title: "Configurez votre prestation",
      variants_heading: "Votre modèle",
      extras_heading: "Options",
      price_reassurance: "Prix ferme. Aucun supplément le jour de l'intervention.",
      add_to_cart_button: "Ajouter au panier",
      footer_label: "Cette prestation",
      unavailable_mode_error: "Indisponible dans ce mode.",
      add_to_cart_error: "Impossible d'ajouter cette prestation au panier.",
      quote_reassurance: "Prix indicatif, confirmé dans votre devis gratuit et sans engagement.",
    },
    utilities: {
      yes_button: "Oui, j'ai les deux",
      no_button: "Non, il me manque l'un ou l'autre",
      tap_label: "Un robinet",
      socket_label: "Une prise électrique",
      workshop_title: "Venez plutôt à notre atelier",
      workshop_suffix: " à l'atelier",
      workshop_same: "Même nettoyage. Vous déposez le véhicule et le reprenez une fois prêt.",
      workshop_button: "Passer à l'atelier",
      finally_button: "J'ai finalement les deux",
      skip_button: "Ne pas ajouter ce nettoyage",
      remove_button: "Retirer ce nettoyage",
      skipped_notice: "Le nettoyage du véhicule n'a pas été ajouté.",
      added_workshop_suffix: " ajouté, à l'atelier de Visé",
      impossible_title: "Pas possible à domicile",
      impossible_text: "Sans eau ni électricité, nous ne pouvons pas nettoyer ce véhicule chez vous, et cette prestation ne se fait pas à l'atelier.",
      prep_label: "À prévoir chez vous",
      prep_title: "Un robinet et une prise électrique",
      prep_text: "Près du véhicule. Sans eux, le nettoyage est impossible.",
      two_places: "Deux lieux : vous choisirez un rendez-vous pour chacun.",
      link_help: "Appelez-nous : nous trouvons une solution ensemble.",
    },
    cart: {
      title: "Votre panier",
      added_suffix: " ajouté",
      close_label: "Fermer le panier",
      expired_notice: "Votre panier a expiré : vos prestations ont été retirées.",
      open_label: "Ouvrir le panier",
      footnote: "Déplacement offert · vous payez après l'intervention",
      remove_label: "Retirer",
      empty_message: "Votre panier est vide. Ajoutez une prestation pour commencer.",
      empty_button: "Choisir une prestation",
      discount_label: "Remise groupée",
      total_label: "Total TVAC",
      add_another_button: "Ajouter une autre prestation",
      multi_hint: "−{percent} % sur la 2ᵉ prestation et les suivantes",
      checkout_button: "Choisir mon rendez-vous",
      checkout_quote_button: "Demander mon devis",
      quote_notice: "Votre sélection contient une prestation sur devis : nous confirmons le prix et la date avec vous, avant toute intervention.",
    },
    intake: {
      title: "Quelques précisions",
      reassurance: "Si l'état diffère, on vous prévient avant de commencer. Vous restez libre de refuser.",
    },
    contact: {
      title: "Vos coordonnées",
      first_name_label: "Prénom",
      last_name_label: "Nom",
      email_label: "E-mail",
      phone_label: "Téléphone",
      address_heading: "Adresse d'intervention",
      street_label: "Rue",
      number_label: "Numéro",
      postal_label: "Code postal",
      city_label: "Ville",
      privacy_reassurance: "Vos données servent à organiser votre rendez-vous et à vous recontacter au sujet de nos services (désinscription en un clic). Si vous n'allez pas au bout, un e-mail vous permettra de reprendre votre réservation.",
      consent_label: "J'accepte les conditions générales et la politique de confidentialité.",
      consent_link_label: "Lire les conditions générales",
      continue_button: "Continuer",
      consent_error: "Merci d'accepter les conditions pour continuer.",
      continue_quote_button: "Vérifier ma demande",
    },
    slot: {
      title: "Votre rendez-vous",
      duration_prefix: "durée estimée ",
      empty_onsite: "Aucun créneau à domicile ce mois-ci.",
      empty_workshop: "Aucun créneau atelier ce mois-ci.",
      onsite_heading: "À domicile",
      workshop_heading: "À l'atelier",
      continue_button: "Continuer",
      select_required_error: "Merci de choisir un créneau.",
      no_slot_heading: "Aucune disponibilité ce mois-ci",
      month_previous_label: "Mois précédent",
      month_next_label: "Mois suivant",
      month_hint: "Utilisez les flèches pour voir les mois suivants.",
      kept_choice_prefix: "Créneau retenu : ",
      choice_expired: "Le créneau que vous aviez choisi n'est plus disponible. Choisissez-en un autre.",
      callback_hint: "Aucun créneau ne vous convient ? Laissez votre demande, nous vous appelons pour fixer une date ensemble.",
      callback_button: "Être rappelé",
      load_error: "Impossible de vérifier les disponibilités pour le moment.",
      retry_button: "Réessayer",
      morning_label: "Matin",
      afternoon_label: "Après-midi",
      evening_label: "Soir",
      workshop_slot_prefix: "Dépôt ",
      workshop_slot_reprise: " · reprise ~",
    },
    recap: {
      title: "Vérifiez votre rendez-vous",
      discount_label: "Remise groupée",
      total_label: "Total TVAC",
      promo_label: "Code promo",
      promo_button: "Appliquer le code",
      cancellation_reassurance: "Annulation sans frais jusqu'à 24 h avant. Vous payez après l'intervention.",
      confirm_button: "Confirmer mon rendez-vous",
      callback_button: "Envoyer ma demande",
      slot_taken_error: "Ce créneau vient d'être réservé. Merci d'en choisir un autre.",
      quote_title: "Votre demande de devis",
      quote_button: "Envoyer ma demande de devis",
      quote_reassurance: "Gratuit et sans engagement · réponse personnelle sous 24 h ouvrées.",
      quote_total_label: "Estimation TVAC",
      when_label: "Quand",
      where_label: "Où",
      who_label: "Vos coordonnées",
      date_to_agree: "Date à convenir avec vous",
      en_route_sms: "Vous recevrez un SMS quand le technicien partira chez vous.",
      workshop_pickup_prefix: "Reprise vers ",
      promo_toggle: "J'ai un code promo",
      edit_link: "Modifier",
    },
    done: {
      title: "C'est confirmé !",
      message_prefix: "Référence ",
      message_suffix: ". Un e-mail de confirmation vient de partir.",
      subtext: "Vous recevez un email de confirmation. Vous payez après l'intervention.",
      pending_subtext: "Nous vous appelons très vite pour fixer une date ensemble. Vous payez après l'intervention.",
      contact_prefix: "Une question ? Appelez-nous au ",
      contact_fallback_phone: "+32 (0)4 55 13 84 19",
      restart_button: "Réserver une autre prestation",
      quote_title: "Demande envoyée !",
      quote_subtext: "Nous revenons vers vous sous 24 h ouvrées avec votre devis. Aucun paiement en ligne.",
      when_label: "Quand",
      where_label: "Où",
      what_label: "Quoi",
      pay_label: "À payer après l'intervention",
      agenda_button: "Ajouter à mon agenda",
      agenda_hint: "Apple, Google, Outlook",
      manage_button: "Gérer mon rendez-vous",
      manage_hint: "Déplacer ou annuler en 2 clics",
      next_title: "Et maintenant ?",
      next_now_title: "Maintenant",
      next_now_text: "E-mail de confirmation avec tous les détails et le lien pour gérer votre rendez-vous.",
      next_eve_title: "La veille",
      next_eve_text: "SMS de rappel.",
      next_day_title: "Le jour J",
      next_day_text: "SMS quand votre technicien est en route.",
      next_day_workshop_text: "Vous déposez votre véhicule à l'atelier.",
      next_after_title: "Après l'intervention",
      next_after_text: "Vous payez sur place : QR code, virement ou cash.",
      prep_title: "Pour préparer notre venue",
      social_title: "En attendant, suivez nos aventures !",
      social_text: "Des avant/après, des conseils d'entretien et les coulisses de l'équipe.",
      home_button: "Retour au site",
      quote_next_title: "La suite, étape par étape",
      quote_step1_title: "Maintenant",
      quote_step1_text: "E-mail récapitulatif de votre demande.",
      quote_step2_title: "Nous étudions votre demande",
      quote_step2_text: "Si besoin, nous vous appelons pour une précision.",
      quote_step3_title: "Vous recevez votre devis",
      quote_step3_text: "Par e-mail. Vous l'acceptez en un clic, sans engagement avant.",
      quote_step4_title: "On fixe la date ensemble",
      quote_step4_text: "Puis e-mail et SMS de confirmation, comme pour un rendez-vous.",
    },
    link: {
      header_label: "Votre rendez-vous",
      greeting: "Bonjour",
      title: "Choisissez votre rendez-vous",
      subtitle: "Votre prestation est prête. Il ne reste qu'à choisir le jour et l'heure.",
      summary_heading: "Votre prestation",
      confirm_button: "Confirmer ce rendez-vous",
      select_hint: "Choisissez un jour et une heure",
      no_slot: "Aucun créneau libre sur cette période. Appelez-nous, nous trouvons une date ensemble.",
      taken_error: "Ce créneau vient d'être réservé. Choisissez-en un autre.",
      done_title: "C'est confirmé !",
      done_text: "Vous recevez la confirmation par e-mail. Vous payez après l'intervention.",
      already_title: "Votre rendez-vous est déjà fixé",
      manage_button: "Voir ou modifier mon rendez-vous",
      cancelled_title: "Cette prestation a été annulée",
      invalid_title: "Ce lien n'est plus valable",
      invalid_text: "Appelez-nous, nous vous aidons à fixer une date.",
    },
    shared: {
      loading: "Chargement…",
      resume_welcome: "Bon retour ! Votre panier :",
      resume_view: "Voir",
      field_required: "Ce champ est nécessaire.",
      email_invalid: "Cette adresse e-mail semble incorrecte.",
      phone_invalid: "Ce numéro semble incomplet.",
      fix_fields: "Merci de corriger les champs signalés.",
      generic_error: "Une erreur est survenue.",
      cart_start_error: "Impossible de continuer pour le moment. Réessayez dans un instant ou appelez-nous au +32 (0)4 55 13 84 19.",
      out_of_zone_message: "Nous n'intervenons pas encore automatiquement à cette adresse. Contactez-nous pour un devis sur mesure :",
      out_of_zone_fallback: "Contactez-nous depuis notre site.",
      step_prefix: "Étape",
      trust_rating: "4,9/5 · 162 avis Google",
      back_label: "Étape précédente",
      exit_label: "Quitter et revenir au site",
      step_of: "sur",
      from_prefix: "dès ",
      on_quote: "Sur devis",
      help_prefix: "Une question ? ",
      whatsapp_label: "WhatsApp",
      review_quote: "Exceptionnel et professionnel ! Absolument rien à redire.",
      review_author: "France Degryse · avis Google",
      mode_onsite: "À domicile",
      mode_workshop: "À l'atelier de Visé",
    },
  };
  // Résout "étape.clé" depuis catalog.texts (édité en admin), avec repli sur
  // TEXT_DEFAULTS si catalog n'est pas encore chargé ou si la clé est absente.
  function t(path) {
    var parts = path.split(".");
    var custom = (catalog && catalog.texts) || {};
    var def = TEXT_DEFAULTS;
    var val = custom[parts[0]] && custom[parts[0]][parts[1]];
    if (val) return val;
    def = def[parts[0]] && def[parts[0]][parts[1]];
    return def || "";
  }

  // Éléments persistants du « chrome » (montés une fois par mountShell()).
  var scroller, headEl, headBack, headCount, headLabel, headRating, headPill, headFill, headExit;
  var footEl, footInner, drawerWrap, drawerEl;

  // Petites icônes (traits, couleur héritée). Jamais d'emoji : le rendu
  // changeait d'un téléphone à l'autre.
  var ICONS = {
    back: '<path d="M15 18l-6-6 6-6"/>',
    next: '<path d="M9 6l6 6-6 6"/>',
    arrow: '<path d="M5 12h14M13 6l6 6-6 6"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    bag: '<path d="M6 7h12l-1 13H7L6 7z"/><path d="M9 7a3 3 0 0 1 6 0"/>',
    close: '<path d="M6 6l12 12M18 6L6 18"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    check: '<path d="M5 12l5 5 9-10"/>',
    home: '<path d="M3 11l9-7 9 7"/><path d="M5 10v10h5v-6h4v6h5V10"/>',
    workshop: '<path d="M3 21V9l9-5 9 5v12"/><path d="M7 21v-8h10v8"/><path d="M7 17h10"/>',
    calendar: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18"/>',
    pin: '<path d="M12 21s-7-6.2-7-11a7 7 0 0 1 14 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
    sofa: '<path d="M4 11V8a3 3 0 0 1 3-3h10a3 3 0 0 1 3 3v3"/><path d="M2 13a2 2 0 0 1 4 0v2h12v-2a2 2 0 0 1 4 0v5H2z"/><path d="M5 18v2M19 18v2"/>',
    pencil: '<path d="M4 20h4L19 9l-4-4L4 16v4z"/><path d="M13.5 6.5l4 4"/>',
    mail: '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
    sms: '<path d="M4 5h16v11H9l-5 4z"/><path d="M8 9h8M8 12h5"/>',
    van: '<path d="M2 7h11v9H2zM13 10h4l4 3v3h-8"/><circle cx="6" cy="17" r="2"/><circle cx="17" cy="17" r="2"/>',
    euro: '<path d="M17 6.5A6 6 0 1 0 17 17.5"/><path d="M4 10h9M4 14h9"/>',
    doc: '<path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4M9 12h6M9 16h6"/>',
    phone: '<path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2"/>',
    drop: '<path d="M12 3s6 6.4 6 11a6 6 0 0 1-12 0c0-4.6 6-11 6-11z"/>',
    plug: '<path d="M9 3v5M15 3v5M6 8h12v3a6 6 0 0 1-12 0zM12 17v4"/>',
    instagram: '<rect x="3" y="3" width="18" height="18" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.5" cy="6.5" r="1"/>',
    facebook: '<path d="M14 8h3V4h-3a4 4 0 0 0-4 4v3H7v4h3v6h4v-6h3l1-4h-4V8z"/>',
  };
  function icon(name, size) {
    var s = size || 20;
    return '<svg class="kn-ico" width="' + s + '" height="' + s + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + ICONS[name] + "</svg>";
  }

  // --- Montage du chrome : en-tête, écran, barre du bas, tiroir panier -------
  // Le formulaire se comporte comme une application : pas de zoom. Le
  // double toucher zoomait par surprise ; le pincement est aussi bloqué.
  // Les champs restent en 16 px, Safari ne zoome donc pas à la saisie.
  function blockZoom() {
    var content = "width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover";
    var meta = document.querySelector('meta[name="viewport"]');
    if (!meta) {
      meta = document.createElement("meta");
      meta.name = "viewport";
      (document.head || document.documentElement).appendChild(meta);
    }
    meta.setAttribute("content", content);
    // Safari iOS ignore user-scalable=no : on bloque le pincement à la main.
    ["gesturestart", "gesturechange", "gestureend"].forEach(function (type) {
      document.addEventListener(type, function (e) { e.preventDefault(); }, { passive: false });
    });
  }

  function mountShell() {
    // Le formulaire occupe toute la page (en-tête et barre du bas fixes) :
    // pas d'effet rebond quand on tire au-delà du haut ou du bas, il faisait
    // glisser le contenu sous l'en-tête et découvrait le fond de la page.
    // La page elle-même ne défile plus : seule la zone centrale du formulaire
    // défile. Safari iOS gère mal les éléments fixes d'une page qui défile
    // (barre d'adresse flottante, clavier, rebond) : barre du bas au milieu
    // de l'écran, contenu qui glisse sous l'en-tête.
    try {
      [document.documentElement, document.body].forEach(function (n) {
        if (!n) return;
        n.style.overflow = "hidden";
        n.style.overscrollBehavior = "none";
        n.style.height = "100%";
        // Pas de zoom au double toucher (iOS, Android).
        n.style.touchAction = "manipulation";
      });
      blockZoom();
    } catch (e) {}
    headEl = el(
      '<header class="kn-head"><div class="kn-head-inner">' +
        '<button type="button" class="kn-head-back">' + icon("back") + "</button>" +
        '<div class="kn-head-step"><span class="kn-head-count"></span><span class="kn-head-label"></span></div>' +
        '<span class="kn-head-rating"></span>' +
        '<button type="button" class="kn-cartpill">' + icon("bag") + '<span class="kn-cartpill-n"></span></button>' +
        '<button type="button" class="kn-head-exit">' + icon("close") + "</button>" +
        '</div><div class="kn-head-track"><div class="kn-head-fill"></div></div></header>'
    );
    headBack = headEl.querySelector(".kn-head-back");
    headCount = headEl.querySelector(".kn-head-count");
    headLabel = headEl.querySelector(".kn-head-label");
    headRating = headEl.querySelector(".kn-head-rating");
    headPill = headEl.querySelector(".kn-cartpill");
    headFill = headEl.querySelector(".kn-head-fill");
    headExit = headEl.querySelector(".kn-head-exit");
    headExit.setAttribute("aria-label", t("shared.exit_label"));
    headExit.setAttribute("title", t("shared.exit_label"));
    // Sortie du formulaire : le panier reste gardé dans ce navigateur, le
    // client le retrouve s'il revient plus tard.
    headExit.addEventListener("click", function () {
      save();
      window.location.href = exitUrl();
    });
    headBack.addEventListener("click", function () {
      // Dans une catégorie : on remonte d'abord à la liste des catégories.
      var p = currentPanel();
      if (state.step === "what" && state.categoryId && p && p.querySelector(".kn-back")) {
        p.querySelector(".kn-back").click();
        return;
      }
      var prev = previousStep(state.step);
      if (!prev) return;
      // Même geste que le bouton retour du téléphone : on recule dans
      // l'historique au lieu d'y empiler un nouvel écran, sinon le bouton du
      // téléphone repartirait ensuite vers l'avant.
      if (historyIndex() > 0) {
        history.back();
        return;
      }
      goto(prev, { replace: true });
    });
    headPill.addEventListener("click", function () {
      openCart();
    });
    root.appendChild(headEl);

    scroller = el('<main class="kn-scroller"></main>');
    root.appendChild(scroller);

    footEl = el('<div class="kn-foot" hidden><div class="kn-foot-inner"></div></div>');
    footInner = footEl.firstChild;
    root.appendChild(footEl);

    drawerWrap = el(
      '<div class="kn-drawer-wrap" hidden><div class="kn-drawer-backdrop"></div>' +
        '<section class="kn-drawer" role="dialog" aria-modal="true" aria-labelledby="kn-drawer-title" tabindex="-1"></section></div>'
    );
    drawerEl = drawerWrap.querySelector(".kn-drawer");
    drawerWrap.querySelector(".kn-drawer-backdrop").addEventListener("click", function () {
      closeCart();
    });
    root.appendChild(drawerWrap);

    setupTypingMode();
    if ("ResizeObserver" in window) {
      new ResizeObserver(syncFootHeight).observe(footEl);
    }
    window.addEventListener("popstate", onPopState);
    // Saisie gardée au fil de l'eau : sans cela, ce qui était tapé dans les
    // coordonnées n'était enregistré qu'au passage à l'écran suivant, et
    // perdu si le client fermait l'onglet entre-temps.
    var saveTimer = null;
    function saveSoon() {
      clearTimeout(saveTimer);
      saveTimer = setTimeout(save, 400);
    }
    ["input", "change", "click"].forEach(function (type) {
      root.addEventListener(type, saveSoon);
    });
    window.addEventListener("pagehide", function () {
      clearTimeout(saveTimer);
      save();
    });
  }

  // Saisie en cours sur un écran tactile (clavier ouvert) : la barre du bas
  // s'efface pour laisser la place au clavier, sans changer la mise en page.
  var typing = false;
  function setupTypingMode() {
    var coarse = window.matchMedia && window.matchMedia("(pointer: coarse)").matches;
    if (!coarse) return;
    var timer = null;
    function isTextField(n) {
      if (!n || !n.tagName) return false;
      if (n.tagName === "TEXTAREA" || n.tagName === "SELECT") return true;
      return n.tagName === "INPUT" && !/^(checkbox|radio|button|submit)$/i.test(n.type || "");
    }
    function set(on) {
      if (on === typing) return;
      typing = on;
      root.classList.toggle("kn-typing", on);
      // Clavier refermé : iOS laisse parfois la page décalée vers le haut.
      if (!on && (window.scrollY || window.pageYOffset)) window.scrollTo(0, 0);
    }
    root.addEventListener("focusin", function (e) {
      clearTimeout(timer);
      set(isTextField(e.target) && !drawerOpen);
    });
    root.addEventListener("focusout", function () {
      // D'un champ à l'autre : pas de va-et-vient de la barre.
      clearTimeout(timer);
      timer = setTimeout(function () {
        var a = (shadow && shadow.activeElement) || null;
        set(isTextField(a));
      }, 150);
    });
  }



  // La hauteur de la barre du bas varie (aide au-dessus du bouton, retour à
  // la ligne) : le bas de l'écran garde toujours assez de place pour qu'elle
  // ne cache jamais le dernier champ.
  function syncFootHeight() {
    var h = footEl.hidden ? 0 : footEl.offsetHeight;
    root.style.setProperty("--kn-foot-h", h + "px");
  }

  // Étapes réellement parcourues, pour « Étape N sur M ». La configuration
  // compte même quand une prestation n'a rien à configurer ; une demande de
  // devis n'a pas de créneau (l'équipe fixe la date avec le client).
  function pathSteps() {
    return STEPS.filter(function (s) {
      if (s.key === "done") return false;
      if (s.key === "slot" && isQuoteCart()) return false;
      return true;
    });
  }

  // Étape précédente pour le bouton retour : la configuration n'a de sens
  // que pendant qu'une prestation est en cours de choix.
  function previousStep(step) {
    var path = pathSteps().map(function (s) { return s.key; });
    var i = path.indexOf(step);
    for (var j = i - 1; j >= 0; j--) {
      if (path[j] === "details" && !state.serviceId) continue;
      return path[j];
    }
    return null;
  }

  // Page à rejoindre avec la croix : la page du site d'où vient le client,
  // sinon l'accueil du site public (réglage « Page de réservation ») : ouvert
  // sur l'application, « / » mènerait à la connexion admin.
  function exitUrl() {
    try {
      var ref = document.referrer ? new URL(document.referrer) : null;
      var here = window.location;
      if (ref && ref.origin === here.origin && ref.pathname !== here.pathname) return siteLink(ref.href);
    } catch (e) {}
    var site = catalog && catalog.contact ? catalog.contact.site_url : null;
    if (typeof site === "string" && /^https?:\/\//i.test(site)) return siteLink(site);
    return siteLink("/");
  }

  function cartCount() {
    return state.cart && state.cart.item_count ? state.cart.item_count : 0;
  }

  function updateHeader(step) {
    var path = pathSteps();
    var idx = path.findIndex(function (s) { return s.key === step; });
    var done = step === "done";
    headBack.hidden = done || !previousStep(step);
    headBack.setAttribute("aria-label", t("shared.back_label"));
    if (done) {
      headCount.textContent = "";
      headLabel.textContent = state.booking && (state.booking.is_quote || state.booking.scheduled === false) ? t("done.quote_title").replace(/\s*!$/, "") : STEPS[STEPS.length - 1].label;
      headFill.style.width = "100%";
    } else {
      var i = idx < 0 ? 0 : idx;
      // La progression ne recule pas quand le client revient ajouter une
      // prestation : le compteur garde l'étape la plus avancée tant que le
      // panier n'est pas vide (l'intitulé reste celui de l'écran affiché).
      var shown = i;
      if (cartCount() > 0) {
        state.navMax = Math.max(state.navMax || 0, i);
        if (step === "what" || step === "details") shown = Math.min(state.navMax, path.length - 1);
      } else {
        state.navMax = i;
      }
      headCount.textContent = t("shared.step_prefix") + " " + (shown + 1) + " " + t("shared.step_of") + " " + path.length;
      headLabel.textContent = path[i].label;
      // Un peu de barre dès la première étape : une barre vide se lit comme
      // « rien n'a commencé », pas comme « c'est parti ».
      headFill.style.width = Math.max(6, Math.round((shown / path.length) * 100)) + "%";
    }
    var n = cartCount();
    headPill.hidden = done || n === 0;
    headPill.querySelector(".kn-cartpill-n").textContent = String(n);
    headPill.setAttribute("aria-label", t("cart.open_label") + " : " + n + " prestation" + (n > 1 ? "s" : ""));
    headRating.hidden = !headPill.hidden || done;
    headRating.textContent = "★ " + t("shared.trust_rating");
  }

  // --- Barre du bas : le prix à gauche, l'unique action principale à droite.
  // `panel` : l'écran qui la demande. Un écran qui n'est plus affiché (réponse
  // réseau arrivée après un changement d'étape) n'y touche plus.
  function setFooter(panel, opts) {
    var dummy = { button: null, setAmount: function () {}, setDisabled: function () {}, setHint: function () {}, setLabel: function () {}, setSub: function () {} };
    if (panel && !panel.isConnected) return dummy;
    footInner.innerHTML = "";
    if (!opts) {
      footEl.hidden = true;
      syncFootHeight();
      return dummy;
    }
    var hint = el('<p class="kn-foot-hint" hidden></p>');
    footInner.appendChild(hint);
    var price = null;
    var sub = null;
    if (opts.amount !== undefined) {
      price = el('<div class="kn-foot-price"><span class="kn-foot-label"></span><strong class="kn-foot-amount" aria-live="polite"></strong><span class="kn-foot-sub" hidden></span></div>');
      price.firstChild.textContent = opts.label || t("cart.total_label");
      price.children[1].textContent = opts.amount || "";
      sub = price.children[2];
      footInner.appendChild(price);
    }
    var btn = el('<button type="button" class="kn-btn kn-btn-primary kn-foot-btn"></button>');
    function setLabel(text, ico) {
      var i = ico === undefined ? opts.icon : ico;
      btn.innerHTML = (i === "plus" ? icon("plus") : "") + "<span>" + esc(text) + "</span>" + (i === "plus" || i === "none" ? "" : icon("arrow"));
    }
    setLabel(opts.button);
    btn.addEventListener("click", function () {
      if (!btn.disabled && opts.onClick) opts.onClick();
    });
    footInner.appendChild(btn);
    footEl.hidden = false;
    var api = {
      button: btn,
      setAmount: function (text, label) {
        if (!price) return;
        price.children[1].textContent = text;
        if (label) price.firstChild.textContent = label;
      },
      setSub: function (text) {
        if (!sub) return;
        sub.textContent = text || "";
        sub.hidden = !text;
        syncFootHeight();
      },
      setDisabled: function (off) {
        btn.disabled = !!off;
      },
      setHint: function (text) {
        hint.textContent = text || "";
        hint.hidden = !text;
        syncFootHeight();
      },
      setLabel: setLabel,
    };
    api.setDisabled(opts.disabled);
    api.setHint(opts.hint);
    api.setSub(opts.sub);
    syncFootHeight();
    return api;
  }

  // Total du panier, tel que le client le paiera.
  function cartTotalLabel() {
    var p = state.cart && state.cart.pricing;
    var R = state.cart && state.cart.rugs;
    if (R && R.alone) return euroRound(rugDueCents(R));
    if (!p) return "";
    // Total tapis compris : la part des tapis se paie à leur retour.
    if (R) return euroRound((p.due_now_tvac_cents || 0) + rugDueCents(R));
    return isQuoteCart() && !p.total_tvac_cents ? t("shared.on_quote") : p.total_tvac_formatted;
  }

  // Dispatch d'étape : construit le contenu d'un écran dans le panneau fourni.
  function renderStepInto(panel, step) {
    if (!panel.isConnected) return; // réponse tardive pour un écran quitté
    if (step === "where") renderWhere(panel);
    else if (step === "what") renderWhat(panel);
    else if (step === "details") renderDetails(panel);
    else if (step === "slot") renderSlot(panel);
    else if (step === "contact") renderContact(panel);
    else if (step === "recap") renderRecap(panel);
    else if (step === "done") renderDone(panel);
  }

  function currentPanel() {
    return scroller.firstElementChild;
  }
  // Conservé pour les appels existants : il n'y a plus qu'un écran à la fois.
  function findPanel(step) {
    var p = currentPanel();
    return p && p.dataset.step === step ? p : null;
  }

  // --- Navigation : un écran à la fois ----------------------------------------
  // Avant : chaque étape s'empilait sous la précédente, la page dépassait
  // 2 400 px au panier et le défilement sautait d'un panneau à l'autre.
  function goto(step, opts) {
    opts = opts || {};
    closeCart({ keepHistory: true });
    if (!opts.initial) state._resumed = false;
    // Fiche quittée sans ajouter au panier : la prestation est oubliée, pour
    // que le retour ne ramène pas plus tard sur cette fiche.
    if (state.step === "details" && step !== "details") forgetService(state);
    var stale = shadow.querySelector(".kn-flash");
    if (stale) stale.remove();
    state.step = step;
    trackStep(step);
    noteStep(step);
    if (typing) {
      typing = false;
      root.classList.remove("kn-typing");
    }
    save();
    clear(scroller);
    setFooter(null, null);
    var panel = el('<section class="kn-step-panel" data-step="' + step + '" tabindex="-1"></section>');
    scroller.appendChild(panel);
    renderStepInto(panel, step);
    updateHeader(step);
    if (opts.replace) replaceHistory(step);
    else if (!opts.noHistory) pushHistory(step);
    if (!opts.initial) {
      scrollToWidgetTop();
      panel.focus({ preventScroll: true });
    }
  }
  function scrollToWidgetTop() {
    if (scroller) scroller.scrollTop = 0;
  }

  // Le bouton « retour » du téléphone ramène à l'écran précédent du
  // formulaire au lieu de quitter la page.
  // Chaque écran du formulaire porte son rang (`knIdx`) dans l'historique :
  // 0 pour l'écran d'arrivée, +1 à chaque écran suivant. Au-dessus de 0, la
  // flèche retour peut simplement reculer dans l'historique.
  var lastIdx = 0; // rang de l'écran affiché, pour savoir dans quel sens on navigue
  function historyIndex() {
    var st = history.state;
    return st && typeof st.knIdx === "number" ? st.knIdx : 0;
  }
  function pushHistory(step) {
    try {
      var st = Object.assign({}, history.state || {}, { knStep: step, knCat: state.categoryId || null, knIdx: historyIndex() + 1, knVisit: visit.key });
      history.pushState(st, "");
      lastIdx = st.knIdx;
    } catch (e) {}
  }
  function replaceHistory(step, idx) {
    try {
      var st = Object.assign({}, history.state || {}, { knStep: step, knCat: state.categoryId || null, knVisit: visit.key });
      st.knIdx = typeof idx === "number" ? idx : historyIndex();
      history.replaceState(st, "");
      lastIdx = st.knIdx;
    } catch (e) {}
  }
  function onPopState(e) {
    if (linkMode) return;
    var step = e.state && e.state.knStep;
    var idx = historyIndex();
    var forward = idx > lastIdx;
    lastIdx = idx;
    if (drawerOpen) closeCart({ keepHistory: true });
    if (!step || state.step === "done") return;
    // Entrée qui ne changerait rien à l'écran (fiche d'une prestation déjà
    // ajoutée ou abandonnée, même liste) : on la saute, pour qu'un geste
    // « retour » fasse toujours quelque chose de visible.
    var cat = sameScreenCat((e.state && e.state.knCat) || null);
    var target = usableStep(step);
    // Fiche d'une prestation qui n'est plus en cours (ajoutée ou abandonnée).
    var goneSheet = step === "details" && target !== "details";
    if (goneSheet || (target === state.step && (target !== "what" || cat === sameScreenCat(state.categoryId || null)))) {
      if (forward) history.forward();
      else if (idx > 0) history.back();
      return;
    }
    if (step === state.step) {
      // Même écran, autre catégorie (liste des catégories ↔ prestations).
      if (step === "what" && cat !== (state.categoryId || null)) {
        state.categoryId = cat;
        save();
        var p = currentPanel();
        if (p) renderStepInto(clear(p), "what");
      }
      return;
    }
    if (target === "what") state.categoryId = cat;
    goto(target, { noHistory: true });
  }

  // Une catégorie à prestation unique (Matelas…) s'affiche comme la liste
  // des catégories : pour l'historique, c'est le même écran.
  function sameScreenCat(cat) {
    if (!cat || !catalog) return cat;
    var c = findCategory(cat);
    return c && soleService(c) ? null : cat;
  }

  // Ramène une étape mémorisée (ou venue de l'historique) à un écran qui a
  // de quoi s'afficher. Les anciennes versions avaient « cart » et « intake ».
  function usableStep(step) {
    if (step === "cart") {
      state._openCart = true;
      return "what";
    }
    if (step === "intake") step = "contact";
    if (STEPS.findIndex(function (s) { return s.key === step; }) < 0) return "where";
    if (step === "details" && !state.serviceId) return "what";
    if ((step === "slot" || step === "contact" || step === "recap") && cartCount() === 0) return state.mode ? "what" : "where";
    if (step === "slot" && isQuoteCart()) return "contact";
    // Panier repris sans réponse à « eau et électricité », ou impossible tel quel.
    if ((step === "slot" || step === "contact" || step === "recap") && (cartAsksUtilities() || (state.cart && state.cart.blocked))) {
      state._openCart = true;
      return "what";
    }
    if (step === "done" && !state.booking) return "where";
    return step;
  }

  // --- Étape 1 : LIEU (domicile + code postal, ou atelier) --------------------
  function renderWhere(body) {
    var heroUrl = catalog && catalog.hero_image ? apiBase.replace(/\/$/, "") + catalog.hero_image : apiBase.replace(/\/$/, "") + "/assets/formulaire-accueil.jpg";
    body.appendChild(el(
      '<div class="kn-hero"><img src="' + esc(heroUrl) + '" alt="' + esc(t("where.hero_alt")) + '">' +
        (t("where.hero_badge") ? '<span class="kn-hero-badge">' + esc(t("where.hero_badge")) + "</span>" : "") + "</div>"
    ));
    var head = el('<div class="kn-title"><h1 class="kn-h"></h1><p class="kn-sub"></p></div>');
    head.firstChild.textContent = t("where.title");
    head.lastChild.textContent = t("where.subtitle");
    body.appendChild(head);

    // Choix en cours (pas encore validé : state.mode n'est posé qu'au bouton).
    var sel = state._whereSel || state.mode || null;
    var zone = "unknown"; // unknown | checking | ok | out
    var localities = [];

    var group = el('<div class="kn-opts" role="radiogroup"></div>');
    group.setAttribute("aria-label", t("where.title"));
    var onsite = optionCard("onsite", "home", t("where.onsite_title"), t("where.onsite_subtitle"));
    var workshop = optionCard("workshop", "workshop", t("where.workshop_title"), t("where.workshop_subtitle"));
    group.appendChild(onsite);
    group.appendChild(workshop);
    body.appendChild(group);

    // Code postal : dans la carte « Chez moi », seulement quand elle est choisie.
    var postalBox = el(
      '<div class="kn-postal" hidden><div class="kn-field"><label for="kn-postal">' + esc(t("where.postal_label")) + "</label>" +
        '<input id="kn-postal" inputmode="numeric" autocomplete="postal-code" maxlength="4" placeholder="' + esc(t("where.postal_placeholder")) + '"></div>' +
        '<div class="kn-postal-msg" role="status"></div></div>'
    );
    onsite.appendChild(postalBox);
    var input = postalBox.querySelector("input");
    input.value = state.postal || "";
    var msg = postalBox.querySelector(".kn-postal-msg");

    var checks = el('<ul class="kn-checks"></ul>');
    [t("where.trust_price"), t("where.trust_payment")].forEach(function (txt) {
      if (txt) checks.appendChild(el("<li>" + icon("check", 16) + "<span>" + esc(txt) + "</span></li>"));
    });
    body.appendChild(checks);

    var foot = setFooter(body, { button: t("where.continue_button"), onClick: proceed });

    function optionCard(mode, ico, title, sub) {
      var card = el(
        '<div class="kn-opt kn-opt-lg">' +
          '<div class="kn-opt-row" role="radio" tabindex="0" aria-checked="false"><span class="kn-radio" aria-hidden="true"></span>' +
          '<span class="kn-opt-ico">' + icon(ico, 22) + "</span>" +
          '<span class="kn-opt-txt"><span class="kn-opt-title">' + esc(title) + '</span><span class="kn-opt-sub">' + esc(sub) + "</span></span></div></div>"
      );
      function choose() {
        if (sel === mode) return;
        sel = mode;
        state._whereSel = mode;
        save();
        sync();
        if (mode === "onsite") input.focus();
      }
      card.firstChild.addEventListener("click", choose);
      card.firstChild.addEventListener("keydown", function (e) {
        if (e.key === " " || e.key === "Enter") {
          e.preventDefault();
          choose();
        }
      });
      card._knMode = mode;
      return card;
    }

    function sync() {
      [onsite, workshop].forEach(function (c) {
        var on = c._knMode === sel;
        c.classList.toggle("on", on);
        c.firstChild.setAttribute("aria-checked", on ? "true" : "false");
      });
      postalBox.hidden = sel !== "onsite";
      msg.innerHTML = "";
      foot.setLabel(t("where.continue_button"));
      if (!sel) {
        foot.setDisabled(true);
        foot.setHint(t("where.choose_hint"));
        return;
      }
      if (sel === "workshop") {
        foot.setDisabled(false);
        foot.setHint("");
        return;
      }
      if ((state.postal || "").length !== 4) {
        foot.setDisabled(true);
        foot.setHint(t("where.postal_hint"));
        return;
      }
      if (zone === "ok") {
        if (localities.length > 1) msg.appendChild(localityChooser());
        msg.appendChild(el('<p class="kn-ok-line">' + icon("check", 16) + "<span>" + esc(t("where.zone_ok")) + "</span></p>"));
        foot.setDisabled(false);
        foot.setHint("");
      } else if (zone === "out") {
        var box = el('<div class="kn-alert"><p class="kn-alert-title"></p></div>');
        box.firstChild.textContent = t("where.out_of_zone_title");
        box.appendChild(outOfZoneMessage(true));
        msg.appendChild(box);
        foot.setDisabled(false);
        foot.setHint("");
        foot.setLabel(t("where.out_of_zone_workshop_button"));
      } else {
        foot.setDisabled(true);
        foot.setHint(zone === "checking" ? t("shared.loading") : t("where.postal_hint"));
      }
    }

    // Localités du code postal (BeST Address) : pastilles, ou liste
    // déroulante quand il y en a beaucoup (6700 Arlon en compte 23).
    function localityChooser() {
      var wrap = el('<div class="kn-localities"><p class="kn-field-label" id="kn-loc-label"></p></div>');
      wrap.firstChild.textContent = t("where.locality_label");
      if (localities.length > 6) {
        var select = el('<select aria-labelledby="kn-loc-label"></select>');
        localities.forEach(function (name) {
          var o = document.createElement("option");
          o.value = o.textContent = name;
          if (name === state.address.city) o.selected = true;
          select.appendChild(o);
        });
        select.addEventListener("change", function () {
          state.address.city = select.value;
          save();
        });
        wrap.appendChild(select);
        return wrap;
      }
      var row = el('<div class="kn-choice-row" role="radiogroup" aria-labelledby="kn-loc-label"></div>');
      localities.forEach(function (name) {
        var on = name === state.address.city;
        var b = el('<button type="button" class="kn-chip' + (on ? " on" : "") + '" role="radio" aria-checked="' + on + '"></button>');
        b.textContent = name;
        b.addEventListener("click", function () {
          state.address.city = name;
          save();
          row.querySelectorAll(".kn-chip").forEach(function (c) {
            var me = c === b;
            c.classList.toggle("on", me);
            c.setAttribute("aria-checked", me ? "true" : "false");
          });
        });
        row.appendChild(b);
      });
      wrap.appendChild(row);
      return wrap;
    }

    var checkTimer = null;
    var checkSeq = 0;
    function check() {
      clearTimeout(checkTimer);
      localities = [];
      if ((state.postal || "").length !== 4) {
        zone = "unknown";
        sync();
        return;
      }
      zone = "checking";
      sync();
      var mine = ++checkSeq;
      var postal = state.postal;
      checkTimer = setTimeout(function () {
        checkPostalZone(postal).then(function (res) {
          if (mine !== checkSeq || !body.isConnected) return;
          zone = res.ok ? "ok" : "out";
          localities = res.localities;
          noteVisit({ out: res.ok ? "" : postal });
          // Code complet et vérifié : le clavier se referme, le bouton et
          // les localités apparaissent.
          if (shadow.activeElement === input) input.blur();
          // Localité : celle déjà choisie si elle existe pour ce code, sinon
          // la principale (le client change d'un toucher).
          if (localities.length && localities.indexOf(state.address.city) < 0) state.address.city = localities[0];
          save();
          sync();
        });
      }, 250);
    }
    input.addEventListener("input", function () {
      var v = input.value.replace(/\D/g, "").slice(0, 4);
      if (v !== input.value) input.value = v;
      state.postal = v;
      // Autre code postal : l'ancienne localité ne vaut plus.
      if (v !== state.address.postal_code) state.address.city = "";
      save();
      check();
    });
    input.addEventListener("keydown", function (e) {
      if (e.key === "Enter" && !foot.button.disabled) proceed();
    });

    function proceed() {
      if (sel === "workshop" || (sel === "onsite" && zone === "out")) {
        state._whereSel = "workshop";
        proceedMode("workshop");
        return;
      }
      if (sel === "onsite" && zone === "ok") {
        // Code postal validé : il sert de point de départ à l'adresse.
        state.address.postal_code = state.postal;
        proceedMode("onsite");
      }
    }

    sync();
    if (sel === "onsite") check();
  }
  function proceedMode(mode) {
    if (state.mode !== mode) state.categoryId = null;
    state.mode = mode;
    ensureCart().then(function () {
      goto("what");
    }, cartStartError);
  }
  // Panne réseau : ne bloque pas une saisie potentiellement valide.
  function checkPostalZone(postal) {
    return api("/zones/check?postal=" + encodeURIComponent(postal))
      .then(function (r) {
        var list = Array.isArray(r.localities) ? r.localities : [];
        state._localities = { postal: postal, list: list };
        return { ok: !!r.ok, localities: list };
      })
      .catch(function () {
        flash(t("where.zone_check_error"));
        return { ok: true, localities: [] };
      });
  }

  // --- Étape 2 : PRESTATION (catégorie → prestation) --------------------------
  function renderWhat(body) {
    body.appendChild(contextChips(true));
    var h = el('<h1 class="kn-h"></h1>');
    h.textContent = t("what.title");
    body.appendChild(h);
    if (!catalog) {
      body.appendChild(loading());
      api("/catalog").then(function (d) {
        catalog = d;
        renderStepInto(clear(body), body.dataset.step);
      });
      return;
    }

    var list = el('<div class="kn-navlist"></div>');
    // Une catégorie qui ne contient qu'une prestation (Matelas, Canapés…) ne
    // mérite pas un écran « choisissez la prestation » à une seule carte : on
    // reste sur la liste des catégories et on passe aux détails.
    var single = state.categoryId ? soleService(findCategory(state.categoryId)) : null;
    if (!state.categoryId || single) {
      var dispo = catalog.categories.filter(function (cat) {
        return categoryHasCompatibleService(cat);
      });

      // Une seule catégorie proposée : on passe directement aux prestations.
      if (dispo.length === 1 && !state.categoryId) {
        state.categoryId = dispo[0].id;
        var only = soleService(dispo[0]);
        renderStepInto(clear(body), body.dataset.step);
        if (only && !state.serviceId) chooseService(only);
        return;
      }

      dispo.forEach(function (cat) {
        list.appendChild(
          navCard(cat.name, cat.description || "", imgUrl(cat.image_path), categoryPriceLabel(cat), categoryInCart(cat), function () {
            state.categoryId = cat.id;
            leaveLaterSteps();
            var svc = soleService(cat);
            if (svc) chooseService(svc);
            else {
              pushHistory("what");
              renderStepInto(clear(body), body.dataset.step);
              scrollToWidgetTop();
            }
          })
        );
      });
    } else {
      var cat = findCategory(state.categoryId);
      servicesIn(cat).forEach(function (svc) {
        list.appendChild(
          navCard(svc.name, svc.short_description || "", imgUrl(svc.image_path), servicePriceLabel(svc), serviceInCart(svc.id), function () {
            chooseService(svc);
          }, svc.badge_label)
        );
      });
    }
    body.appendChild(list);
    if (state.categoryId && !single) {
      body.appendChild(backLink(function () {
        // Entrée d'historique de la catégorie : le retour navigateur la consomme.
        if (history.state && history.state.knStep === "what" && history.state.knCat === state.categoryId) {
          history.back();
          return;
        }
        state.categoryId = null;
        leaveLaterSteps();
        renderStepInto(clear(body), body.dataset.step);
      }, t("what.back_link")));
    }

    // Panier déjà commencé : on peut le rouvrir et passer au rendez-vous.
    if (cartCount() > 0) {
      setFooter(body, { label: t("cart.total_label"), amount: cartTotalLabel(), sub: rugSubLine(), button: t("what.cart_button"), onClick: function () { openCart(); } });
    }
  }
  // Changer de catégorie abandonne la prestation en cours de configuration.
  // Le panier, lui, reste intact.
  function leaveLaterSteps() {
    state.serviceId = null;
    state._serviceConfig = null;
    save();
  }
  function serviceInCart(serviceId) {
    return !!(state.cart && state.cart.items && state.cart.items.some(function (it) { return it.service_id === serviceId; }));
  }
  function categoryInCart(cat) {
    var ids = [];
    (function walk(c) {
      ids.push(c.id);
      (c.children || []).forEach(walk);
    })(cat);
    return catalog.services.some(function (s) {
      return ids.indexOf(s.category_id) >= 0 && serviceInCart(s.id);
    });
  }
  // Prestations compatibles avec le mode choisi, dans la catégorie et ses
  // sous-catégories directes.
  function servicesIn(cat) {
    if (!cat) return [];
    var out = [];
    (cat.children && cat.children.length ? cat.children : [cat]).forEach(function (c) {
      catalog.services.forEach(function (s) {
        if (s.category_id === c.id && serviceSupportsMode(s, state.mode)) out.push(s);
      });
    });
    return out;
  }
  function soleService(cat) {
    var list = servicesIn(cat);
    return list.length === 1 ? list[0] : null;
  }
  function chooseService(svc) {
    if (isRugService(svc)) {
      // Tapis : pas de taille ni d'option, les dimensions de chaque tapis.
      state.serviceId = svc.id;
      state.variantId = null;
      state.extraIds = [];
      state._serviceConfig = { id: svc.id, rug: true };
      state._rugDraft = null;
      goto("details");
      return;
    }
    state.serviceId = svc.id;
    state.variantId = null;
    state.extraIds = [];
    state._serviceConfig = null;
    api("/services/" + svc.id)
      .then(function (cfg) {
        state._serviceConfig = cfg;
        if (cfg.variants.length === 0 && cfg.extras.length === 0) {
          // Rien à configurer : directement dans le panier.
          addToCart();
        } else {
          goto("details");
        }
      })
      .catch(function () {
        goto("details");
      });
  }
  // Une prestation sans info de mode est considérée compatible par défaut,
  // pour ne jamais masquer le catalogue par erreur.
  function serviceSupportsMode(svc, mode) {
    return !svc.modes || svc.modes.length === 0 || svc.modes.indexOf(mode) >= 0;
  }
  function categoryHasCompatibleService(cat) {
    var direct = catalog.services.some(function (s) {
      return s.category_id === cat.id && serviceSupportsMode(s, state.mode);
    });
    if (direct) return true;
    return (cat.children || []).some(categoryHasCompatibleService);
  }
  function findCategory(id) {
    var found = null;
    (function walk(nodes) {
      nodes.forEach(function (n) {
        if (n.id === id) found = n;
        if (n.children) walk(n.children);
      });
    })(catalog.categories);
    return found;
  }
  function findService(id) {
    return (catalog && catalog.services.filter(function (s) { return s.id === id; })[0]) || null;
  }


  // --- Tapis -----------------------------------------------------------------
  // Une prestation « tapis » (kind = rug) demande les dimensions de chaque
  // tapis. Avec une prestation à domicile, le technicien les emporte pendant
  // son passage ; seuls dans le panier, le client choisit une tournée tapis ou
  // le dépôt à l'atelier (à l'étape Rendez-vous). Ils se paient à leur retour,
  // au prix calculé sur les dimensions données (TVAC), ajusté seulement si un
  // tapis est plus grand une fois mesuré.
  function isRugService(svc) {
    return !!(svc && svc.kind === "rug");
  }
  function rugItem() {
    var items = (state.cart && state.cart.items) || [];
    return items.filter(function (it) { return it.kind === "rug"; })[0] || null;
  }
  function rugOnlyCart() {
    return !!(state.cart && state.cart.rugs && state.cart.rugs.alone);
  }
  function hasOtherThanRugs() {
    var items = (state.cart && state.cart.items) || [];
    return items.some(function (it) { return it.kind !== "rug"; });
  }
  function euroRound(cents) {
    return cents % 100 === 0 ? (cents / 100).toLocaleString("fr-BE") + " €" : euro(cents);
  }
  // Prix des tapis, arrondi à l'euro. Prix ferme : il ne change que si un
  // tapis se révèle plus grand une fois mesuré au retrait.
  function rugPrice(cents) {
    return euroRound(rugCents(cents));
  }
  function rugCents(cents) {
    return Math.round((cents || 0) / 100) * 100;
  }
  // Montant des tapis du panier (moins la remise atelier s'ils sont déposés).
  function rugDueCents(R) {
    if (!R) return 0;
    var atelier = R.alone && state.rugHandover && state.rugHandover.mode === "atelier" && R.atelier_estimate_cents != null;
    return rugCents(atelier ? R.atelier_estimate_cents : R.estimate_cents);
  }
  // Sous le total : la part payée au retour des tapis.
  function rugSubLine() {
    var R = state.cart && state.cart.rugs;
    return R && !R.alone ? "dont " + euroRound(rugDueCents(R)) + " au retour des tapis" : "";
  }
  function pctLabel(p) {
    return String(Math.round(p * 10) / 10).replace(".", ",");
  }
  function multiPct() {
    var rp = catalog && catalog.rug_pricing;
    return rp && rp.multi_bp ? rp.multi_bp / 100 : 0;
  }
  function rugUnitPrice(l, w) {
    var rp = catalog && catalog.rug_pricing;
    if (!rp) return 0;
    var m2 = (l * w) / 10000;
    if (m2 <= 0) return 0;
    var total = 0, from = 0;
    for (var i = 0; i < rp.tiers.length; i++) {
      if (m2 <= from) break;
      var to = rp.tiers[i].to == null ? Infinity : rp.tiers[i].to;
      total += (Math.min(m2, to) - from) * rp.tiers[i].rate;
      from = to;
    }
    return Math.max(Math.round(total / 100) * 100, rp.min_rug_cents || 0);
  }
  // Même calcul que le serveur (RugPricing::order) : −X % sur chaque tapis
  // quand le panier contient une autre prestation ; seuls, le plus cher reste
  // plein tarif et le minimum de commande s'applique.
  function rugEstimate(sizes, alone) {
    var rp = (catalog && catalog.rug_pricing) || {};
    var bp = rp.multi_bp || 0;
    var lines = sizes.map(function (z) { return rugUnitPrice(z[0], z[1]); });
    var full = alone && lines.length ? lines.indexOf(Math.max.apply(null, lines)) : -1;
    var sum = 0, multi = 0, nets = [];
    lines.forEach(function (pr, i) {
      var d = bp > 0 && i !== full ? Math.round((pr * bp) / 10000) : 0;
      sum += pr;
      multi += d;
      nets.push(pr - d);
    });
    var after = sum - multi;
    var minimum = alone && after > 0 && after < (rp.min_order_cents || 0) ? rp.min_order_cents - after : 0;
    return { lines: lines, nets: nets, multi: multi, minimum: minimum, total: after + minimum };
  }
  function rugPriceLabel() {
    var rp = catalog && catalog.rug_pricing;
    return rp && rp.min_rug_cents ? t("shared.from_prefix") + euroRound(rp.min_rug_cents) : null;
  }
  function rugsSummary(it) {
    var rugs = (it && it.rugs) || [];
    var m2 = rugs.reduce(function (a, r) { return a + (r.m2 || 0); }, 0);
    return rugs.length + " tapis · " + m2.toLocaleString("fr-BE", { maximumFractionDigits: 1 }) + " m²";
  }
  function editRugs() {
    var svc = catalog && catalog.services.filter(isRugService)[0];
    closeCart();
    if (svc) chooseService(svc);
  }

  function renderRugs(body) {
    body.appendChild(contextChips(false));
    var title = el('<div class="kn-title"><h1 class="kn-h">Vos tapis</h1><p class="kn-sub">Indiquez la longueur et la largeur de chaque tapis.</p></div>');
    body.appendChild(title);
    if (!state._rugDraft || !state._rugDraft.length) {
      var it = rugItem();
      state._rugDraft = it && it.rugs && it.rugs.length
        ? it.rugs.map(function (r) { return [String(r.length), String(r.width)]; })
        : [["", ""]];
    }
    var other = hasOtherThanRugs();
    var rp = (catalog && catalog.rug_pricing) || {};
    var list = el('<div class="kn-rugs"></div>');
    body.appendChild(list);
    var addBtn = el('<button type="button" class="kn-addmore kn-rug-add">' + icon("plus", 18) + "<span>Ajouter un tapis</span></button>");
    addBtn.addEventListener("click", function () {
      state._rugDraft.push(["", ""]);
      save();
      draw();
      var ins = list.querySelectorAll("input");
      if (ins.length > 1) ins[ins.length - 2].focus();
    });
    body.appendChild(addBtn);
    body.appendChild(el('<p class="kn-rug-note">Prix calculé sur vos dimensions. Si un tapis est plus grand une fois mesuré, le prix est ajusté au moment du retrait.</p>'));
    var info = el('<p class="kn-rug-info"></p>');
    info.innerHTML = other
      ? "Le technicien <strong>emporte vos tapis pendant son passage</strong> (environ " + (rp.visit_extra_min || 10) + " minutes de plus). Prêts en 10 jours environ : vous choisirez la date de retour par e-mail. Vous payez les tapis à leur retour."
      : "Si vous réservez aussi une prestation à domicile (canapé, matelas, voiture…), le technicien <strong>emporte vos tapis pendant son passage</strong>. Sinon, nous passons lors d'une tournée tapis ou vous les déposez à l'atelier. Prêts en 10 jours environ : vous choisirez la date de retour par e-mail. Vous payez les tapis à leur retour.";
    body.appendChild(info);

    var foot = setFooter(body, { label: "Tapis", amount: "—", button: "Ajouter mes tapis", icon: "plus", onClick: submit });

    function parse(v) {
      var n = parseInt(String(v).replace(/\D/g, ""), 10);
      return isNaN(n) ? 0 : n;
    }
    function sizes() {
      var out = [];
      state._rugDraft.forEach(function (r) {
        var l = parse(r[0]), w = parse(r[1]);
        if (l >= 20 && w >= 20 && l <= 2000 && w <= 2000) out.push([Math.max(l, w), Math.min(l, w)]);
      });
      return out;
    }
    function draw() {
      clear(list);
      state._rugDraft.forEach(function (r, i) {
        var idL = "kn-rug-l-" + ++fieldSeq, idW = "kn-rug-w-" + ++fieldSeq;
        var row = el(
          '<div class="kn-rug"><div class="kn-rug-head"><strong>Tapis ' + (i + 1) + "</strong>" +
            (state._rugDraft.length > 1 ? '<button type="button" class="kn-link kn-rug-del">Retirer</button>' : "") + "</div>" +
            '<div class="kn-rug-dims"><div class="kn-field"><label for="' + idL + '">Longueur (cm)</label><input id="' + idL + '" type="text" inputmode="numeric" autocomplete="off" maxlength="4" placeholder="ex. 300"></div>' +
            '<span class="kn-rug-x" aria-hidden="true">×</span>' +
            '<div class="kn-field"><label for="' + idW + '">Largeur (cm)</label><input id="' + idW + '" type="text" inputmode="numeric" autocomplete="off" maxlength="4" placeholder="ex. 200"></div></div>' +
            '<p class="kn-rug-price" aria-live="polite"></p></div>'
        );
        var ins = row.querySelectorAll("input");
        ins[0].value = r[0];
        ins[1].value = r[1];
        [0, 1].forEach(function (k) {
          ins[k].addEventListener("input", function () {
            state._rugDraft[i][k] = ins[k].value.replace(/\D/g, "");
            if (ins[k].value !== state._rugDraft[i][k]) ins[k].value = state._rugDraft[i][k];
            save();
            update();
          });
        });
        var del = row.querySelector(".kn-rug-del");
        if (del) {
          del.setAttribute("aria-label", "Retirer le tapis " + (i + 1));
          del.addEventListener("click", function () {
            state._rugDraft.splice(i, 1);
            save();
            draw();
          });
        }
        list.appendChild(row);
      });
      update();
    }
    function update() {
      var all = sizes();
      var est = rugEstimate(all, !other);
      var k = 0;
      list.querySelectorAll(".kn-rug").forEach(function (row, i) {
        var r = state._rugDraft[i];
        var l = parse(r[0]), w = parse(r[1]);
        var pEl = row.querySelector(".kn-rug-price");
        if (!(l >= 20 && w >= 20 && l <= 2000 && w <= 2000)) {
          pEl.textContent = l || w ? "Entre 20 et 2 000 cm" : "";
          return;
        }
        var m2 = ((l * w) / 10000).toLocaleString("fr-BE", { maximumFractionDigits: 1 });
        var full = est.lines[k], net = est.nets[k];
        k++;
        pEl.innerHTML = '<span class="kn-rug-m2">' + esc(m2) + " m²</span><span>" +
          (net < full ? "<s>" + esc(euroRound(Math.round(full / 100) * 100)) + "</s> " : "") + "<strong>" + esc(rugPrice(net)) + "</strong></span>";
      });
      var n = all.length;
      foot.setAmount(n ? rugPrice(est.total) : "—", "Tapis" + (est.multi > 0 ? ", −" + pctLabel(multiPct()) + " % inclus" : ""));
      foot.setLabel(n ? "Ajouter " + n + " tapis" : "Ajouter mes tapis");
      foot.setDisabled(n === 0);
      foot.setHint(est.minimum > 0 ? "Minimum de commande : " + euroRound(rp.min_order_cents) + "." : "");
    }
    var sending = false;
    function submit(retried) {
      if (sending) return;
      var all = sizes();
      var partial = state._rugDraft.some(function (r) {
        var l = parse(r[0]), w = parse(r[1]);
        return (l || w) && !(l >= 20 && w >= 20 && l <= 2000 && w <= 2000);
      });
      if (!all.length || partial) {
        flash("Indiquez la longueur et la largeur de chaque tapis, entre 20 et 2 000 cm.");
        return;
      }
      sending = true;
      ensureCart().then(function () {
        api("/cart/" + state.token + "/rugs", {
          method: "POST",
          body: { replace: true, rugs: all.map(function (z) { return { length: z[0], width: z[1] }; }) },
        })
          .then(function (snap) {
            sending = false;
            state.cart = snap;
            gaCartEvent("add_to_cart", snap, { only: (snap.items || []).filter(function (it) { return it.kind === "rug"; }).map(function (it) { return it.id; }) });
            forgetService(state);
            if (state.categoryId && soleService(findCategory(state.categoryId))) state.categoryId = null;
            goto("what");
            openCart(all.length > 1 ? all.length + " tapis ajoutés" : "Tapis ajouté", true);
          })
          .catch(function (err) {
            sending = false;
            if (err && err.status === 404 && retried !== true && /panier/i.test((err.data && err.data.error) || "panier")) {
              dropCart(true);
              submit(true);
              return;
            }
            flash((err && err.data && err.data.error) || t("details.add_to_cart_error"));
          });
      }, function (err) {
        sending = false;
        cartStartError(err);
      });
    }
    draw();
  }

  // Étape Rendez-vous d'un panier « tapis seuls » : une tournée tapis près de
  // chez le client, ou un créneau de dépôt à l'atelier.
  function renderRugHandover(body) {
    var R = state.cart.rugs || {};
    var h = state.rugHandover || (state.rugHandover = { mode: "home" });
    var title = el('<div class="kn-title"><h1 class="kn-h">Comment nous confier vos tapis ?</h1><p class="kn-sub">Votre panier ne contient que des tapis : on passe lors d\'une tournée tapis, ou vous les déposez à l\'atelier.</p></div>');
    body.appendChild(title);
    var opts = el('<div class="kn-opts" role="radiogroup" aria-label="Comment nous confier vos tapis"></div>');
    var discount = R.atelier_discount_cents ? " · −" + euroRound(R.atelier_discount_cents) : "";
    [["home", "home", "On vient les chercher", "à domicile"], ["atelier", "workshop", "Je les dépose", "atelier" + discount]].forEach(function (o) {
      var on = h.mode === o[0];
      var card = el(
        '<div class="kn-opt kn-opt-lg' + (on ? " on" : "") + '"><div class="kn-opt-row" role="radio" tabindex="0" aria-checked="' + on + '"><span class="kn-radio" aria-hidden="true"></span>' +
          '<span class="kn-opt-ico">' + icon(o[1], 22) + '</span><span class="kn-opt-txt"><span class="kn-opt-title">' + esc(o[2]) + '</span><span class="kn-opt-sub">' + esc(o[3]) + "</span></span></div></div>"
      );
      function pick() {
        if (h.mode === o[0]) return;
        state.rugHandover = h = { mode: o[0] };
        save();
        renderStepInto(clear(body), "slot");
      }
      card.firstChild.addEventListener("click", pick);
      card.firstChild.addEventListener("keydown", function (e) {
        if (e.key === " " || e.key === "Enter") {
          e.preventDefault();
          pick();
        }
      });
      opts.appendChild(card);
    });
    body.appendChild(opts);
    var box = el('<div class="kn-rug-slots"></div>');
    body.appendChild(box);
    box.appendChild(loading());

    var count = R.count || 0;
    var footLabel = count + " tapis" + (R.multi_cents > 0 ? ", −" + pctLabel(multiPct()) + " % sur le 2ᵉ" : "");
    var foot = setFooter(body, {
      label: footLabel,
      amount: rugPrice(h.mode === "atelier" && R.atelier_estimate_cents != null ? R.atelier_estimate_cents : R.estimate_cents),
      button: t("slot.continue_button"),
      onClick: function () {
        if (!(h.mode === "home" ? h.tour_id : h.slot)) {
          flash(h.mode === "home" ? "Choisissez un passage." : "Choisissez un créneau de dépôt.");
          return;
        }
        save();
        goto("contact");
      },
    });

    var a = state.address || {};
    var q = "?mode=" + (h.mode === "atelier" ? "atelier" : "home") +
      "&postal_code=" + encodeURIComponent(a.postal_code || state.postal || "") +
      "&street=" + encodeURIComponent(a.street || "") + "&number=" + encodeURIComponent(a.number || "") + "&city=" + encodeURIComponent(a.city || "");
    api("/cart/" + state.token + "/rug-slots" + q)
      .then(function (res) {
        if (!box.isConnected) return;
        clear(box);
        if (res.estimate_cents != null) foot.setAmount(rugPrice(res.estimate_cents));
        box.appendChild(sectionLabel(h.mode === "atelier" ? "Créneaux de dépôt à l'atelier" : "Prochaines tournées tapis près de chez vous"));
        var slots = res.slots || [];
        noteSlots(slots.map(function (sl) { return sl.date; }));
        if (!slots.length) {
          box.appendChild(el('<p class="kn-muted">' + esc(res.reason || "Aucun créneau pour le moment.") + "</p>"));
          box.appendChild(helpLine());
          return;
        }
        var g = el('<div class="kn-opts" role="radiogroup"></div>');
        slots.forEach(function (sl) {
          var on = h.mode === "home" ? h.tour_id === sl.tour_id : !!(h.slot && h.slot.date === sl.date && h.slot.from === sl.from);
          g.appendChild(optionRow("radio", sl.label, "", on, function () {
            if (h.mode === "home") h.tour_id = sl.tour_id;
            else h.slot = { date: sl.date, from: sl.from, to: sl.to };
            h.label = sl.label;
            save();
            g.querySelectorAll(".kn-opt").forEach(function (x, j) {
              var sel = slots[j] === sl;
              x.classList.toggle("on", sel);
              x.firstChild.setAttribute("aria-checked", sel ? "true" : "false");
            });
          }));
        });
        box.appendChild(g);
        box.appendChild(okLine(h.mode === "atelier"
          ? "Dépôt à l'atelier : la réduction de " + euroRound(R.atelier_discount_cents || 0) + " s'applique si vous venez aussi les rechercher à l'atelier."
          : "Vous recevez l'heure précise (1 h) par SMS la veille."));
      })
      .catch(function (err) {
        if (!box.isConnected) return;
        clear(box);
        box.appendChild(el('<p class="kn-muted">' + esc((err && err.data && err.data.error) || t("shared.generic_error")) + "</p>"));
      });
  }

  // --- Étape 3 : CONFIGURATION (taille, options, prix en bas) -----------------
  function renderDetails(body) {
    if (!state.serviceId) return;
    if (catalog && isRugService(findService(state.serviceId))) {
      renderRugs(body);
      return;
    }
    body.appendChild(contextChips(false));
    var cfg = state._serviceConfig;
    if (!cfg || cfg.id !== state.serviceId) {
      body.appendChild(loading());
      api("/services/" + state.serviceId).then(function (d) {
        state._serviceConfig = d;
        renderStepInto(clear(body), body.dataset.step);
      });
      return;
    }
    var svc = findService(state.serviceId);
    var title = el('<div class="kn-title"><h1 class="kn-h"></h1></div>');
    title.firstChild.textContent = (svc && svc.name) || cfg.name || t("details.title");
    body.appendChild(title);

    // Taille / formule : un seul choix, présélectionné (celle marquée par
    // défaut dans l'admin, sinon la première).
    if (cfg.variants.length && !state.variantId) {
      var defaultVariant = cfg.variants.filter(function (v) { return v.is_default; })[0] || cfg.variants[0];
      state.variantId = defaultVariant.id;
    }
    if (cfg.variants.length) {
      body.appendChild(sectionLabel(t("details.variants_heading")));
      var vgroup = el('<div class="kn-opts" role="radiogroup"></div>');
      vgroup.setAttribute("aria-label", t("details.variants_heading"));
      cfg.variants.forEach(function (v) {
        var vp = v.prices && v.prices[state.mode] != null ? v.prices[state.mode] : null;
        var vLabel = vp == null ? "" : cfg.booking_mode === "request" ? t("shared.from_prefix") + tvacShort(vp) : tvacExact(vp);
        vgroup.appendChild(
          optionRow("radio", v.label, vLabel, state.variantId === v.id, function () {
            state.variantId = v.id;
            save();
            renderStepInto(clear(body), body.dataset.step);
          }, imgUrl(v.image_path), v.description)
        );
      });
      body.appendChild(vgroup);
    }

    // Options : choix multiples.
    if (cfg.extras.length) {
      body.appendChild(sectionLabel(t("details.extras_heading")));
      var xgroup = el('<div class="kn-opts"></div>');
      cfg.extras.forEach(function (x) {
        var on = state.extraIds.indexOf(x.id) >= 0;
        xgroup.appendChild(
          optionRow("check", x.label, "+" + tvac(x.price_cents), on, function () {
            toggleExtra(x, state.extraIds.indexOf(x.id) < 0, cfg);
            save();
            renderStepInto(clear(body), body.dataset.step);
          }, imgUrl(x.image_path), x.description)
        );
      });
      body.appendChild(xgroup);
    }

    if (needsUtilities(state.serviceId)) {
      var prep = el('<div class="kn-util-prep"><span class="kn-util-icos">' + icon("drop") + icon("plug") + "</span><span><strong></strong><small></small></span></div>");
      prep.querySelector("strong").textContent = t("utilities.prep_label");
      prep.querySelector("small").textContent = catalog.utilities.prep;
      body.appendChild(prep);
    }
    body.appendChild(okLine(cfg.booking_mode === "request" ? t("details.quote_reassurance") : t("details.price_reassurance")));

    var foot = setFooter(body, {
      label: t("details.footer_label"),
      amount: "…",
      button: t("details.add_to_cart_button"),
      icon: "plus",
      onClick: function () {
        // Véhicule à domicile : l'eau et l'électricité d'abord.
        if (needsUtilities(state.serviceId) && !(state.cart && state.cart.utilities_ok)) askBeforeAdding(cfg);
        else addToCart();
      },
    });
    livePrice(foot, cfg);
  }
  function toggleExtra(x, on, cfg) {
    if (on && x.selection_type === "radio" && x.exclusive_group) {
      // Exclusivité : retire les autres options du même groupe.
      state.extraIds = state.extraIds.filter(function (id) {
        var other = cfg.extras.find(function (z) { return z.id === id; });
        return !(other && other.exclusive_group === x.exclusive_group);
      });
    }
    if (on) {
      if (state.extraIds.indexOf(x.id) < 0) state.extraIds.push(x.id);
    } else {
      state.extraIds = state.extraIds.filter(function (id) { return id !== x.id; });
    }
  }
  // Prix de la prestation en cours, dans la barre du bas.
  var priceSeq = 0;
  function livePrice(foot, cfg) {
    var mine = ++priceSeq;
    var line = {
      service_id: state.serviceId,
      mode: state.mode,
      variant_id: state.variantId || 0,
      extra_ids: state.extraIds,
      quantity: state.quantity,
    };
    api("/quote", { method: "POST", body: { lines: [line] } })
      .then(function (q) {
        if (mine !== priceSeq) return;
        var isQuote = cfg.booking_mode === "request";
        foot.setAmount(isQuote && !q.total_tvac_cents ? t("shared.on_quote") : (isQuote ? t("shared.from_prefix") : "") + q.total_tvac_formatted);
      })
      .catch(function (err) {
        if (mine !== priceSeq) return;
        foot.setAmount("—");
        foot.setDisabled(true);
        foot.setHint((err && err.data && err.data.error) || t("details.unavailable_mode_error"));
      });
  }
  // --- Eau et électricité (véhicules à domicile) -------------------------------
  // Sans elles, le nettoyage à domicile est impossible : la question est posée
  // avant l'ajout au panier, et « Non » propose l'atelier avec son prix.
  function needsUtilities(serviceId) {
    var s = catalog && catalog.utilities ? findService(serviceId) : null;
    return !!(s && s.needs_utilities && state.mode === "onsite");
  }
  /**
   * La question, dans le tiroir.
   * ctx.yes()            « Oui, j'ai les deux »
   * ctx.offer()          promesse { label, now, then } (prix TVAC) ou null
   * ctx.workshop()       passer à l'atelier
   * ctx.skipLabel/skip() renoncer
   */
  function askUtilities(ctx) {
    var T = (catalog && catalog.utilities) || {};
    var show = ctx.show || sheet;
    var busy = false;
    var run = function (fn) {
      return function () {
        if (busy) return;
        busy = true;
        Promise.resolve(fn()).then(function () { busy = false; }, function () { busy = false; });
      };
    };
    var button = function (cls, label, fn) {
      var b = el('<button type="button" class="' + cls + '"></button>');
      b.textContent = label;
      b.addEventListener("click", run(fn));
      return b;
    };
    var question = function () {
      show(T.question, function (box) {
        box.appendChild(el('<p class="kn-util-help">' + esc(T.help) + "</p>"));
        box.appendChild(el('<div class="kn-util-two"><span>' + icon("drop") + "<strong>" + esc(t("utilities.tap_label")) + "</strong></span><span>" +
          icon("plug") + "<strong>" + esc(t("utilities.socket_label")) + "</strong></span></div>"));
        box.appendChild(button("kn-btn kn-btn-primary kn-btn-block", t("utilities.yes_button"), ctx.yes));
        box.appendChild(button("kn-btn kn-btn-ghost kn-btn-block", t("utilities.no_button"), function () {
          noteVisit({ util: true });
          return ctx.offer().then(refusal, function () { refusal(null); });
        }));
      });
    };
    var refusal = function (offer) {
      // Comme les cartes du catalogue : 79,99 € (arrondi de TVA) se lit 80 €.
      var price = function (c) { return euroRound(c % 100 === 99 ? c + 1 : c); };
      show(offer ? t("utilities.workshop_title") : t("utilities.impossible_title"), function (box) {
        box.appendChild(el('<p class="kn-util-help">' + esc(offer ? T.no : ctx.impossible || t("utilities.impossible_text")) + "</p>"));
        if (offer) {
          var card = el('<div class="kn-util-offer"><p class="kn-util-price"><strong></strong><span></span></p><p>' + icon("pin", 18) + "<span></span></p><p>" + icon("check", 18) + "<span></span></p></div>");
          card.querySelector("strong").textContent = offer.label + t("utilities.workshop_suffix");
          card.querySelector(".kn-util-price span").innerHTML = (offer.then !== offer.now ? "<s>" + esc(price(offer.now)) + "</s> " : "") + "<b>" + esc(price(offer.then)) + "</b>";
          card.children[1].lastChild.textContent = workshopAddress();
          card.children[2].lastChild.textContent = t("utilities.workshop_same");
          box.appendChild(card);
          box.appendChild(button("kn-btn kn-btn-primary kn-btn-block", t("utilities.workshop_button") + ", " + price(offer.then), ctx.workshop));
        }
        box.appendChild(button("kn-btn kn-btn-ghost kn-btn-block", t("utilities.finally_button"), ctx.yes));
        if (ctx.skip) box.appendChild(button("kn-link kn-util-skip", ctx.skipLabel, ctx.skip));
        if (!offer) box.appendChild(helpLine());
      });
    };
    question();
  }
  function workshopAddress() {
    return (catalog && catalog.contact && catalog.contact.workshop_address) || t("shared.mode_workshop");
  }
  /** Avant l'ajout d'un véhicule à domicile. */
  function askBeforeAdding(cfg) {
    var variant = cfg.variants.filter(function (v) { return v.id === state.variantId; })[0];
    var name = variant ? variant.label : cfg.name;
    var priced = function (mode) {
      return api("/quote", { method: "POST", body: { lines: [{
        service_id: state.serviceId, mode: mode, variant_id: state.variantId || 0, extra_ids: state.extraIds, quantity: state.quantity,
      }] } });
    };
    askUtilities({
      yes: function () { return addToCart({ utilities: true }); },
      offer: function () {
        return Promise.all([priced("onsite"), priced("workshop")]).then(function (q) {
          return { label: name, now: q[0].total_tvac_cents, then: q[1].total_tvac_cents };
        });
      },
      workshop: function () { return addToCart({ mode: "workshop" }); },
      skipLabel: t("utilities.skip_button"),
      skip: function () {
        closeCart();
        state.serviceId = null;
        state.variantId = null;
        state.extraIds = [];
        state._serviceConfig = null;
        goto("what");
        flash(t("utilities.skipped_notice"));
      },
    });
  }
  /** Panier repris (ancien, relance, « réserver à nouveau ») : même question, avant la date. */
  function askForCart() {
    var send = function (answer) {
      return api("/cart/" + state.token + "/utilities", { method: "POST", body: { answer: answer } }).then(function (snap) {
        state.cart = snap;
        save();
        updateHeader(state.step);
        return snap;
      }).catch(function (err) {
        if (err && err.status === 404) {
          closeCart();
          dropCart();
        } else flash((err && err.data && err.data.error) || t("shared.generic_error"));
        throw err;
      });
    };
    var offer = state.cart.workshop_offer;
    askUtilities({
      yes: function () {
        return send("yes").then(function () {
          noteVisit({ util: false });
          closeCart();
          goto("slot");
        });
      },
      offer: function () { return Promise.resolve(offer ? { label: offer.label, now: offer.now_cents, then: offer.then_cents } : null); },
      workshop: function () {
        return send("workshop").then(function () { noteVisit({ util: false }); openCart(offer.label + t("utilities.added_workshop_suffix"), true); });
      },
      skipLabel: t("utilities.remove_button"),
      skip: function () {
        var gone = state.cart.items.filter(function (it) { return it.needs_utilities; });
        return gone.reduce(function (p, it) {
          return p.then(function () {
            return api("/cart/" + state.token + "/items/" + it.id, { method: "DELETE" }).then(function (snap) { state.cart = snap; });
          });
        }, Promise.resolve()).then(function () {
          save();
          updateHeader(state.step);
          if (cartCount() === 0 && state.step !== "what") {
            closeCart();
            goto("what");
          } else openCart();
        });
      },
    });
  }
  function cartAsksUtilities() {
    return !!(state.cart && state.cart.needs_utilities && !state.cart.utilities_ok && !isQuoteCart());
  }

  var adding = false;
  // opts.utilities : « Oui » à la question ; opts.mode : l'atelier plutôt que chez soi.
  function addToCart(opts, retried) {
    if (adding) return Promise.resolve();
    adding = true;
    opts = opts || {};
    var body = {
      service_id: state.serviceId,
      mode: opts.mode || state.mode,
      variant_id: state.variantId || 0,
      extra_ids: state.extraIds,
      quantity: state.quantity,
    };
    if (opts.utilities) body.utilities = true;
    return ensureCart().then(function () {
      return api("/cart/" + state.token + "/items", { method: "POST", body: body })
        .then(function (snap) {
          adding = false;
          // La ligne ajoutée : la plus récente du panier.
          var before = (state.cart && state.cart.items ? state.cart.items : []).map(function (it) { return it.id; });
          var added = snap.items.filter(function (it) { return before.indexOf(it.id) < 0; })[0];
          state.cart = snap;
          if (added) gaCartEvent("add_to_cart", snap, { only: [added.id] });
          noteVisit({ util: false });
          state.serviceId = null;
          state.variantId = null;
          state.extraIds = [];
          state._serviceConfig = null;
          if (state.categoryId && soleService(findCategory(state.categoryId))) state.categoryId = null;
          goto("what");
          if (added && opts.mode === "workshop") openCart(added.label + t("utilities.added_workshop_suffix"), true);
          else openCart(added ? added.label : null);
        })
        .catch(function (err) {
          adding = false;
          if (err && err.status === 404 && !retried) {
            // Panier expiré : on en ouvre un nouveau et on réessaie.
            dropCart(true);
            return addToCart(opts, true);
          }
          flash((err && err.data && err.data.error) || t("details.add_to_cart_error"));
        });
    }, function (err) {
      adding = false;
      cartStartError(err);
    });
  }

  // --- Panier (tiroir) ---------------------------------------------------------
  // Il monte du bas de l'écran (sur ordinateur : glisse depuis la droite)
  // par-dessus l'étape en cours, au lieu d'être une étape de plus.
  var drawerOpen = false;
  var drawerReturnFocus = null;
  function openCart(addedLabel, rawLabel) {
    renderCartInto(drawerEl, addedLabel, rawLabel);
    if (!drawerOpen && !addedLabel && cartCount() > 0) gaCartEvent("view_cart", state.cart);
    showDrawer();
  }
  /** Autre contenu dans le même tiroir : un titre, une croix, puis fill(box). */
  function sheet(title, fill) {
    clear(drawerEl);
    drawerEl.appendChild(el('<div class="kn-drawer-grip" aria-hidden="true"></div>'));
    drawerEl.appendChild(drawerHead(title));
    fill(drawerEl);
    drawerEl.scrollTop = 0;
    showDrawer();
  }
  function drawerHead(title) {
    var head = el('<div class="kn-drawer-head"><h2 class="kn-h2" id="kn-drawer-title"></h2><button type="button" class="kn-drawer-close">' + icon("close", 18) + "</button></div>");
    head.firstChild.textContent = title;
    head.lastChild.setAttribute("aria-label", title === t("cart.title") ? t("cart.close_label") : "Fermer");
    head.lastChild.addEventListener("click", function () { closeCart(); });
    return head;
  }
  function showDrawer() {
    if (!drawerOpen) {
      drawerOpen = true;
      drawerReturnFocus = shadow.activeElement || document.activeElement;
      drawerWrap.hidden = false;
      document.addEventListener("keydown", onDrawerKey, true);
      // Laisse le navigateur peindre l'état fermé avant d'animer.
      requestAnimationFrame(function () {
        requestAnimationFrame(function () {
          drawerWrap.classList.add("open");
        });
      });
      lockPageScroll(true);
    }
    var close = drawerEl.querySelector(".kn-drawer-close");
    if (close) close.focus({ preventScroll: true });
  }
  function closeCart(opts) {
    if (!drawerOpen) return;
    drawerOpen = false;
    drawerWrap.classList.remove("open");
    document.removeEventListener("keydown", onDrawerKey, true);
    lockPageScroll(false);
    var wrap = drawerWrap;
    setTimeout(function () {
      if (!drawerOpen) wrap.hidden = true;
    }, prefersReducedMotion() ? 0 : 260);
    if (drawerReturnFocus && drawerReturnFocus.focus && !(opts && opts.keepHistory)) {
      try { drawerReturnFocus.focus({ preventScroll: true }); } catch (e) {}
    }
  }
  function onDrawerKey(e) {
    if (e.key === "Escape") {
      e.preventDefault();
      closeCart();
      return;
    }
    // Le focus reste dans le tiroir tant qu'il est ouvert.
    if (e.key === "Tab") {
      var f = drawerEl.querySelectorAll("button, a[href], input");
      if (!f.length) return;
      var first = f[0], last = f[f.length - 1];
      var active = shadow.activeElement;
      if (e.shiftKey && (active === first || active === drawerEl)) {
        e.preventDefault();
        last.focus();
      } else if (!e.shiftKey && active === last) {
        e.preventDefault();
        first.focus();
      }
    }
  }
  var savedOverflow = null;
  function lockPageScroll(on) {
    if (!scroller) return;
    if (on) {
      if (savedOverflow === null) savedOverflow = scroller.style.overflowY;
      scroller.style.overflowY = "hidden";
    } else if (savedOverflow !== null) {
      scroller.style.overflowY = savedOverflow;
      savedOverflow = null;
    }
  }
  function renderCartInto(box, addedLabel, rawLabel) {
    clear(box);
    box.appendChild(el('<div class="kn-drawer-grip" aria-hidden="true"></div>'));
    if (addedLabel) {
      var ok = el('<p class="kn-added" role="status">' + icon("check") + "<span></span></p>");
      ok.lastChild.textContent = addedLabel + (rawLabel ? "" : t("cart.added_suffix"));
      box.appendChild(ok);
    }
    box.appendChild(drawerHead(t("cart.title")));

    if (cartCount() === 0) {
      box.appendChild(el('<p class="kn-muted">' + esc(t("cart.empty_message")) + "</p>"));
      var add0 = el('<button class="kn-btn kn-btn-primary" type="button"></button>');
      add0.textContent = t("cart.empty_button");
      add0.addEventListener("click", function () { addAnother(); });
      box.appendChild(add0);
      return;
    }

    var ul = el('<ul class="kn-cart-lines"></ul>');
    state.cart.items.forEach(function (it) {
      var li = el(
        '<li><span class="kn-cart-txt"><span class="kn-cart-name"></span><span class="kn-cart-meta"></span></span>' +
          '<span class="kn-cart-price"></span><button type="button" class="kn-cart-del">' + icon("trash") + "</button></li>"
      );
      if (it.kind === "rug") {
        var R0 = state.cart.rugs || {};
        li.querySelector(".kn-cart-name").textContent = rugsSummary(it);
        li.querySelector(".kn-cart-meta").textContent = (R0.alone ? "Tournée tapis ou dépôt à l'atelier" : "Emportés pendant le passage") +
          " · payés au retour" + (R0.multi_cents > 0 ? " · −" + pctLabel(multiPct()) + " % inclus" : "");
        li.querySelector(".kn-cart-price").textContent = rugPrice(R0.estimate_cents);
        var edit = el('<button type="button" class="kn-link kn-cart-edit">Modifier</button>');
        edit.addEventListener("click", editRugs);
        li.querySelector(".kn-cart-txt").appendChild(edit);
      } else {
        li.querySelector(".kn-cart-name").textContent = it.label + (it.quantity > 1 ? " ×" + it.quantity : "");
        li.querySelector(".kn-cart-meta").textContent = modeLabel(it.mode) + " · " + it.unit_duration_min * it.quantity + " min";
        li.querySelector(".kn-cart-price").textContent = !it.unit_price_cents ? t("shared.on_quote") : tvacExact(it.unit_price_cents * it.quantity);
        // Un véhicule passé à l'atelier : où le déposer.
        if (it.mode === "workshop" && it.vehicle) {
          var adr = el('<span class="kn-cart-meta"></span>');
          adr.textContent = workshopAddress();
          li.querySelector(".kn-cart-txt").appendChild(adr);
        }
      }
      var del = li.querySelector(".kn-cart-del");
      del.setAttribute("aria-label", t("cart.remove_label") + " " + it.label);
      del.addEventListener("click", function () {
        del.disabled = true;
        var cartBefore = state.cart;
        api("/cart/" + state.token + "/items/" + it.id, { method: "DELETE" })
          .then(function (snap) {
            gaCartEvent("remove_from_cart", cartBefore, { only: [it.id] });
            state.cart = snap;
            save();
            renderCartInto(box, null);
            updateHeader(state.step);
            var close = box.querySelector(".kn-drawer-close");
            if (close) close.focus({ preventScroll: true });
            // L'écran derrière dépend du panier (total, « dans le panier »).
            var panel = currentPanel();
            if (panel) {
              if (cartCount() === 0 && state.step !== "what" && state.step !== "where" && state.step !== "details") {
                closeCart();
                goto("what");
              } else if (state.step === "what" || state.step === "slot" || state.step === "contact" || state.step === "recap") {
                renderStepInto(clear(panel), state.step);
              }
            }
          })
          .catch(function (err) {
            del.disabled = false;
            if (err && err.status === 404) {
              closeCart();
              dropCart();
              return;
            }
            flash(t("shared.generic_error"));
          });
      });
      ul.appendChild(li);
    });
    box.appendChild(ul);

    var p = state.cart.pricing;
    var R = state.cart.rugs;
    var shownDiscount = p ? (R ? (R.alone ? 0 : p.due_now_cumul_cents || 0) : p.cumul_discount_cents) : 0;
    if (shownDiscount > 0) {
      box.appendChild(el('<p class="kn-cart-row kn-ok"><span>' + esc(t("cart.discount_label")) + "</span><span>−" + tvacOff(shownDiscount) + "</span></p>"));
    }
    var tot = el('<p class="kn-cart-total"><span></span><strong></strong></p>');
    tot.firstChild.textContent = R && R.alone ? "Total TVAC, payé au retour" : isQuoteCart() ? t("recap.quote_total_label") : t("cart.total_label");
    tot.lastChild.textContent = cartTotalLabel();
    box.appendChild(tot);
    if (R && !R.alone) {
      box.appendChild(el('<p class="kn-cart-row kn-cart-split"><span>Le jour de la prestation</span><span>' + esc(euroRound(p.due_now_tvac_cents || 0)) + "</span></p>"));
      box.appendChild(el('<p class="kn-cart-row kn-cart-split"><span>Au retour des tapis</span><span>' + esc(euroRound(rugDueCents(R))) + "</span></p>"));
    }
    box.appendChild(el('<p class="kn-cart-foot">' + esc(R && R.alone ? "Vous choisissez ensuite le passage ou le dépôt à l'atelier." : isQuoteCart() ? t("cart.quote_notice") : t("cart.footnote")) + "</p>"));

    if (state.cart.two_places && !state.cart.blocked) box.appendChild(el('<p class="kn-util-note">' + esc(t("utilities.two_places")) + "</p>"));
    if (state.cart.blocked) box.appendChild(el('<p class="kn-alert">' + esc(state.cart.blocked) + "</p>"));

    var go = el('<button class="kn-btn kn-btn-primary kn-btn-block" type="button"></button>');
    if (state.cart.blocked) go.disabled = true;
    go.innerHTML = "<span>" + esc(rugOnlyCart() ? "Choisir le passage" : isQuoteCart() ? t("cart.checkout_quote_button") : t("cart.checkout_button")) + "</span>" + icon("arrow");
    go.addEventListener("click", function () {
      gaCartEvent("begin_checkout", state.cart);
      // Les questions dépendent du contenu du panier : rechargées à l'écran
      // des coordonnées.
      state._form = null;
      if (cartAsksUtilities()) {
        askForCart();
        return;
      }
      goto(isQuoteCart() ? "contact" : "slot");
    });
    box.appendChild(go);
    var more = el('<button class="kn-addmore" type="button">' + icon("plus", 18) + "<span></span></button>");
    more.lastChild.textContent = t("cart.add_another_button");
    more.addEventListener("click", addAnother);
    box.appendChild(more);
    // « −10 % sur la 2ᵉ prestation et les suivantes » sous le bouton.
    var pct = state.cart.multi_percent;
    if (pct > 0 && t("cart.multi_hint")) {
      var mh = el('<p class="kn-multi-hint"></p>');
      mh.textContent = t("cart.multi_hint").replace("{percent}", pctLabel(pct));
      box.appendChild(mh);
    }
  }
  function addAnother() {
    if (state.categoryId && soleService(findCategory(state.categoryId))) state.categoryId = null;
    closeCart();
    if (state.step !== "what") goto("what");
  }

  // --- Questions sur la prestation (sur l'écran des coordonnées) -------------
  // Les questions du formulaire publié (/admin/formulaire), pertinentes pour
  // le panier. Avant : une étape à part entière ; désormais une section de
  // l'écran Coordonnées, pour un parcours en six étapes.
  function intakeSection(hasOnsite) {
    var wrap = el('<div class="kn-intake"></div>');
    if (!state._form || !state._form.fields || state._form.fields.length === 0) return wrap;
    var h = el('<h2 class="kn-h2"></h2>');
    h.textContent = t("intake.title");
    wrap.appendChild(h);
    var container = el('<div class="kn-intake-fields"></div>');
    wrap.appendChild(container);
    renderFormFields(container, hasOnsite);
    wrap.appendChild(el('<p class="kn-muted">' + esc(t("intake.reassurance")) + "</p>"));
    return wrap;
  }
  // Champs effectivement visibles/requis après application des conditions.
  function formState(hasOnsite) {
    var st = {};
    state._form.fields.forEach(function (f) {
      var onsiteOnly = f.config && f.config.onsite_only;
      st[f.field_key] = { field: f, visible: onsiteOnly ? hasOnsite : true, required: !!f.is_required };
    });
    var byId = {};
    state._form.fields.forEach(function (f) { byId[f.id] = f; });
    state._form.conditions.forEach(function (c) {
      var src = byId[c.source_field_id], tgt = byId[c.target_field_id];
      if (!src || !tgt) return;
      var val = state.answers[src.field_key];
      if (!condMatches(val, c.operator, c.compare_value)) return;
      var s = st[tgt.field_key];
      if (c.action === "show") s.visible = true;
      else if (c.action === "hide") s.visible = false;
      else if (c.action === "require") s.required = true;
      else if (c.action === "optional") s.required = false;
    });
    return st;
  }
  function condMatches(val, op, cmp) {
    switch (op) {
      case "eq": return String(val) === String(cmp);
      case "neq": return String(val) !== String(cmp);
      case "in": return String(cmp || "").split(",").map(function (s) { return s.trim(); }).indexOf(String(val)) >= 0;
      case "filled": return val != null && String(val).trim() !== "";
      case "empty": return val == null || String(val).trim() === "";
      default: return false;
    }
  }
  function renderFormFields(container, hasOnsite) {
    var st = formState(hasOnsite);
    var nodes = [];
    state._form.fields.forEach(function (f) {
      if (!st[f.field_key].visible) return;
      var node = fieldNode(f, st[f.field_key].required, hasOnsite, container);
      if (node) nodes.push(node);
    });
    // Remplacement d'un bloc : pas d'état intermédiaire vide.
    if (container.replaceChildren) container.replaceChildren.apply(container, nodes);
    else {
      container.innerHTML = "";
      nodes.forEach(function (n) { container.appendChild(n); });
    }
  }
  // Questions visibles et requises : ne redessiner que si cela change.
  function visibleSignature(hasOnsite) {
    var st = formState(hasOnsite);
    return Object.keys(st).map(function (k) {
      return k + (st[k].visible ? "v" : "") + (st[k].required ? "r" : "");
    }).join("|");
  }
  // Les champs du formulaire dynamique portaient le même défaut que ceux des
  // coordonnées : libellé et champ frères, sans association. `data-field` vaut
  // ici la clé du champ, car c'est elle que FormValidator renvoie dans
  // `fields` quand le serveur revalide les réponses.
  function fieldNode(f, required, hasOnsite, container) {
    var label = f.label;
    var star = required ? ' <span class="kn-req" aria-hidden="true">*</span>' : "";
    var id = "kn-q-" + ++fieldSeq;
    var req = required ? ' required aria-required="true"' : "";
    var errP = '<p class="kn-field-error" id="' + id + '-err" hidden></p>';
    var attrs = ' id="' + id + '"' + req + ' aria-describedby="' + id + '-err"';

    if (f.field_type === "radio" || f.field_type === "select" || f.field_type === "cards") {
      // Groupe de boutons : pas de champ natif à étiqueter, on décrit donc le
      // groupe lui-même (role=group + aria-labelledby).
      var wrap = el(
        '<div class="kn-field" data-field="' + esc(f.field_key) + '">' +
          '<span class="kn-field-label" id="' + id + '">' + esc(label) + star + "</span>" +
          errP +
          "</div>"
      );
      var row = el('<div class="kn-choice-row" role="group" aria-labelledby="' + id + '"></div>');
      (f.options || []).forEach(function (o) {
        var selected = state.answers[f.field_key] === o.value;
        var b = el(
          '<button type="button" class="kn-chip ' + (selected ? "on" : "") + '" aria-pressed="' +
            (selected ? "true" : "false") + '">' + esc(o.label) + "</button>"
        );
        b.addEventListener("click", function () {
          var before = visibleSignature(hasOnsite);
          state.answers[f.field_key] = o.value;
          clearFieldError(wrap);
          if (visibleSignature(hasOnsite) !== before) {
            renderFormFields(container, hasOnsite);
            return;
          }
          row.querySelectorAll(".kn-chip").forEach(function (c) {
            var me = c === b;
            c.classList.toggle("on", me);
            c.setAttribute("aria-pressed", me ? "true" : "false");
          });
        });
        row.appendChild(b);
      });
      wrap.insertBefore(row, wrap.querySelector(".kn-field-error"));
      return wrap;
    }
    if (f.field_type === "checkbox") {
      var w2 = el(
        '<div class="kn-field" data-field="' + esc(f.field_key) + '">' +
          '<label class="kn-extra"><span>' + esc(label) + star + "</span>" +
          '<input id="' + id + '" type="checkbox" ' + (state.answers[f.field_key] === "yes" ? "checked" : "") + "></label>" +
          errP +
          "</div>"
      );
      w2.querySelector("input").addEventListener("change", function (e) {
        state.answers[f.field_key] = e.target.checked ? "yes" : "no";
        clearFieldError(w2);
      });
      return w2;
    }
    if (f.field_type === "textarea") {
      var w3 = el(
        '<div class="kn-field" data-field="' + esc(f.field_key) + '">' +
          '<label for="' + id + '">' + esc(label) + star + "</label>" +
          "<textarea" + attrs + ' rows="2" style="width:100%;min-height:64px;padding:8px;border:1px solid var(--line);border-radius:8px;font:inherit;">' +
          esc(state.answers[f.field_key] || "") + "</textarea>" +
          errP +
          "</div>"
      );
      w3.querySelector("textarea").addEventListener("input", function (e) {
        state.answers[f.field_key] = e.target.value;
        clearFieldError(w3);
      });
      return w3;
    }
    // text, number, date, consent, autres → input
    var type = f.field_type === "number" ? "number" : f.field_type === "date" ? "date" : "text";
    var inputmode = f.field_type === "number" ? ' inputmode="numeric"' : "";
    var w4 = el(
      '<div class="kn-field" data-field="' + esc(f.field_key) + '">' +
        '<label for="' + id + '">' + esc(label) + star + "</label>" +
        '<input type="' + type + '"' + attrs + inputmode + ' value="' + esc(state.answers[f.field_key] || "") + '">' +
        errP +
        "</div>"
    );
    w4.querySelector("input").addEventListener("input", function (e) {
      state.answers[f.field_key] = e.target.value;
      clearFieldError(w4);
    });
    return w4;
  }

  // Renvoie les erreurs par clé de champ, et non un simple booléen : le
  // message doit pouvoir s'afficher sous le champ concerné.
  function formErrors(hasOnsite) {
    var st = formState(hasOnsite);
    var errors = {};
    state._form.fields.forEach(function (f) {
      var m = st[f.field_key];
      if (!m.visible || !m.required) return;
      var v = state.answers[f.field_key];
      if (v == null || String(v).trim() === "") errors[f.field_key] = t("shared.field_required");
    });
    return errors;
  }

  // --- Étape 5 : COORDONNÉES (+ questions sur la prestation) ------------------
  function renderContact(body) {
    var title = el('<div class="kn-title"><h1 class="kn-h"></h1></div>');
    title.firstChild.textContent = t("contact.title");
    body.appendChild(title);
    var banner = resumeBanner();
    if (banner) title.appendChild(banner);
    if (!state._form) {
      body.appendChild(loading());
      api("/form?token=" + encodeURIComponent(state.token))
        .then(function (f) {
          state._form = f;
        })
        .catch(function () {
          state._form = { fields: [], conditions: [] };
        })
        .then(function () {
          save();
          renderStepInto(clear(body), body.dataset.step);
        });
      return;
    }
    var hasOnsite = cartHasMode("onsite") && !(rugOnlyCart() && state.rugHandover && state.rugHandover.mode === "atelier");

    var who = el('<div class="kn-grid2"></div>');
    who.appendChild(textField("customer", "first_name", t("contact.first_name_label"), "given-name", "text", { required: true }));
    who.appendChild(textField("customer", "last_name", t("contact.last_name_label"), "family-name", "text", { required: true }));
    body.appendChild(who);
    body.appendChild(textField("customer", "email", t("contact.email_label"), "email", "email", { required: true }));
    // Le formulaire promet un SMS au départ du technicien : le téléphone n'est
    // pas optionnel.
    body.appendChild(textField("customer", "phone", t("contact.phone_label"), "tel", "tel", { required: true, inputmode: "tel" }));

    if (hasOnsite) {
      body.appendChild(sectionTitle(t("contact.address_heading")));
      var street = el('<div class="kn-grid-31"></div>');
      var streetField = textField("address", "street", t("contact.street_label"), "address-line1", "text", { required: true });
      street.appendChild(streetField);
      // Pas d'autocomplétion sur le numéro : le navigateur y recopiait la
      // rue entière (« address-line2 » n'est pas un numéro de maison).
      var numberField = textField("address", "number", t("contact.number_label"), "off", "text", { required: true });
      street.appendChild(numberField);
      body.appendChild(street);
      // « Rue de la Gare 12 » saisi d'un bloc : le numéro passe dans sa case.
      streetField.querySelector("input").addEventListener("blur", function (e) {
        var parts = splitStreet(e.target.value);
        if (!parts || (state.address.number || "").trim() !== "") return;
        state.address.street = e.target.value = parts[0];
        state.address.number = numberField.querySelector("input").value = parts[1];
        clearFieldError(numberField);
        clearFieldError(streetField);
        save();
      });
      // Repris du premier écran, où il a été vérifié. Le client peut le
      // corriger ici.
      if (!state.address.postal_code) state.address.postal_code = state.postal;
      var town = el('<div class="kn-grid-12"></div>');
      town.appendChild(textField("address", "postal_code", t("contact.postal_label"), "postal-code", "text", { required: true, inputmode: "numeric" }));
      var cityField = textField("address", "city", t("contact.city_label"), "address-level2", "text", { required: true });
      town.appendChild(cityField);
      body.appendChild(town);
      localityList(cityField);
      streetSuggest(streetField, street.lastChild, cityField);
    }

    body.appendChild(intakeSection(hasOnsite));

    // Le lien vers les conditions vient du réglage company.terms_url.
    var termsUrl = catalog && catalog.contact ? catalog.contact.terms_url : null;
    var consentText = esc(t("contact.consent_label"));
    if (termsUrl) {
      consentText += ' <a href="' + esc(termsUrl) + '" target="_blank" rel="noopener noreferrer">' + esc(t("contact.consent_link_label")) + "</a>";
    }
    var consentId = "kn-consent-" + ++fieldSeq;
    var consent = el(
      '<label class="kn-consent" for="' + consentId + '"><input type="checkbox" id="' + consentId + '"' + (state._consent ? " checked" : "") + "><span>" + consentText + "</span></label>"
    );
    body.appendChild(consent);
    body.appendChild(el('<p class="kn-muted kn-small">' + esc(t("contact.privacy_reassurance")) + "</p>"));

    // Coordonnées transmises dès leur saisie : une seule relance permettra
    // de reprendre si le client s'arrête avant la fin.
    body.addEventListener("change", function (e) {
      if (e.target && e.target.closest && e.target.closest('[data-field^="customer."]')) captureContact();
    });
    body.appendChild(helpLine());

    setFooter(body, {
      label: isQuoteCart() ? t("recap.quote_total_label") : t("cart.total_label"),
      amount: cartTotalLabel(),
      sub: rugSubLine(),
      button: isQuoteCart() ? t("contact.continue_quote_button") : t("contact.continue_button"),
      onClick: function () {
        var errors = validateContact(hasOnsite);
        if (state._form && state._form.fields && state._form.fields.length) {
          var fe = formErrors(hasOnsite);
          Object.keys(fe).forEach(function (k) { errors[k] = fe[k]; });
        }
        if (Object.keys(errors).length) {
          noteVisit({ cerr: true });
          showFieldErrors(body, errors);
          flash(t("shared.fix_fields"));
          return;
        }
        clearAllErrors(body);
        if (!consent.querySelector("input").checked) {
          noteVisit({ cerr: true });
          consent.classList.add("has-error");
          consent.scrollIntoView({ behavior: prefersReducedMotion() ? "auto" : "smooth", block: "center" });
          flash(t("contact.consent_error"));
          return;
        }
        state._consent = true;
        captureContact();
        goto("recap");
      },
    });
    consent.querySelector("input").addEventListener("change", function () {
      consent.classList.remove("has-error");
    });
  }

  var lastContactSent = "";
  function captureContact() {
    var c = state.customer || {};
    var email = (c.email || "").trim();
    if (!state.token || !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) return;
    var body = { email: email, first_name: (c.first_name || "").trim(), phone: (c.phone || "").trim(), postal_code: state.postal || "" };
    var sig = JSON.stringify(body);
    if (sig === lastContactSent) return;
    lastContactSent = sig;
    api("/cart/" + state.token + "/contact", { method: "POST", body: body }).catch(function () {
      lastContactSent = ""; // réessayé au prochain changement
    });
  }

  // Mêmes règles que le serveur (BookingService::assertCustomerAndAddress) :
  // le client les applique pour éviter un aller-retour réseau, le serveur
  // reste l'autorité.
  function validateContact(hasOnsite) {
    var errors = {};
    var val = function (bag, key) {
      return (state[bag][key] || "").trim();
    };

    ["first_name", "last_name", "email", "phone"].forEach(function (key) {
      if (val("customer", key) === "") errors["customer." + key] = t("shared.field_required");
    });

    var email = val("customer", "email");
    if (email !== "" && !/^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/.test(email)) {
      errors["customer.email"] = t("shared.email_invalid");
    }

    var phone = val("customer", "phone");
    if (phone !== "" && phone.replace(/\D+/g, "").length < 8) {
      errors["customer.phone"] = t("shared.phone_invalid");
    }

    if (hasOnsite) {
      ["street", "number", "postal_code", "city"].forEach(function (key) {
        if (val("address", key) === "") errors["address." + key] = t("shared.field_required");
      });
    }

    return errors;
  }
  // Champ de saisie accessible.
  //
  // L'ancienne version produisait « <label>Prénom</label><input> » : deux
  // FRÈRES, sans `for`/`id` et sans imbrication — aucune association, donc un
  // lecteur d'écran annonçait « champ de saisie » sans nom, sur les huit
  // champs de l'étape Coordonnées. Le `data-field` sert de cible aux erreurs
  // renvoyées par l'API (clés `customer.email`, `address.street`…).
  var fieldSeq = 0;
  function textField(bag, key, label, autocomplete, type, opts) {
    opts = opts || {};
    var id = "kn-f-" + ++fieldSeq;
    var f = el(
      '<div class="kn-field" data-field="' + bag + "." + key + '">' +
        '<label for="' + id + '">' +
        esc(label) +
        (opts.required ? ' <span class="kn-req" aria-hidden="true">*</span>' : "") +
        "</label>" +
        '<input id="' + id + '" type="' + type + '"' +
        (autocomplete ? ' autocomplete="' + autocomplete + '"' : "") +
        (opts.inputmode ? ' inputmode="' + opts.inputmode + '"' : "") +
        (opts.required ? ' required aria-required="true"' : "") +
        ' value="' + esc(state[bag][key] || "") + '">' +
        '<p class="kn-field-error" id="' + id + '-err" hidden></p>' +
        "</div>"
    );
    var input = f.querySelector("input");
    input.addEventListener("input", function (e) {
      state[bag][key] = e.target.value;
    });
    // L'erreur reste affichée pendant la saisie (pas de saut de mise en page à
    // chaque lettre) et disparaît en quittant le champ, une fois correct.
    input.addEventListener("blur", function (e) {
      if (bag === "customer" && key === "phone") {
        var nice = formatPhone(e.target.value);
        if (nice !== e.target.value) state[bag][key] = e.target.value = nice;
      }
      if (!f.classList.contains("has-error")) return;
      var still = bag === "customer" || bag === "address"
        ? validateContact(bag === "address")[bag + "." + key]
        : (opts.required && !String(e.target.value).trim() ? t("shared.field_required") : null);
      if (still) setFieldError(f.parentNode, bag + "." + key, still);
      else clearFieldError(f);
    });
    return f;
  }

  // « Rue de la Gare 12 » → ["Rue de la Gare", "12"] ; « Avenue Blonden 3 bte 2 »
  // → ["Avenue Blonden", "3 bte 2"]. Rien si aucun numéro n'est en fin de rue.
  function splitStreet(value) {
    var m = /^(.*?[^\d\s,])[\s,]+(\d+\s?[a-zA-Z]?(?:\s*(?:bte|bus|boîte|b)\.?\s*\w+)?)$/i.exec(String(value || "").trim());
    return m ? [m[1].trim(), m[2].trim()] : null;
  }

  // Numéro belge lisible : « 0470 12 34 56 », « 04 123 45 67 »,
  // « +32 470 12 34 56 ». Un autre format est laissé tel quel.
  function formatPhone(value) {
    var raw = String(value || "").trim();
    var d = raw.replace(/[^\d+]/g, "");
    if (/^(\+|00)32/.test(d)) {
      var n = d.replace(/^(\+|00)32/, "").replace(/^0/, "");
      if (/^4\d{8}$/.test(n)) return "+32 " + n.replace(/^(\d{3})(\d{2})(\d{2})(\d{2})$/, "$1 $2 $3 $4");
      if (/^\d{8}$/.test(n)) return "+32 " + (/^[2349]/.test(n) ? n.replace(/^(\d)(\d{3})(\d{2})(\d{2})$/, "$1 $2 $3 $4") : n.replace(/^(\d{2})(\d{2})(\d{2})(\d{2})$/, "$1 $2 $3 $4"));
      return raw;
    }
    if (/^04\d{8}$/.test(d)) return d.replace(/^(\d{4})(\d{2})(\d{2})(\d{2})$/, "$1 $2 $3 $4");
    if (/^0\d{8}$/.test(d)) {
      return /^0[2349]/.test(d)
        ? d.replace(/^(\d{2})(\d{3})(\d{2})(\d{2})$/, "$1 $2 $3 $4")
        : d.replace(/^(\d{3})(\d{2})(\d{2})(\d{2})$/, "$1 $2 $3 $4");
    }
    return raw;
  }

  // Localités connues du code postal (premier écran) : proposées dans le
  // champ, sans l'imposer.
  function localityList(cityField) {
    var known = state._localities;
    if (!known || known.postal !== state.address.postal_code || known.list.length < 2) return;
    var input = cityField.querySelector("input");
    var id = input.id + "-list";
    var dl = document.createElement("datalist");
    dl.id = id;
    known.list.forEach(function (name) {
      var o = document.createElement("option");
      o.value = name;
      dl.appendChild(o);
    });
    cityField.appendChild(dl);
    input.setAttribute("list", id);
  }

  // Suggestions de rues (BeST Address) pendant la saisie. La saisie libre
  // reste possible : une rue toute neuve peut manquer à la liste.
  function streetSuggest(streetField, numberField, cityField) {
    var input = streetField.querySelector("input");
    var listId = input.id + "-suggest";
    var combo = el('<div class="kn-combo"></div>');
    input.parentNode.insertBefore(combo, input);
    combo.appendChild(input);
    var list = el('<ul class="kn-suggest" role="listbox" hidden></ul>');
    list.id = listId;
    combo.appendChild(list);
    input.setAttribute("role", "combobox");
    input.setAttribute("aria-autocomplete", "list");
    input.setAttribute("aria-expanded", "false");
    input.setAttribute("aria-controls", listId);
    input.setAttribute("autocomplete", "off");

    var items = [];
    var active = -1;
    var timer = null;
    var seq = 0;

    function close() {
      list.hidden = true;
      input.setAttribute("aria-expanded", "false");
      input.removeAttribute("aria-activedescendant");
      active = -1;
    }
    function highlight(i) {
      active = i;
      [].forEach.call(list.children, function (li, j) {
        li.setAttribute("aria-selected", j === i ? "true" : "false");
      });
      if (i >= 0) input.setAttribute("aria-activedescendant", listId + "-" + i);
      else input.removeAttribute("aria-activedescendant");
    }
    function choose(i) {
      var it = items[i];
      if (!it) return;
      input.value = it.name;
      state.address.street = it.name;
      clearFieldError(streetField);
      if (it.locality && cityField) {
        var city = cityField.querySelector("input");
        city.value = it.locality;
        state.address.city = it.locality;
        clearFieldError(cityField);
      }
      save();
      close();
      var num = numberField && numberField.querySelector("input");
      if (num) num.focus();
    }
    function show(found) {
      items = found;
      clear(list);
      var focused = (shadow && shadow.activeElement) || document.activeElement;
      if (!found.length || focused !== input) {
        close();
        return;
      }
      found.forEach(function (it, i) {
        var li = el('<li role="option" aria-selected="false"><span class="kn-suggest-name"></span><small></small></li>');
        li.id = listId + "-" + i;
        li.firstChild.textContent = it.name;
        li.lastChild.textContent = it.locality;
        li.addEventListener("pointerdown", function (e) {
          e.preventDefault(); // garde le focus dans le champ
          choose(i);
        });
        list.appendChild(li);
      });
      list.hidden = false;
      input.setAttribute("aria-expanded", "true");
      highlight(-1);
      // Liste cachée par le bas de la zone (ou le clavier) : on remonte le
      // champ en haut de la zone qui défile.
      var viewH = window.visualViewport ? window.visualViewport.height : window.innerHeight;
      var box = scroller.getBoundingClientRect();
      if (list.getBoundingClientRect().bottom > Math.min(box.bottom, viewH)) {
        scroller.scrollTop += combo.getBoundingClientRect().top - box.top - 12;
      }
    }
    input.addEventListener("input", function () {
      clearTimeout(timer);
      var q = input.value.trim();
      var postal = (state.address.postal_code || "").trim();
      if (q.length < 2 || !/^\d{4}$/.test(postal)) {
        close();
        return;
      }
      var mine = ++seq;
      timer = setTimeout(function () {
        api("/addresses/streets?postal=" + encodeURIComponent(postal) + "&q=" + encodeURIComponent(q))
          .then(function (r) {
            if (mine !== seq || !input.isConnected) return;
            show((r && r.streets) || []);
          })
          .catch(function () {
            close();
          });
      }, 180);
    });
    input.addEventListener("keydown", function (e) {
      if (list.hidden) return;
      if (e.key === "ArrowDown") {
        e.preventDefault();
        highlight(Math.min(items.length - 1, active + 1));
      } else if (e.key === "ArrowUp") {
        e.preventDefault();
        highlight(Math.max(-1, active - 1));
      } else if (e.key === "Enter" && active >= 0) {
        e.preventDefault();
        choose(active);
      } else if (e.key === "Escape") {
        close();
      }
    });
    input.addEventListener("blur", function () {
      setTimeout(close, 120);
    });
  }

  // --- Erreurs de saisie ----------------------------------------------------
  // flash() seul ne suffisait pas : message global, effacé au bout de 3,5 s,
  // sans dire quel champ était en cause ni rien annoncer à un lecteur d'écran.
  // Les messages vivent désormais SOUS le champ fautif, et l'API renvoie déjà
  // ces erreurs par champ (clé `fields`) — elles étaient simplement ignorées.
  function clearFieldError(fieldEl) {
    var p = fieldEl.querySelector(".kn-field-error");
    var i = fieldEl.querySelector("input, select, textarea");
    if (p) {
      p.hidden = true;
      p.textContent = "";
    }
    if (i) {
      i.removeAttribute("aria-invalid");
      i.removeAttribute("aria-describedby");
    }
    fieldEl.classList.remove("has-error");
  }

  function clearAllErrors(scope) {
    Array.prototype.forEach.call((scope || root).querySelectorAll(".kn-field"), clearFieldError);
  }

  function setFieldError(scope, path, message) {
    var fieldEl = (scope || root).querySelector('[data-field="' + path + '"]');
    if (!fieldEl) return null;
    var p = fieldEl.querySelector(".kn-field-error");
    var i = fieldEl.querySelector("input, select, textarea");
    if (p) {
      p.textContent = message;
      p.hidden = false;
    }
    if (i) {
      i.setAttribute("aria-invalid", "true");
      if (p && p.id) i.setAttribute("aria-describedby", p.id);
    }
    fieldEl.classList.add("has-error");
    return fieldEl;
  }

  // Affiche un lot d'erreurs, amène le premier champ fautif à l'écran et lui
  // donne le focus. Renvoie le nombre d'erreurs effectivement placées.
  function showFieldErrors(scope, errors) {
    clearAllErrors(scope);
    var first = null;
    var placed = 0;
    Object.keys(errors).forEach(function (path) {
      var f = setFieldError(scope, path, errors[path]);
      if (f) {
        placed++;
        if (!first) first = f;
      }
    });
    if (first) {
      first.scrollIntoView({ behavior: prefersReducedMotion() ? "auto" : "smooth", block: "center" });
      var input = first.querySelector("input, select, textarea");
      if (input) input.focus({ preventScroll: true });
    }
    return placed;
  }

  // --- Étape 7 : RENDEZ-VOUS -------------------------------------------------
  // Le client navigue de mois en mois, aussi loin que l'agenda est ouvert.
  // Auparavant : une bande horizontale des dates d'une fenêtre glissante de 30
  // jours, élargissable à 60 puis 90 par un bouton « Chercher plus loin », puis
  // plus rien. Qui voulait réserver en mars depuis novembre n'avait aucun
  // moyen d'y arriver. Chaque mois affiché est une requête ; le serveur dit
  // lui-même jusqu'où on peut aller (window.first_month / last_month).
  var MONTHS_FR = [
    "Janvier", "Février", "Mars", "Avril", "Mai", "Juin",
    "Juillet", "Août", "Septembre", "Octobre", "Novembre", "Décembre",
  ];
  // Semaine commençant le lundi : c'est la convention belge.
  var WEEKDAYS_FR = ["L", "M", "M", "J", "V", "S", "D"];

  function pad2(n) {
    return (n < 10 ? "0" : "") + n;
  }
  function monthKeyOf(date) {
    return date.getFullYear() + "-" + pad2(date.getMonth() + 1);
  }
  function monthShift(key, delta) {
    return monthKeyOf(new Date(+key.slice(0, 4), +key.slice(5, 7) - 1 + delta, 1));
  }
  function monthLabel(key) {
    return MONTHS_FR[+key.slice(5, 7) - 1] + " " + key.slice(0, 4);
  }

  // Date retenue qui ne tient plus : passée, ou absente des disponibilités
  // du mois affiché (prise entre-temps). On la retire tout de suite et on le
  // dit, au lieu de laisser le client buter dessus à la confirmation.
  function dropUnavailableChoices(av, monthKey) {
    var dropped = false;
    ["onsite", "workshop"].forEach(function (mode) {
      var chosen = state.slots && state.slots[mode];
      if (!chosen) return;
      var start = Date.parse(chosen.start_utc || "");
      var gone = !start || start <= Date.now();
      if (!gone && chosen.start_local) {
        var parts = chosen.start_local.split(" ")[0].split("/"); // JJ/MM/AAAA
        var block = av[mode];
        if (parts[2] + "-" + parts[1] === monthKey && block && block.status === "ok") {
          gone = !(block.slots || []).some(function (s) { return s.start_utc === chosen.start_utc; });
        }
      }
      if (gone) {
        delete state.slots[mode];
        dropped = true;
      }
    });
    if (dropped) {
      save();
      flash(t("slot.choice_expired"));
    }
  }

  // Arrivée par le lien de la relance : rappel du panier en haut du premier
  // écran, sans ouvrir le tiroir qui cacherait le calendrier.
  function resumeBanner() {
    if (!state._resumed || cartCount() === 0) return null;
    var box = el('<div class="kn-resume"><p></p><button type="button" class="kn-link"></button></div>');
    var labels = state.cart.items.map(function (it) { return it.label; }).join(", ");
    box.firstChild.textContent = t("shared.resume_welcome") + " " + labels + " · " + cartTotalLabel();
    box.lastChild.textContent = t("shared.resume_view");
    box.lastChild.addEventListener("click", function () {
      openCart();
    });
    return box;
  }

  function renderSlot(body) {
    if (rugOnlyCart()) {
      renderRugHandover(body);
      return;
    }
    var foot = setFooter(body, {
      label: t("cart.total_label"),
      amount: cartTotalLabel(),
      sub: rugSubLine(),
      button: t("slot.continue_button"),
      onClick: function () {
        var need = body._knSlotModes || [];
        var ok = need.length > 0 && need.every(function (m) { return state.slots[m]; });
        if (!ok) {
          flash(t("slot.select_required_error"));
          return;
        }
        state._dateless = false;
        save();
        goto("contact");
      },
    });
    // Première arrivée : on s'autorise à avancer jusqu'au premier mois qui a
    // quelque chose à offrir. Dès que le client a tourné une page du
    // calendrier lui-même, on respecte son choix et on n'avance plus seul.
    load(state._slotMonth || monthKeyOf(new Date()), state._slotMonthPicked ? 0 : 3);

    function heading() {
      var box = el('<div class="kn-title"><h1 class="kn-h"></h1><p class="kn-sub"></p></div>');
      box.firstChild.textContent = t("slot.title");
      var parts = [];
      if (cartHasMode("onsite")) parts.push(t("shared.mode_onsite") + (state.postal ? " · " + state.postal : ""));
      if (cartHasMode("workshop")) parts.push(t("shared.mode_workshop"));
      var minutes = state.cart && state.cart.two_places ? 0 : cartMinutes();
      if (minutes) parts.push(t("slot.duration_prefix") + durationLabel(minutes));
      box.lastChild.textContent = parts.join(" · ");
      var banner = resumeBanner();
      if (banner) box.appendChild(banner);
      return box;
    }

    // `autoHops` : quand le client arrive sur un mois vide sans l'avoir
    // choisi (fin de mois, agenda fermé), on avance tout seul jusqu'au premier
    // mois qui a quelque chose à offrir, au plus trois fois. Au-delà, on le
    // dit et on propose le rappel plutôt que de faire défiler l'année.
    function load(monthKey, autoHops) {
      // Le dernier chargement demandé est le seul qui a le droit d'écrire.
      var mySeq = (body._knSlotSeq = (body._knSlotSeq || 0) + 1);
      var stale = function () {
        return body._knSlotSeq !== mySeq || !body.isConnected;
      };

      clear(body);
      body.appendChild(heading());
      body.appendChild(loading());

      api("/availability", {
        method: "POST",
        body: { token: state.token, postal: state.address.postal_code || state.postal, month: monthKey },
      })
        .then(function (av) {
          if (stale()) return;
          state.availability = av;
          // Le serveur a pu ramener le mois dans la période réservable : c'est
          // le sien qui fait foi.
          var win = av.window || { month: monthKey, first_month: monthKey, last_month: monthKey };
          state._slotMonth = win.month;
          dropUnavailableChoices(av, win.month);

          var withSlots = [];
          ["onsite", "workshop"].forEach(function (mode) {
            var block = av[mode];
            if (block && block.status === "ok" && block.slots && block.slots.length) withSlots.push(mode);
          });
          // Modes présents dans le panier : un créneau est requis pour chacun.
          body._knSlotModes = ["onsite", "workshop"].filter(function (m) { return av[m] && av[m].status === "ok"; });

          if (withSlots.length === 0 && autoHops > 0 && win.month < win.last_month) {
            load(monthShift(win.month, 1), autoHops - 1);
            return;
          }

          noteSlots(withSlots.reduce(function (all, mode) {
            return all.concat(av[mode].slots.map(function (sl) { return sl.start_local.slice(0, 10).split("/").reverse().join("-"); }));
          }, []));
          clear(body);
          body.appendChild(heading());
          body.appendChild(monthNav(win));

          var outOfZone = false;
          var both = ["onsite", "workshop"].filter(function (m) { return av[m]; }).length > 1;
          ["onsite", "workshop"].forEach(function (mode) {
            var block = av[mode];
            if (!block) return;
            if (block.status === "out_of_zone") {
              outOfZone = true;
              body.appendChild(outOfZoneMessage());
              return;
            }
            if (withSlots.indexOf(mode) < 0) {
              body.appendChild(el('<p class="kn-muted">' + esc(mode === "onsite" ? t("slot.empty_onsite") : t("slot.empty_workshop")) + "</p>"));
              return;
            }
            if (both) {
              body.appendChild(sectionTitle(mode === "onsite" ? t("slot.onsite_heading") : t("slot.workshop_heading")));
              body.appendChild(el('<p class="kn-muted kn-util-place">' + esc(placeLabels(mode)) + "</p>"));
            }
            body.appendChild(slotPicker(mode, block.slots, win.month));
          });

          // Date retenue dans un autre mois que celui affiché : on le dit.
          ["onsite", "workshop"].forEach(function (mode) {
            var chosen = state.slots[mode];
            if (!chosen || !chosen.start_local) return;
            var parts = chosen.start_local.split(" ")[0].split("/"); // JJ/MM/AAAA
            if (parts[2] + "-" + parts[1] === win.month) return;
            body.appendChild(el('<p class="kn-muted">' + esc(t("slot.kept_choice_prefix") + longDate(chosen.start_local)) + "</p>"));
          });

          var confirmEl = el('<div class="kn-slot-confirm" aria-live="polite"></div>');
          body.appendChild(confirmEl);
          body._knShowChoice = function () {
            clear(confirmEl);
            ["onsite", "workshop"].forEach(function (mode) {
              var s = state.slots[mode];
              if (!s || !s.start_local || body._knSlotModes.indexOf(mode) < 0) return;
              confirmEl.appendChild(okLine(slotSentence(mode, s)));
            });
          };
          body._knShowChoice();

          // Pas de date qui convient : on peut demander à être rappelé. Les
          // coordonnées viennent à l'étape suivante.
          if (withSlots.length === 0) {
            if (!outOfZone) {
              body.appendChild(sectionTitle(t("slot.no_slot_heading")));
              if (win.month < win.last_month) body.appendChild(el('<p class="kn-muted">' + esc(t("slot.month_hint")) + "</p>"));
            }
          }
          var cb = el('<div class="kn-callback"><p class="kn-muted"></p><button type="button" class="kn-link"></button></div>');
          cb.firstChild.textContent = t("slot.callback_hint");
          cb.lastChild.textContent = t("slot.callback_button");
          cb.lastChild.addEventListener("click", function () {
            state._dateless = true;
            save();
            goto("contact");
          });
          body.appendChild(cb);
          foot.setDisabled(withSlots.length === 0);
        })
        .catch(function (err) {
          if (stale()) return;
          if (err && err.status === 404) {
            dropCart();
            return;
          }
          clear(body);
          body.appendChild(heading());
          body.appendChild(el('<p class="kn-alert">' + esc(t("slot.load_error")) + "</p>"));
          var retry = el('<button class="kn-btn kn-btn-ghost" type="button">' + esc(t("slot.retry_button")) + "</button>");
          retry.addEventListener("click", function () {
            load(state._slotMonth || monthKeyOf(new Date()), 0);
          });
          body.appendChild(retry);
          flash(err && err.data && err.data.error ? err.data.error : t("shared.generic_error"));
        });
    }

    // Barre de navigation du calendrier. Les flèches portent un nom
    // accessible et sont désactivées quand elles ne mènent nulle part.
    function monthNav(win) {
      var nav = el('<div class="kn-month-nav"></div>');
      var prev = el('<button type="button" class="kn-month-arrow">' + icon("back") + "</button>");
      var next = el('<button type="button" class="kn-month-arrow">' + icon("next") + "</button>");
      prev.setAttribute("aria-label", t("slot.month_previous_label"));
      next.setAttribute("aria-label", t("slot.month_next_label"));
      if (win.month <= win.first_month) prev.disabled = true;
      if (win.month >= win.last_month) next.disabled = true;
      prev.addEventListener("click", function () {
        state._slotMonthPicked = true;
        load(monthShift(win.month, -1), 0);
      });
      next.addEventListener("click", function () {
        state._slotMonthPicked = true;
        load(monthShift(win.month, 1), 0);
      });
      nav.appendChild(prev);
      nav.appendChild(el('<div class="kn-month-label" aria-live="polite">' + esc(monthLabel(win.month)) + "</div>"));
      nav.appendChild(next);
      return nav;
    }
  }
  // Minutes de travail du panier (somme des prestations).
  function cartMinutes() {
    if (!state.cart || !state.cart.items) return 0;
    var R = state.cart.rugs;
    return state.cart.items.reduce(function (sum, it) { return sum + it.unit_duration_min * it.quantity; }, 0) + (R && !R.alone ? R.visit_extra_min || 0 : 0);
  }
  function durationLabel(min) {
    var h = Math.floor(min / 60), m = min % 60;
    if (!h) return m + " min";
    return h + " h" + (m ? " " + pad2(m) : "");
  }
  // « Vendredi 18 décembre à 9 h. Vous recevrez un SMS… » : l'heure choisie,
  // sans fourchette d'arrivée ; le SMS « en route » prévient du départ.
  function slotSentence(mode, s) {
    var day = longDate(s.start_local).replace(/ à \d{2}:\d{2}$/, "");
    day = day.charAt(0).toUpperCase() + day.slice(1);
    var hhmm = (s.start_local || "").split(" ")[1] || "";
    if (mode === "onsite") {
      return day + " à " + hourFr(hhmm) + ". " + t("recap.en_route_sms");
    }
    return day + " : " + t("slot.workshop_slot_prefix").toLowerCase() + hhmm + (s.pickup_local ? t("slot.workshop_slot_reprise") + s.pickup_local : "") + ".";
  }

  // Calendrier d'un mois + heures du jour choisi.
  function slotPicker(mode, slots, monthKey) {
    // Les créneaux portent une date locale « JJ/MM/AAAA HH:MM ».
    var byDate = {};
    slots.forEach(function (s) {
      var d = s.start_local.split(" ")[0];
      (byDate[d] = byDate[d] || []).push(s);
    });

    var wrap = el('<div class="kn-slots"></div>');
    var grid = el('<div class="kn-cal" role="group" aria-label="' + esc(monthLabel(monthKey)) + '"></div>');
    WEEKDAYS_FR.forEach(function (w) {
      grid.appendChild(el('<div class="kn-cal-wd" aria-hidden="true">' + esc(w) + "</div>"));
    });

    var year = +monthKey.slice(0, 4);
    var monthIdx = +monthKey.slice(5, 7) - 1;
    // getDay() : 0 = dimanche. On décale pour une semaine qui commence lundi.
    var offset = (new Date(year, monthIdx, 1).getDay() + 6) % 7;
    var daysInMonth = new Date(year, monthIdx + 1, 0).getDate();
    for (var i = 0; i < offset; i++) {
      grid.appendChild(el('<div class="kn-cal-pad"></div>'));
    }

    var listBox = el('<div class="kn-slot-list"></div>');
    // Jour retenu : celui déjà choisi s'il est dans ce mois et encore
    // disponible, sinon le premier jour ouvert — jamais un jour vide.
    var chosenKey = state.slots[mode] ? dayKeyOfChosen(mode, byDate) : null;
    var openDays = Object.keys(byDate).sort(function (a, b) {
      return a.split("/").reverse().join("") < b.split("/").reverse().join("") ? -1 : 1;
    });
    var selected = chosenKey || openDays[0];

    var dayButtons = {};
    for (var day = 1; day <= daysInMonth; day++) {
      var key = pad2(day) + "/" + pad2(monthIdx + 1) + "/" + year;
      var open = !!byDate[key];
      var cell = el(
        '<button type="button" class="kn-cal-day' + (open ? "" : " off") + (key === selected ? " on" : "") + '"' +
          (open ? "" : " disabled") +
          ' aria-pressed="' + (key === selected ? "true" : "false") + '">' +
          day +
          "</button>"
      );
      if (open) {
        dayButtons[key] = cell;
        (function (k, b) {
          b.addEventListener("click", function () {
            selected = k;
            Object.keys(dayButtons).forEach(function (x) {
              dayButtons[x].classList.remove("on");
              dayButtons[x].setAttribute("aria-pressed", "false");
            });
            b.classList.add("on");
            b.setAttribute("aria-pressed", "true");
            fillSlots(listBox, mode, byDate[k]);
          });
        })(key, cell);
      }
      grid.appendChild(cell);
    }

    wrap.appendChild(grid);
    wrap.appendChild(listBox);
    fillSlots(listBox, mode, byDate[selected] || []);
    return wrap;
  }

  // Le jour du créneau déjà retenu, s'il fait partie de ceux encore proposés.
  function dayKeyOfChosen(mode, byDate) {
    var chosen = state.slots[mode];
    var found = null;
    Object.keys(byDate).forEach(function (d) {
      if (found) return;
      if (byDate[d].some(function (s) { return s.start_utc === chosen.start_utc; })) found = d;
    });
    return found;
  }
  // Le moteur de disponibilité renvoie un créneau DISTINCT par technicien
  // libre à une même heure (technician_id porté par chaque créneau, pour que
  // le serveur choisisse qui l'exécute) — le client ne choisit jamais son
  // technicien explicitement, donc on regroupe par heure pour n'afficher
  // qu'un seul bouton, quel que soit le nombre de techniciens libres.
  function groupSlotsByTime(slots) {
    var order = [];
    var groups = {};
    slots.forEach(function (s) {
      if (!groups[s.start_utc]) {
        groups[s.start_utc] = [];
        order.push(s.start_utc);
      }
      groups[s.start_utc].push(s);
    });
    return order.map(function (startUtc) {
      return groups[startUtc];
    });
  }
  // Matin/après-midi/soir : rend une longue liste de créneaux scannable en un
  // coup d'œil plutôt qu'un mur de boutons identiques (utile dès qu'une
  // journée a beaucoup de créneaux libres, ex. plusieurs techniciens).
  function timeOfDay(hhmm) {
    var h = parseInt(hhmm.split(":")[0], 10);
    if (h < 12) return "morning";
    if (h < 18) return "afternoon";
    return "evening";
  }
  function fillSlots(box, mode, slots) {
    box.innerHTML = "";
    if (slots.length) {
      var day = longDate(slots[0].start_local).replace(/ à \d{2}:\d{2}$/, "");
      box.appendChild(el('<div class="kn-slot-day">' + esc(day.charAt(0).toUpperCase() + day.slice(1)) + "</div>"));
    }
    var buckets = { morning: [], afternoon: [], evening: [] };
    groupSlotsByTime(slots).forEach(function (group) {
      buckets[timeOfDay(group[0].start_local.split(" ")[1])].push(group);
    });

    [
      ["morning", t("slot.morning_label")],
      ["afternoon", t("slot.afternoon_label")],
      ["evening", t("slot.evening_label")],
    ].forEach(function (pair) {
      var groups = buckets[pair[0]];
      if (!groups.length) return;
      box.appendChild(el('<div class="kn-slot-heading">' + esc(pair[1]) + "</div>"));
      groups.forEach(function (group) {
        var s = group[0];
        var label = mode === "onsite" ? s.start_local.split(" ")[1] : t("slot.workshop_slot_prefix") + s.start_local.split(" ")[1] + t("slot.workshop_slot_reprise") + s.pickup_local;
        var chosen = state.slots[mode] && state.slots[mode].start_utc === s.start_utc;
        var b = el('<button type="button" class="kn-slot ' + (chosen ? "on" : "") + '" aria-pressed="' + (chosen ? "true" : "false") + '">' + esc(label) + "</button>");
        b.addEventListener("click", function () {
          // Garde le technicien déjà choisi s'il est toujours libre à ce
          // créneau, sinon prend le premier disponible du groupe.
          var current = state.slots[mode];
          var pick = (current && group.find(function (g) { return g.technician_id === current.technician_id; })) || group[0];
          // start_local n'est pas envoyé au serveur (normaliseSlots ne lit que
          // start_utc / technician_id / bay_id) : il sert à rappeler au client
          // la date qu'il a retenue quand il regarde un autre mois.
          state.slots[mode] = { start_utc: pick.start_utc, technician_id: pick.technician_id, bay_id: pick.bay_id || null, start_local: pick.start_local, pickup_local: pick.pickup_local || null };
          // Le choix n'était mémorisé qu'au changement d'étape : recharger la
          // page à cet écran le perdait, alors que le tunnel promet de
          // retrouver le client là où il s'était arrêté.
          save();
          box.querySelectorAll(".kn-slot").forEach(function (x) {
            x.classList.remove("on");
            x.setAttribute("aria-pressed", "false");
          });
          b.classList.add("on");
          b.setAttribute("aria-pressed", "true");
          var pnl = box.closest(".kn-step-panel");
          if (pnl && pnl._knShowChoice) pnl._knShowChoice();
        });
        box.appendChild(b);
      });
    });
  }

  // --- Étape 6 : RÉCAPITULATIF -------------------------------------------------
  function renderRecap(body) {
    var quote = isQuoteCart();
    var dateless = quote || !!state._dateless;
    var title = el('<div class="kn-title"><h1 class="kn-h"></h1></div>');
    title.firstChild.textContent = quote ? t("recap.quote_title") : t("recap.title");
    body.appendChild(title);
    var foot = setFooter(body, {
      label: quote ? t("recap.quote_total_label") : t("recap.total_label"),
      amount: cartTotalLabel(),
      sub: rugSubLine(),
      button: quote ? t("recap.quote_button") : state._dateless ? t("recap.callback_button") : t("recap.confirm_button"),
      icon: "none",
      onClick: function () {
        // Sans créneau (devis, ou rappel demandé), le serveur crée une
        // demande à planifier et accuse réception au lieu de confirmer.
        foot.setDisabled(true);
        submitBooking({ dateless: dateless, onFail: function () { foot.setDisabled(false); } });
      },
    });
    refreshCart().then(function () {
      if (!body.isConnected) return;
      foot.setAmount(cartTotalLabel());
      foot.setSub(rugSubLine());
      var p = state.cart.pricing;
      body.appendChild(recapInfo());
      var ticket = el('<div class="kn-ticket"></div>');
      var R = state.cart.rugs;
      state.cart.items.forEach(function (it) {
        if (it.kind === "rug") {
          ticket.appendChild(el('<div class="kn-line"><span>' + esc(rugsSummary(it)) + (R && R.multi_cents > 0 ? '<small class="kn-muted"> · −' + esc(pctLabel(multiPct())) + " % inclus</small>" : "") + "</span><span>" + esc(rugPrice(R && R.estimate_cents)) + "</span></div>"));
          return;
        }
        ticket.appendChild(el('<div class="kn-line"><span>' + esc(it.label) + (it.quantity > 1 ? " ×" + it.quantity : "") + "</span><span>" + (!it.unit_price_cents ? t("shared.on_quote") : tvacExact(it.unit_price_cents * it.quantity)) + "</span></div>"));
      });
      var atelierRug = R && R.alone && state.rugHandover && state.rugHandover.mode === "atelier" && R.atelier_discount_cents > 0;
      if (atelierRug) ticket.appendChild(el('<div class="kn-line kn-ok"><span>Dépôt et retrait à l\'atelier</span><span>−' + esc(euroRound(R.atelier_discount_cents)) + "</span></div>"));
      var disc = R ? (R.alone ? 0 : p.due_now_cumul_cents || 0) : p.cumul_discount_cents;
      if (disc > 0) ticket.appendChild(el('<div class="kn-line kn-ok"><span>' + esc(t("recap.discount_label")) + "</span><span>−" + tvacOff(disc) + "</span></div>"));
      var totLabel = R && R.alone ? "Total TVAC, payé au retour" : quote ? t("recap.quote_total_label") : t("recap.total_label");
      ticket.appendChild(el('<div class="kn-line kn-total"><span>' + esc(totLabel) + "</span><span>" + esc(cartTotalLabel()) + "</span></div>"));
      if (R && !R.alone) ticket.appendChild(el('<p class="kn-line-sub">dont ' + esc(euroRound(rugDueCents(R))) + " payés au retour des tapis</p>"));
      body.appendChild(ticket);
      if (R) body.appendChild(okLine(R.alone ? "Vous payez vos tapis à leur retour, au prix annoncé (ajusté seulement si un tapis est plus grand une fois mesuré " + (atelierRug ? "au dépôt" : "à l'enlèvement") + ")." : "Le technicien emporte vos tapis pendant son passage. Vous les payez à leur retour, au prix annoncé (ajusté seulement si un tapis est plus grand)."));

      // Code promo REPLIÉ : un champ grand ouvert au moment de payer invite à
      // quitter la page pour aller chercher un code.
      var promo = el('<details class="kn-promo"' + (state.cart.coupon_code ? " open" : "") + "><summary>" + esc(t("recap.promo_toggle")) + "</summary></details>");
      var cf = el('<div class="kn-field"><label for="kn-coupon">' + esc(t("recap.promo_label")) + '</label><input id="kn-coupon" value="' + esc(state.cart.coupon_code || "") + '"></div>');
      promo.appendChild(cf);
      var applyC = el('<button class="kn-link" type="button">' + esc(t("recap.promo_button")) + "</button>");
      applyC.addEventListener("click", function () {
        api("/cart/" + state.token + "/coupon", { method: "POST", body: { code: cf.querySelector("input").value } })
          .then(function (snap) {
            state.cart = snap;
            goto("recap", { noHistory: true });
          })
          .catch(function (err) {
            if (err && err.data && err.data.cart) state.cart = err.data.cart;
            flash((err && err.data && err.data.error) || t("shared.generic_error"));
          });
      });
      promo.appendChild(applyC);
      body.appendChild(promo);

      if (quote) body.appendChild(okLine(t("recap.quote_reassurance")));
      // La preuve sociale au moment où l'on hésite : juste avant de confirmer.
      body.appendChild(reviewCard());
      body.appendChild(helpLine());
      // Champ-piège pour les robots (voir renderContact) : sur l'écran qui
      // envoie la réservation, puisqu'un seul écran existe à la fois.
      var honeypotId = "kn-hp-" + ++fieldSeq;
      body.appendChild(el(
        '<div class="kn-hp" aria-hidden="true"><label for="' + honeypotId + '">Ne remplissez pas ce champ</label>' +
          '<input id="' + honeypotId + '" type="text" name="subject_line" tabindex="-1" autocomplete="off"></div>'
      ));
    });
  }
  // Valeur du piège, lue dans le champ vivant au moment de l'envoi et jamais
  // recopiée dans `state`. La version précédente la mémorisait à l'étape
  // Coordonnées : comme tout `state` part dans localStorage, une valeur
  // déposée par erreur (remplissage automatique) survivait au rechargement et
  // condamnait le client à « Requête rejetée. » pour toujours, sans qu'il
  // puisse rien y faire. Ici, recharger la page suffit à repartir propre.
  function honeypotValue() {
    var f = shadow.querySelector(".kn-hp input");
    return f ? f.value : "";
  }

  function slotsOfCart() {
    var out = {};
    cartModes().forEach(function (m) { if (state.slots && state.slots[m]) out[m] = state.slots[m]; });
    return out;
  }
  function submitBooking(opts) {
    opts = opts || {};
    // event_id partagé pixel/serveur pour la déduplication Meta CAPI.
    var eventId = state._eventId || (state._eventId = uuid());
    var payload = {
      token: state.token,
      customer: state.customer,
      address: state.address,
      // Demande de rappel : aucun créneau transmis, le serveur crée des jobs
      // non planifiés et accuse réception au lieu de confirmer.
      slots: opts.dateless ? {} : slotsOfCart(),
      answers: state.answers,
      consent_terms: !!state._consent,
      event_id: eventId,
      source: readSource() || {},
      visit: visit.key,
      hp: honeypotValue(),
    };
    sendVisit();
    if (rugOnlyCart()) {
      var rh = state.rugHandover || {};
      payload.slots = {};
      payload.rug_handover = { mode: rh.mode === "atelier" ? "atelier" : "home", tour_id: rh.tour_id || 0, slot: rh.slot || {} };
    }
    api("/bookings", { method: "POST", body: payload })
      .then(function (res) {
        var rawRes = res;
        if (res.rug_order) {
          res = { rug_order: true, reference: "", manage_path: res.manage_path, label: (state.rugHandover || {}).label || "", atelier: (state.rugHandover || {}).mode === "atelier" };
        }
        state.booking = res;
        // GA4 (dataLayer de la page hôte) + Meta dédupliqué serveur (event_id).
        // Une demande de devis n'est pas une vente : generate_lead, pas purchase.
        // Panier lu AVANT reset() : c'est lui qui décrit la commande.
        var paid = state.cart;
        if (rawRes.rug_order) {
          gaCartEvent("purchase", paid, {
            transaction_id: "TAPIS-" + rawRes.rug_order_id,
            value_cents: rawRes.total_cents,
            shipping_tier: (state.rugHandover || {}).mode === "atelier" ? "Dépôt à l'atelier" : "Enlèvement à domicile",
            extra: { event_id: eventId, kn_kind: "tapis" },
          });
        } else if (res.is_quote) {
          gaCartEvent("generate_lead", paid, { extra: { lead_type: "devis", kn_reference: res.reference, event_id: eventId, kn_kind: "devis" } });
        } else {
          gaCartEvent("purchase", paid, {
            transaction_id: res.reference,
            extra: { event_id: eventId, kn_kind: res.scheduled === false ? "rappel" : "rdv" },
          });
        }
        // L'écran de fin décrit le rendez-vous : on fige ce qu'il faut savoir
        // avant que le panier ne soit consommé.
        if (!res.rug_order) res.summary = doneSummary(!!opts.dateless);
        endVisit();
        goto("done");
        reset(); // panier consommé
      })
      .catch(function (e) {
        noteVisit({ serr: true });
        if (opts.onFail) opts.onFail();
        if (e.status === 404 && e.data && /panier/i.test(e.data.error || "")) {
          dropCart();
          return;
        }
        if (rugOnlyCart() && e.data && e.data.fields && (e.data.fields.tour_id || e.data.fields.slot)) {
          goto("slot");
          flash(e.data.error || t("shared.fix_fields"));
          return;
        }
        if (e.status === 409) {
          // Créneau pris entre-temps : retour au calendrier.
          if (state.mode && state.slots) state.slots = {};
          goto("slot");
          flash(state.cart && state.cart.two_places && e.data && e.data.error ? e.data.error : t("recap.slot_taken_error"));
          return;
        }
        // L'API renvoie ses erreurs PAR CHAMP (clé `fields`) ; elles étaient
        // jusqu'ici jetées au profit d'un message global. On ramène
        // l'utilisateur à l'étape concernée et on marque les champs fautifs.
        var fields = e && e.data && e.data.fields;
        if (fields && Object.keys(fields).length) {
          // Coordonnées et questions sont sur le même écran.
          var step = "contact";
          goto(step);
          var panel = findPanel(step);
          if (panel) showFieldErrors(panel, fields);
          flash(e.data.error || t("shared.fix_fields"));
          return;
        }
        flash(e.message || t("shared.generic_error"));
      });
  }
  // --- Parcours de réservation (Finances → Parcours) --------------------------
  // Jusqu'où va cette ouverture du formulaire, sans cookie, sans stockage et
  // sans donnée personnelle. La clé qui relie les étapes est tirée au hasard et
  // vit dans l'historique de cette page : elle tient à un rechargement, pas à
  // une nouvelle visite. window.knOrigine vient du site : la source de la
  // visite, ou `false` sur un site de test (rien n'est compté).
  var visit = { key: null, facts: {} };
  function noteVisit(facts) {
    if (linkMode || window.knOrigine === false || !navigator.sendBeacon || state.step === "done") return;
    if (!visit.key) {
      var kept = history.state && history.state.knVisit;
      visit = { key: /^[a-f0-9]{32}$/.test(kept || "") ? kept : randomKey(), facts: {} };
    }
    Object.assign(visit.facts, facts);
    clearTimeout(visit.timer);
    visit.timer = setTimeout(sendVisit, 500);
  }
  function noteStep(step) {
    var far = VISIT_STEPS.indexOf(visit.facts.step);
    noteVisit(VISIT_STEPS.indexOf(step) > far ? { step: step } : {});
  }
  // days : dates proposées, AAAA-MM-JJ.
  function noteSlots(days) {
    if (!days.length) {
      noteVisit({ slots: "none" });
      return;
    }
    var now = new Date();
    var first = Date.parse(days.slice().sort()[0]);
    noteVisit({ slots: "some", first: Math.max(0, Math.round((first - Date.UTC(now.getFullYear(), now.getMonth(), now.getDate())) / 864e5)) });
  }
  function sendVisit() {
    if (!visit.key) return;
    clearTimeout(visit.timer);
    // Page préparée à l'avance par le navigateur, pas encore regardée.
    if (document.prerendering) {
      document.addEventListener("prerenderingchange", sendVisit, { once: true });
      return;
    }
    var first = state.cart && state.cart.items ? state.cart.items[0] : null;
    var cat = first ? topCategory(findService(first.service_id)) : null;
    var ping = Object.assign({
      k: visit.key,
      d: Math.min(screen.width, screen.height) < 600 ? "phone" : "desktop",
      s: window.knOrigine || visitSource(),
      p: visitPage(),
      cart: cartCount() > 0,
    }, visit.facts);
    if (cat) ping.cat = cat.id;
    var raw = JSON.stringify(ping);
    if (raw === visit.sent) return;
    visit.sent = raw;
    navigator.sendBeacon(API + "/parcours", raw);
  }
  // Réservation faite : une autre, dans la foulée, sera une nouvelle ouverture.
  function endVisit() {
    clearTimeout(visit.timer);
    visit = { key: null, facts: {} };
  }
  function randomKey() {
    return Array.prototype.map.call(crypto.getRandomValues(new Uint8Array(16)), function (b) {
      return ("0" + b.toString(16)).slice(-2);
    }).join("");
  }
  // Page du site d'où le formulaire a été ouvert ; vide s'il y est arrivé directement.
  function visitPage() {
    try {
      var ref = new URL(document.referrer);
      return ref.origin === location.origin && ref.pathname !== location.pathname ? ref.pathname.toLowerCase() : "";
    } catch (e) {
      return "";
    }
  }
  // Source déduite de cette seule page, quand le site ne la transmet pas.
  // Mêmes règles que le site (app/views/layouts/_visite.php).
  function visitSource() {
    var q = function (k) { return (urlParam(k) || "").toLowerCase(); };
    var src = q("utm_source");
    var host = "";
    try { host = new URL(document.referrer).hostname; } catch (e) {}
    if (q("gclid") || q("gbraid") || q("wbraid") || (/google/.test(src) && /cpc|ppc|paid/.test(q("utm_medium")))) return "google-ads";
    if (q("kn_cart") || q("utm_medium") === "email" || /brevo|newsletter/.test(src) || /^mail\.|android\.gm$/.test(host)) return "mails";
    if (q("fbclid") || /facebook|instagram|meta|^fb$|^ig$/.test(src) || /(^|\.)(facebook|instagram)\.com$/.test(host)) return "meta";
    if (/google/.test(src) || (!src && /(^|\.)google\./.test(host))) return "google";
    return src || (host && !/(^|\.)keepnew\.be$/.test(host) && host !== location.hostname) ? "autres" : "direct";
  }
  function siteLink(url) {
    return window.knLien ? window.knLien(url) : url;
  }

  // --- Tracking GA4 (dataLayer) ---------------------------------------------
  function dl(event, data) {
    try {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push(Object.assign({ event: event }, data || {}));
    } catch (e) {}
  }
  // ===== Suivi GA4 / GTM (dataLayer de la page hôte) ========================
  // Format e-commerce GA4 : chaque événement pousse un bloc « ecommerce »
  // (vidé juste avant, comme le recommande Google). Prix TVAC, remises
  // réparties sur les lignes pour que la somme des lignes = la valeur.
  // Aucune donnée personnelle (ni nom, ni e-mail, ni code postal).
  function vatBp() {
    return (catalog && catalog.vat_rate_bp) || 2100;
  }
  function withVat(centsHt) {
    return Math.round((centsHt * (10000 + vatBp())) / 10000);
  }
  function eur(cents) {
    return Math.round(cents) / 100;
  }
  function modeName(mode) {
    return mode === "workshop" ? "Atelier" : "Domicile";
  }
  function topCategory(svc) {
    if (!svc || !catalog) return null;
    var cat = findCategory(svc.category_id);
    var guard = 0;
    while (cat && cat.parent_id && guard++ < 5) {
      var up = findCategory(cat.parent_id);
      if (!up) break;
      cat = up;
    }
    return cat || null;
  }
  function topCategoryName(svc) {
    var cat = topCategory(svc);
    return cat ? cat.name : "";
  }
  // Prix unitaire TVAC d'une ligne : HTVA en base, sauf les tapis (déjà TVAC).
  function lineUnitTvac(it) {
    return it.kind === "rug" ? it.unit_price_cents || 0 : withVat(it.unit_price_cents || 0);
  }
  // Une ligne du panier → un article GA4 (prix TVAC unitaire avant remise).
  function gaItem(it, index, coupon) {
    var svc = catalog ? findService(it.service_id) : null;
    var parts = String(it.label || "").split(" — ");
    var variant = parts.length > 1 ? parts.slice(1).join(" — ") : "";
    if (it.kind === "rug" && it.rugs) variant = it.rugs.length + " tapis";
    var item = {
      item_id: String(it.service_id),
      item_name: svc ? svc.name : parts[0],
      item_brand: "Keepnew",
      item_category: it.kind === "rug" ? "Tapis" : topCategoryName(svc),
      item_category2: modeName(it.mode),
      item_category3: it.booking_mode === "request" ? "Sur devis" : "Prix fixe",
      item_variant: variant || undefined,
      item_options: (it.extras || []).map(function (e) { return e.label; }).join(", ") || undefined,
      index: index,
      quantity: it.quantity || 1,
      price: eur(lineUnitTvac(it)),
      coupon: coupon || undefined,
    };
    return item;
  }
  // Articles + totaux d'un panier. opts.only : ids de lignes à garder
  // (ajout / retrait) ; sinon tout le panier, remises réparties.
  function gaCartData(cart, opts) {
    opts = opts || {};
    var all = (cart && cart.items) || [];
    var coupon = (cart && cart.coupon_code) || undefined;
    var p = cart && cart.pricing ? cart.pricing : null;
    if (opts.only) {
      var picked = all.filter(function (it) { return opts.only.indexOf(it.id) >= 0; });
      var items = picked.map(function (it, k) { return gaItem(it, k, coupon); });
      var v = items.reduce(function (sum, x) { return sum + Math.round(x.price * 100) * x.quantity; }, 0);
      return { items: items, value: eur(v), coupon: coupon };
    }
    var lines = all.map(function (it, k) {
      var g = gaItem(it, k, coupon);
      return { item: g, gross: lineUnitTvac(it) * (it.quantity || 1) };
    });
    var gross = lines.reduce(function (sum, l) { return sum + l.gross; }, 0);
    var total = opts.value_cents != null ? opts.value_cents : p ? p.total_tvac_cents : gross;
    var discount = Math.max(0, gross - total);
    // Remise répartie au prorata, le reste d'arrondi sur la plus grosse ligne.
    var given = 0, biggest = 0;
    lines.forEach(function (l, k) {
      l.disc = gross > 0 ? Math.floor((discount * l.gross) / gross) : 0;
      given += l.disc;
      if (l.gross > lines[biggest].gross) biggest = k;
    });
    if (lines.length) lines[biggest].disc += discount - given;
    var items = lines.map(function (l) {
      var q = l.item.quantity;
      var unitDisc = l.disc / q;
      if (l.disc > 0) {
        l.item.discount = eur(unitDisc);
        l.item.price = eur(l.gross / q - unitDisc);
      }
      return l.item;
    });
    var modes = {};
    all.forEach(function (it) { modes[it.mode] = true; });
    return {
      items: items,
      value: eur(total),
      tax: p && opts.value_cents == null ? eur(p.total_tvac_cents - p.net_htva_cents) : undefined,
      coupon: coupon,
      discount: eur(discount),
      tier: modes.onsite && modes.workshop ? "Domicile + atelier" : modes.workshop ? "Atelier" : "Domicile",
      duration: p ? p.total_active_duration_min : undefined,
    };
  }
  function gaPush(event, ecommerce, extra) {
    try {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push({ ecommerce: null });
      window.dataLayer.push(Object.assign({ event: event, ecommerce: ecommerce }, extra || {}));
    } catch (e) {}
  }
  // Événement e-commerce sur un panier (ajout, retrait, panier, commande).
  function gaCartEvent(event, cart, opts) {
    opts = opts || {};
    if (!cart || !cart.items || !cart.items.length) return;
    var d = gaCartData(cart, opts);
    var ec = { currency: "EUR", value: d.value, items: d.items };
    if (d.coupon) ec.coupon = d.coupon;
    if (opts.transaction_id) {
      ec.transaction_id = opts.transaction_id;
      ec.affiliation = "Réservation en ligne";
      ec.shipping = 0;
    }
    if (d.tax !== undefined && (event === "purchase" || event === "begin_checkout")) ec.tax = d.tax;
    if (event === "add_shipping_info" || event === "purchase") ec.shipping_tier = opts.shipping_tier || d.tier;
    var extra = Object.assign({
      kn_quote: !!cart.requires_quote,
      kn_items_count: cart.items.length,
    }, opts.only ? {} : {
      kn_mode: opts.shipping_tier || d.tier,
      kn_discount: d.discount,
      kn_duration_min: d.duration || undefined,
    }, opts.extra || {});
    // generate_lead n'est pas un événement e-commerce : valeur aussi au premier niveau.
    if (event === "generate_lead") {
      extra.value = d.value;
      extra.currency = "EUR";
    }
    gaPush(event, ec, extra);
  }
  // Une étape vue = un événement « kn_step » (entonnoir dans GA4 / GTM).
  // Réafficher le même écran (retour réseau, rechargement) ne compte pas.
  var lastTrackedStep = null;
  function trackStep(step) {
    if (step === lastTrackedStep) return;
    var prev = lastTrackedStep;
    lastTrackedStep = step;
    var path = pathSteps();
    var idx = path.map(function (s) { return s.key; }).indexOf(step);
    var def = STEPS.filter(function (s) { return s.key === step; })[0];
    var p = state.cart && state.cart.pricing ? state.cart.pricing : null;
    dl("kn_step", {
      kn_step: step,
      kn_step_label: def ? def.label : step,
      kn_step_number: step === "done" ? path.length + 1 : idx + 1,
      kn_steps_total: path.length,
      kn_quote: isQuoteCart(),
      kn_items_count: cartCount(),
      kn_cart_value: p ? eur(p.total_tvac_cents) : 0,
    });
    if (!catalog) return;
    if (step === "what") {
      // Prestations proposées pour le lieu choisi (prix « dès », TVAC).
      var list = (catalog.services || []).filter(function (svc) {
        return !state.mode || !svc.modes || svc.modes.indexOf(state.mode) >= 0;
      });
      gaPush("view_item_list", {
        item_list_id: state.mode === "workshop" ? "atelier" : "domicile",
        item_list_name: state.mode === "workshop" ? "Prestations à l'atelier" : "Prestations à domicile",
        items: list.map(function (svc, k) {
          return {
            item_id: String(svc.id),
            item_name: svc.name,
            item_brand: "Keepnew",
            item_category: isRugService(svc) ? "Tapis" : topCategoryName(svc),
            item_category2: state.mode ? modeName(state.mode) : undefined,
            item_category3: svc.booking_mode === "request" ? "Sur devis" : "Prix fixe",
            index: k,
            price: svc.from_price_cents ? eur(withVat(svc.from_price_cents)) : undefined,
          };
        }),
      });
    }
    if (step === "details" && state.serviceId) {
      var svc = findService(state.serviceId);
      if (svc) {
        var from = svc.from_price_cents ? eur(withVat(svc.from_price_cents)) : undefined;
        gaPush("view_item", {
          currency: "EUR",
          value: from,
          items: [{
            item_id: String(svc.id),
            item_name: svc.name,
            item_brand: "Keepnew",
            item_category: isRugService(svc) ? "Tapis" : topCategoryName(svc),
            item_category2: state.mode ? modeName(state.mode) : undefined,
            item_category3: svc.booking_mode === "request" ? "Sur devis" : "Prix fixe",
            price: from,
            quantity: 1,
          }],
        });
      }
    }
    // Créneau (ou passage des tapis) choisi : équivalent de la « livraison ».
    if (step === "contact" && prev === "slot" && state.cart) {
      var rh = state.rugHandover;
      var R = state.cart.rugs;
      gaCartEvent("add_shipping_info", state.cart, rugOnlyCart() && rh ? {
        shipping_tier: rh.mode === "atelier" ? "Dépôt à l'atelier" : "Enlèvement à domicile",
        value_cents: R ? (rh.mode === "atelier" && R.atelier_estimate_cents != null ? R.atelier_estimate_cents : R.estimate_cents) : undefined,
      } : {});
    }
  }
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return "xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx".replace(/[xy]/g, function (c) {
      var r = (Math.random() * 16) | 0;
      return (c === "x" ? r : (r & 0x3) | 0x8).toString(16);
    });
  }

  // --- CONFIRMATION -------------------------------------------------------------
  function renderDone(body) {
    var ref = state.booking ? state.booking.reference : "";
    var contact = (catalog && catalog.contact) || {};
    var phone = contact.phone || t("done.contact_fallback_phone");
    var phoneHref = telHref(phone);
    var quoteDone = state.booking && state.booking.is_quote;
    if (state.booking && state.booking.rug_order) {
      var b = state.booking;
      var done = el('<div class="kn-done"><div class="kn-done-mark">' + icon("check", 34) + "</div>" +
        '<h1 class="kn-h">C\'est noté !</h1>' +
        "<p>" + esc(b.atelier ? "Nous vous attendons à l'atelier" : "Nous passons chercher vos tapis") + (b.label ? " : <strong>" + esc(b.label) + "</strong>" : "") + ".</p>" +
        '<p class="kn-muted">' + esc(b.atelier ? "Vous recevez un e-mail de confirmation avec l'adresse de l'atelier." : "Vous recevez un e-mail de confirmation, puis l'heure précise par SMS la veille.") + "</p>" +
        "<p>" + esc(t("done.contact_prefix")) + '<a href="' + esc(phoneHref) + '">' + esc(phone) + "</a>.</p></div>");
      if (b.manage_path) {
        var follow = el('<a class="kn-btn kn-btn-primary" target="_blank" rel="noopener">Suivre ma commande</a>');
        follow.href = apiBase.replace(/\/$/, "") + b.manage_path;
        done.appendChild(follow);
      }
      body.appendChild(done);
      var rugSocial = socialBlock();
      if (rugSocial) body.appendChild(rugSocial);
      var again0 = el('<button class="kn-btn kn-btn-ghost" type="button">' + esc(t("done.restart_button")) + "</button>");
      again0.addEventListener("click", function () {
        reset();
        window.location.reload();
      });
      body.appendChild(again0);
      return;
    }
    var B = state.booking || {};
    var S = B.summary || {};
    var pending = !quoteDone && B.scheduled === false;
    var confirmed = !quoteDone && !pending;
    body.classList.add("kn-is-done");
    var titleText = quoteDone || pending ? t("done.quote_title") : t("done.title");
    var hero = el('<div class="kn-cf-hero"><div class="kn-cf-mark">' + icon("check", 30) + '</div><h1 class="kn-h"></h1><p class="kn-cf-ref"></p></div>');
    hero.querySelector("h1").textContent = nbspPunct(withFirstName(titleText, S.first_name));
    var refP = hero.querySelector(".kn-cf-ref");
    // Deux lieux : deux réservations, chacune avec sa référence et ses liens.
    var many = S.places && B.bookings && B.bookings.length > 1 ? B.bookings : null;
    if (many) ref = many.map(function (x) { return x.reference; }).join(" et ");
    refP.appendChild(document.createTextNode(t("done.message_prefix")));
    var refStrong = document.createElement("strong");
    refStrong.textContent = ref;
    refP.appendChild(refStrong);
    refP.appendChild(document.createTextNode(t("done.message_suffix")));
    if (!ref) refP.textContent = t("done.message_suffix").replace(/^[.\s]+/, "");
    if (quoteDone || pending) hero.appendChild(el('<p class="kn-cf-sub">' + esc(quoteDone ? t("done.quote_subtext") : t("done.pending_subtext")) + "</p>"));
    // Même ordre partout ; sur ordinateur, les blocs se rangent en cartes (version B validée).
    var grid = el('<div class="kn-cf-grid"></div>');
    grid.appendChild(hero);
    var rdv = el('<div class="kn-cf-rdv"></div>');

    // Carte du rendez-vous : quand, où, quoi, et ce qui reste à payer.
    var base = apiBase.replace(/\/$/, "");
    var visit = function (S, token, total) {
      if (quoteDone || !(S.where || S.what)) return;
      var card = el('<div class="kn-cf-card"></div>');
      [["calendar", t("done.when_label"), S.when || t("recap.date_to_agree")], ["pin", t("done.where_label"), S.where], ["sofa", t("done.what_label"), S.what]]
        .forEach(function (r) {
          if (!r[2]) return;
          var row = el('<div class="kn-cf-row"><span class="kn-cf-ico">' + icon(r[0], 18) + '</span><span><small></small><strong></strong></span></div>');
          row.querySelector("small").textContent = r[1];
          row.querySelector("strong").textContent = r[2];
          card.appendChild(row);
        });
      if (total) {
        var pay = el('<div class="kn-cf-pay"><span></span><strong></strong></div>');
        pay.firstChild.textContent = t("done.pay_label");
        pay.lastChild.textContent = total;
        card.appendChild(pay);
      }
      rdv.appendChild(card);
      if (!confirmed || !token) return;
      // Agenda et gestion du rendez-vous : les liens que l'e-mail donne aussi.
      var acts = el('<div class="kn-cf-actions"></div>');
      var ag = cfButton("kn-btn-primary", "calendar", t("done.agenda_button"), t("done.agenda_hint"), base + "/rdv/" + encodeURIComponent(token) + "/agenda", "confirmation_agenda");
      var mg = cfButton("kn-btn-ghost", "pencil", t("done.manage_button"), t("done.manage_hint"), base + "/rdv/" + encodeURIComponent(token), "confirmation_gerer");
      mg.target = "_blank";
      mg.rel = "noopener";
      acts.appendChild(ag);
      acts.appendChild(mg);
      rdv.appendChild(acts);
    };
    if (many) {
      S.places.forEach(function (P) {
        var own = many.filter(function (x) { return x.mode === P.mode; })[0] || {};
        visit(P, own.manage_token, own.total_cents ? euro(own.total_cents) : "");
      });
    } else visit(S, B.manage_token, S.total);
    if (rdv.childNodes.length) grid.appendChild(rdv);

    // Ce qui va se passer ensuite.
    var steps = quoteDone
      ? [["mail", "quote_step1"], ["doc", "quote_step2"], ["check", "quote_step3"], ["calendar", "quote_step4"]].map(function (x) { return [x[0], t("done." + x[1] + "_title"), t("done." + x[1] + "_text")]; })
      : confirmed
        ? [["mail", t("done.next_now_title"), t("done.next_now_text")], ["sms", t("done.next_eve_title"), t("done.next_eve_text")],
           ["van", t("done.next_day_title"), S.mode === "workshop" ? t("done.next_day_workshop_text") : t("done.next_day_text")],
           ["euro", t("done.next_after_title"), t("done.next_after_text")]]
        : [];
    if (steps.length) {
      var next = el('<section class="kn-cf-sec kn-cf-next"><h2 class="kn-cf-h2">' + esc(nbspPunct(quoteDone ? t("done.quote_next_title") : t("done.next_title"))) + "</h2></section>");
      var tl = el('<ol class="kn-cf-steps"></ol>');
      steps.forEach(function (st, i) {
        if (!st[1]) return;
        var li = el('<li><span class="kn-cf-dot' + (i === 0 ? " is-now" : "") + '">' + icon(st[0], 16) + '</span><span><strong></strong><small></small></span></li>');
        li.querySelector("strong").textContent = st[1];
        li.querySelector("small").textContent = st[2];
        tl.appendChild(li);
      });
      next.appendChild(tl);
      grid.appendChild(next);
    }

    // Conseils de préparation des services réservés (fiche du service).
    var pair = el('<div class="kn-cf-pair"></div>');
    var tips = confirmed ? prepTipsFor(S.service_ids || [], S.home_ids || []) : [];
    if (tips.length) {
      var prep = el('<section class="kn-cf-sec kn-cf-prep"><h2 class="kn-cf-h2">' + esc(t("done.prep_title")) + "</h2></section>");
      var ul = el('<ul class="kn-cf-tips"></ul>');
      tips.forEach(function (tip) {
        var li = el("<li>" + icon("check", 16) + "<span></span></li>");
        li.querySelector("span").textContent = tip;
        ul.appendChild(li);
      });
      prep.appendChild(ul);
      // Sur ordinateur, le contact descend dans ce bloc (masqué sur mobile, où il reste en bas).
      var ask = el('<p class="kn-cf-ask">' + icon("phone", 17) + "<span></span></p>");
      var askSpan = ask.querySelector("span");
      askSpan.appendChild(document.createTextNode(t("done.contact_prefix")));
      var askA = document.createElement("a");
      askA.href = phoneHref;
      askA.textContent = phone;
      askSpan.appendChild(askA);
      prep.appendChild(ask);
      pair.appendChild(prep);
    }

    var social = socialBlock();
    if (social) pair.appendChild(social);
    if (pair.childNodes.length) grid.appendChild(pair);

    body.appendChild(grid);
    var foot = doneFooter(phone, phoneHref);
    if (tips.length) foot.classList.add("kn-cf-foot-noask");
    body.appendChild(foot);
  }
  // Espace insécable devant ! ? : pour qu'ils ne passent pas seuls à la ligne.
  function nbspPunct(text) {
    return String(text || "").replace(/ ([!?:;])/g, "\u00a0$1");
  }
  // « C'est confirmé ! » → « C'est confirmé, Alex ! »
  function withFirstName(title, first) {
    first = (first || "").trim();
    if (!first) return title;
    var m = /\s*!\s*$/.exec(title);
    return m ? title.slice(0, m.index) + ", " + first + "\u00a0!" : title + ", " + first;
  }
  function cfButton(kind, ico, label, hint, href, eventName) {
    var a = el('<a class="kn-btn ' + kind + ' kn-cf-btn">' + icon(ico, 18) + '<span><span class="kn-cf-btn-l"></span>' + (hint ? '<small></small>' : "") + "</span></a>");
    a.href = href;
    a.querySelector(".kn-cf-btn-l").textContent = label;
    if (hint) a.querySelector("small").textContent = hint;
    if (eventName) a.addEventListener("click", function () { dl(eventName, { kn_reference: (state.booking || {}).reference || "" }); });
    return a;
  }
  function prepTipsFor(ids, homeIds) {
    var out = [];
    // Véhicule à domicile : un robinet et une prise, avant tout le reste.
    if (catalog && catalog.utilities && (homeIds || []).some(function (id) { var s = findService(id); return s && s.needs_utilities; })) out.push(catalog.utilities.prep);
    ids.forEach(function (id) {
      var svc = catalog ? findService(id) : null;
      ((svc && svc.prep_tips) || []).forEach(function (tip) {
        if (out.indexOf(tip) === -1 && out.length < 6) out.push(tip);
      });
    });
    return out;
  }
  // Réseaux sociaux (Réglages → Entreprise) : rien si aucun lien n'est saisi.
  function socialBlock() {
    var c = (catalog && catalog.contact) || {};
    var links = [["instagram", "Instagram", c.instagram_url, "clic_instagram"], ["facebook", "Facebook", c.facebook_url, "clic_facebook"]]
      .filter(function (l) { return typeof l[2] === "string" && /^https?:\/\//i.test(l[2]); });
    if (!links.length) return null;
    var box = el('<section class="kn-cf-sec kn-cf-social"><h2 class="kn-cf-h2"></h2></section>');
    box.querySelector("h2").textContent = nbspPunct(t("done.social_title"));
    var card = el('<div class="kn-cf-card"></div>');
    // Derniers posts Instagram (copiés par la plateforme) sinon photos des Réglages.
    var posts = (c.social_posts || []).filter(function (p) { return p && p.image && /^https:\/\/(www\.)?instagram\.com\//.test(p.url || ""); }).slice(0, 3);
    var photos = posts.length ? posts : (c.confirm_photos || []).slice(0, 3).map(function (p) { return { image: p }; });
    if (photos.length) {
      var row = el('<div class="kn-cf-photos"></div>');
      photos.forEach(function (p, i) {
        var img = el('<img alt="" loading="lazy">');
        img.src = imgUrl(p.image);
        if (p.url) {
          var a = el('<a target="_blank" rel="noopener"></a>');
          a.href = p.url;
          a.setAttribute("aria-label", "Voir la publication Instagram " + (i + 1));
          a.addEventListener("click", function () { dl("clic_post_instagram", { kn_place: "confirmation" }); });
          a.appendChild(img);
          row.appendChild(a);
        } else {
          row.appendChild(img);
        }
      });
      card.appendChild(row);
    }
    if (t("done.social_text")) card.appendChild(el('<p class="kn-cf-social-txt">' + esc(t("done.social_text")) + "</p>"));
    var btns = el('<div class="kn-cf-social-btns"></div>');
    links.forEach(function (l) {
      var a = el('<a class="kn-cf-soc kn-cf-' + l[0] + '" target="_blank" rel="noopener">' + icon(l[0], 18) + "<span></span></a>");
      a.href = l[2];
      a.querySelector("span").textContent = l[1];
      a.addEventListener("click", function () { dl(l[3], { kn_place: "confirmation" }); });
      btns.appendChild(a);
    });
    card.appendChild(btns);
    box.appendChild(card);
    return box;
  }
  function doneFooter(phone, phoneHref) {
    var f = el('<div class="kn-cf-foot"></div>');
    var home = el('<a class="kn-btn kn-btn-ghost kn-cf-home">' + icon("home", 18) + "<span></span></a>");
    home.href = exitUrl();
    home.querySelector("span").textContent = t("done.home_button");
    home.addEventListener("click", function () { dl("confirmation_retour_site", {}); });
    f.appendChild(home);
    var q = el('<p class="kn-cf-help"></p>');
    q.appendChild(document.createTextNode(t("done.contact_prefix")));
    var a = document.createElement("a");
    a.href = phoneHref;
    a.textContent = phone;
    q.appendChild(a);
    f.appendChild(q);
    return f;
  }
  // Ce que l'écran de fin affiche du rendez-vous, figé à l'envoi.
  function doneSummary(dateless, onlyMode) {
    var cart = state.cart || {};
    var modes = cartModes();
    var mode = onlyMode || modes[0];
    var items = (cart.items || []).filter(function (it) { return !onlyMode || it.mode === onlyMode; });
    var slot = state.slots && state.slots[mode];
    var when = "";
    if (!dateless && !isQuoteCart() && slot && slot.start_local) {
      var hhmm = (slot.start_local || "").split(" ")[1] || "";
      var day = longDate(slot.start_local).replace(/ à \d{2}:\d{2}$/, "");
      when = day.charAt(0).toUpperCase() + day.slice(1) + " " + ("à " + hourFr(hhmm)).replace(/ /g, "\u00a0");
    }
    var a = state.address || {};
    var where = mode === "onsite"
      ? [[a.street, a.number].filter(Boolean).join(" "), [a.postal_code, a.city].filter(Boolean).join(" ")].filter(Boolean).join(", ")
      : (catalog && catalog.contact && catalog.contact.workshop_address) || t("shared.mode_workshop");
    var ids = [];
    var what = items.map(function (it) {
      if (it.service_id && ids.indexOf(it.service_id) === -1) ids.push(it.service_id);
      if (it.kind === "rug") return rugsSummary(it);
      return it.label + (it.quantity > 1 ? " ×" + it.quantity : "");
    }).filter(Boolean).join(" · ");
    return {
      first_name: (state.customer && state.customer.first_name) || "",
      when: when,
      where: where,
      what: what,
      mode: mode,
      total: isQuoteCart() ? "" : cartTotalLabel(),
      service_ids: ids,
      home_ids: items.filter(function (it) { return it.mode === "onsite"; }).map(function (it) { return it.service_id; }),
      // Deux lieux : un rendez-vous, donc un résumé, pour chacun.
      places: !onlyMode && modes.length > 1 ? modes.map(function (m) { return doneSummary(dateless, m); }) : null,
    };
  }

  // --- Composants réutilisables ---------------------------------------------
  // Carte qui fait avancer : photo, titre, prix d'appel, flèche.
  function navCard(title, desc, imageUrl, price, inCart, onClick, badge) {
    var c = el(
      '<button type="button" class="kn-nav">' +
        (imageUrl ? '<img class="kn-nav-img" src="' + esc(imageUrl) + '" alt="" loading="lazy">' : "") +
        '<span class="kn-nav-body"><span class="kn-nav-title"></span>' +
        (desc ? '<span class="kn-nav-desc"></span>' : "") +
        (price ? '<span class="kn-nav-price"></span>' : "") +
        "</span>" + icon("next", 22) + "</button>"
    );
    var tEl = c.querySelector(".kn-nav-title");
    tEl.textContent = title;
    if (badge) tEl.appendChild(el('<span class="kn-badge">' + esc(badge) + "</span>"));
    if (inCart) tEl.appendChild(el('<span class="kn-incart">' + esc(t("what.in_cart_label")) + "</span>"));
    if (desc) c.querySelector(".kn-nav-desc").textContent = desc;
    if (price) {
      // « dès 110 € » : le montant en gras, le « dès » discret.
      var pref = t("shared.from_prefix");
      var pe = c.querySelector(".kn-nav-price");
      if (pref && price.indexOf(pref) === 0) {
        pe.appendChild(document.createTextNode(pref));
        var strong = document.createElement("strong");
        strong.textContent = price.slice(pref.length);
        pe.appendChild(strong);
      } else {
        var st = document.createElement("strong");
        st.textContent = price;
        pe.appendChild(st);
      }
    }
    c.addEventListener("click", onClick);
    return c;
  }
  // Option à choisir : rond (choix unique) ou case (choix multiple), le prix
  // à droite. Jamais de flèche : choisir n'est pas avancer.
  function optionRow(kind, label, price, on, onClick, imageUrl, description) {
    var r = el(
      '<div class="kn-opt' + (on ? " on" : "") + '"><div class="kn-opt-row" role="' + (kind === "radio" ? "radio" : "checkbox") + '" tabindex="0" aria-checked="' + (on ? "true" : "false") + '">' +
        '<span class="' + (kind === "radio" ? "kn-radio" : "kn-checkbox") + '" aria-hidden="true">' + (kind === "radio" ? "" : icon("check", 14)) + "</span>" +
        (imageUrl ? '<img class="kn-opt-img" src="' + esc(imageUrl) + '" alt="" loading="lazy">' : "") +
        '<span class="kn-opt-label"><span class="kn-opt-name"></span>' + (description ? '<small class="kn-opt-desc"></small>' : "") + "</span>" +
        (price ? '<span class="kn-opt-price"></span>' : "") +
        "</div></div>"
    );
    r.querySelector(".kn-opt-name").textContent = label;
    if (description) r.querySelector(".kn-opt-desc").textContent = description;
    if (price) r.querySelector(".kn-opt-price").textContent = price;
    var row = r.firstChild;
    row.addEventListener("click", onClick);
    row.addEventListener("keydown", function (e) {
      if (e.key === " " || e.key === "Enter") {
        e.preventDefault();
        onClick();
      }
    });
    return r;
  }
  // Rappel des choix précédents (« À domicile · 4000 », catégorie).
  function contextChips(withEdit) {
    var row = el('<div class="kn-ctx"></div>');
    if (state.mode) {
      var chip = el('<span class="kn-ctx-chip"></span>');
      chip.textContent = modeLabel(state.mode) + (state.mode === "onsite" && state.postal ? " · " + state.postal : "");
      row.appendChild(chip);
    }
    if (!withEdit && catalog && state.categoryId) {
      var c = findCategory(state.categoryId);
      if (c) {
        var chip2 = el('<span class="kn-ctx-chip"></span>');
        chip2.textContent = c.name;
        row.appendChild(chip2);
      }
    }
    if (withEdit && state.mode) {
      var edit = el('<button type="button" class="kn-ctx-edit"></button>');
      edit.textContent = t("what.edit_link");
      edit.addEventListener("click", function () {
        state._whereSel = state.mode;
        goto("where");
      });
      row.appendChild(edit);
    }
    return row;
  }
  function sectionLabel(text) {
    var p = el('<p class="kn-section-label"></p>');
    p.textContent = text;
    return p;
  }
  function sectionTitle(text) {
    var h = el('<h2 class="kn-h2"></h2>');
    h.textContent = text;
    return h;
  }
  // Ligne rassurante, cochée en vert.
  function okLine(text) {
    var p = el('<p class="kn-ok-line">' + icon("check", 16) + "<span></span></p>");
    p.lastChild.textContent = text;
    return p;
  }
  function modeLabel(mode) {
    return mode === "workshop" ? t("shared.mode_workshop") : t("shared.mode_onsite");
  }
  var DAYS_FR = ["dimanche", "lundi", "mardi", "mercredi", "jeudi", "vendredi", "samedi"];
  // « 16/12/2026 10:00 » → « mercredi 16 décembre à 10:00 ».
  function longDate(startLocal) {
    var m = /^(\d{2})\/(\d{2})\/(\d{4}) (\d{2}:\d{2})/.exec(startLocal || "");
    if (!m) return startLocal || "";
    var d = new Date(+m[3], +m[2] - 1, +m[1]);
    return DAYS_FR[d.getDay()] + " " + (+m[1]) + " " + MONTHS_FR[+m[2] - 1].toLowerCase() + " à " + m[4];
  }
  // « 09:00 » → « 9 h », « 12:30 » → « 12 h 30 ».
  function hourFr(hhmm) {
    var p = String(hhmm || "").split(":");
    if (p.length < 2) return hhmm || "";
    return +p[0] + " h" + (p[1] !== "00" ? " " + p[1] : "");
  }
  // Ce que le client vérifie avant de confirmer : QUAND, OÙ, et comment le
  // joindre. Le récapitulatif ne montrait que des lignes de prix — on
  // confirmait un rendez-vous sans revoir ni sa date ni son adresse.
  function recapInfo() {
    var box = el('<dl class="kn-recap-info"></dl>');
    var modes = cartModes();
    var rh = rugOnlyCart() ? state.rugHandover || {} : null;
    if (rh && rh.mode === "atelier") modes = ["workshop"];
    modes.forEach(function (mode) { recapPlace(box, mode, rh, modes.length > 1); });
    if (state.cart && state.cart.needs_utilities) {
      var up = el('<div class="kn-recap-row kn-util-recap"><dt></dt><dd><strong></strong><small></small></dd></div>');
      up.querySelector("dt").textContent = t("utilities.prep_label");
      up.querySelector("strong").textContent = t("utilities.prep_title");
      up.querySelector("small").textContent = t("utilities.prep_text");
      box.appendChild(up);
    }
    var c = state.customer || {};
    recapRow(box, t("recap.who_label"), "<strong>" + esc([c.first_name, c.last_name].filter(Boolean).join(" ")) + "</strong>" +
      "<small>" + esc([formatPhone(c.phone), c.email].filter(Boolean).join(" · ")) + "</small>", "contact");
    return box;
  }
  function recapRow(box, label, html, step) {
    var item = el('<div class="kn-recap-row"><dt>' + esc(label) + "</dt><dd>" + html + "</dd></div>");
    if (!(step === "slot" && isQuoteCart())) {
      var edit = el('<button type="button" class="kn-recap-edit">' + esc(t("recap.edit_link")) + "</button>");
      edit.addEventListener("click", function () {
        goto(step);
      });
      item.appendChild(edit);
    }
    box.appendChild(item);
  }
  // Quand et où, pour un lieu. Avec deux lieux, chacun dit ce qui s'y fait.
  function recapPlace(box, mode, rh, several) {
    var when;
    var slot = state.slots && state.slots[mode];
    if (rh) {
      when = "<strong>" + esc(rh.mode === "atelier" ? "Dépôt à l'atelier" : "Passage tapis") + "</strong><small>" + esc(rh.label || "") + "</small>";
    } else if (isQuoteCart() || state._dateless || !slot) {
      when = '<strong>' + esc(t("recap.date_to_agree")) + "</strong>";
    } else {
      var hhmm = (slot.start_local || "").split(" ")[1] || "";
      var sub = mode === "onsite"
        ? t("recap.en_route_sms")
        : (slot.pickup_local ? t("recap.workshop_pickup_prefix") + slot.pickup_local : "");
      var whenDay = longDate(slot.start_local).replace(/ à \d{2}:\d{2}$/, "");
      when = '<strong>' + esc(whenDay.charAt(0).toUpperCase() + whenDay.slice(1) + " à " + hourFr(hhmm)) + "</strong>" + (sub ? "<small>" + esc(sub) + "</small>" : "");
    }
    var a = state.address || {};
    var where = mode === "onsite"
      ? esc([[a.street, a.number].filter(Boolean).join(" "), [a.postal_code, a.city].filter(Boolean).join(" ")].filter(Boolean).join(", "))
      : esc(workshopAddress());
    recapRow(box, t("recap.when_label"), when, "slot");
    recapRow(box, t("recap.where_label"), "<strong>" + modeLabel(mode) + "</strong><small>" + where + "</small>" + (several ? "<small>" + esc(placeLabels(mode)) + "</small>" : ""), "contact");
  }
  function isQuoteCart() {
    return !!(state.cart && state.cart.requires_quote);
  }
  // Prix d'appel des cartes, en euros ronds quand l'écart est d'un centime :
  // la base stocke du HTVA, et 80 € TVAC n'a pas d'équivalent exact (6 611 c
  // donnent 79,99 €). Afficher « dès 80 € » reste honnête — le client paie
  // au plus ce montant — et colle au site. Le prix détaillé, lui, est exact.
  function tvacShort(centsHt) {
    var bp = (catalog && catalog.vat_rate_bp) || 2100;
    var c = Math.round((centsHt * (10000 + bp)) / 10000);
    if (c % 100 === 99) c += 1;
    return c % 100 === 0 ? (c / 100).toLocaleString("fr-BE") + " €" : euro(c);
  }
  function tvacExact(centsHt) {
    var bp = (catalog && catalog.vat_rate_bp) || 2100;
    var c = Math.round((centsHt * (10000 + bp)) / 10000);
    return c % 100 === 0 ? (c / 100).toLocaleString("fr-BE") + " €" : euro(c);
  }
  function servicePriceLabel(svc) {
    if (isRugService(svc)) return rugPriceLabel();
    var cents = svc.from_prices && svc.from_prices[state.mode] != null ? svc.from_prices[state.mode] : svc.from_price_cents;
    if (svc.booking_mode === "request" && !cents) return t("shared.on_quote");
    if (cents == null) return null;
    return t("shared.from_prefix") + tvacShort(cents);
  }
  function categoryPriceLabel(cat) {
    var ids = [];
    (function walk(c) {
      ids.push(c.id);
      (c.children || []).forEach(walk);
    })(cat);
    var best = null, allQuote = true, rugs = false;
    catalog.services.forEach(function (s) {
      if (ids.indexOf(s.category_id) < 0 || !serviceSupportsMode(s, state.mode)) return;
      if (isRugService(s)) {
        rugs = true;
        return;
      }
      var c = s.from_prices && s.from_prices[state.mode] != null ? s.from_prices[state.mode] : s.from_price_cents;
      if (c) {
        allQuote = false;
        best = best == null ? c : Math.min(best, c);
      }
    });
    if (best == null && rugs) return rugPriceLabel();
    if (best == null) return allQuote ? t("shared.on_quote") : null;
    return t("shared.from_prefix") + tvacShort(best);
  }
  function reviewCard() {
    return el(
      '<figure class="kn-review"><div class="kn-review-stars" aria-label="5 étoiles sur 5">★★★★★</div>' +
        "<blockquote>« " + esc(t("shared.review_quote")) + " »</blockquote>" +
        "<figcaption>" + esc(t("shared.review_author")) + "</figcaption></figure>"
    );
  }
  // « +32 (0)4 55 13 84 19 » → tel:+32455138419. Le « (0) » belge, recopié
  // tel quel dans le lien, le rendait inutilisable.
  function telHref(phone) {
    var p = String(phone || "").replace(/\(0\)/g, "").replace(/[^\d+]/g, "");
    return "tel:" + p;
  }
  // Une issue humaine sous les étapes qui engagent : appeler ou écrire sur
  // WhatsApp plutôt que d'abandonner.
  function helpLine() {
    var contact = (catalog && catalog.contact) || {};
    var phone = contact.phone || t("done.contact_fallback_phone");
    var html = '<p class="kn-help">' + esc(t("shared.help_prefix")) +
      '<a href="' + esc(telHref(phone)) + '">' + esc(phone) + "</a>";
    if (contact.whatsapp_url) {
      html += ' · <a href="' + esc(contact.whatsapp_url) + '" target="_blank" rel="noopener">' + esc(t("shared.whatsapp_label")) + "</a>";
    }
    return el(html + "</p>");
  }
  // Message affiché quand l'adresse est hors zone de service : au lieu d'un
  // cul-de-sac, propose un contact réel (téléphone/email) pour un devis sur
  // mesure. Les coordonnées viennent de /api/catalog (catalog.contact).
  function outOfZoneMessage(inline) {
    var contact = (catalog && catalog.contact) || {};
    var links = "";
    if (contact.phone) {
      links += '<a class="kn-link" href="' + esc(telHref(contact.phone)) + '">' + esc(contact.phone) + "</a>";
    }
    if (contact.email) {
      links += (links ? " · " : "") + '<a class="kn-link" href="mailto:' + esc(contact.email) + '">' + esc(contact.email) + "</a>";
    }
    var wrap = el(inline ? "<div></div>" : '<div class="kn-alert"></div>');
    wrap.appendChild(el("<p>" + esc(t("shared.out_of_zone_message")) + "</p>"));
    wrap.appendChild(el("<p>" + (links || esc(t("shared.out_of_zone_fallback"))) + "</p>"));
    return wrap;
  }
  function backLink(onClick, label) {
    var b = el('<button type="button" class="kn-back">' + esc(label || "← Revenir") + "</button>");
    b.addEventListener("click", onClick);
    return b;
  }
  function loading() {
    return el('<p class="kn-muted">' + esc(t("shared.loading")) + "</p>");
  }
  function clear(node) {
    node.innerHTML = "";
    return node;
  }
  // role="alert" : sans lui, un lecteur d'écran n'annonçait jamais l'erreur.
  // 3,5 s suffisaient à peine pour lire un message de validation ; 7 s laissent
  // le temps de comprendre avant que le message ne s'efface.
  function flash(msg) {
    var f = shadow.querySelector(".kn-flash");
    if (f) f.remove();
    var n = el('<div class="kn-flash" role="alert" aria-live="assertive">' + esc(msg) + "</div>");
    root.appendChild(n);
    setTimeout(function () {
      n.remove();
    }, 7000);
  }

  // --- Helpers d'état --------------------------------------------------------
  // Le panier n'a pas pu être créé (serveur en erreur, réseau coupé) : on le
  // dit au client au lieu de laisser un bouton qui ne fait rien.
  function cartStartError(err) {
    if (window.console && console.error) console.error("Keepnew : création du panier impossible", err && err.status, err && err.message);
    flash((err && err.data && err.data.error) || t("shared.cart_start_error"));
  }
  function ensureCart() {
    if (state.token) return Promise.resolve(state.token);
    return api("/cart", { method: "POST" }).then(function (d) {
      state.token = d.token;
      return d.token;
    });
  }
  // Le panier n'existe plus côté serveur (expiré, ou déjà réservé ailleurs) :
  // on le vide ici aussi, et on ramène le client à un écran utilisable.
  function dropCart(silent) {
    var had = cartCount() > 0;
    state.token = null;
    state.cart = null;
    forgetDate(state);
    save();
    updateHeader(state.step);
    var target = usableStep(state.step);
    if (target !== state.step) goto(target, { replace: true });
    else if (state.step === "what") {
      var p = currentPanel();
      if (p) renderStepInto(clear(p), "what");
    }
    if (had && !silent) flash(t("cart.expired_notice"));
  }
  // Au retour sur le formulaire : le panier gardé dans ce navigateur est
  // comparé à celui du serveur, qui fait foi (prix, prestations, expiration).
  function syncCart() {
    if (!state.token) return;
    var token = state.token;
    api("/cart/" + token)
      .then(function (snap) {
        if (state.token !== token) return;
        var before = cartCount();
        state.cart = snap;
        save();
        updateHeader(state.step);
        if (cartCount() !== before) {
          var target = usableStep(state.step);
          if (target !== state.step) goto(target, { replace: true });
        } else if (usableStep(state.step) !== state.step) {
          // Le panier attend une réponse (eau et électricité) : on y revient.
          state._openCart = false;
          goto(usableStep(state.step), { replace: true });
          state._openCart = false;
          openCart();
        }
      })
      .catch(function (err) {
        if (err && err.status === 404 && state.token === token) dropCart();
      });
  }
  function refreshCart() {
    if (!state.token) return Promise.resolve();
    return api("/cart/" + state.token)
      .then(function (snap) {
        state.cart = snap;
      })
      .catch(function () {});
  }
  // Lieux du panier, dans l'ordre d'affichage.
  function cartModes() {
    var modes = ["onsite", "workshop"].filter(cartHasMode);
    return modes.length ? modes : [state.mode || "onsite"];
  }
  function placeLabels(mode) {
    return ((state.cart && state.cart.items) || []).filter(function (it) { return it.mode === mode; }).map(function (it) {
      return it.kind === "rug" ? rugsSummary(it) : it.label + (it.quantity > 1 ? " ×" + it.quantity : "");
    }).join(" · ");
  }
  function cartHasMode(mode) {
    return state.cart && state.cart.items && state.cart.items.some(function (it) {
      return it.mode === mode;
    });
  }

  // --- Lien « choisissez votre rendez-vous » -----------------------------------
  function linkHeader(label, done) {
    headBack.hidden = true;
    headCount.textContent = "";
    headLabel.textContent = label;
    headFill.style.width = done ? "100%" : "50%";
    headPill.hidden = true;
    headRating.hidden = !!done;
    headRating.textContent = "★ " + t("shared.trust_rating");
  }

  function linkPanel() {
    clear(scroller);
    setFooter(null, null);
    var panel = el('<section class="kn-step-panel" data-step="link" tabindex="-1"></section>');
    scroller.appendChild(panel);
    return panel;
  }

  function startLink() {
    state.step = "link";
    var panel = linkPanel();
    linkHeader(t("link.header_label"));
    panel.appendChild(loading());
    api("/bookings/" + LINK_TOKEN + "/link")
      .then(function (v) {
        if (!panel.isConnected) return;
        clear(panel);
        if (v.status === "cancelled") {
          linkMessage(panel, t("link.cancelled_title"), t("link.invalid_text"));
        } else if (!v.needs_slot) {
          linkAlready(panel, v);
        } else if (v.ask_utilities) {
          linkUtilities(panel, v);
        } else {
          renderLinkSlots(panel, v);
        }
      })
      .catch(function () {
        if (!panel.isConnected) return;
        clear(panel);
        linkMessage(panel, t("link.invalid_title"), t("link.invalid_text"));
      });
  }

  // Véhicule à domicile : la question passe avant le choix de la date.
  function linkUtilities(panel, v) {
    var send = function (answer) {
      return api("/bookings/" + LINK_TOKEN + "/link/utilities", { method: "POST", body: { answer: answer } }).then(function (next) {
        if (!panel.isConnected) return;
        clear(panel);
        if (!next.needs_slot) linkAlready(panel, next);
        else renderLinkSlots(panel, next);
        scrollToWidgetTop();
      }).catch(function (err) {
        flash((err && err.data && err.data.error) || t("shared.generic_error"));
      });
    };
    var draw = function () {
      askUtilities({
        show: function (title, fill) {
          clear(panel);
          var head = el('<div class="kn-title"><h1 class="kn-h"></h1></div>');
          head.firstChild.textContent = title;
          panel.appendChild(head);
          var box = el('<div class="kn-util-inline"></div>');
          panel.appendChild(box);
          fill(box);
          var details = el('<details class="kn-link-sum"><summary></summary></details>');
          details.firstChild.textContent = t("link.summary_heading") + " (" + v.items.length + ")";
          details.appendChild(linkSummary(v));
          panel.appendChild(details);
        },
        yes: function () { return send("yes"); },
        offer: function () {
          var o = v.workshop_offer;
          return Promise.resolve(o ? { label: v.items.map(function (it) { return it.label; }).join(" + "), now: o.now_cents, then: o.then_cents } : null);
        },
        workshop: function () { return send("workshop"); },
        impossible: t("utilities.impossible_text") + " " + t("utilities.link_help"),
      });
    };
    panel._knRerender = draw;
    draw();
  }

  function linkMessage(panel, title, text) {
    var draw = function () {
      clear(panel);
      var box = el('<div class="kn-title"><h1 class="kn-h"></h1><p class="kn-sub"></p></div>');
      box.firstChild.textContent = title;
      box.lastChild.textContent = text;
      panel.appendChild(box);
      panel.appendChild(helpLine());
    };
    panel._knRerender = draw;
    draw();
  }

  function manageUrl() {
    return apiBase.replace(/\/$/, "") + "/rdv/" + LINK_TOKEN;
  }

  function linkAlready(panel, v) {
    var box = el('<div class="kn-title"><h1 class="kn-h"></h1><p class="kn-sub"></p></div>');
    box.firstChild.textContent = t("link.already_title");
    box.lastChild.textContent = v.scheduled_local ? longDate(v.scheduled_local).replace(/^./, function (c) { return c.toUpperCase(); }) + "." : "";
    panel.appendChild(box);
    panel.appendChild(linkSummary(v));
    var a = el('<a class="kn-btn kn-btn-ghost" style="margin-top:16px"></a>');
    a.href = manageUrl();
    a.textContent = t("link.manage_button");
    panel.appendChild(a);
    panel.appendChild(helpLine());
  }

  // Récapitulatif de ce que l'équipe a préparé : prestations et total.
  function linkSummary(v) {
    var ticket = el('<div class="kn-ticket" style="margin-top:12px"></div>');
    v.items.forEach(function (it) {
      ticket.appendChild(el('<div class="kn-line"><span>' + esc(it.label) + (it.quantity > 1 ? " ×" + it.quantity : "") + "</span><span>" +
        (it.total_cents ? esc(euro(it.total_cents)) : esc(t("shared.on_quote"))) + "</span></div>"));
    });
    ticket.appendChild(el('<div class="kn-line kn-total"><span>' + esc(t("recap.total_label")) + "</span><span>" +
      esc(v.total_cents ? v.total_formatted : t("shared.on_quote")) + "</span></div>"));
    return ticket;
  }

  function renderLinkSlots(panel, v) {
    var mode = v.mode || "onsite";
    var foot = setFooter(panel, {
      label: t("recap.total_label"),
      amount: v.total_cents ? v.total_formatted : t("shared.on_quote"),
      button: t("link.confirm_button"),
      icon: "none",
      disabled: true,
      hint: t("link.select_hint"),
      onClick: confirm,
    });
    var slotBox = el("<div></div>");
    var confirmEl = el('<div class="kn-slot-confirm" aria-live="polite"></div>');

    function heading() {
      var box = el('<div class="kn-title"><h1 class="kn-h"></h1><p class="kn-sub"></p></div>');
      box.firstChild.textContent = (v.first_name ? t("link.greeting") + " " + v.first_name + " ! " : "") + t("link.title");
      var parts = [t("link.subtitle")];
      box.lastChild.textContent = parts.join(" ");
      return box;
    }
    function info() {
      var where = mode === "workshop" ? t("shared.mode_workshop") : t("shared.mode_onsite") + (v.place ? " · " + v.place : "");
      var line = el('<p class="kn-muted" style="margin:4px 0 0"></p>');
      line.textContent = where + (v.duration_min ? " · " + t("slot.duration_prefix") + durationLabel(v.duration_min) : "");
      return line;
    }

    panel.appendChild(heading());
    panel.appendChild(info());
    var details = el('<details class="kn-link-sum"><summary></summary></details>');
    details.firstChild.textContent = t("link.summary_heading") + " (" + v.items.length + ")";
    details.appendChild(linkSummary(v));
    panel.appendChild(details);
    panel.appendChild(slotBox);
    panel.appendChild(confirmEl);
    panel.appendChild(helpLine());

    panel._knShowChoice = function () {
      clear(confirmEl);
      var s = state.slots[mode];
      if (s && s.start_local) confirmEl.appendChild(okLine(slotSentence(mode, s)));
      foot.setDisabled(!s);
      foot.setHint(s ? "" : t("link.select_hint"));
    };

    var seq = 0;
    function load(monthKey, autoHops) {
      var mySeq = ++seq;
      clear(slotBox);
      slotBox.appendChild(loading());
      api("/bookings/" + LINK_TOKEN + "/link/availability", { method: "POST", body: { month: monthKey } })
        .then(function (av) {
          if (mySeq !== seq || !panel.isConnected) return;
          var win = av.window;
          state._slotMonth = win.month;
          var block = av[mode] || { slots: [] };
          if (!block.slots.length && autoHops > 0 && win.month < win.last_month) {
            load(monthShift(win.month, 1), autoHops - 1);
            return;
          }
          clear(slotBox);
          slotBox.appendChild(monthNavFor(win));
          if (!block.slots.length) {
            slotBox.appendChild(el('<p class="kn-muted">' + esc(t("link.no_slot")) + "</p>"));
          } else {
            slotBox.appendChild(slotPicker(mode, block.slots, win.month));
          }
          panel._knShowChoice();
        })
        .catch(function () {
          if (mySeq !== seq || !panel.isConnected) return;
          clear(slotBox);
          slotBox.appendChild(el('<p class="kn-alert">' + esc(t("slot.load_error")) + "</p>"));
          var retry = el('<button class="kn-btn kn-btn-ghost" type="button">' + esc(t("slot.retry_button")) + "</button>");
          retry.addEventListener("click", function () { load(monthKey, 0); });
          slotBox.appendChild(retry);
        });
    }
    function monthNavFor(win) {
      var nav = el('<div class="kn-month-nav"></div>');
      var prev = el('<button type="button" class="kn-month-arrow">' + icon("back") + "</button>");
      var next = el('<button type="button" class="kn-month-arrow">' + icon("next") + "</button>");
      prev.setAttribute("aria-label", t("slot.month_previous_label"));
      next.setAttribute("aria-label", t("slot.month_next_label"));
      if (win.month <= win.first_month) prev.disabled = true;
      if (win.month >= win.last_month) next.disabled = true;
      prev.addEventListener("click", function () { load(monthShift(win.month, -1), 0); });
      next.addEventListener("click", function () { load(monthShift(win.month, 1), 0); });
      nav.appendChild(prev);
      nav.appendChild(el('<div class="kn-month-label" aria-live="polite">' + esc(monthLabel(win.month)) + "</div>"));
      nav.appendChild(next);
      return nav;
    }

    function confirm() {
      var s = state.slots[mode];
      if (!s) return;
      foot.setDisabled(true);
      api("/bookings/" + LINK_TOKEN + "/link/choose", { method: "POST", body: { start_utc: s.start_utc } })
        .then(function (res) {
          linkDone(res, s, mode);
        })
        .catch(function (err) {
          if (!panel.isConnected) return;
          if (err && err.status === 409) {
            state.slots = {};
            flash((err.data && err.data.error) || t("link.taken_error"));
            load(state._slotMonth || monthKeyOf(new Date()), 0);
            return;
          }
          foot.setDisabled(false);
          flash((err && err.data && err.data.error) || t("shared.generic_error"));
        });
    }

    load(monthKeyOf(new Date()), 3);
  }

  function linkDone(v, s, mode) {
    var panel = linkPanel();
    linkHeader(t("link.done_title").replace(/\s*!$/, ""), true);
    var done = el('<div class="kn-done"><div class="kn-done-mark">' + icon("check", 34) + "</div>" +
      '<h1 class="kn-h"></h1><p class="kn-when"></p><p class="kn-muted"></p><p class="kn-muted kn-ref"></p></div>');
    done.querySelector("h1").textContent = t("link.done_title");
    done.querySelector(".kn-when").textContent = slotSentence(mode, s);
    done.querySelector("p.kn-muted").textContent = t("link.done_text");
    done.querySelector(".kn-ref").textContent = v && v.reference ? "Réf. " + v.reference : "";
    panel.appendChild(done);
    var a = el('<a class="kn-btn kn-btn-ghost" style="margin-top:8px"></a>');
    a.href = manageUrl();
    a.textContent = t("link.manage_button");
    panel.appendChild(a);
    panel.appendChild(helpLine());
    scrollToWidgetTop();
  }

  // --- Démarrage -------------------------------------------------------------
  captureSource();
  mountShell();
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "hidden") sendVisit();
  });
  // Lien « reprendre ma réservation » de la relance : ?kn_cart=<jeton>.
  // Il ouvre toujours le panier, y compris quand ce navigateur avait gardé
  // la session et l'aurait rouverte plus loin.
  var resumeToken = urlParam("kn_cart");
  if (linkMode) {
    startLink();
  } else if (resumeToken) {
    api("/cart/" + encodeURIComponent(resumeToken) + "/resume")
      .then(function (d) {
        if (applyResume(d)) return fillCityFromPostal();
      })
      .catch(function () {}) // panier converti ou expiré : on repart normalement
      .then(function () {
        cleanResumeParam();
        start();
      });
  } else {
    start();
    syncCart();
  }

  function start() {
    var step = usableStep(state.step || "where");
    goto(step, { noHistory: true, initial: true });
    replaceHistory(step, 0);
    if (state._openCart) {
      state._openCart = false;
      save();
      if (cartCount() > 0) openCart();
    }
  }

  // Ville déduite du code postal (localité principale, modifiable ensuite).
  function fillCityFromPostal() {
    var postal = (state.address && state.address.postal_code) || state.postal || "";
    if (!/^\d{4}$/.test(postal) || (state.address && state.address.city)) return;
    return checkPostalZone(postal).then(function (res) {
      state.address = state.address || {};
      if (!state.address.city && res.localities.length) {
        state.address.city = res.localities[0];
        state.address.postal_code = state.address.postal_code || postal;
        save();
      }
    });
  }

  function applyResume(d) {
    if (!d || !d.cart || !d.cart.item_count) return false;
    if (state.token && state.token === d.cart.token) {
      // Même navigateur : on garde tout ce qui a été saisi (adresse,
      // questions, nom…) et on se place simplement sur le panier à jour.
      state.cart = d.cart;
      state.step = "slot";
      state._resumed = true;
      forgetDate(state);
      forgetService(state);
      state.categoryId = null;
      state.customer = state.customer || {};
      ["first_name", "email", "phone"].forEach(function (k) {
        if (!state.customer[k] && d.contact[k]) state.customer[k] = d.contact[k];
      });
      save();
      return true;
    }
    var first = d.cart.items[0];
    state = {
      step: "slot",
      _resumed: true,
      token: d.cart.token,
      postal: d.postal_code || "",
      mode: first.mode,
      categoryId: null,
      serviceId: null,
      variantId: null,
      extraIds: [],
      quantity: 1,
      cart: d.cart,
      answers: {},
      customer: {
        first_name: d.contact.first_name || "",
        email: d.contact.email || "",
        phone: d.contact.phone || "",
      },
      address: { postal_code: d.postal_code || "" },
      slots: {},
      availability: null,
      booking: null,
    };
    save();
    return true;
  }
  function cleanResumeParam() {
    try {
      var u = new URL(window.location.href);
      u.searchParams.delete("kn_cart");
      window.history.replaceState(null, "", u.toString());
    } catch (e) {}
  }
  // Préchargement en arrière-plan (non bloquant) : renderWhere() a besoin de
  // catalog.contact pour outOfZoneMessage() dès l'étape 1 ; renderWhat()
  // garde son propre filet de sécurité si l'utilisateur va plus vite que ce
  // chargement.
  if (!catalog) {
    api("/catalog").then(function (d) {
      catalog = d;
      // Le tout premier rendu (fait avant même le départ de cet appel, pour
      // un affichage instantané) a forcément utilisé les textes par défaut
      // faute de catalog.texts — on rafraîchit l'étape actuellement affichée
      // dès que possible, si son panneau existe toujours.
      var panel = currentPanel();
      if (linkMode) {
        // Le lien a son propre écran : seuls l'en-tête et les textes du
        // message d'erreur éventuel dépendent du catalogue.
        if (panel && panel._knRerender) panel._knRerender();
        return;
      }
      if (panel) {
        // L'écran du lieu garde la saisie en cours : seuls ses textes et sa
        // photo changent, on ne le redessine que s'il n'est pas en cours
        // d'utilisation.
        var typing = state.step === "where" && shadow.activeElement && shadow.activeElement.tagName === "INPUT";
        if (!typing) {
          renderStepInto(clear(panel), state.step);
          updateHeader(state.step);
        }
      }
    });
  }

  // --- CSS (tokens de marque inline, scopé au Shadow DOM) -------------------
  function CSS() {
    return (
      // Système visuel du site keepnew : navy, crème, rose poudré ; titres en
      // Playfair Display, texte en Jost. Un rôle = un style :
      //   - action principale : bleu marine plein, une seule par écran, en bas ;
      //   - panier : rose poudré, seul élément rose ;
      //   - prix : du texte, jamais dans un bloc coloré ;
      //   - carte qui fait avancer : photo + flèche ;
      //   - option à choisir : rond ou case, sans flèche ;
      //   - action secondaire : lien bleu (« + »), retirer en rouge.
      ".kn{--navy:#24355C;--navy-deep:#1B2A4A;--ink:#1B2A4A;--text-2:#3B4560;--muted:#5C6479;--paper:#F7F4EC;--surface:#fff;--line:#E4DECF;--line-strong:#C9C2AF;" +
      "--ai:#2F40A3;--rose:#F8E7E9;--blush:#EFC6CB;--rose-ink:#8E4A57;--gold:#8A631A;--ok:#2F6640;--ok-bg:#E9F2EB;--alert:#A23830;--grey-chip:#EEE9DD;" +
      "--shadow:0 1px 2px rgba(27,42,74,.06),0 8px 24px rgba(27,42,74,.08);--card-shadow:0 1px 2px rgba(27,42,74,.06);" +
      "font-family:'Jost','Century Gothic',Futura,system-ui,sans-serif;font-size:16px;line-height:1.5;color:var(--navy);background:var(--paper);" +
      "position:fixed;inset:0;z-index:2147483000;display:flex;flex-direction:column;margin:0;overflow:hidden;-webkit-font-smoothing:antialiased}" +
      ".kn *{box-sizing:border-box}" +
      ".kn,.kn *{touch-action:manipulation}" +
      ".kn a{color:var(--ai)}" +
      ".kn [hidden]{display:none!important}" +
      ".kn-ico{flex:0 0 auto;display:block}" +
      ".kn-resume{display:flex;align-items:center;justify-content:space-between;gap:12px;margin:14px 0 0;padding:10px 14px;border-radius:12px;background:var(--rose);color:var(--navy);font-size:14px;line-height:1.4}" +
      ".kn-resume p{margin:0}.kn-resume .kn-link{flex:0 0 auto;font-weight:600}" +
      // En-tête navy fixe : retour, étape, panier rose, progression.
      ".kn-head{position:relative;flex:0 0 auto;z-index:30;background:var(--navy);color:#fff;padding:max(10px,env(safe-area-inset-top)) 16px 0;box-shadow:0 2px 10px rgba(20,31,56,.18)}" +
      ".kn-head-inner{max-width:600px;margin:0 auto;display:flex;align-items:center;gap:8px;min-height:44px}" +
      ".kn-head-back{width:44px;height:44px;border-radius:22px;border:1px solid rgba(255,255,255,.35);background:transparent;color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;flex:0 0 auto;padding:0}" +
      ".kn-head-exit{width:44px;height:44px;border-radius:22px;border:0;background:transparent;color:#fff;display:flex;align-items:center;justify-content:center;cursor:pointer;flex:0 0 auto;padding:0;margin-right:-8px;opacity:.85}" +
      ".kn-head-exit:hover{opacity:1}" +
      ".kn-head-back:focus-visible,.kn-cartpill:focus-visible,.kn-head-exit:focus-visible{outline:2px solid var(--blush);outline-offset:2px}" +
      ".kn-head-step{flex:1;min-width:0;display:flex;flex-direction:column;line-height:1.25}" +
      ".kn-head-count{font-size:12px;letter-spacing:.08em;text-transform:uppercase;color:var(--blush);font-weight:600}" +
      ".kn-head-label{font-size:16px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}" +
      ".kn-head-rating{font-size:14px;white-space:nowrap}" +
      ".kn-cartpill{height:44px;padding:0 14px;border-radius:22px;border:0;background:var(--blush);color:var(--navy-deep);display:flex;align-items:center;gap:8px;font:inherit;font-weight:700;cursor:pointer;flex:0 0 auto}" +
      ".kn-head-track{max-width:600px;margin:10px auto 10px;height:4px;background:rgba(255,255,255,.18);border-radius:2px;overflow:hidden}" +
      ".kn-head-fill{height:100%;background:var(--blush);border-radius:2px;transition:width .35s ease}" +
      // Écran : une étape à la fois, sous l'en-tête et au-dessus de la barre du bas.
      ".kn-scroller{display:block;flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;padding:20px 16px 32px}" +
      ".kn.kn-typing .kn-foot{display:none}" +
      ".kn-step-panel{margin:0 auto;width:100%;max-width:600px;outline:none;display:flex;flex-direction:column;gap:14px}" +
      ".kn-step-panel>*{margin-top:0;margin-bottom:0}" +
      ".kn-step-panel p{margin:0}" +
      ".kn-title{display:flex;flex-direction:column;gap:6px}" +
      ".kn-h{font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:clamp(1.75rem,6.5vw,2.1rem);line-height:1.15;color:var(--navy);margin:0;letter-spacing:-.01em}" +
      ".kn-h2{font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:1.25rem;line-height:1.2;color:var(--navy);margin:6px 0 0}" +
      ".kn-sub{font-size:15px;line-height:1.45;color:var(--text-2)}" +
      ".kn-section-label{font-size:13px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:var(--muted);margin-top:4px!important}" +
      ".kn-muted{color:var(--muted);font-size:.9rem}.kn-small{font-size:.82rem}" +
      // Photo du premier écran (modifiable dans l'admin).
      ".kn-hero{position:relative;height:128px;border-radius:12px;overflow:hidden;background:var(--line)}" +
      "@media(min-width:600px){.kn-hero{height:180px}}" +
      ".kn-hero img{width:100%;height:100%;object-fit:cover;display:block}" +
      ".kn-hero-badge{position:absolute;left:10px;bottom:10px;padding:6px 12px;border-radius:999px;background:rgba(20,31,56,.82);color:#fff;font-size:14px;font-weight:500}" +
      // Rappel des choix précédents.
      ".kn-ctx{display:flex;flex-wrap:wrap;gap:8px;align-items:center}.kn-ctx:empty{display:none}" +
      ".kn-ctx-chip{font-size:14px;padding:6px 12px;border-radius:999px;background:var(--surface);border:1px solid var(--line)}" +
      ".kn-ctx-edit{background:none;border:0;padding:6px 4px;font:inherit;font-size:14px;font-weight:600;color:var(--ai);text-decoration:underline;cursor:pointer}" +
      // Cartes qui font avancer.
      ".kn-navlist{display:flex;flex-direction:column;gap:10px}" +
      ".kn-nav{display:flex;align-items:center;gap:14px;width:100%;text-align:left;background:var(--surface);border:1px solid var(--line);border-radius:12px;padding:10px;color:var(--navy);font:inherit;cursor:pointer;box-shadow:var(--card-shadow);transition:border-color .15s,box-shadow .15s}" +
      ".kn-nav:hover{border-color:var(--line-strong);box-shadow:var(--shadow)}" +
      ".kn-nav:focus-visible{outline:2px solid var(--ai);outline-offset:2px}" +
      ".kn-nav-img{width:76px;height:76px;border-radius:8px;object-fit:cover;flex:0 0 auto;display:block}" +
      ".kn-nav-body{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}" +
      ".kn-nav-title{font-size:17px;font-weight:600;line-height:1.3}" +
      ".kn-nav-desc,.kn-nav-price{font-size:14px;color:var(--muted);line-height:1.35}" +
      ".kn-nav-price strong{color:var(--navy);font-size:15px;font-variant-numeric:tabular-nums}" +
      ".kn-incart{font-size:12px;font-weight:600;color:var(--ok);margin-left:6px;white-space:nowrap}" +
      ".kn-badge{display:inline-block;vertical-align:2px;font-size:.66rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;background:var(--grey-chip);color:var(--text-2);border-radius:999px;padding:2px 8px;margin-left:6px}" +
      ".kn-back{align-self:flex-start;background:none;border:0;color:var(--ai);cursor:pointer;font:inherit;font-size:15px;padding:6px 0;text-decoration:underline}" +
      // Options à choisir (rond = un seul choix, case = plusieurs).
      ".kn-opts{display:flex;flex-direction:column;gap:8px}" +
      ".kn-opt{background:var(--surface);border:1px solid var(--line);border-radius:10px;transition:border-color .15s,background .15s}" +
      ".kn-opt-row{display:flex;align-items:center;gap:12px;min-height:56px;padding:8px 16px;cursor:pointer;border-radius:10px;outline:none}" +
      ".kn-opt-row:focus-visible{box-shadow:0 0 0 2px var(--ai)}" +
      ".kn-opt:hover{border-color:var(--line-strong)}" +
      ".kn-opt.on{background:var(--rose);border:2px solid var(--navy)}" +
      ".kn-opt.on>.kn-opt-row{padding:7px 15px}" +
      ".kn-radio{width:22px;height:22px;border-radius:11px;border:2px solid #8B93A7;flex:0 0 auto;display:flex;align-items:center;justify-content:center}" +
      ".kn-opt.on .kn-radio{border-color:var(--navy)}" +
      ".kn-opt.on .kn-radio::after{content:'';width:10px;height:10px;border-radius:5px;background:var(--navy)}" +
      ".kn-checkbox{width:22px;height:22px;border-radius:5px;border:2px solid #8B93A7;flex:0 0 auto;display:flex;align-items:center;justify-content:center;color:transparent}" +
      ".kn-opt.on .kn-checkbox{background:var(--navy);border-color:var(--navy);color:#fff}" +
      ".kn-opt-label{flex:1;min-width:0;font-size:16px;font-weight:500}" +
      ".kn-opt-name{display:block}" +
      ".kn-opt-desc{display:block;margin-top:2px;font-size:13.5px;font-weight:400;line-height:1.35;color:var(--muted)}" +
      ".kn-opt.on .kn-opt-label,.kn-opt.on .kn-opt-price{font-weight:700;color:var(--navy-deep)}" +
      ".kn-opt-price{font-size:16px;color:var(--muted);font-variant-numeric:tabular-nums;white-space:nowrap}" +
      ".kn-opt-img{width:44px;height:44px;border-radius:6px;object-fit:cover;flex:0 0 auto}" +
      // Grandes options du premier écran (icône dans un rond rose).
      ".kn-opt-lg{border-radius:12px;box-shadow:var(--card-shadow)}" +
      ".kn-opt-lg>.kn-opt-row{min-height:72px;padding:12px 14px;border-radius:12px}" +
      ".kn-opt-lg.on>.kn-opt-row{padding:11px 13px}" +
      ".kn-opt-ico{width:40px;height:40px;border-radius:20px;background:var(--rose);color:var(--rose-ink);display:flex;align-items:center;justify-content:center;flex:0 0 auto}" +
      ".kn-opt-lg.on .kn-opt-ico{background:#fff}" +
      ".kn-opt-txt{display:flex;flex-direction:column;gap:2px;min-width:0}" +
      ".kn-opt-title{font-size:17px;font-weight:600}.kn-opt-lg.on .kn-opt-title{font-weight:700}" +
      ".kn-opt-sub{font-size:14px;color:var(--muted);line-height:1.4}.kn-opt-lg.on .kn-opt-sub{color:var(--text-2)}" +
      ".kn-postal{padding:0 13px 14px;display:flex;flex-direction:column;gap:10px}" +
      ".kn-postal input{font-size:18px!important;letter-spacing:.04em}" +
      ".kn-postal-msg:empty{display:none}" +
      ".kn-checks{list-style:none;margin:2px 0 0;padding:0;display:flex;flex-direction:column;gap:6px;font-size:14px;color:var(--text-2)}" +
      ".kn-checks li{display:flex;align-items:center;gap:8px}.kn-checks .kn-ico{color:var(--ok)}" +
      ".kn-ok-line{display:flex;gap:8px;align-items:flex-start;font-size:14px;color:var(--ok);font-weight:500;line-height:1.4}" +
      ".kn-ok-line .kn-ico{margin-top:2px}" +
      // Champs.
      ".kn-field{margin:0;min-width:0}.kn-field label,.kn-field-label{display:block;font-size:14px;font-weight:600;color:var(--navy);margin-bottom:6px}" +
      ".kn-req{color:var(--alert)}" +
      ".kn-field-error{margin:6px 0 0!important;font-size:.84rem;color:var(--alert)}" +
      ".kn-field.has-error input,.kn-field.has-error textarea,.kn-field.has-error select{border-color:var(--alert);outline-color:var(--alert)}" +
      ".kn-field.has-error .kn-choice-row{outline:1px solid var(--alert);outline-offset:4px;border-radius:8px}" +
      ".kn-hp{display:none!important}" +
      ".kn input[type=text],.kn input[type=email],.kn input[type=tel],.kn input[type=number],.kn input[type=date],.kn input:not([type]),.kn textarea,.kn select{width:100%;min-height:50px;padding:0 14px;font-size:16px;font-family:inherit;border:1px solid var(--line-strong);border-radius:8px;background:#fff;color:var(--navy);transition:border-color .15s}" +
      ".kn textarea{padding:12px 14px;min-height:96px}" +
      ".kn input:focus,.kn textarea:focus,.kn select:focus{outline:2px solid var(--ai);outline-offset:1px;border-color:var(--ai)}" +
      ".kn-grid2{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}" +
      ".kn-grid-31{display:grid;grid-template-columns:minmax(0,3fr) minmax(0,1fr);gap:12px}" +
      ".kn-grid-12{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);gap:12px}" +
      ".kn-intake{display:flex;flex-direction:column;gap:14px}.kn-intake:empty{display:none}" +
      ".kn-localities{display:flex;flex-direction:column;gap:2px}.kn-localities .kn-chip{min-height:44px;background:#fff}" +
      ".kn-combo{position:relative}" +
      ".kn-suggest{position:absolute;left:0;right:0;top:calc(100% + 4px);z-index:20;margin:0;padding:4px;list-style:none;background:#fff;border:1px solid var(--line-strong);border-radius:10px;box-shadow:var(--shadow);max-height:300px;overflow-y:auto}" +
      ".kn-suggest li{display:flex;flex-direction:column;justify-content:center;min-height:48px;padding:6px 12px;border-radius:8px;cursor:pointer;line-height:1.3}" +
      ".kn-suggest li:hover,.kn-suggest li[aria-selected=true]{background:var(--rose)}" +
      ".kn-suggest-name{font-weight:500}.kn-suggest small{font-size:13px;color:var(--muted)}" +
      ".kn-intake-fields{display:flex;flex-direction:column;gap:14px}" +
      ".kn-extra{display:flex;justify-content:space-between;align-items:center;gap:12px;border:1px solid var(--line);border-radius:10px;padding:12px 14px;min-height:56px;cursor:pointer;background:var(--surface)}" +
      ".kn-extra input{width:22px;height:22px;accent-color:var(--navy)}" +
      ".kn-choice-row{display:flex;gap:8px;flex-wrap:wrap}" +
      ".kn-chip{min-height:46px;padding:0 18px;border:1px solid var(--line-strong);border-radius:10px;background:var(--surface);color:var(--navy);font:inherit;font-weight:500;cursor:pointer}" +
      ".kn-chip.on{border:2px solid var(--navy);background:var(--rose);font-weight:700;padding:0 17px}" +
      ".kn-consent{display:flex;gap:12px;align-items:flex-start;font-size:15px;line-height:1.45;cursor:pointer;padding:12px 14px;border:1px solid var(--line);border-radius:10px;background:var(--surface)}" +
      ".kn-consent input{width:22px;height:22px;flex:0 0 auto;margin:1px 0 0;accent-color:var(--navy)}" +
      ".kn-consent.has-error{border-color:var(--alert);box-shadow:0 0 0 1px var(--alert)}" +
      // Boutons.
      ".kn-btn{min-height:52px;padding:0 24px;border-radius:999px;font:inherit;font-weight:600;font-size:17px;border:1px solid transparent;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;transition:background .15s,box-shadow .15s,transform .1s}" +
      ".kn-btn:active:not(:disabled){transform:translateY(1px)}" +
      ".kn-btn:focus-visible{outline:2px solid var(--ai);outline-offset:3px}" +
      ".kn-btn-primary{background:var(--navy);color:#fff}" +
      ".kn-btn-primary:hover:not(:disabled){background:var(--navy-deep)}" +
      ".kn-btn-primary:disabled{background:var(--line);color:var(--muted);cursor:not-allowed}" +
      ".kn-btn-ghost{background:transparent;color:var(--navy);border-color:var(--line-strong)}" +
      ".kn-btn-ghost:hover{background:var(--surface)}" +
      ".kn-btn-block{width:100%}" +
      ".kn-link{background:none;border:0;color:var(--ai);text-decoration:underline;cursor:pointer;font:inherit;padding:4px 0}" +
      // Barre du bas : prix à gauche, action principale à droite.
      ".kn-foot{position:relative;flex:0 0 auto;z-index:25;background:#fff;border-top:1px solid var(--line);box-shadow:0 -6px 20px rgba(27,42,74,.08);padding:12px 16px max(14px,env(safe-area-inset-bottom))}" +
      ".kn-foot-inner{max-width:600px;margin:0 auto;display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px}" +
      ".kn-foot-hint{flex:1 0 100%;margin:0;font-size:14px;color:var(--muted);text-align:center}" +
      ".kn-foot-price{display:flex;flex-direction:column;line-height:1.15}" +
      ".kn-foot-label{font-size:13px;color:var(--muted)}" +
      ".kn-foot-sub{font-size:12.5px;color:var(--muted);line-height:1.2;margin-top:1px}" +
      ".kn-foot-amount{font-family:'Playfair Display',Georgia,serif;font-size:26px;font-weight:700;font-variant-numeric:tabular-nums;color:var(--navy);white-space:nowrap}" +
      ".kn-foot-btn{flex:1 1 180px;white-space:nowrap;padding:0 18px;font-size:clamp(15px,4.3vw,17px)}" +
      "@media(max-width:380px){.kn-foot-amount{font-size:22px}}" +
      // Tiroir du panier.
      ".kn-drawer-wrap{position:fixed;inset:0;z-index:50}" +
      ".kn-drawer-backdrop{position:absolute;inset:0;background:rgba(20,31,56,.55);opacity:0;transition:opacity .25s ease}" +
      ".kn-drawer-wrap.open .kn-drawer-backdrop{opacity:1}" +
      ".kn-drawer{position:absolute;left:0;right:0;bottom:0;max-width:600px;margin:0 auto;max-height:88vh;overflow-y:auto;background:#fff;border-radius:18px 18px 0 0;padding:10px 16px max(22px,env(safe-area-inset-bottom));display:flex;flex-direction:column;gap:14px;box-shadow:0 -10px 30px rgba(20,31,56,.25);transform:translateY(100%);transition:transform .25s ease;outline:none}" +
      ".kn-drawer-wrap.open .kn-drawer{transform:none}" +
      "@media(min-width:900px){.kn-drawer{left:auto;right:0;top:0;bottom:0;width:420px;max-width:none;max-height:none;border-radius:0;padding:24px;transform:translateX(100%)}.kn-drawer-grip{display:none}}" +
      ".kn-drawer p{margin:0}" +
      ".kn-drawer-grip{width:40px;height:4px;border-radius:2px;background:var(--line-strong);align-self:center;flex:0 0 auto}" +
      ".kn-added{display:flex;align-items:center;gap:10px;padding:10px 12px;background:var(--ok-bg);border-radius:10px;color:var(--ok);font-size:15px;font-weight:600}" +
      ".kn-drawer-head{display:flex;align-items:center;justify-content:space-between;gap:12px}" +
      ".kn-drawer-head .kn-h2{margin:0;font-size:26px}" +
      ".kn-drawer-close{width:44px;height:44px;border-radius:22px;border:1px solid var(--line);background:#fff;color:var(--navy);display:flex;align-items:center;justify-content:center;cursor:pointer;flex:0 0 auto;padding:0}" +
      // Question « eau et électricité » (véhicules à domicile).
      ".kn-util-prep{display:flex;align-items:center;gap:14px;background:#fff;border:1px solid var(--line);border-radius:10px;padding:12px 16px;color:var(--navy)}" +
      ".kn-util-prep>span:last-child{display:flex;flex-direction:column;gap:2px}.kn-util-prep strong{font-size:15px;font-weight:600}.kn-util-prep small{font-size:14px;color:var(--muted);line-height:1.35}" +
      ".kn-util-icos{display:flex;gap:6px;flex:0 0 auto}" +
      ".kn-util-help{font-size:16px;line-height:1.45;color:var(--text-2)}" +
      ".kn-util-two{display:grid;grid-template-columns:1fr 1fr;gap:10px}" +
      ".kn-util-two>span{display:flex;flex-direction:column;gap:8px;background:var(--paper);border-radius:10px;padding:14px;color:var(--navy)}.kn-util-two strong{font-size:16px;font-weight:600;line-height:1.3}" +
      ".kn-util-offer{border:2px solid var(--navy);border-radius:12px;padding:14px 16px;display:flex;flex-direction:column;gap:8px;color:var(--navy);font-size:15px;line-height:1.4}" +
      ".kn-util-offer p{margin:0;display:flex;gap:9px;align-items:flex-start}.kn-util-offer .kn-ico{flex:0 0 auto;margin-top:2px}" +
      ".kn-util-offer .kn-util-price{justify-content:space-between;align-items:baseline;font-size:18px}.kn-util-price strong{font-weight:600}.kn-util-price span{white-space:nowrap}.kn-util-price s{color:var(--muted);font-size:16px;margin-right:4px}" +
      ".kn-util-skip{align-self:center;font-weight:600;font-size:16px;padding:8px 4px}" +
      ".kn-util-note{background:var(--paper);border-radius:10px;padding:11px 14px;font-size:14.5px;line-height:1.4}" +
      ".kn-util-place{margin:-6px 0 8px}" +
      ".kn-util-inline{display:flex;flex-direction:column;gap:14px;margin-bottom:16px}.kn-util-inline p{margin:0}" +
      ".kn-util-recap{background:#EEF0FB;margin:0 -16px;padding:12px 16px!important}" +
      ".kn-cart-lines{list-style:none;margin:0;padding:0}" +
      ".kn-cart-lines li{display:flex;align-items:center;gap:12px;padding:12px 0;border-bottom:1px solid #EFEAE0}" +
      ".kn-cart-txt{flex:1;min-width:0;display:flex;flex-direction:column;gap:2px}" +
      ".kn-cart-name{font-size:16px;font-weight:600}.kn-cart-meta{font-size:13px;color:var(--muted)}" +
      ".kn-cart-price{font-size:16px;font-weight:600;font-variant-numeric:tabular-nums;white-space:nowrap}" +
      ".kn-cart-del{width:44px;height:44px;border:0;background:transparent;color:var(--alert);display:flex;align-items:center;justify-content:center;cursor:pointer;flex:0 0 auto;margin-right:-10px;border-radius:22px}" +
      ".kn-cart-del:hover{background:#F7E4E2}" +
      ".kn-cart-row{display:flex;justify-content:space-between;font-size:15px}" +
      ".kn-cart-total{display:flex;align-items:baseline;justify-content:space-between;font-size:16px;font-weight:600}" +
      ".kn-cart-total strong{font-family:'Playfair Display',Georgia,serif;font-size:30px;font-weight:700;font-variant-numeric:tabular-nums}" +
      ".kn-cart-foot{margin-top:-8px!important;font-size:13px;color:var(--muted)}" +
      ".kn-multi-hint{margin:-6px 0 0!important;text-align:center;font-size:13px;color:var(--ok)}" +
      ".kn-cart-edit{align-self:flex-start;font-size:13px;padding:2px 0}" +
      ".kn-rugs{display:flex;flex-direction:column;gap:12px}" +
      ".kn-rug{border:1px solid var(--line);border-radius:12px;background:var(--surface);padding:14px 16px;display:flex;flex-direction:column;gap:10px}" +
      ".kn-rug-head{display:flex;justify-content:space-between;align-items:center;font-size:16px}" +
      ".kn-rug-dims{display:grid;grid-template-columns:1fr auto 1fr;align-items:end;gap:10px}" +
      ".kn-rug-x{padding-bottom:14px;color:var(--muted);font-size:18px}" +
      ".kn-rug-price{margin:0!important;display:flex;justify-content:space-between;gap:12px;font-variant-numeric:tabular-nums;font-size:15px;min-height:1.4em}" +
      ".kn-rug-price s{color:var(--muted);font-weight:400}.kn-rug-m2{color:var(--muted)}" +
      ".kn-rug-add{align-self:flex-start}" +
      ".kn-rug-note{font-size:14px;line-height:1.5;color:var(--navy);border:1px solid var(--line);border-left:3px solid var(--navy);border-radius:10px;padding:10px 14px;margin:0 0 12px;background:#fff}" +
      ".kn-line-sub{margin:4px 0 0;font-size:13.5px;color:var(--muted);text-align:right}" +
      ".kn-rug-info{font-size:14px;line-height:1.5;color:var(--text-2);background:var(--rose);border-radius:10px;padding:12px 14px}" +
      ".kn-rug-slots{display:flex;flex-direction:column;gap:10px;margin-top:6px}" +
      ".kn-addmore{align-self:center;display:inline-flex;align-items:center;gap:6px;background:none;border:0;color:var(--ai);font:inherit;font-size:16px;font-weight:600;cursor:pointer;padding:8px 4px;text-decoration:underline}" +
      ".kn-alert{background:#F7E4E2;color:var(--alert);padding:12px 14px;border-radius:10px;display:flex;flex-direction:column;gap:6px;font-size:15px}" +
      ".kn-alert p{margin:0}.kn-alert-title{font-weight:700}" +
      // Avis client au moment de s'engager.
      ".kn-review{margin:0;background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:14px 16px}" +
      ".kn-review-stars{color:var(--gold);letter-spacing:2px;font-size:.9rem}" +
      ".kn-review blockquote{margin:6px 0;font-family:'Playfair Display',Georgia,serif;font-style:italic;font-size:1.05rem;color:var(--navy);line-height:1.4}" +
      ".kn-review figcaption{font-size:.82rem;color:var(--muted)}" +
      ".kn-help{text-align:center;font-size:.88rem;color:var(--muted)}" +
      ".kn a[href^='tel:']{white-space:nowrap}" +
      ".kn-ticket{font-variant-numeric:tabular-nums;border:1px solid var(--line);border-radius:10px;padding:4px 16px;background:var(--surface)}" +
      ".kn-line{display:flex;justify-content:space-between;gap:12px;padding:10px 0;border-bottom:1px solid #EFEAE0}" +
      ".kn-line>span:last-child{white-space:nowrap}" +
      ".kn-total{border-bottom:0;font-weight:700;font-size:1.15rem}" +
      ".kn-ok{color:var(--ok)}" +
      // Récapitulatif : quand / où / qui, chacun modifiable.
      ".kn-recap-info{margin:0;background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:4px 16px}" +
      ".kn-recap-row{display:grid;grid-template-columns:1fr auto;gap:2px 12px;padding:12px 0;border-bottom:1px solid var(--line)}" +
      ".kn-recap-row:last-child{border-bottom:0}" +
      ".kn-recap-row dt{grid-column:1/-1;font-size:12px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;color:var(--muted)}" +
      ".kn-recap-row dd{margin:0;display:flex;flex-direction:column;gap:2px;color:var(--navy)}" +
      ".kn-recap-row dd small{color:var(--muted);font-size:.86rem}" +
      ".kn-recap-edit{align-self:center;background:none;border:0;color:var(--ai);text-decoration:underline;font:inherit;font-size:.9rem;cursor:pointer;padding:8px 0 8px 8px}" +
      ".kn-promo summary{cursor:pointer;color:var(--ai);font-size:.95rem;text-decoration:underline;padding:6px 0}" +
      ".kn-promo .kn-field{margin:8px 0 4px}" +
      ".kn-link-sum{margin-top:12px;background:#fff;border:1px solid var(--line);border-radius:14px;padding:0 16px}" +
      ".kn-link-sum summary{list-style:none;cursor:pointer;display:flex;justify-content:space-between;align-items:center;padding:14px 0;font-weight:500;color:var(--ink)}" +
      ".kn-link-sum summary::-webkit-details-marker{display:none}" +
      ".kn-link-sum summary::after{content:'';width:8px;height:8px;border-right:2px solid currentColor;border-bottom:2px solid currentColor;transform:rotate(45deg);margin:-4px 4px 0 12px;transition:transform .2s}" +
      ".kn-link-sum[open] summary::after{transform:rotate(-135deg);margin-top:4px}" +
      ".kn-link-sum .kn-ticket{margin:0 0 6px!important;border:0;padding:0;background:none;box-shadow:none}" +
      // Calendrier : jours libres en pastilles blanches, jours fermés en texte gris.
      ".kn-month-nav{display:flex;align-items:center;justify-content:space-between;gap:8px}" +
      ".kn-month-arrow{width:44px;height:44px;border:1px solid var(--line-strong);border-radius:22px;background:var(--surface);color:var(--navy);display:flex;align-items:center;justify-content:center;cursor:pointer;padding:0}" +
      ".kn-month-arrow:disabled{border-color:var(--line);background:transparent;color:var(--line-strong);cursor:default}" +
      ".kn-month-label{flex:1;text-align:center;font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:20px;color:var(--navy)}" +
      ".kn-slots{display:flex;flex-direction:column;gap:14px}" +
      ".kn-cal{display:grid;grid-template-columns:repeat(7,minmax(0,1fr));gap:4px 6px}" +
      ".kn-cal-wd{text-align:center;font-size:12px;font-weight:600;color:var(--muted);letter-spacing:.04em}" +
      ".kn-cal-pad{min-height:40px}" +
      ".kn-cal-day{height:40px;border:1px solid var(--line-strong);border-radius:20px;background:#fff;color:var(--navy);font:inherit;font-size:15px;font-weight:600;cursor:pointer;padding:0;font-variant-numeric:tabular-nums}" +
      ".kn-cal-day:hover:not(.off):not(.on){border-color:var(--navy)}" +
      ".kn-cal-day.off{border-color:transparent;background:transparent;color:#A8A292;font-weight:400;cursor:default}" +
      ".kn-cal-day.on{background:var(--navy);border-color:var(--navy);color:#fff;font-weight:700}" +
      ".kn-slot-list{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}" +
      ".kn-slot-day{grid-column:1/-1;font-size:17px;font-weight:600;margin-top:4px}" +
      ".kn-slot-heading{grid-column:1/-1;font-size:13px;font-weight:600;color:var(--muted);text-transform:uppercase;letter-spacing:.06em;margin-top:6px}" +
      ".kn-slot{min-height:46px;border:1px solid var(--line-strong);border-radius:10px;background:var(--surface);color:var(--navy);font:inherit;font-size:16px;font-weight:500;cursor:pointer;font-variant-numeric:tabular-nums;padding:4px 6px;line-height:1.25}" +
      ".kn-slot:hover:not(.on){border-color:var(--navy)}" +
      ".kn-slot.on{border:2px solid var(--navy);background:var(--navy);color:#fff;font-weight:700}" +
      ".kn-slot-confirm:empty{display:none}.kn-slot-confirm{display:flex;flex-direction:column;gap:6px}" +
      ".kn-callback{display:flex;flex-direction:column;align-items:flex-start;gap:2px;padding-top:6px;border-top:1px solid var(--line)}" +
      ".kn-flash{position:fixed;left:50%;bottom:calc(var(--kn-foot-h,0px) + 16px);transform:translateX(-50%);background:var(--navy-deep);color:#fff;padding:12px 20px;border-radius:14px;z-index:60;box-shadow:var(--shadow);width:max-content;max-width:min(480px,calc(100% - 32px));text-align:center;line-height:1.4}" +
      ".kn-done{text-align:center;padding:24px 0;display:flex;flex-direction:column;gap:10px;align-items:center}" +
      ".kn-done-mark{width:72px;height:72px;border-radius:50%;background:var(--navy);color:var(--blush);display:flex;align-items:center;justify-content:center;margin:0 auto 8px;box-shadow:0 0 0 8px var(--rose)}" +
      ".kn-done p{margin:0}" +
      // Écran de fin : carte du rendez-vous, actions, étapes, conseils, réseaux.
      ".kn-cf-grid{display:flex;flex-direction:column;gap:14px}.kn-cf-rdv,.kn-cf-sec,.kn-cf-pair{display:flex;flex-direction:column;gap:14px;min-width:0}" +
      ".kn-cf-ask{display:none}" +
      ".kn-cf-hero{text-align:center;display:flex;flex-direction:column;align-items:center;gap:8px;padding:8px 0 2px}" +
      ".kn-cf-hero .kn-h{margin:4px 0 0}.kn-cf-hero p{margin:0}.kn-cf-ref{color:var(--text-2);font-size:15px;line-height:1.5}.kn-cf-sub{color:var(--muted);font-size:15px;line-height:1.5}" +
      ".kn-cf-mark{width:68px;height:68px;border-radius:50%;background:var(--ok-bg);color:var(--ok);display:flex;align-items:center;justify-content:center;box-shadow:0 0 0 8px rgba(47,102,64,.08)}" +
      ".kn-cf-card{background:var(--surface);border:1px solid var(--line);border-radius:14px;padding:16px;display:flex;flex-direction:column;gap:14px}" +
      ".kn-cf-row{display:flex;gap:12px;align-items:flex-start}.kn-cf-row>span:last-child{display:flex;flex-direction:column;gap:2px;min-width:0}" +
      ".kn-cf-row small{font-size:12px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--muted)}.kn-cf-row strong{font-size:16px;font-weight:600;color:var(--ink);line-height:1.35}" +
      ".kn-cf-ico{width:36px;height:36px;border-radius:50%;background:var(--paper);color:var(--navy);display:flex;align-items:center;justify-content:center;flex:0 0 auto}" +
      ".kn-cf-pay{display:flex;justify-content:space-between;align-items:baseline;gap:12px;border-top:1px solid var(--line);padding-top:12px;font-size:14px;color:var(--text-2)}" +
      ".kn-cf-pay strong{font-family:'Playfair Display',Georgia,serif;font-size:26px;font-weight:700;color:var(--ink);font-variant-numeric:tabular-nums}" +
      ".kn-cf-actions{display:flex;flex-direction:column;gap:10px}" +
      ".kn-cf-btn{display:flex;align-items:center;justify-content:center;gap:12px;text-decoration:none;min-height:56px;text-align:left}.kn-cf-btn>span{display:flex;flex-direction:column;line-height:1.2}" +
      ".kn-cf-btn small{font-size:12.5px;font-weight:500;opacity:.85}.kn-cf-btn.kn-btn-ghost{background:#fff;border-color:var(--navy)}.kn a.kn-cf-btn.kn-btn-primary{color:#fff}.kn a.kn-cf-btn.kn-btn-ghost,.kn a.kn-cf-home{color:var(--navy)}.kn a.kn-cf-soc{color:#fff}" +
      ".kn-cf-h2{font-family:'Playfair Display',Georgia,serif;font-size:22px;font-weight:700;color:var(--ink);margin:8px 0 0}" +
      ".kn-cf-steps{list-style:none;margin:0;padding:16px;background:var(--surface);border:1px solid var(--line);border-radius:14px;display:flex;flex-direction:column;gap:16px}" +
      ".kn-cf-steps li{display:flex;gap:12px;align-items:flex-start;position:relative}" +
      ".kn-cf-steps li:not(:last-child)::before{content:'';position:absolute;left:17px;top:38px;bottom:-14px;width:2px;background:var(--line)}" +
      ".kn-cf-steps li>span:last-child{display:flex;flex-direction:column;gap:2px}.kn-cf-steps strong{font-size:15px;color:var(--ink)}.kn-cf-steps small{font-size:14px;color:var(--text-2);line-height:1.45}" +
      ".kn-cf-dot{width:36px;height:36px;border-radius:50%;border:1px solid var(--line-strong);background:#fff;color:var(--navy);display:flex;align-items:center;justify-content:center;flex:0 0 auto;position:relative;z-index:1}" +
      ".kn-cf-dot.is-now{background:var(--ok);border-color:var(--ok);color:#fff}" +
      ".kn-cf-tips{list-style:none;margin:0;padding:16px;background:var(--surface);border:1px solid var(--line);border-radius:14px;display:flex;flex-direction:column;gap:10px}" +
      ".kn-cf-tips li{display:flex;gap:10px;align-items:flex-start;font-size:15px;line-height:1.45;color:var(--text-2)}.kn-cf-tips .kn-ico{color:var(--ok);flex:0 0 auto;margin-top:2px}" +
      ".kn-cf-social{display:flex;flex-direction:column;gap:14px}" +
      ".kn-cf-photos{display:grid;grid-template-columns:repeat(3,1fr);gap:8px}.kn-cf-photos img{width:100%;aspect-ratio:1;object-fit:cover;border-radius:10px;display:block}.kn-cf-photos a{display:block;border-radius:10px;transition:opacity .15s}.kn-cf-photos a:hover{opacity:.88}" +
      ".kn-cf-social-txt{margin:0;font-size:15px;line-height:1.45;color:var(--text-2)}" +
      ".kn-cf-social-btns{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:10px}" +
      ".kn-cf-soc{display:flex;align-items:center;justify-content:center;gap:8px;min-height:48px;border-radius:999px;color:#fff;font-weight:600;font-size:15px;text-decoration:none}" +
      ".kn-cf-instagram{background:linear-gradient(90deg,#F58529,#DD2A7B 55%,#8134AF)}.kn-cf-facebook{background:#1877F2}" +
      ".kn-cf-foot{display:flex;flex-direction:column;align-items:center;gap:10px;padding:6px 0 10px}" +
      ".kn-cf-home{display:inline-flex;align-items:center;gap:8px;text-decoration:none}" +
      ".kn-cf-help{margin:0;font-size:14px;color:var(--muted)}.kn-cf-help a{color:var(--ai);font-weight:600}" +
      // Ordinateur (version B) : titre centré, récap en bandeau, frise en ligne, puis deux blocs de même hauteur.
      "@media(min-width:960px){.kn-step-panel.kn-is-done{max-width:1000px}.kn-cf-grid{gap:24px}" +
      ".kn-cf-hero{gap:10px;padding:8px 0 6px}.kn-cf-hero .kn-h{font-size:40px;line-height:1.1}.kn-cf-mark{width:76px;height:76px;box-shadow:0 0 0 9px rgba(47,102,64,.08)}.kn-cf-ref{font-size:16px}" +
      ".kn-cf-rdv,.kn-cf-sec{background:var(--surface);border:1px solid var(--line);border-radius:16px;padding:22px;gap:16px}" +
      ".kn-cf-h2{margin:0}.kn-cf-sec .kn-cf-card,.kn-cf-steps,.kn-cf-tips{background:none;border:0;border-radius:0;padding:0}" +
      ".kn-cf-rdv .kn-cf-card{background:none;border:0;padding:0;flex-direction:row;align-items:stretch;gap:20px}" +
      ".kn-cf-rdv .kn-cf-row{flex:1 1 0;min-width:0}.kn-cf-rdv .kn-cf-row+.kn-cf-row{border-left:1px solid var(--line);padding-left:20px}" +
      ".kn-cf-rdv .kn-cf-pay{flex:0 0 auto;flex-direction:column-reverse;align-items:flex-end;justify-content:center;gap:2px;border-top:0;border-left:1px solid var(--line);padding:0 0 0 20px;font-size:13.5px;text-align:right;max-width:190px}" +
      ".kn-cf-rdv .kn-cf-pay strong{font-size:28px}" +
      ".kn-cf-rdv .kn-cf-actions{flex-direction:row;gap:12px}.kn-cf-rdv .kn-cf-card+.kn-cf-actions{border-top:1px solid var(--line);padding-top:16px}.kn-cf-actions .kn-cf-btn{flex:1 1 0}" +
      ".kn-cf-next{padding-bottom:26px}.kn-cf-steps{display:grid;grid-auto-flow:column;grid-auto-columns:minmax(0,1fr);gap:16px}" +
      ".kn-cf-steps li{flex-direction:column;align-items:center;text-align:center;gap:8px}" +
      ".kn-cf-steps li:not(:last-child)::before{left:calc(50% + 22px);right:calc(-50% + 6px);top:21px;bottom:auto;width:auto;height:2px}" +
      ".kn-cf-steps li>span:last-child{align-items:center;gap:6px}.kn-cf-steps strong{font-size:15.5px}.kn-cf-steps small{max-width:220px}" +
      ".kn-cf-steps .kn-cf-dot{width:44px;height:44px}" +
      ".kn-cf-pair{display:grid;grid-template-columns:1fr 1fr;gap:24px;align-items:stretch}.kn-cf-pair>:only-child{grid-column:1/-1}" +
      ".kn-cf-tips{gap:12px}.kn-cf-social .kn-cf-card{flex:1;gap:14px}.kn-cf-social .kn-cf-social-btns{margin-top:auto}" +
      ".kn-cf-photos img{aspect-ratio:4/3}" +
      ".kn-cf-pair>.kn-cf-social:only-child .kn-cf-photos img{aspect-ratio:16/9}" +
      ".kn-cf-ask{display:flex;align-items:center;gap:12px;margin:auto 0 0;background:var(--paper);border-radius:12px;padding:12px 14px;font-size:14.5px;line-height:1.4;color:var(--text-2)}" +
      ".kn-cf-ask .kn-ico{width:36px;height:36px;padding:9.5px;box-sizing:border-box;border-radius:50%;background:#fff;color:var(--navy);flex:0 0 auto}.kn-cf-ask a{color:var(--ai);font-weight:600}" +
      ".kn-cf-foot{flex-direction:row;justify-content:center;gap:20px}.kn-cf-foot-noask .kn-cf-help{display:none}}" +
      "@media(max-width:360px){.kn-head-rating{display:none}.kn-grid2{grid-template-columns:1fr}}" +
      "@media(prefers-reduced-motion:reduce){.kn *{scroll-behavior:auto!important;transition:none!important}}"
    );
  }
})();
