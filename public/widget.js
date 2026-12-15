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

  // --- État -----------------------------------------------------------------
  var state = load() || {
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

  // Étapes nommées (barre de progression + dispatch de rendu).
  var STEPS = [
    { key: "where", label: "Où" },
    { key: "what", label: "Quoi" },
    { key: "details", label: "Détails" },
    { key: "cart", label: "Panier" },
    { key: "intake", label: "Questions" },
    { key: "contact", label: "Coordonnées" },
    { key: "slot", label: "Rendez-vous" },
    { key: "recap", label: "Récapitulatif" },
    { key: "done", label: "Confirmé" },
  ];

  // Textes fixes par défaut, éditables depuis /admin/formulaire/textes.
  // Filet de secours uniquement (si /api/catalog échoue totalement) — la
  // source de vérité normale est catalog.texts, fusionnée côté serveur sur
  // les mêmes valeurs par défaut (src/Support/TunnelTexts.php).
  var TEXT_DEFAULTS = {
    where: {
      title: "À domicile ou à l'atelier ?",
      onsite_title: "Je veux qu'on vienne chez moi",
      onsite_subtitle: "Un technicien vient chez vous. Déplacement offert.",
      workshop_title: "Je viens à l'atelier",
      workshop_subtitle: "À notre atelier de Visé. Moins cher pour les véhicules.",
      postal_label: "Votre code postal",
      postal_placeholder: "Ex. 4000",
      continue_button: "Continuer",
      zone_reassurance: "Déplacement offert dans toute notre zone d'intervention.",
      postal_required_error: "Indiquez d'abord votre code postal.",
      zone_check_error: "Impossible de vérifier votre zone pour le moment.",
    },
    what: {
      title: "Que souhaitez-vous nettoyer ?",
      back_link: "← Revenir",
    },
    details: {
      title: "Configurez votre prestation",
      variants_heading: "Votre modèle",
      extras_heading: "Options",
      price_reassurance: "Prix ferme. Aucun supplément le jour de l'intervention.",
      add_to_cart_button: "Ajouter au panier",
      price_duration_label: "TVAC · durée estimée",
      unavailable_mode_error: "Indisponible dans ce mode.",
      add_to_cart_error: "Impossible d'ajouter cette prestation au panier.",
      quote_reassurance: "Prix indicatif, confirmé dans votre devis gratuit et sans engagement.",
    },
    cart: {
      title: "Votre sélection",
      empty_message: "Votre panier est vide. Ajoutez une prestation pour commencer.",
      empty_button: "Choisir une prestation",
      onsite_badge: "À domicile",
      workshop_badge: "Atelier",
      discount_label: "Remise groupée",
      total_label: "Total TVAC",
      add_another_button: "Ajouter une autre prestation",
      checkout_button: "Finaliser ma réservation",
      checkout_quote_button: "Demander mon devis",
      quote_notice: "Votre sélection contient une prestation sur devis : nous confirmons le prix et la date avec vous, avant toute intervention.",
    },
    intake: {
      title: "Quelques précisions",
      reassurance: "Si l'état diffère, on vous prévient avant de commencer. Vous restez libre de refuser.",
      continue_button: "Continuer",
      validation_error: "Merci de compléter les champs requis.",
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
      continue_button: "Choisir un créneau",
      required_error: "Merci d'indiquer au moins votre prénom et votre email.",
      consent_error: "Merci d'accepter les conditions pour continuer.",
      continue_quote_button: "Vérifier ma demande",
    },
    slot: {
      title: "Choisissez votre créneau",
      empty_onsite: "Aucun créneau à domicile ce mois-ci.",
      empty_workshop: "Aucun créneau atelier ce mois-ci.",
      onsite_heading: "À domicile",
      workshop_heading: "À l'atelier",
      sms_reassurance: "Vous recevez un SMS quand le technicien part vers chez vous.",
      continue_button: "Continuer",
      select_required_error: "Merci de choisir un créneau.",
      no_slot_heading: "Aucune disponibilité ce mois-ci",
      month_previous_label: "Mois précédent",
      month_next_label: "Mois suivant",
      month_hint: "Utilisez les flèches pour voir les mois suivants.",
      pick_a_day_hint: "Choisissez une date pour voir les heures disponibles.",
      kept_choice_prefix: "Créneau retenu : ",
      callback_hint: "Vous préférez qu'on vous rappelle ? Nous vous proposons une date par e-mail, sans engagement.",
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
      slot_taken_error: "Ce créneau vient d'être réservé. Merci d'en choisir un autre.",
      quote_title: "Votre demande de devis",
      quote_button: "Envoyer ma demande de devis",
      quote_reassurance: "Gratuit et sans engagement · réponse personnelle sous 24 h ouvrées.",
      quote_total_label: "Estimation TVAC",
      when_label: "Quand",
      where_label: "Où",
      who_label: "Vos coordonnées",
      date_to_agree: "Date à convenir avec vous",
      arrival_window_prefix: "Arrivée entre ",
      arrival_window_and: " et ",
      workshop_pickup_prefix: "Reprise vers ",
      promo_toggle: "J'ai un code promo",
      edit_link: "Modifier",
    },
    done: {
      title: "C'est réservé !",
      message_prefix: "Votre demande ",
      message_suffix: " est bien enregistrée.",
      subtext: "Vous recevez un email de confirmation. Vous payez après l'intervention.",
      pending_subtext: "Nous revenons vers vous très vite avec une proposition de date. Vous payez après l'intervention.",
      contact_prefix: "Une question ? Appelez-nous au ",
      contact_fallback_phone: "+32 (0)4 55 13 84 19",
      restart_button: "Réserver une autre prestation",
      quote_title: "Demande envoyée !",
      quote_subtext: "Nous revenons vers vous sous 24 h ouvrées avec votre devis. Aucun paiement en ligne.",
    },
    shared: {
      loading: "Chargement…",
      field_required: "Ce champ est nécessaire.",
      email_invalid: "Cette adresse e-mail semble incorrecte.",
      phone_invalid: "Ce numéro semble incomplet.",
      fix_fields: "Merci de corriger les champs signalés.",
      generic_error: "Une erreur est survenue.",
      out_of_zone_message: "Nous n'intervenons pas encore automatiquement à cette adresse. Contactez-nous pour un devis sur mesure :",
      out_of_zone_fallback: "Contactez-nous depuis notre site.",
      step_prefix: "Étape",
      trust_rating: "4,9/5 · 162 avis Google",
      trust_travel: "Déplacement offert",
      trust_payment: "Paiement après la prestation",
      price_eyebrow: "Votre prix tout compris",
      price_note: "TVA comprise · déplacement offert · paiement après la prestation",
      from_prefix: "dès ",
      on_quote: "Sur devis",
      help_prefix: "Une question ? ",
      whatsapp_label: "WhatsApp",
      review_quote: "Exceptionnel et professionnel ! Absolument rien à redire.",
      review_author: "France Degryse · avis Google",
      eyebrow_where: "Réservation en ligne · 2 minutes",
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
  var scroller, progressFillEl, progressLabelEl, quoteBarSlot, stepObserver, trustEl;

  // --- Montage du chrome (barre de progression + scroller + panier) ---------
  function mountShell() {
    var progress = el('<div class="kn-progress" role="navigation" aria-label="Étapes"></div>');
    var progressInner = el('<div class="kn-progress-inner"></div>');
    var track = el('<div class="kn-progress-track"></div>');
    progressFillEl = el('<div class="kn-progress-fill"></div>');
    track.appendChild(progressFillEl);
    progressInner.appendChild(track);
    progressLabelEl = el('<div class="kn-progress-label"></div>');
    var meta = el('<div class="kn-progress-meta"></div>');
    meta.appendChild(progressLabelEl);
    // Les trois arguments que le site met en tête de chaque page : ils
    // répondent aux objections au moment où elles se posent (combien
    // d'avis ? le déplacement est-il facturé ? faut-il payer d'avance ?).
    trustEl = el('<div class="kn-trust" aria-label="Nos engagements"></div>');
    meta.appendChild(trustEl);
    progressInner.appendChild(meta);
    progress.appendChild(progressInner);
    root.appendChild(progress);

    scroller = el('<div class="kn-scroller"></div>');
    root.appendChild(scroller);

    quoteBarSlot = el('<div class="kn-quotebar-slot"></div>');
    root.appendChild(quoteBarSlot);

    setupStepObserver();
    setupViewportGuard();
  }

  // Sous Safari iOS, la barre d'outils apparaît/disparaît dynamiquement au
  // défilement sans que le viewport de layout (sur lequel se calent les
  // éléments position:fixed) ne change — le viewport VISUEL, lui, change.
  // Résultat : un bandeau fixé en bas peut se retrouver masqué sous la barre
  // d'outils. window.visualViewport expose l'écart réel ; on l'utilise pour
  // décaler la barre de progression et le bandeau panier au plus près du
  // viewport réellement visible. Navigateurs sans visualViewport : pas de
  // correction, comportement CSS de base inchangé.
  function setupViewportGuard() {
    if (!("visualViewport" in window)) return;
    var vv = window.visualViewport;
    var raf = null;
    function apply() {
      raf = null;
      var bottomGap = Math.max(0, window.innerHeight - vv.height - vv.offsetTop);
      var topGap = Math.max(0, vv.offsetTop);
      root.style.setProperty("--kn-vv-bottom", bottomGap + "px");
      root.style.setProperty("--kn-vv-top", topGap + "px");
    }
    function schedule() {
      if (raf === null) raf = requestAnimationFrame(apply);
    }
    vv.addEventListener("resize", schedule);
    vv.addEventListener("scroll", schedule);
    apply();
  }

  // Suit le panneau le plus visible pendant un défilement manuel : met à jour
  // l'étape courante + la barre de progression sans jamais toucher au DOM des
  // panneaux (défilement passif = non destructif, contrairement à goto()).
  function setupStepObserver() {
    if (!("IntersectionObserver" in window)) return;
    var saveTimer = null;
    stepObserver = new IntersectionObserver(
      function (entries) {
        var best = null;
        entries.forEach(function (entry) {
          if (entry.isIntersecting && (!best || entry.intersectionRatio > best.intersectionRatio)) {
            best = entry;
          }
        });
        if (best && best.target.dataset.step) {
          state.step = best.target.dataset.step;
          updateProgressBar(state.step);
          updateQuoteBar();
          // Persistance différée (pas à chaque callback pendant un flick rapide).
          clearTimeout(saveTimer);
          saveTimer = setTimeout(save, 400);
        }
      },
      { root: null, threshold: [0.5] }
    );
  }

  function stepIndex(key) {
    return STEPS.findIndex(function (s) {
      return s.key === key;
    });
  }

  // Étapes réellement parcourues : « Confirmé » est un aboutissement, pas une
  // étape de travail, et « Questions » disparaît quand le formulaire publié
  // n'a aucun champ. Le dénominateur était figé à 9 : le client lisait « 9
  // étapes » pour un parcours qui en compte souvent 7.
  function pathSteps() {
    return STEPS.filter(function (s) {
      if (s.key === "done") return false;
      if (s.key === "intake" && state._form && state._form.fields && state._form.fields.length === 0) return false;
      // Une demande de devis n'a pas de créneau : le prix et la durée sont
      // confirmés par l'équipe, qui fixe la date avec le client.
      if (s.key === "slot" && isQuoteCart()) return false;
      return true;
    });
  }

  function updateProgressBar(step) {
    if (trustEl && !trustEl.firstChild) {
      trustEl.innerHTML =
        '<span class="kn-trust-star" aria-hidden="true">★</span> <strong>' + esc(t("shared.trust_rating")) + "</strong>" +
        '<span class="kn-trust-sep kn-trust-more" aria-hidden="true">·</span><span class="kn-trust-more">' + esc(t("shared.trust_travel")) + "</span>" +
        '<span class="kn-trust-sep kn-trust-more" aria-hidden="true">·</span><span class="kn-trust-more">' + esc(t("shared.trust_payment")) + "</span>";
    }
    var path = pathSteps();
    var idx = path.findIndex(function (s) {
      return s.key === step;
    });

    // Sur l'écran de confirmation, le parcours est terminé : barre pleine.
    if (step === "done") {
      progressFillEl.style.width = "100%";
      // Un devis n'est pas « confirmé » : il est envoyé.
      progressLabelEl.textContent = state.booking && state.booking.is_quote ? t("done.quote_title").replace(/\s*!$/, "") : STEPS[STEPS.length - 1].label;
      return;
    }

    var safeIdx = idx < 0 ? 0 : idx;
    progressFillEl.style.width = Math.round(((safeIdx + 1) / path.length) * 100) + "%";
    progressLabelEl.textContent = "Étape " + (safeIdx + 1) + "/" + path.length + " · " + path[safeIdx].label;
  }

  // Masqué à partir de l'étape Panier (incluse) : une fois le devis établi,
  // le prospect entre dans le tunnel de finalisation et ne doit plus être
  // distrait par le bouton flottant (qui fait par ailleurs doublon avec le
  // ticket affiché en pleine page dès l'étape Panier elle-même).
  function updateQuoteBar() {
    quoteBarSlot.innerHTML = "";
    var show = !!(state.cart && state.cart.item_count > 0 && stepIndex(state.step) >= 0 && stepIndex(state.step) < stepIndex("cart"));
    root.classList.toggle("has-quotebar", show);
    if (show) {
      quoteBarSlot.appendChild(quoteBar());
    }
  }

  // Dispatch d'étape : construit le contenu d'un step dans le panneau fourni.
  function renderStepInto(panel, step) {
    if (step === "where") renderWhere(panel);
    else if (step === "what") renderWhat(panel);
    else if (step === "details") renderDetails(panel);
    else if (step === "cart") renderCart(panel);
    else if (step === "intake") renderIntake(panel);
    else if (step === "contact") renderContact(panel);
    else if (step === "slot") renderSlot(panel);
    else if (step === "recap") renderRecap(panel);
    else if (step === "done") renderDone(panel);
  }

  function createPanel(step) {
    var panel = el('<section class="kn-step-panel" data-step="' + step + '" tabindex="-1"></section>');
    scroller.appendChild(panel);
    if (stepObserver) stepObserver.observe(panel);
    return panel;
  }

  function findPanel(step) {
    return (
      Array.prototype.filter.call(scroller.children, function (p) {
        return p.dataset.step === step;
      })[0] || null
    );
  }

  function scrollToPanel(panel) {
    panel.scrollIntoView({ behavior: prefersReducedMotion() ? "auto" : "smooth", block: "start" });
  }

  // Rend le focus clavier au panneau une fois le défilement stabilisé
  // (uniquement après une navigation programmatique via goto(), jamais après
  // un défilement manuel — on ne vole pas le focus pendant une consultation).
  function focusPanelWhenSettled(panel) {
    var done = false;
    function doFocus() {
      if (done) return;
      done = true;
      panel.focus({ preventScroll: true });
    }
    if ("onscrollend" in window) {
      window.addEventListener("scrollend", doFocus, { once: true });
    }
    setTimeout(doFocus, 500);
  }

  // Retire du DOM tous les panneaux postérieurs à `step` (navigation arrière
  // délibérée). Les étapes asynchrones (cart/slot/recap) refont déjà un appel
  // API à chaque exécution : rien à mettre en cache, la troncature est gratuite.
  function truncateAfter(step) {
    var idx = STEPS.findIndex(function (s) {
      return s.key === step;
    });
    Array.prototype.slice.call(scroller.children).forEach(function (panel) {
      var pIdx = STEPS.findIndex(function (s) {
        return s.key === panel.dataset.step;
      });
      if (pIdx > idx) {
        if (stepObserver) stepObserver.unobserve(panel);
        panel.remove();
      }
    });
  }

  // --- Navigation entre étapes -------------------------------------------
  // Seul point d'appel externe (~10 endroits, signature inchangée). Tout
  // appel à goto() est un clic délibéré (le défilement passif à la souris/au
  // doigt ne passe jamais par ici) : il peut donc trancher sans ambiguïté
  // entre 3 cas selon la position du panneau ciblé par rapport au plus avancé.
  function goto(step) {
    var existing = findPanel(step);

    if (!existing) {
      // Cas A — étape jamais atteinte : nouveau panneau, on avance.
      var panel = createPanel(step);
      renderStepInto(panel, step);
      state.step = step;
      save();
      scrollToPanel(panel);
      focusPanelWhenSettled(panel);
    } else {
      // Cas B — panneau déjà créé : soit auto-rafraîchissement sur place
      // (ex. suppression d'une ligne panier), soit l'utilisateur a défilé en
      // arrière puis fait un nouveau choix dans un panneau antérieur (ex.
      // reprendre une autre prestation depuis "what"). Toujours re-rendu :
      // un panneau peut dépendre d'un state.* modifié depuis sa création (le
      // mode choisi à "where" change ce que "what" doit proposer).
      // truncateAfter() est un no-op naturel si `step` est déjà le panneau
      // le plus avancé.
      truncateAfter(step);
      renderStepInto(clear(existing), step);
      state.step = step;
      save();
      scrollToPanel(existing);
      focusPanelWhenSettled(existing);
    }
    updateProgressBar(state.step);
    updateQuoteBar();
  }

  // Reconstruit l'historique des panneaux au chargement (reprise localStorage) :
  // rejoue chaque étape de "where" jusqu'à l'étape sauvegardée, pour que le
  // défilement arrière fonctionne aussi après un rechargement de page.
  function replaySession(opts) {
    var targetIdx = STEPS.findIndex(function (s) {
      return s.key === state.step;
    });
    if (targetIdx < 0) targetIdx = 0;
    var lastPanel = null;
    for (var i = 0; i <= targetIdx; i++) {
      var panel = createPanel(STEPS[i].key);
      renderStepInto(panel, STEPS[i].key);
      lastPanel = panel;
    }
    updateProgressBar(state.step);
    updateQuoteBar();
    if (lastPanel) keepInView(lastPanel, opts && opts.settle);
  }

  // Amène le panneau en haut de l'écran. Avec « settle », on le réaligne
  // encore pendant quelques secondes : les photos des étapes précédentes
  // finissent de charger et poussent le panneau vers le bas (Safari iOS ne
  // compense pas ce décalage). On arrête dès que la personne fait défiler.
  function keepInView(panel, settle) {
    function align() { panel.scrollIntoView({ behavior: "auto", block: "start" }); }
    requestAnimationFrame(align);
    if (!settle) return;
    var stopped = false;
    function stop() { stopped = true; }
    ["wheel", "touchstart", "keydown", "mousedown"].forEach(function (ev) {
      window.addEventListener(ev, stop, { once: true, passive: true });
    });
    [400, 1200, 2500].forEach(function (ms) {
      setTimeout(function () { if (!stopped) align(); }, ms);
    });
    window.addEventListener("load", function () { if (!stopped) align(); }, { once: true });
  }

  // --- Étape 1 : OÙ (mode d'abord ; code postal seulement pour le domicile) --
  function renderWhere(body) {
    body.appendChild(stepTitle(body, t("where.title")));

    var cards = el('<div class="kn-cards"></div>');
    var onsiteCard = choiceCard("🏠", t("where.onsite_title"), t("where.onsite_subtitle"), function () {
      // Retour visuel immédiat : state.mode n'est posé qu'au clic sur
      // Continuer, mais la sélection doit déjà être visible pendant la
      // saisie du code postal.
      onsiteCard.classList.add("on");
      workshopCard.classList.remove("on");
      showPostal();
    }, state.mode === "onsite");
    var workshopCard = choiceCard("🔧", t("where.workshop_title"), t("where.workshop_subtitle"), function () {
      onsiteCard.classList.remove("on");
      workshopCard.classList.add("on");
      pickMode("workshop");
    }, state.mode === "workshop");
    cards.appendChild(onsiteCard);
    cards.appendChild(workshopCard);
    body.appendChild(cards);

    // Le code postal ne concerne que le domicile (résolution de zone) : il
    // n'est révélé qu'après le choix « chez moi », jamais pour l'atelier.
    var postalWrap = el('<div class="kn-postal-wrap" hidden></div>');
    var field = el(
      '<div class="kn-field"><label for="kn-postal">' + esc(t("where.postal_label")) + "</label>" +
        '<input id="kn-postal" inputmode="numeric" autocomplete="postal-code" maxlength="4" value="' +
        esc(state.postal) +
        '" placeholder="' + esc(t("where.postal_placeholder")) + '"></div>'
    );
    postalWrap.appendChild(field);
    var postalMsgWrap = el("<div></div>");
    postalWrap.appendChild(postalMsgWrap);
    var cont = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(t("where.continue_button")) + "</button>");
    cont.addEventListener("click", function () {
      pickMode("onsite");
    });
    postalWrap.appendChild(cont);
    body.appendChild(postalWrap);

    var input = field.querySelector("input");
    // Vérification de zone dès la saisie (débounced), pour un retour immédiat
    // sans attendre le clic sur Continuer — pickMode() reste l'unique point de
    // blocage autoritaire (voir plus bas), ceci n'est qu'un retour visuel.
    var checkTimer = null;
    input.addEventListener("input", function () {
      state.postal = input.value.replace(/\D/g, "").slice(0, 4);
      postalMsgWrap.innerHTML = "";
      clearTimeout(checkTimer);
      if (state.postal.length === 4) {
        checkTimer = setTimeout(function () {
          checkPostalZone(state.postal).then(function (ok) {
            if (!ok && state.postal.length === 4) {
              postalMsgWrap.innerHTML = "";
              postalMsgWrap.appendChild(outOfZoneMessage());
            }
          });
        }, 400);
      }
    });
    input.addEventListener("keydown", function (e) {
      if (e.key === "Enter") pickMode("onsite");
    });

    function showPostal() {
      postalWrap.hidden = false;
      input.focus();
    }
    if (state.mode === "onsite") showPostal();

    body.appendChild(reassure(t("where.zone_reassurance")));

    // Vérification autoritaire à la validation (toujours réévaluée, jamais de
    // cache pouvant être obsolète) : bloque le passage à l'étape suivante tant
    // que le code postal n'est pas couvert.
    function pickMode(mode) {
      if (mode === "onsite" && (!state.postal || state.postal.length < 4)) {
        flash(t("where.postal_required_error"));
        return;
      }
      if (mode !== "onsite") {
        proceedMode(mode);
        return;
      }
      checkPostalZone(state.postal).then(function (ok) {
        if (!ok) {
          postalMsgWrap.innerHTML = "";
          postalMsgWrap.appendChild(outOfZoneMessage());
          return;
        }
        // Synchronise dès la validation de zone, avant même l'étape
        // Coordonnées : state.postal reste l'unique source de vérité, une
        // correction faite ici (même après un premier passage par
        // Coordonnées avec un code invalide) ne doit jamais rester figée.
        state.address.postal_code = state.postal;
        proceedMode("onsite");
      });
    }
  }
  function proceedMode(mode) {
    state.mode = mode;
    ensureCart().then(function () {
      setTimeout(function () {
        goto("what");
      }, 300);
    });
  }
  // Panne réseau : ne bloque pas abusivement une saisie potentiellement
  // valide, cohérent avec le choix déjà fait ailleurs dans le tunnel.
  function checkPostalZone(postal) {
    return api("/zones/check?postal=" + encodeURIComponent(postal))
      .then(function (r) {
        return !!r.ok;
      })
      .catch(function () {
        flash(t("where.zone_check_error"));
        return true;
      });
  }

  // Note sur les six appels `renderStepInto(clear(body), body.dataset.step)`
  // ci-dessous : ils redessinaient `state.step`, l'étape COURANTE, dans un
  // panneau qui n'est pas forcément le sien. À la reprise d'une session
  // (replaySession reconstruit tous les panneaux d'un coup), le catalogue
  // arrive après coup et le callback du panneau « Quoi » se déclenche alors
  // que l'étape courante est déjà « Coordonnées » : le formulaire de
  // coordonnées était rendu DANS le panneau « Quoi ». D'où, en remontant le
  // tunnel, un second formulaire identique, des `id` en double — et un second
  // champ-piège. Un panneau ne redessine que sa propre étape.

  // --- Étape 2 : QUOI (catégorie → service) ---------------------------------
  function renderWhat(body) {
    body.appendChild(stepTitle(body, t("what.title")));
    if (!catalog) {
      body.appendChild(loading());
      api("/catalog").then(function (d) {
        catalog = d;
        renderStepInto(clear(body), body.dataset.step);
      });
      return;
    }
    var cards = el('<div class="kn-cards"></div>');
    // Une catégorie qui ne contient qu'une prestation (Matelas, Canapés…) ne
    // mérite pas un écran « choisissez la prestation » à une seule carte :
    // c'est une étape qui ne pose aucune question. On reste alors sur la liste
    // des catégories, carte choisie en surbrillance, et on passe aux détails.
    var single = state.categoryId ? soleService(findCategory(state.categoryId)) : null;
    if (!state.categoryId || single) {
      var dispo = catalog.categories.filter(function (cat) {
        return categoryHasCompatibleService(cat);
      });

      // Une seule catégorie proposée : un écran entier pour une carte unique
      // est une étape qui ne pose aucune question. On passe directement aux
      // prestations, sans la faire cliquer. (Sauf si cette catégorie n'a
      // elle-même qu'une prestation : on la choisit, une seule fois.)
      if (dispo.length === 1 && !state.categoryId) {
        state.categoryId = dispo[0].id;
        var only = soleService(dispo[0]);
        if (only) {
          renderStepInto(clear(body), body.dataset.step);
          if (!state.serviceId) chooseService(only);
          return;
        }
        renderStepInto(clear(body), body.dataset.step);
        return;
      }

      dispo.forEach(function (cat) {
        cards.appendChild(
          // L'icône vient de la fiche catégorie (/admin/catalogue) : le
          // widget affichait le même 📦 pour toutes, ce qui ne distinguait
          // rien, alors que le champ existait en base sans jamais être lu.
          choiceCard(cat.icon || "📦", cat.name, cat.description || "", function () {
            state.categoryId = cat.id;
            leaveLaterSteps();
            var svc = soleService(cat);
            // Descend d'un niveau si sous-catégories, sinon services.
            renderStepInto(clear(body), body.dataset.step);
            if (svc) chooseService(svc);
          }, single && cat.id === state.categoryId, imgUrl(cat.image_path), null, categoryPriceLabel(cat))
        );
      });
    } else {
      var cat = findCategory(state.categoryId);
      servicesIn(cat).forEach(function (svc) {
        cards.appendChild(
          choiceCard("", svc.name, svc.short_description || "", function () {
            chooseService(svc);
          }, svc.id === state.serviceId, imgUrl(svc.image_path), svc.badge_label, servicePriceLabel(svc))
        );
      });
      body.appendChild(backLink(function () {
        state.categoryId = null;
        leaveLaterSteps();
        renderStepInto(clear(body), body.dataset.step);
      }, t("what.back_link")));
    }
    body.appendChild(cards);
  }
  // Changer de catégorie invalide les détails déjà affichés plus bas : sans
  // ça, passer de Canapés à Véhicules laissait la configuration du canapé
  // sous la liste des formules. Même effet que « Ajouter une autre
  // prestation » (goto("what")) : le panier reste en mémoire, seul son
  // panneau est retiré, et il revient à l'ajout suivant.
  function leaveLaterSteps() {
    truncateAfter("what");
    state.serviceId = null;
    state._serviceConfig = null;
    state.step = "what";
    save();
    updateProgressBar(state.step);
    updateQuoteBar();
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
    state.serviceId = svc.id;
    state.variantId = null;
    state.extraIds = [];
    state._serviceConfig = null;
    api("/services/" + svc.id)
      .then(function (cfg) {
        state._serviceConfig = cfg;
        setTimeout(function () {
          if (cfg.variants.length === 0 && cfg.extras.length === 0) {
            // Rien à configurer : on ajoute directement au panier,
            // l'étape Détails n'apparaît jamais pour ce produit.
            addToCart();
          } else {
            goto("details");
          }
        }, 300);
      })
      .catch(function () {
        // Filet de sécurité réseau : comportement normal,
        // renderDetails() gère elle-même son propre chargement/erreur.
        setTimeout(function () {
          goto("details");
        }, 300);
      });
  }
  // Une prestation sans info de mode (API pas encore à jour) est considérée
  // compatible par défaut, pour ne jamais masquer le catalogue par erreur.
  function serviceSupportsMode(svc, mode) {
    return !svc.modes || svc.modes.length === 0 || svc.modes.indexOf(mode) >= 0;
  }
  // Une catégorie n'est affichée que si elle (ou l'une de ses sous-catégories)
  // contient au moins une prestation compatible avec le mode choisi.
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

  // --- Étape 3 : DÉTAILS (variante + extras + prix live) --------------------
  function renderDetails(body) {
    // Reprise d'un panier : aucune prestation « en cours de configuration ».
    // On masque ce panneau plutôt que d'afficher un chargement sans fin.
    body.hidden = !state.serviceId;
    if (!state.serviceId) return;
    body.appendChild(stepTitle(body, t("details.title")));
    var cfg = state._serviceConfig;
    if (!cfg || cfg.id !== state.serviceId) {
      body.appendChild(loading());
      api("/services/" + state.serviceId).then(function (d) {
        state._serviceConfig = d;
        renderStepInto(clear(body), body.dataset.step);
      });
      return;
    }

    // Variantes (choix unique → auto-avance non, car on continue à configurer).
    // Pré-sélection : tant que l'utilisateur n'a jamais choisi lui-même (state.variantId
    // remis à null au choix du service), on retient la variante marquée par défaut
    // côté admin, sinon la première — jamais aucune sélection par défaut.
    if (cfg.variants.length && !state.variantId) {
      var defaultVariant = cfg.variants.filter(function (v) {
        return v.is_default;
      })[0] || cfg.variants[0];
      state.variantId = defaultVariant.id;
    }
    if (cfg.variants.length) {
      body.appendChild(el('<h3 class="kn-h3">' + esc(t("details.variants_heading")) + "</h3>"));
      var vcards = el('<div class="kn-cards kn-cards-sm"></div>');
      cfg.variants.forEach(function (v) {
        // Le prix de chaque taille, pour le lieu choisi : le site les affiche
        // toutes, le tunnel obligeait à cliquer pour les découvrir.
        var vp = v.prices && v.prices[state.mode] != null ? v.prices[state.mode] : null;
        // « dès » : arrondi à l'euro (le client paie au plus ce montant). Prix
        // ferme : montant exact, au centime, comme sur la carte de prix.
        var vLabel = vp == null ? null : cfg.booking_mode === "request" ? t("shared.from_prefix") + tvacShort(vp) : tvacExact(vp);
        vcards.appendChild(
          choiceCard("", v.label, "", function () {
            state.variantId = v.id;
            renderDetails(clear(body));
          }, state.variantId === v.id, null, null, vLabel)
        );
      });
      body.appendChild(vcards);
    }

    // Extras (choix multiple → jamais d'auto-avance).
    if (cfg.extras.length) {
      body.appendChild(el('<h3 class="kn-h3">' + esc(t("details.extras_heading")) + "</h3>"));
      var list = el('<div class="kn-extras"></div>');
      cfg.extras.forEach(function (x) {
        var checked = state.extraIds.indexOf(x.id) >= 0;
        var thumb = imgUrl(x.image_path)
          ? '<img class="kn-extra-img" src="' + esc(imgUrl(x.image_path)) + '" alt="" loading="lazy">'
          : "";
        var row = el(
          '<label class="kn-extra">' +
            thumb +
            '<span class="kn-extra-txt">' +
            esc(x.label) +
            ' <span class="kn-muted">+' +
            tvac(x.price_cents) +
            "</span></span>" +
            '<input type="checkbox" ' +
            (checked ? "checked" : "") +
            "></label>"
        );
        row.querySelector("input").addEventListener("change", function (e) {
          toggleExtra(x, e.target.checked, cfg);
          livePrice(live);
        });
        list.appendChild(row);
      });
      body.appendChild(list);
    }

    body.appendChild(reassure(cfg.booking_mode === "request" ? t("details.quote_reassurance") : t("details.price_reassurance")));

    var live = el('<div class="kn-live"></div>');
    body.appendChild(live);
    livePrice(live);

    var actions = el('<div class="kn-actions"></div>');
    var add = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(t("details.add_to_cart_button")) + "</button>");
    add.addEventListener("click", addToCart);
    actions.appendChild(add);
    body.appendChild(actions);
  }
  function toggleExtra(x, on, cfg) {
    if (on && x.selection_type === "radio" && x.exclusive_group) {
      // Exclusivité : retire les autres extras du même groupe.
      state.extraIds = state.extraIds.filter(function (id) {
        var other = cfg.extras.find(function (z) {
          return z.id === id;
        });
        return !(other && other.exclusive_group === x.exclusive_group);
      });
    }
    if (on) {
      if (state.extraIds.indexOf(x.id) < 0) state.extraIds.push(x.id);
    } else {
      state.extraIds = state.extraIds.filter(function (id) {
        return id !== x.id;
      });
    }
  }
  function livePrice(liveEl) {
    if (!liveEl) return;
    var line = {
      service_id: state.serviceId,
      mode: state.mode,
      variant_id: state.variantId || 0,
      extra_ids: state.extraIds,
      quantity: state.quantity,
    };
    api("/quote", { method: "POST", body: { lines: [line] } })
      .then(function (q) {
        var cfg = state._serviceConfig || {};
        var isQuote = cfg.booking_mode === "request";
        liveEl.innerHTML = "";
        liveEl.appendChild(
          priceCard(
            isQuote ? t("recap.quote_total_label") : t("shared.price_eyebrow"),
            isQuote && !q.total_tvac_cents ? t("shared.on_quote") : (isQuote ? t("shared.from_prefix") : "") + q.total_tvac_formatted,
            isQuote ? t("details.quote_reassurance") : t("shared.price_note")
          )
        );
      })
      .catch(function (err) {
        liveEl.innerHTML =
          '<p class="kn-muted">' +
          esc((err && err.data && err.data.error) || t("details.unavailable_mode_error")) +
          "</p>";
      });
  }
  function addToCart() {
    var body = {
      service_id: state.serviceId,
      mode: state.mode,
      variant_id: state.variantId || 0,
      extra_ids: state.extraIds,
      quantity: state.quantity,
    };
    ensureCart().then(function () {
      api("/cart/" + state.token + "/items", { method: "POST", body: body })
        .then(function (snap) {
          state.cart = snap;
          var p = snap.pricing;
          dl("add_to_cart", { currency: "EUR", value: p ? p.total_tvac_cents / 100 : undefined, items: cartItemsForTracking() });
          state.serviceId = null;
          state.variantId = null;
          state.extraIds = [];
          state._serviceConfig = null;
          goto("cart");
        })
        .catch(function (err) {
          flash((err && err.data && err.data.error) || t("details.add_to_cart_error"));
        });
    });
  }

  // --- Étape 4 : PANIER ------------------------------------------------------
  function renderCart(body) {
    body.appendChild(stepTitle(body, t("cart.title")));
    refreshCart().then(function () {
      clear(body);
      body.appendChild(stepTitle(body, t("cart.title")));
      if (!state.cart || state.cart.item_count === 0) {
        body.appendChild(el('<p class="kn-muted">' + esc(t("cart.empty_message")) + "</p>"));
        var add0 = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(t("cart.empty_button")) + "</button>");
        add0.addEventListener("click", function () {
          goto("what");
        });
        body.appendChild(add0);
        return;
      }
      // Groupes par mode (domicile / atelier).
      var ticket = el('<div class="kn-ticket"></div>');
      state.cart.items.forEach(function (it) {
        var row = el(
          '<div class="kn-line"><div><strong>' +
            esc(it.label) +
            '</strong> <span class="kn-badge">' +
            esc(it.mode === "onsite" ? t("cart.onsite_badge") : t("cart.workshop_badge")) +
            "</span><br><span class=\"kn-muted\">×" +
            it.quantity +
            " · " +
            it.unit_duration_min +
            " min</span></div>" +
            '<div class="kn-line-r"><span>' +
            tvac(it.unit_price_cents * it.quantity) +
            '</span></div></div>'
        );
        var del = el('<button class="kn-link" type="button">Supprimer</button>');
        del.addEventListener("click", function () {
          api("/cart/" + state.token + "/items/" + it.id, { method: "DELETE" }).then(function (snap) {
            state.cart = snap;
            goto("cart");
          });
        });
        row.querySelector(".kn-line-r").appendChild(del);
        ticket.appendChild(row);
      });
      var p = state.cart.pricing;
      if (p) {
        if (p.cumul_discount_cents > 0) {
          ticket.appendChild(el('<div class="kn-line kn-ok"><span>' + esc(t("cart.discount_label")) + "</span><span>−" + tvac(p.cumul_discount_cents) + "</span></div>"));
        }
        ticket.appendChild(el('<div class="kn-line kn-total"><span>' + esc(t("cart.total_label")) + "</span><span>" + p.total_tvac_formatted + "</span></div>"));
      }
      body.appendChild(ticket);
      if (isQuoteCart()) body.appendChild(reassure(t("cart.quote_notice")));

      var actions = el('<div class="kn-actions"></div>');
      var more = el('<button class="kn-btn kn-btn-ghost" type="button">' + esc(t("cart.add_another_button")) + "</button>");
      more.addEventListener("click", function () {
        // Catégorie à prestation unique : rien à proposer en restant dedans,
        // et sa carte resterait en surbrillance sans rien en dessous.
        if (state.categoryId && soleService(findCategory(state.categoryId))) state.categoryId = null;
        goto("what");
      });
      var cont = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(isQuoteCart() ? t("cart.checkout_quote_button") : t("cart.checkout_button")) + "</button>");
      cont.addEventListener("click", function () {
        var p = state.cart && state.cart.pricing ? state.cart.pricing : null;
        dl("begin_checkout", { currency: "EUR", value: p ? p.total_tvac_cents / 100 : undefined, items: cartItemsForTracking() });
        // Toujours refetch (pas de cache) : la composition du panier a pu
        // changer depuis le dernier appel, la pertinence des questions doit
        // être recalculée à chaque clic sur ce bouton.
        api("/form?token=" + encodeURIComponent(state.token))
          .then(function (f) {
            state._form = f;
          })
          .catch(function () {
            state._form = { fields: [], conditions: [] };
          })
          .then(function () {
            goto(state._form.fields.length === 0 ? "contact" : "intake");
          });
      });
      // Le bouton qui fait avancer d'abord : en colonne sur mobile, c'est lui
      // que le pouce trouve sans chercher.
      actions.appendChild(cont);
      actions.appendChild(more);
      body.appendChild(actions);
    });
  }

  // --- Étape 5 : QUESTIONS D'INTAKE (formulaire dynamique) ------------------
  function renderIntake(body) {
    body.appendChild(stepTitle(body, t("intake.title")));
    if (!state._form) {
      body.appendChild(loading());
      api("/form?token=" + encodeURIComponent(state.token))
        .then(function (f) {
          state._form = f;
          if (f.fields.length === 0) {
            if (state.step === body.dataset.step) {
              // Le client est bien sur cette étape, qui n'a finalement rien à
              // demander : on l'avance (aucun risque de réentrance, ce
              // callback s'exécute après le retour du goto() qui a mené ici).
              goto("contact");
              return;
            }
            // Reprise d'une session DÉJÀ plus avancée : ce panneau n'est que
            // de l'historique de défilement. Le `goto("contact")` était
            // inconditionnel — un client qui rechargeait la page à l'étape
            // Rendez-vous était ramené aux Coordonnées, et son créneau
            // disparaissait avec les panneaux tronqués. On retire simplement
            // le panneau vide ; la barre de progression ne compte déjà plus
            // « Questions » quand le formulaire publié n'a aucun champ.
            if (stepObserver) stepObserver.unobserve(body);
            body.remove();
            return;
          }
          renderStepInto(clear(body), body.dataset.step);
        })
        .catch(function () {
          state._form = { fields: [], conditions: [] };
          renderStepInto(clear(body), body.dataset.step);
        });
      return;
    }

    var hasOnsite = cartHasMode("onsite");
    var container = el("<div></div>");
    body.appendChild(container);
    renderFormFields(container, hasOnsite);

    body.appendChild(reassure(t("intake.reassurance")));
    var actions = el('<div class="kn-actions"></div>');
    var cont = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(t("intake.continue_button")) + "</button>");
    cont.addEventListener("click", function () {
      var errors = formErrors(hasOnsite);
      if (Object.keys(errors).length) {
        showFieldErrors(body, errors);
        flash(t("intake.validation_error"));
        return;
      }
      goto("contact");
    });
    actions.appendChild(cont);
    body.appendChild(actions);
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
    container.innerHTML = "";
    var st = formState(hasOnsite);
    state._form.fields.forEach(function (f) {
      if (!st[f.field_key].visible) return;
      var node = fieldNode(f, st[f.field_key].required, hasOnsite, container);
      if (node) container.appendChild(node);
    });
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
          state.answers[f.field_key] = o.value;
          renderFormFields(container, hasOnsite);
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

  // --- Étape 6 : COORDONNÉES -------------------------------------------------
  function renderContact(body) {
    body.appendChild(stepTitle(body, t("contact.title")));
    var hasOnsite = cartHasMode("onsite");
    var fields = [
      ["first_name", t("contact.first_name_label"), "given-name", "text", {}],
      ["last_name", t("contact.last_name_label"), "family-name", "text", {}],
      ["email", t("contact.email_label"), "email", "email", {}],
      // Le tunnel promet un SMS au départ du technicien : le téléphone n'est
      // pas optionnel.
      ["phone", t("contact.phone_label"), "tel", "tel", { inputmode: "tel" }],
    ];
    fields.forEach(function (f) {
      var opts = f[4] || {};
      opts.required = true;
      body.appendChild(textField("customer", f[0], f[1], f[2], f[3], opts));
    });
    if (hasOnsite) {
      body.appendChild(el('<h3 class="kn-h3">' + esc(t("contact.address_heading")) + "</h3>"));
      body.appendChild(textField("address", "street", t("contact.street_label"), "address-line1", "text", { required: true }));
      body.appendChild(textField("address", "number", t("contact.number_label"), "address-line2", "text", { required: true }));
      // Toujours resynchronisé depuis state.postal (validé à l'étape « Où »),
      // jamais figé à la première visite : un retour en arrière pour corriger
      // le code postal ne doit jamais laisser une ancienne valeur invalide
      // traîner jusqu'à l'étape créneau (state.address.postal_code y est lu
      // en priorité, voir renderSlot()). L'utilisateur reste libre de la
      // modifier manuellement ensuite dans ce champ.
      state.address.postal_code = state.postal;
      // inputmode numérique, comme à l'étape « Où » : le clavier alphabétique
      // par défaut sur un code postal était une friction mobile gratuite.
      body.appendChild(textField("address", "postal_code", t("contact.postal_label"), "postal-code", "text", { required: true, inputmode: "numeric" }));
      body.appendChild(textField("address", "city", t("contact.city_label"), "address-level2", "text", { required: true }));
    }
    body.appendChild(reassure(t("contact.privacy_reassurance")));

    // Le consentement portait sur des documents que le client ne pouvait pas
    // ouvrir : le texte était brut, sans lien. Le lien vient du réglage
    // company.terms_url, exposé par /api/catalog.
    var termsUrl = catalog && catalog.contact ? catalog.contact.terms_url : null;
    var consentText = esc(t("contact.consent_label"));
    if (termsUrl) {
      consentText +=
        ' <a href="' + esc(termsUrl) + '" target="_blank" rel="noopener noreferrer">' +
        esc(t("contact.consent_link_label")) +
        "</a>";
    }
    var consentId = "kn-consent-" + ++fieldSeq;
    var consent = el('<label class="kn-extra" for="' + consentId + '"><span>' + consentText + '</span><input type="checkbox" id="' + consentId + '"></label>');
    body.appendChild(consent);

    // Honeypot RÉEL. Le widget envoyait `hp: ""` en dur, sans qu'aucun champ
    // n'existe dans le DOM : le contrôle serveur ne pouvait jamais se
    // déclencher, un robot omettant simplement la clé.
    //
    // Il doit être invisible POUR LE NAVIGATEUR, pas seulement pour l'œil.
    // Première version : masqué par `position:absolute;left:-9999px` et nommé
    // `company_website`. Les deux étaient faux. Un champ sorti de l'écran
    // reste, pour Chrome, un champ affiché et remplissable, et un nom
    // contenant « company » est justement ce que son remplissage automatique
    // d'adresse associe à `organization`. Résultat : le client qui remplissait
    // ses coordonnées d'un clic voyait son piège rempli par son propre
    // navigateur, et le serveur le prenait pour un robot — « Requête
    // rejetée. », sans recours.
    //
    // `display:none` (voir la règle .kn-hp) est ignoré par le remplissage
    // automatique de Chrome, de Safari et des gestionnaires de mots de passe,
    // alors qu'un script qui poste tous les `<input>` d'un formulaire le
    // remplit toujours — c'est-à-dire exactement la population visée.
    var honeypotId = "kn-hp-" + ++fieldSeq;
    var honeypot = el(
      '<div class="kn-hp" aria-hidden="true">' +
        '<label for="' + honeypotId + '">Ne remplissez pas ce champ</label>' +
        '<input id="' + honeypotId + '" type="text" name="subject_line" tabindex="-1" autocomplete="off">' +
        "</div>"
    );
    body.appendChild(honeypot);

    // Coordonnées transmises dès leur saisie (et non à la toute fin) : si le
    // client s'arrête au choix du créneau, une seule relance lui permettra de
    // reprendre où il en était. `change` = champ quitté, pas chaque touche.
    body.addEventListener("change", function (e) {
      if (e.target && e.target.closest && e.target.closest('[data-field^="customer."]')) captureContact();
    });

    var actions = el('<div class="kn-actions"></div>');
    var cont = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(isQuoteCart() ? t("contact.continue_quote_button") : t("contact.continue_button")) + "</button>");
    cont.addEventListener("click", function () {
      var errors = validateContact(hasOnsite);
      if (Object.keys(errors).length) {
        showFieldErrors(body, errors);
        flash(t("shared.fix_fields"));
        return;
      }
      clearAllErrors(body);
      if (!consent.querySelector("input").checked) {
        flash(t("contact.consent_error"));
        return;
      }
      state._consent = true;
      captureContact();
      goto(isQuoteCart() ? "recap" : "slot");
    });
    actions.appendChild(cont);
    body.appendChild(actions);
    body.appendChild(helpLine());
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
    f.querySelector("input").addEventListener("input", function (e) {
      state[bag][key] = e.target.value;
      clearFieldError(f); // l'erreur s'effacera dès la correction
    });
    return f;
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
  var WEEKDAYS_FR = ["Lun", "Mar", "Mer", "Jeu", "Ven", "Sam", "Dim"];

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

  function renderSlot(body) {
    // Première arrivée : on s'autorise à avancer jusqu'au premier mois qui a
    // quelque chose à offrir. Dès que le client a tourné une page du
    // calendrier lui-même, on respecte son choix et on n'avance plus seul.
    load(state._slotMonth || monthKeyOf(new Date()), state._slotMonthPicked ? 0 : 3);

    // `autoHops` : quand le client arrive sur un mois vide sans l'avoir
    // choisi (fin de mois, agenda fermé), on avance tout seul jusqu'au premier
    // mois qui a quelque chose à offrir, au plus trois fois. Au-delà, on le
    // dit et on propose le rappel plutôt que de faire défiler l'année.
    function load(monthKey, autoHops) {
      // Deux rendus du même panneau peuvent se chevaucher (le panneau est
      // redessiné quand le catalogue arrive, alors qu'un chargement de
      // disponibilité est déjà en vol). Sans repère, c'est la réponse la plus
      // lente qui gagnait le DOM — donc parfois le mauvais mois. Le dernier
      // chargement demandé est le seul qui a le droit d'écrire.
      var mySeq = (body._knSlotSeq = (body._knSlotSeq || 0) + 1);
      var stale = function () {
        return body._knSlotSeq !== mySeq;
      };

      clear(body);
      body.appendChild(stepTitle(body, t("slot.title")));
      body.appendChild(loading());

      api("/availability", {
        method: "POST",
        body: { token: state.token, postal: state.address.postal_code || state.postal, month: monthKey },
      })
        .then(function (av) {
          if (stale()) return;
          state.availability = av;
          // Le serveur a pu ramener le mois dans la période réservable : c'est
          // le sien qui fait foi, jamais celui qu'on a demandé.
          var win = av.window || { month: monthKey, first_month: monthKey, last_month: monthKey };
          state._slotMonth = win.month;

          var withSlots = [];
          ["onsite", "workshop"].forEach(function (mode) {
            var block = av[mode];
            if (block && block.status === "ok" && block.slots && block.slots.length) withSlots.push(mode);
          });

          if (withSlots.length === 0 && autoHops > 0 && win.month < win.last_month) {
            load(monthShift(win.month, 1), autoHops - 1);
            return;
          }

          clear(body);
          body.appendChild(stepTitle(body, t("slot.title")));
          body.appendChild(monthNav(win));

          var outOfZone = false;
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
            body.appendChild(el('<h3 class="kn-h3">' + esc(mode === "onsite" ? t("slot.onsite_heading") : t("slot.workshop_heading")) + "</h3>"));
            body.appendChild(slotPicker(mode, block.slots, win.month));
          });

          // Le client peut avoir retenu une date puis être parti regarder un
          // autre mois : le calendrier affiché ne montre alors aucune
          // sélection, alors que « Continuer » fonctionne. On le dit, plutôt
          // que de le laisser croire qu'il a perdu son choix.
          ["onsite", "workshop"].forEach(function (mode) {
            var chosen = state.slots[mode];
            if (!chosen || !chosen.start_local) return;
            var parts = chosen.start_local.split(" ")[0].split("/"); // JJ/MM/AAAA
            if (parts[2] + "-" + parts[1] === win.month) return;
            body.appendChild(el('<p class="kn-muted">' + esc(t("slot.kept_choice_prefix") + chosen.start_local) + "</p>"));
          });

          // SORTIE DE SECOURS. Auparavant : une phrase grise, et rien. Le
          // prospect avait traversé six étapes et livré toutes ses
          // coordonnées — c'est le moment d'intention maximale, et le tunnel
          // s'arrêtait là. Les flèches restent au-dessus : « chercher plus
          // loin », c'est désormais le calendrier lui-même.
          if (withSlots.length === 0) {
            if (!outOfZone) {
              body.appendChild(el('<h3 class="kn-h3">' + esc(t("slot.no_slot_heading")) + "</h3>"));
              if (win.month < win.last_month) body.appendChild(reassure(t("slot.month_hint")));
            }
            body.appendChild(reassure(t("slot.callback_hint")));
            var callback = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(t("slot.callback_button")) + "</button>");
            callback.addEventListener("click", function () {
              // Commande sans créneau : jobs `unscheduled`, statut « pending ».
              // Le client posera sa date depuis son lien de gestion.
              submitBooking({ dateless: true });
            });
            body.appendChild(callback);
            return;
          }

          body.appendChild(reassure(t("slot.sms_reassurance")));
          var actions = el('<div class="kn-actions"></div>');
          var cont = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(t("slot.continue_button")) + "</button>");
          cont.addEventListener("click", function () {
            var ok = withSlots.every(function (m) {
              return state.slots[m];
            });
            if (!ok) {
              flash(t("slot.select_required_error"));
              return;
            }
            goto("recap");
          });
          actions.appendChild(cont);
          body.appendChild(actions);
        })
        .catch(function (err) {
          if (stale()) return;
          clear(body);
          body.appendChild(stepTitle(body, t("slot.title")));
          body.appendChild(el('<p class="kn-alert">' + esc(t("slot.load_error")) + "</p>"));
          var retry = el('<button class="kn-btn kn-btn-ghost" type="button">' + esc(t("slot.retry_button")) + "</button>");
          retry.addEventListener("click", function () {
            load(state._slotMonth || monthKeyOf(new Date()), 0);
          });
          body.appendChild(retry);
          flash(err && err.data && err.data.error ? err.data.error : t("shared.generic_error"));
        });
    }

    // Barre de navigation du calendrier. Les flèches ne sont pas des icônes
    // muettes : elles portent un nom accessible et disparaissent du parcours
    // clavier quand elles ne mènent nulle part.
    function monthNav(win) {
      var nav = el('<div class="kn-month-nav"></div>');
      var prev = el('<button type="button" class="kn-month-arrow" aria-label="' + esc(t("slot.month_previous_label")) + '">‹</button>');
      var next = el('<button type="button" class="kn-month-arrow" aria-label="' + esc(t("slot.month_next_label")) + '">›</button>');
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
        var b = el('<button type="button" class="kn-slot ' + (chosen ? "on" : "") + '">' + esc(label) + "</button>");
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
          });
          b.classList.add("on");
        });
        box.appendChild(b);
      });
    });
  }

  // --- Étape 8 : RÉCAPITULATIF ----------------------------------------------
  function renderRecap(body) {
    body.appendChild(stepTitle(body, isQuoteCart() ? t("recap.quote_title") : t("recap.title")));
    refreshCart().then(function () {
      clear(body);
      body.appendChild(stepTitle(body, isQuoteCart() ? t("recap.quote_title") : t("recap.title")));
      var p = state.cart.pricing;
      var ticket = el('<div class="kn-ticket"></div>');
      state.cart.items.forEach(function (it) {
        ticket.appendChild(el('<div class="kn-line"><span>' + esc(it.label) + " ×" + it.quantity + "</span><span>" + tvac(it.unit_price_cents * it.quantity) + "</span></div>"));
      });
      if (p.cumul_discount_cents > 0) ticket.appendChild(el('<div class="kn-line kn-ok"><span>' + esc(t("recap.discount_label")) + "</span><span>−" + tvac(p.cumul_discount_cents) + "</span></div>"));
      ticket.appendChild(el('<div class="kn-line kn-total"><span>' + esc(isQuoteCart() ? t("recap.quote_total_label") : t("recap.total_label")) + "</span><span>" + (isQuoteCart() && !p.total_tvac_cents ? esc(t("shared.on_quote")) : p.total_tvac_formatted) + "</span></div>"));
      body.appendChild(recapInfo());
      body.appendChild(ticket);

      // Code promo REPLIÉ : un champ vide et grand ouvert au moment de payer
      // invite à quitter la page pour aller chercher un code — et à ne pas
      // revenir. Ceux qui en ont un savent le trouver.
      var promo = el('<details class="kn-promo"' + (state.cart.coupon_code ? " open" : "") + '><summary>' + esc(t("recap.promo_toggle")) + "</summary></details>");
      var cf = el('<div class="kn-field"><label for="kn-coupon">' + esc(t("recap.promo_label")) + '</label><input id="kn-coupon" value="' + esc(state.cart.coupon_code || "") + '"></div>');
      promo.appendChild(cf);
      body.appendChild(promo);
      var applyC = el('<button class="kn-link" type="button">' + esc(t("recap.promo_button")) + "</button>");
      applyC.addEventListener("click", function () {
        api("/cart/" + state.token + "/coupon", { method: "POST", body: { code: cf.querySelector("input").value } }).then(function (snap) {
          state.cart = snap;
          goto("recap");
        });
      });
      promo.appendChild(applyC);

      var quote = isQuoteCart();
      body.appendChild(reassure(quote ? t("recap.quote_reassurance") : t("recap.cancellation_reassurance")));
      // La preuve sociale au moment exact où l'on hésite : juste avant le
      // bouton qui engage.
      body.appendChild(reviewCard());

      var actions = el('<div class="kn-actions"></div>');
      var confirm = el('<button class="kn-btn kn-btn-primary" type="button">' + esc(quote ? t("recap.quote_button") : t("recap.confirm_button")) + "</button>");
      confirm.addEventListener("click", function () {
        // Pour un devis, aucun créneau n'est transmis : le serveur crée une
        // demande (« pending ») et n'envoie ni confirmation ni rappel.
        submitBooking({ dateless: quote });
      });
      actions.appendChild(confirm);
      body.appendChild(actions);
      body.appendChild(helpLine());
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
      slots: opts.dateless ? {} : state.slots,
      answers: state.answers,
      consent_terms: !!state._consent,
      event_id: eventId,
      source: readSource() || {},
      hp: honeypotValue(),
    };
    api("/bookings", { method: "POST", body: payload })
      .then(function (res) {
        state.booking = res;
        // GA4 purchase (dataLayer de la page hôte) + Meta pixel dédupliqué serveur.
        var p = state.cart && state.cart.pricing ? state.cart.pricing : null;
        dl("purchase", {
          transaction_id: res.reference,
          event_id: eventId,
          value: p ? p.total_tvac_cents / 100 : undefined,
          currency: "EUR",
          items: cartItemsForTracking(),
        });
        goto("done");
        reset(); // panier consommé
      })
      .catch(function (e) {
        if (e.status === 409) {
          flash(t("recap.slot_taken_error"));
          return;
        }
        // L'API renvoie ses erreurs PAR CHAMP (clé `fields`) ; elles étaient
        // jusqu'ici jetées au profit d'un message global. On ramène
        // l'utilisateur à l'étape concernée et on marque les champs fautifs.
        var fields = e && e.data && e.data.fields;
        if (fields && Object.keys(fields).length) {
          var onContact = Object.keys(fields).some(function (k) {
            return k.indexOf("customer.") === 0 || k.indexOf("address.") === 0;
          });
          var step = onContact ? "contact" : "intake";
          goto(step);
          var panel = findPanel(step);
          if (panel) showFieldErrors(panel, fields);
          flash(e.data.error || t("shared.fix_fields"));
          return;
        }
        flash(e.message || t("shared.generic_error"));
      });
  }
  // --- Tracking GA4 (dataLayer) ---------------------------------------------
  function dl(event, data) {
    try {
      window.dataLayer = window.dataLayer || [];
      window.dataLayer.push(Object.assign({ event: event }, data || {}));
    } catch (e) {}
  }
  function cartItemsForTracking() {
    if (!state.cart || !state.cart.items) return [];
    return state.cart.items.map(function (it) {
      return { item_name: it.label, quantity: it.quantity, price: it.unit_price_cents / 100 };
    });
  }
  function uuid() {
    if (window.crypto && crypto.randomUUID) return crypto.randomUUID();
    return "xxxxxxxxxxxx4xxxyxxxxxxxxxxxxxxx".replace(/[xy]/g, function (c) {
      var r = (Math.random() * 16) | 0;
      return (c === "x" ? r : (r & 0x3) | 0x8).toString(16);
    });
  }

  // --- Étape 9 : CONFIRMATION ------------------------------------------------
  function renderDone(body) {
    var ref = state.booking ? state.booking.reference : "";
    var contact = (catalog && catalog.contact) || {};
    var phone = contact.phone || t("done.contact_fallback_phone");
    var phoneHref = telHref(phone);
    var quoteDone = state.booking && state.booking.is_quote;
    body.appendChild(el('<div class="kn-done"><div class="kn-done-mark">✓</div>' +
      '<h2 class="kn-h">' + esc(quoteDone ? t("done.quote_title") : t("done.title")) + "</h2>" +
      '<p>' + esc(t("done.message_prefix")) + '<strong>' + esc(ref) + '</strong>' + esc(t("done.message_suffix")) + '</p>' +
      // Une demande de rappel n'est pas une réservation confirmée : le dire,
      // sinon le client attend un rendez-vous dont personne n'a posé la date.
      '<p class="kn-muted">' + esc(quoteDone ? t("done.quote_subtext") : state.booking && state.booking.scheduled === false ? t("done.pending_subtext") : t("done.subtext")) + '</p>' +
      '<p>' + esc(t("done.contact_prefix")) + '<a href="' + esc(phoneHref) + '">' + esc(phone) + '</a>.</p></div>'));
    var again = el('<button class="kn-btn kn-btn-ghost" type="button">' + esc(t("done.restart_button")) + "</button>");
    again.addEventListener("click", function () {
      state = load() || {};
      reset();
      window.location.reload();
    });
    body.appendChild(again);
  }

  // --- Composants réutilisables ---------------------------------------------
  function choiceCard(icon, title, desc, onClick, active, imageUrl, badge, price) {
    // Média à gauche : image (vignette) si disponible, sinon emoji/icône.
    var media = imageUrl
      ? '<img class="kn-card-img" src="' + esc(imageUrl) + '" alt="" loading="lazy">'
      : icon
      ? '<span class="kn-card-icon" aria-hidden="true">' + icon + "</span>"
      : "";
    var c = el(
      '<button type="button" class="kn-card ' +
        (active ? "on" : "") +
        '">' +
        (media ? '<span class="kn-card-media">' + media + "</span>" : "") +
        '<span class="kn-card-body">' +
        '<span class="kn-card-title">' +
        esc(title) +
        (badge ? ' <span class="kn-badge">' + esc(badge) + "</span>" : "") +
        "</span>" +
        (desc ? '<span class="kn-card-desc">' + esc(desc) + "</span>" : "") +
        (price ? '<span class="kn-card-price">' + esc(price) + "</span>" : "") +
        "</span>" +
        '<span class="kn-card-arrow" aria-hidden="true">›</span>' +
        "</button>"
    );
    c.addEventListener("click", onClick);
    return c;
  }
  function reassure(text) {
    return el('<p class="kn-reassure">' + esc(text) + "</p>");
  }

  // Étiquette « Étape N · Libellé » au-dessus du titre, comme les sections du
  // site : on sait où l'on est sans chercher la barre de progression.
  function stepTitle(panel, text) {
    var frag = document.createDocumentFragment();
    var key = panel && panel.dataset ? panel.dataset.step : null;
    var eyebrow = null;
    if (key === "where") eyebrow = t("shared.eyebrow_where");
    // Rappel du choix précédent, là où on le perd de vue.
    else if (key === "what" && state.mode) eyebrow = modeLabel(state.mode) + (state.mode === "onsite" && state.postal ? " · " + state.postal : "");
    else if (key === "details" && catalog && state.categoryId) {
      var c = findCategory(state.categoryId);
      if (c) eyebrow = c.name;
    }
    if (eyebrow) frag.appendChild(el('<p class="kn-eyebrow">' + esc(eyebrow) + "</p>"));
    frag.appendChild(el('<h2 class="kn-h">' + esc(text) + "</h2>"));
    return frag;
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
  function addMinutes(hhmm, min) {
    var p = hhmm.split(":"), t0 = +p[0] * 60 + +p[1] + min;
    return pad2(Math.floor(t0 / 60) % 24) + ":" + pad2(t0 % 60);
  }
  // Ce que le client vérifie avant de confirmer : QUAND, OÙ, et comment le
  // joindre. Le récapitulatif ne montrait que des lignes de prix — on
  // confirmait un rendez-vous sans revoir ni sa date ni son adresse.
  function recapInfo() {
    var box = el('<dl class="kn-recap-info"></dl>');
    var mode = state.mode || (state.cart && state.cart.items[0] && state.cart.items[0].mode) || "onsite";
    var when;
    var slot = state.slots && state.slots[mode];
    if (isQuoteCart() || !slot) {
      when = '<strong>' + esc(t("recap.date_to_agree")) + "</strong>";
    } else {
      var hhmm = (slot.start_local || "").split(" ")[1] || "";
      var sub = mode === "onsite"
        ? t("recap.arrival_window_prefix") + hhmm + t("recap.arrival_window_and") + addMinutes(hhmm, 120)
        : (slot.pickup_local ? t("recap.workshop_pickup_prefix") + slot.pickup_local : "");
      when = '<strong>' + esc(longDate(slot.start_local)) + "</strong>" + (sub ? "<small>" + esc(sub) + "</small>" : "");
    }
    var a = state.address || {};
    var where = mode === "onsite"
      ? esc([[a.street, a.number].filter(Boolean).join(" "), [a.postal_code, a.city].filter(Boolean).join(" ")].filter(Boolean).join(", "))
      : esc((catalog && catalog.contact && catalog.contact.workshop_address) || t("shared.mode_workshop"));
    var c = state.customer || {};
    var who = "<strong>" + esc([c.first_name, c.last_name].filter(Boolean).join(" ")) + "</strong>" +
      "<small>" + esc([c.phone, c.email].filter(Boolean).join(" · ")) + "</small>";
    [[t("recap.when_label"), when, "slot"], [t("recap.where_label"), "<strong>" + modeLabel(mode) + "</strong><small>" + where + "</small>", "contact"], [t("recap.who_label"), who, "contact"]]
      .forEach(function (row) {
        var item = el('<div class="kn-recap-row"><dt>' + esc(row[0]) + "</dt><dd>" + row[1] + "</dd></div>");
        if (!(row[2] === "slot" && (isQuoteCart() || !slot))) {
          var edit = el('<button type="button" class="kn-recap-edit">' + esc(t("recap.edit_link")) + "</button>");
          edit.addEventListener("click", function () {
            goto(row[2]);
          });
          item.appendChild(edit);
        }
        box.appendChild(item);
      });
    return box;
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
    var best = null, allQuote = true;
    catalog.services.forEach(function (s) {
      if (ids.indexOf(s.category_id) < 0 || !serviceSupportsMode(s, state.mode)) return;
      var c = s.from_prices && s.from_prices[state.mode] != null ? s.from_prices[state.mode] : s.from_price_cents;
      if (c) {
        allQuote = false;
        best = best == null ? c : Math.min(best, c);
      }
    });
    if (best == null) return allQuote ? t("shared.on_quote") : null;
    return t("shared.from_prefix") + tvacShort(best);
  }
  // Carte de prix navy « Votre prix tout compris », reprise du simulateur
  // du site.
  function priceCard(eyebrow, amount, note) {
    return el(
      '<div class="kn-price-card"><p class="kn-price-eyebrow">' + esc(eyebrow) + "</p>" +
        '<p class="kn-price-amount">' + esc(amount) + "</p>" +
        (note ? '<p class="kn-price-note">' + esc(note) + "</p>" : "") +
        "</div>"
    );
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
  function outOfZoneMessage() {
    var contact = (catalog && catalog.contact) || {};
    var links = "";
    if (contact.phone) {
      links += '<a class="kn-link" href="' + esc(telHref(contact.phone)) + '">' + esc(contact.phone) + "</a>";
    }
    if (contact.email) {
      links += (links ? " · " : "") + '<a class="kn-link" href="mailto:' + esc(contact.email) + '">' + esc(contact.email) + "</a>";
    }
    var wrap = el('<div class="kn-alert"></div>');
    wrap.appendChild(
      el('<p style="margin:0 0 8px;">' + esc(t("shared.out_of_zone_message")) + "</p>")
    );
    wrap.appendChild(el("<p style=\"margin:0;\">" + (links || esc(t("shared.out_of_zone_fallback"))) + "</p>"));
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
  function quoteBar() {
    var p = state.cart.pricing;
    var total = p ? p.total_tvac_formatted : "";
    var bar = el(
      '<button type="button" class="kn-quotebar"><span>' +
        state.cart.item_count +
        " prestation" +
        (state.cart.item_count > 1 ? "s" : "") +
        '</span><span class="kn-quotebar-total">' +
        total +
        "</span></button>"
    );
    bar.addEventListener("click", function () {
      goto("cart");
    });
    return bar;
  }

  // --- Helpers d'état --------------------------------------------------------
  function ensureCart() {
    if (state.token) return Promise.resolve(state.token);
    return api("/cart", { method: "POST" }).then(function (d) {
      state.token = d.token;
      return d.token;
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
  function cartHasMode(mode) {
    return state.cart && state.cart.items && state.cart.items.some(function (it) {
      return it.mode === mode;
    });
  }

  // --- Démarrage -------------------------------------------------------------
  captureSource();
  mountShell();
  // Lien « reprendre ma réservation » de la relance : ?kn_cart=<jeton>.
  var resumeToken = urlParam("kn_cart");
  if (resumeToken) {
    // Lien de relance : on ouvre toujours le panier (étape 4), y compris quand
    // ce navigateur avait gardé la session et l'aurait rouverte plus loin.
    var resumed = false;
    api("/cart/" + encodeURIComponent(resumeToken) + "/resume")
      .then(function (d) { resumed = applyResume(d); })
      .catch(function () {}) // panier converti ou expiré : on repart normalement
      .then(function () {
        cleanResumeParam();
        replaySession({ settle: resumed });
      });
  } else {
    if (resumeToken) cleanResumeParam();
    replaySession();
  }

  function applyResume(d) {
    if (!d || !d.cart || !d.cart.item_count) return false;
    if (state.token && state.token === d.cart.token) {
      // Même navigateur : on garde tout ce qui a été saisi (adresse,
      // questions, nom…) et on se place simplement sur le panier à jour.
      state.cart = d.cart;
      state.step = "cart";
      state.customer = state.customer || {};
      ["first_name", "email", "phone"].forEach(function (k) {
        if (!state.customer[k] && d.contact[k]) state.customer[k] = d.contact[k];
      });
      save();
      return true;
    }
    var first = d.cart.items[0];
    state = {
      step: "cart",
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
      var panel = findPanel(state.step);
      if (panel) renderStepInto(clear(panel), state.step);
    });
  }

  // --- CSS (tokens de marque inline, scopé au Shadow DOM) -------------------
  function CSS() {
    return (
      // Système visuel du site keepnew (test.aforet.be) : navy, crème, rose
      // poudré, bleu royal ; titres en Playfair Display, texte en Jost ;
      // étiquettes en capitales espacées ; carte de prix navy. Le tunnel doit
      // être la continuité de la page qui y mène, pas un outil tiers greffé.
      //
      // Plein écran, mais avec défilement NATIF de la page (pas de conteneur
      // interne overflow:auto) : c'est le seul modèle sur lequel Safari iOS
      // rétracte fiablement sa barre d'adresse. La barre de progression et le
      // bouton panier sont donc en position:fixed, ancrés au vrai viewport.
      ".kn{--navy:#24355C;--navy-deep:#1B2A4A;--ink:#1B2A4A;--muted:#5C6479;--paper:#F7F4EC;--cream:#FBF9F4;--surface:#fff;--line:#E4DECF;" +
      "--a:#4A63E7;--ai:#2F40A3;--royal-soft:#E5E9FB;--rose:#F8E7E9;--blush:#EFC6CB;--rose-ink:#8E4A57;--gold:#8A631A;--ok:#2F6640;--alert:#A23830;" +
      "--shadow:0 1px 2px rgba(27,42,74,.06),0 8px 24px rgba(27,42,74,.08);" +
      "font-family:'Jost','Century Gothic',Futura,system-ui,sans-serif;font-size:16px;line-height:1.55;color:var(--ink);background:var(--paper);" +
      "display:block;width:100%;min-height:100vh;margin:0;position:relative;-webkit-font-smoothing:antialiased}" +
      "@supports (height:100dvh){.kn{min-height:100dvh}}" +
      ".kn *{box-sizing:border-box}" +
      ".kn a{color:var(--ai)}" +
      // Titres : serif du site, étiquette d'étape au-dessus.
      ".kn-eyebrow{margin:0 0 6px;font-size:.72rem;font-weight:600;letter-spacing:.18em;text-transform:uppercase;color:var(--rose-ink)}" +
      ".kn-h{font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:clamp(1.7rem,5.2vw,2.2rem);line-height:1.15;color:var(--navy);margin:0 0 18px;letter-spacing:-.01em}" +
      ".kn-h3{font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:1.2rem;color:var(--navy);margin:20px 0 10px}" +
      ".kn-muted{color:var(--muted);font-size:.875rem}" +
      // En-tête fixe navy : progression + engagements (comme le bandeau du site).
      ".kn-progress{position:fixed;top:var(--kn-vv-top,0px);left:0;right:0;z-index:20;background:var(--navy);color:#fff;" +
      "padding:max(12px,env(safe-area-inset-top)) 16px 10px;box-shadow:0 2px 10px rgba(20,31,56,.18)}" +
      ".kn-progress-inner{margin:0 auto;width:100%;max-width:600px}" +
      ".kn-progress-track{height:6px;background:rgba(255,255,255,.18);border-radius:999px;overflow:hidden}" +
      ".kn-progress-fill{height:100%;background:var(--blush);border-radius:999px;transition:width .35s ease}" +
      ".kn-progress-meta{display:flex;justify-content:space-between;align-items:center;gap:8px;margin-top:8px;font-size:.78rem}" +
      ".kn-progress-label{font-weight:600;color:#fff;white-space:nowrap}" +
      ".kn-trust{color:#DCE2F2;text-align:right;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}" +
      ".kn-trust strong{color:#fff;font-weight:600}.kn-trust-star{color:var(--blush)}.kn-trust-sep{margin:0 6px;opacity:.6}" +
      "@media(max-width:560px){.kn-trust-more{display:none}}" +
      ".kn-scroller{display:block;padding:104px 16px 32px}" +
      ".kn.has-quotebar .kn-scroller{padding-bottom:104px}" +
      ".kn-step-panel{scroll-margin-top:104px;min-height:calc(100vh - 104px);display:flex;flex-direction:column;justify-content:center;padding:12px 0;margin:0 auto;width:100%;max-width:600px;outline:none}" +
      "@supports (height:100dvh){.kn-step-panel{min-height:calc(100dvh - 104px)}}" +
      ".kn-postal-wrap{display:flex;flex-direction:column;gap:8px;margin-top:4px}" +
      ".kn-postal-wrap[hidden]{display:none}" +
      // Cartes de choix : photo, titre, prix d'appel à droite.
      ".kn-cards{display:grid;gap:12px;margin:12px 0}.kn-cards-sm{grid-template-columns:1fr}" +
      ".kn-card{display:flex;flex-direction:row;align-items:center;gap:14px;text-align:left;background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:12px 14px;min-height:64px;cursor:pointer;font:inherit;color:inherit;transition:border-color .15s,box-shadow .15s,transform .15s}" +
      ".kn-card:hover{border-color:#C9C2AF;box-shadow:var(--shadow)}" +
      ".kn-card:focus-visible{outline:2px solid var(--a);outline-offset:2px}" +
      ".kn-card.on{border-color:var(--navy);box-shadow:0 0 0 1px var(--navy) inset,var(--shadow)}" +
      ".kn-card-media{flex:0 0 auto;display:flex;align-items:center;justify-content:center}" +
      ".kn-card-img{width:76px;height:60px;object-fit:cover;border-radius:8px;display:block}" +
      ".kn-card-body{display:flex;flex-direction:column;gap:3px;min-width:0;flex:1}" +
      ".kn-card-icon{font-size:1.7rem;width:48px;height:48px;line-height:48px;text-align:center;background:var(--rose);border-radius:50%}" +
      ".kn-card-title{font-weight:600;font-size:1.02rem;color:var(--navy)}.kn-card-desc{color:var(--muted);font-size:.86rem;line-height:1.4}" +
      ".kn-card-price{font-weight:700;color:var(--navy);font-variant-numeric:tabular-nums;white-space:nowrap;font-size:.95rem;margin-top:2px}" +
      // Variantes : pas de description, le prix se lit mieux à droite.
      ".kn-cards-sm .kn-card-body{flex-direction:row;align-items:center;justify-content:space-between;gap:12px}" +
      ".kn-cards-sm .kn-card-price{margin-top:0}" +
      ".kn-card-arrow{flex:0 0 auto;color:#6B7184;font-size:1.4rem;line-height:1;margin-left:-4px}" +
      ".kn-card.on .kn-card-arrow{color:var(--navy)}" +
      ".kn-extra-img{width:48px;height:48px;object-fit:cover;border-radius:6px;flex:0 0 auto}.kn-extra-txt{flex:1;min-width:0}" +
      // Champs : fond crème, comme le simulateur du site.
      ".kn-field{margin:12px 0}.kn-field label,.kn-field-label{display:block;font-size:.86rem;font-weight:600;color:var(--ink);margin-bottom:6px}" +
      ".kn-req{color:var(--alert)}" +
      ".kn-field-error{margin:6px 0 0;font-size:.84rem;color:var(--alert)}" +
      ".kn-field.has-error input,.kn-field.has-error textarea,.kn-field.has-error select{border-color:var(--alert);outline-color:var(--alert)}" +
      ".kn-field.has-error .kn-choice-row{outline:1px solid var(--alert);outline-offset:4px;border-radius:8px}" +
      // Honeypot : display:none, et non un simple décalage hors écran — un
      // champ seulement déplacé reste remplissable par le navigateur.
      ".kn-hp{display:none}" +
      ".kn input[type=text],.kn input[type=email],.kn input[type=tel],.kn input:not([type]),.kn textarea,.kn select{width:100%;min-height:52px;padding:0 14px;font-size:16px;font-family:inherit;border:1px solid var(--line);border-radius:6px;background:var(--cream);color:var(--ink);transition:border-color .15s,background .15s}" +
      ".kn textarea{padding:12px 14px;min-height:96px}" +
      ".kn input:hover,.kn textarea:hover{border-color:#C9C2AF}" +
      ".kn input:focus,.kn textarea:focus,.kn select:focus{outline:2px solid var(--a);outline-offset:1px;background:#fff;border-color:var(--a)}" +
      ".kn-extras{display:flex;flex-direction:column;gap:8px}" +
      ".kn-extra{display:flex;justify-content:space-between;align-items:center;gap:12px;border:1px solid var(--line);border-radius:10px;padding:12px 14px;min-height:56px;cursor:pointer;background:var(--surface)}" +
      ".kn-extra input{width:22px;height:22px;accent-color:var(--navy)}" +
      ".kn-choice-row{display:flex;gap:8px;flex-wrap:wrap}" +
      ".kn-chip{min-height:48px;padding:0 20px;border:1px solid var(--line);border-radius:999px;background:var(--surface);color:var(--navy);font:inherit;font-weight:500;cursor:pointer}" +
      ".kn-chip.on{border-color:var(--navy);background:var(--navy);color:#fff}" +
      // Carte de prix navy : « Votre prix tout compris ».
      ".kn-live{margin:18px 0}" +
      ".kn-price-card{background:var(--navy);color:#fff;border-radius:10px;padding:18px 20px;box-shadow:var(--shadow)}" +
      ".kn-price-eyebrow{margin:0 0 4px;font-size:.72rem;font-weight:600;letter-spacing:.16em;text-transform:uppercase;color:var(--blush)}" +
      ".kn-price-amount{margin:0;font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:2.4rem;line-height:1.1;font-variant-numeric:tabular-nums}" +
      ".kn-price-note{margin:6px 0 0;font-size:.85rem;color:#DCE2F2}" +
      // Boutons : action principale navy en pilule, comme « Prendre RDV ».
      ".kn-actions{display:flex;flex-direction:column;gap:10px;margin:18px 0 8px}" +
      ".kn-btn{min-height:54px;padding:0 28px;border-radius:999px;font:inherit;font-weight:600;font-size:1.02rem;border:1px solid transparent;cursor:pointer;transition:background .15s,box-shadow .15s,transform .1s}" +
      ".kn-btn:active{transform:translateY(1px)}" +
      ".kn-btn:focus-visible{outline:2px solid var(--a);outline-offset:3px}" +
      ".kn-btn-primary{background:var(--navy);color:#fff;box-shadow:0 2px 6px rgba(27,42,74,.10),0 12px 32px rgba(27,42,74,.14)}" +
      ".kn-btn-primary::after{content:' →'}" +
      ".kn-btn-primary:hover{background:var(--navy-deep)}" +
      ".kn-btn-ghost{background:transparent;color:var(--navy);border-color:#C9C2AF}" +
      ".kn-btn-ghost:hover{background:var(--surface)}" +
      ".kn-link{background:none;border:0;color:var(--ai);text-decoration:underline;cursor:pointer;font:inherit;padding:4px 0}" +
      ".kn-back{background:none;border:0;color:var(--muted);cursor:pointer;font:inherit;margin-top:8px}" +
      ".kn-badge{display:inline-block;vertical-align:2px;font-size:.66rem;font-weight:700;letter-spacing:.06em;text-transform:uppercase;background:var(--blush);color:var(--navy-deep);border-radius:999px;padding:2px 8px;margin-left:4px}" +
      ".kn-reassure{display:flex;gap:8px;align-items:flex-start;background:var(--royal-soft);padding:10px 14px;border-radius:8px;font-size:.88rem;color:var(--ai);margin:14px 0}" +
      ".kn-reassure::before{content:'✓';font-weight:700}" +
      ".kn-alert{background:#F7E4E2;color:var(--alert);padding:12px;border-radius:8px}" +
      // Avis client au moment de s'engager.
      ".kn-review{margin:16px 0 4px;background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:14px 16px}" +
      ".kn-review-stars{color:var(--gold);letter-spacing:2px;font-size:.9rem}" +
      ".kn-review blockquote{margin:6px 0;font-family:'Playfair Display',Georgia,serif;font-style:italic;font-size:1.05rem;color:var(--navy);line-height:1.4}" +
      ".kn-review figcaption{font-size:.82rem;color:var(--muted)}" +
      ".kn-help{text-align:center;font-size:.88rem;color:var(--muted);margin:10px 0 0}" +
      ".kn a[href^='tel:']{white-space:nowrap}" +
      ".kn-ticket{font-variant-numeric:tabular-nums;border:1px solid var(--line);border-radius:10px;padding:6px 16px;background:var(--surface);box-shadow:var(--shadow)}" +
      ".kn-line{display:flex;justify-content:space-between;gap:12px;padding:10px 0;border-bottom:1px dashed var(--line)}" +
      ".kn-line>span:last-child,.kn-line-r>span{white-space:nowrap}" +
      // Récapitulatif : quand / où / qui, chacun modifiable.
      ".kn-recap-info{margin:0 0 14px;background:var(--surface);border:1px solid var(--line);border-radius:10px;padding:4px 16px}" +
      ".kn-recap-row{display:grid;grid-template-columns:1fr auto;gap:2px 12px;padding:12px 0;border-bottom:1px solid var(--line)}" +
      ".kn-recap-row:last-child{border-bottom:0}" +
      ".kn-recap-row dt{grid-column:1/-1;font-size:.72rem;font-weight:600;letter-spacing:.14em;text-transform:uppercase;color:var(--rose-ink)}" +
      ".kn-recap-row dd{margin:0;display:flex;flex-direction:column;gap:2px;color:var(--navy)}" +
      ".kn-recap-row dd small{color:var(--muted);font-size:.86rem}" +
      ".kn-recap-edit{align-self:center;background:none;border:0;color:var(--ai);text-decoration:underline;font:inherit;font-size:.86rem;cursor:pointer;padding:8px 0 8px 8px}" +
      ".kn-promo{margin:14px 0 0}.kn-promo summary{cursor:pointer;color:var(--ai);font-size:.92rem;text-decoration:underline;padding:6px 0}" +
      ".kn-line-r{display:flex;flex-direction:column;align-items:flex-end;gap:4px}" +
      ".kn-total{border-bottom:0;border-top:2px solid var(--navy);color:var(--navy);font-weight:700;font-size:1.2rem;margin-top:4px;padding-top:12px}" +
      ".kn-ok{color:var(--ok)}" +
      // Calendrier mensuel. Un jour fermé est barré plutôt que simplement
      // pâle, pour rester lisible sans dépendre uniquement de la couleur.
      ".kn-month-nav{display:flex;align-items:center;justify-content:space-between;gap:8px;margin:4px 0 12px}" +
      ".kn-month-arrow{width:48px;height:48px;border:1px solid var(--line);border-radius:50%;background:var(--surface);color:var(--navy);font-size:1.5rem;line-height:1;cursor:pointer}" +
      ".kn-month-arrow:disabled{opacity:.35;cursor:default}" +
      ".kn-month-label{flex:1;text-align:center;font-family:'Playfair Display',Georgia,serif;font-weight:700;font-size:1.2rem;color:var(--navy)}" +
      ".kn-cal{display:grid;grid-template-columns:repeat(7,1fr);gap:4px;border:1px solid var(--line);border-radius:10px;padding:12px;background:var(--surface);box-shadow:var(--shadow)}" +
      ".kn-cal-wd{text-align:center;font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.06em;padding-bottom:4px}" +
      ".kn-cal-pad{min-height:44px}" +
      ".kn-cal-day{min-height:44px;border:0;border-radius:50%;background:transparent;color:var(--navy);font:inherit;font-weight:600;cursor:pointer}" +
      ".kn-cal-day:hover:not(.off):not(.on){background:var(--rose)}" +
      ".kn-cal-day.off{color:var(--muted);opacity:.55;text-decoration:line-through;cursor:default;font-weight:400}" +
      ".kn-cal-day.on{background:var(--navy);color:#fff}" +
      // Hauteur plafonnée + défilement interne : une journée chargée reste
      // scannable sans faire défiler toute la page.
      ".kn-slot-list{display:grid;grid-template-columns:repeat(auto-fill,minmax(96px,1fr));gap:8px;margin-top:10px;max-height:min(50vh,420px);overflow-y:auto;padding-right:2px}" +
      ".kn-slot-heading{grid-column:1/-1;font-size:.72rem;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.12em;margin:8px 0 2px}" +
      ".kn-slot-heading:first-child{margin-top:0}" +
      ".kn-slot{min-height:48px;border:1px solid var(--line);border-radius:999px;background:var(--surface);color:var(--navy);font:inherit;font-weight:600;cursor:pointer;font-variant-numeric:tabular-nums}" +
      ".kn-slot:hover:not(.on){border-color:var(--navy)}" +
      ".kn-slot.on{border-color:var(--navy);background:var(--navy);color:#fff}" +
      // Barre panier : fixe en bas du vrai viewport. --kn-vv-bottom
      // (setupViewportGuard()) compense la barre d'outils de Safari iOS.
      ".kn-quotebar-slot{position:fixed;left:0;right:0;bottom:var(--kn-vv-bottom,0px);z-index:20;padding:8px 16px max(10px,env(safe-area-inset-bottom));pointer-events:none}" +
      ".kn-quotebar-slot:empty{display:none}" +
      ".kn-quotebar{pointer-events:auto;width:100%;max-width:600px;margin:0 auto;display:flex;justify-content:space-between;align-items:center;min-height:58px;padding:0 22px;background:var(--navy);color:#fff;border:0;border-radius:999px;font:inherit;font-weight:600;cursor:pointer;box-shadow:0 8px 24px rgba(27,42,74,.28)}" +
      ".kn-quotebar-total{font-weight:700;font-size:1.15rem;font-variant-numeric:tabular-nums}" +
      ".kn-flash{position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:var(--navy-deep);color:#fff;padding:12px 20px;border-radius:999px;z-index:9999;box-shadow:var(--shadow);max-width:calc(100% - 32px);text-align:center}" +
      ".kn-done{text-align:center;padding:24px 0}.kn-done-mark{width:72px;height:72px;line-height:72px;border-radius:50%;background:var(--navy);color:var(--blush);font-size:2rem;margin:0 auto 18px;box-shadow:0 0 0 8px var(--rose)}" +
      ".kn-done p{margin:8px 0}" +
      "@media(prefers-reduced-motion:reduce){.kn *{scroll-behavior:auto!important;transition:none!important}}"
    );
  }
})();
