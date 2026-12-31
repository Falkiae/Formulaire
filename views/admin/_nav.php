<?php
/**
 * Partial : menu latéral du back-office, filtré par rôle.
 * Inclus dans toutes les vues admin via include __DIR__ . '/_nav.php'
 * (ou dirname(__DIR__) . '/_nav.php' depuis les sous-dossiers).
 *
 * - Ordinateur (≥ 1024 px) : colonne bleu marine fixe à gauche. Le contenu
 *   de la page est décalé d'autant (body.kn-has-side).
 * - Téléphone / tablette : barre du haut avec le logo et un bouton menu ; le
 *   menu s'ouvre en tiroir par la gauche, au-dessus d'un voile.
 *
 * Quatre entrées principales (le travail de tous les jours), puis un groupe
 * « Configuration ». Les pages d'une rubrique s'affichent en onglets en haut
 * du contenu : toute vue incluant ce partial en hérite sans modification.
 *
 * Le rôle courant est lu dans la session ($_SESSION['user_role'], posé au
 * login). Chaque onglet déclare ses rôles (miroir de RoleMiddleware dans
 * routes.php) ; une rubrique n'apparaît que si au moins un onglet est permis.
 *
 * @var callable $e
 */
$_knPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$_knRole = $_SESSION['user_role'] ?? '';
$_knUser = trim((string) ($_SESSION['user_name'] ?? ''));

$_knOps = ['admin', 'dispatcher'];
$_knAll = ['admin', 'dispatcher', 'accountant'];

/** Icônes (traits 24×24), dessinées en currentColor. */
$_knIcons = [
    'home' => '<path d="M3 11l9-7 9 7M5 10v10h14V10"/>',
    'calendar' => '<path d="M4 6h16v14H4zM4 10h16M8 3v4M16 3v4"/>',
    'list' => '<path d="M9 6h11M9 12h11M9 18h11M4 6h.01M4 12h.01M4 18h.01"/>',
    'users' => '<path d="M15 19v-1a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v1M9 10a3 3 0 1 0 0-6 3 3 0 0 0 0 6M21 19v-1a4 4 0 0 0-3-3.9M15.5 4.2a3 3 0 0 1 0 5.6"/>',
    'tag' => '<path d="M20 12l-8 8-9-9V3h8zM7.5 7.5h.01"/>',
    'repeat' => '<path d="M17 2l4 4-4 4M3 11v-1a4 4 0 0 1 4-4h14M7 22l-4-4 4-4M21 13v1a4 4 0 0 1-4 4H3"/>',
    'team' => '<path d="M12 12a4 4 0 1 0 0-8 4 4 0 0 0 0 8M4 21v-1a6 6 0 0 1 6-6h4a6 6 0 0 1 6 6v1"/>',
    'euro' => '<path d="M17 6.5a6 6 0 1 0 0 11M4 10h9M4 14h9"/>',
    'sliders' => '<path d="M4 7h10M18 7h2M4 17h4M12 17h8M14 5v4M8 15v4"/>',
    'inbox' => '<path d="M3 13h5l2 3h4l2-3h5M5.5 5h13L21 13v6H3v-6z"/>',
    'rug' => '<path d="M6 4h12v16H6zM9 8h6v8H9zM3.5 6h2.5M3.5 10h2.5M3.5 14h2.5M3.5 18h2.5M18 6h2.5M18 10h2.5M18 14h2.5M18 18h2.5"/>',
];

/**
 * `match` est un préfixe d'URL servant à détecter la page courante, et c'est
 * le préfixe le PLUS LONG qui gagne : « /admin/formulaire/textes » l'emporte
 * sur « /admin/formulaire » quel que soit l'ordre d'affichage.
 * `also` rattache à la rubrique des pages sans onglet propre (la fiche d'une
 * prestation relève de « Prestations »).
 */
$_knSections = [
    'main' => [
        ['label' => 'Aujourd\'hui', 'icon' => 'home', 'children' => [
            ['label' => 'Aujourd\'hui', 'href' => '/admin/accueil', 'match' => '/admin/accueil', 'roles' => $_knOps],
        ]],
        ['label' => 'Planning', 'icon' => 'calendar', 'children' => [
            ['label' => 'Jour',    'href' => '/admin/dispatch',           'match' => '/admin/dispatch',           'roles' => $_knOps],
            ['label' => 'Semaine', 'href' => '/admin/calendrier/semaine', 'match' => '/admin/calendrier/semaine', 'roles' => $_knAll],
            ['label' => 'Mois',    'href' => '/admin/calendrier',         'match' => '/admin/calendrier',         'roles' => $_knAll],
        ]],
        ['label' => 'Prestations', 'icon' => 'list', 'badge' => 'prestations', 'also' => ['/admin/job', '/admin/serie/'], 'children' => [
            ['label' => 'Toutes les prestations', 'href' => '/admin/prestations',          'match' => '/admin/prestations',          'roles' => $_knAll],
            ['label' => 'Récurrents',             'href' => '/admin/series',               'match' => '/admin/serie',                'roles' => $_knAll],
            ['label' => 'Nouvelle prestation',    'href' => '/admin/prestations/nouvelle', 'match' => '/admin/prestations/nouvelle', 'roles' => $_knOps],
        ]],
        ['label' => 'Demandes', 'icon' => 'inbox', 'badge' => 'demandes', 'badge_title' => 'à traiter', 'also' => ['/admin/demande'], 'children' => [
            ['label' => 'Toutes les demandes', 'href' => '/admin/demandes',          'match' => '/admin/demandes',          'roles' => $_knOps],
            ['label' => 'Demande par téléphone', 'href' => '/admin/demandes/nouvelle', 'match' => '/admin/demandes/nouvelle', 'roles' => $_knOps],
        ]],
        ['label' => 'Tapis', 'icon' => 'rug', 'badge' => 'tapis', 'badge_title' => 'à faire', 'children' => [
            ['label' => 'Suivi',              'href' => '/admin/tapis',            'match' => '/admin/tapis',            'roles' => $_knOps],
            ['label' => 'Tournées et atelier', 'href' => '/admin/tapis/tournees',   'match' => '/admin/tapis/tournee',    'roles' => $_knOps],
            ['label' => 'Partenaire',         'href' => '/admin/tapis/partenaire', 'match' => '/admin/tapis/partenaire', 'roles' => $_knOps],
            ['label' => 'Réglages',           'href' => '/admin/tapis/reglages',   'match' => '/admin/tapis/reglages',   'roles' => ['admin']],
        ]],
        ['label' => 'Clients', 'icon' => 'users', 'children' => [
            ['label' => 'Tous les clients', 'href' => '/admin/clients',          'match' => '/admin/client',           'roles' => $_knAll],
            ['label' => 'Doublons',         'href' => '/admin/clients/doublons', 'match' => '/admin/clients/doublons', 'roles' => $_knOps],
            ['label' => 'Simulateur',       'href' => '/admin/simulateur',       'match' => '/admin/simulateur',       'roles' => $_knOps],
        ]],
        ['label' => 'Abonnements', 'icon' => 'repeat', 'also' => ['/admin/abonnement'], 'children' => [
            ['label' => 'Tous les abonnements', 'href' => '/admin/abonnements',         'match' => '/admin/abonnements',         'roles' => $_knAll],
            ['label' => 'Nouvel abonnement',    'href' => '/admin/abonnements/nouveau', 'match' => '/admin/abonnements/', 'roles' => $_knOps],
        ]],
    ],
    'config' => [
        ['label' => 'Services', 'icon' => 'tag', 'children' => [
            ['label' => 'Services',          'href' => '/admin/catalogue', 'match' => '/admin/catalogue', 'roles' => ['admin']],
            ['label' => 'Options et extras', 'href' => '/admin/extras',    'match' => '/admin/extras',    'roles' => ['admin']],
        ]],
        ['label' => 'Équipe et zones', 'icon' => 'team', 'children' => [
            ['label' => 'Techniciens', 'href' => '/admin/techniciens', 'match' => '/admin/technicien',  'roles' => $_knOps],
            ['label' => 'Pointages',   'href' => '/admin/pointages',   'match' => '/admin/pointages',   'roles' => $_knOps],
            ['label' => 'Trajets',     'href' => '/admin/trajets',     'match' => '/admin/trajets',     'roles' => ['admin']],
            ['label' => 'Statistiques', 'href' => '/admin/statistiques', 'match' => '/admin/statistiques', 'roles' => ['admin']],
            ['label' => 'Zones',       'href' => '/admin/zones',       'match' => '/admin/zones',       'roles' => ['admin']],
            ['label' => 'Ateliers',    'href' => '/admin/ateliers',    'match' => '/admin/ateliers',    'roles' => $_knOps],
            ['label' => 'Compétences', 'href' => '/admin/competences', 'match' => '/admin/competences', 'roles' => ['admin']],
        ]],
        ['label' => 'Finances', 'icon' => 'euro', 'children' => [
            ['label' => 'Factures', 'href' => '/admin/factures', 'match' => '/admin/factures', 'roles' => ['admin', 'accountant']],
            ['label' => 'Recettes', 'href' => '/admin/recettes', 'match' => '/admin/recettes', 'roles' => ['admin', 'accountant']],
            ['label' => 'Cash',     'href' => '/admin/cash',     'match' => '/admin/cash',     'roles' => ['admin', 'accountant']],
            ['label' => 'Chiffres', 'href' => '/admin/rapports', 'match' => '/admin/rapports', 'roles' => ['admin', 'accountant']],
            ['label' => 'Parcours', 'href' => '/admin/parcours', 'match' => '/admin/parcours', 'roles' => ['admin']],
        ]],
        // Trop de pages pour des onglets : la rubrique Réglages a son propre
        // menu, à gauche du contenu, rangé par thème (`group`).
        ['label' => 'Réglages', 'icon' => 'sliders', 'layout' => 'side', 'children' => [
            ['group' => 'Entreprise',  'label' => 'Coordonnées et paiement', 'href' => '/admin/reglages',             'match' => '/admin/reglages',             'roles' => ['admin']],
            ['group' => 'Entreprise',  'label' => 'Comptes et accès',        'href' => '/admin/utilisateurs',         'match' => '/admin/utilisateurs',         'roles' => ['admin']],
            ['group' => 'Réservation', 'label' => 'Réservation en ligne',    'href' => '/admin/reglages/reservation', 'match' => '/admin/reglages/reservation', 'roles' => ['admin']],
            ['group' => 'Réservation', 'label' => 'Formulaire',              'href' => '/admin/formulaire',           'match' => '/admin/formulaire',           'roles' => ['admin']],
            ['group' => 'Réservation', 'label' => 'Textes du formulaire',    'href' => '/admin/formulaire/textes',    'match' => '/admin/formulaire/textes',    'roles' => ['admin']],
            ['group' => 'Facturation', 'label' => 'Prix et TVA',             'href' => '/admin/reglages/prix',        'match' => '/admin/reglages/prix',        'roles' => ['admin']],
            ['group' => 'Facturation', 'label' => 'Codes promo',             'href' => '/admin/codes-promo',          'match' => '/admin/codes-promo',          'roles' => ['admin']],
            ['group' => 'Facturation', 'label' => 'Comptabilité',            'href' => '/admin/reglages/comptabilite', 'match' => '/admin/reglages/comptabilite', 'roles' => ['admin']],
            ['group' => 'Équipe',      'label' => 'Pointage',                'href' => '/admin/reglages/pointage',    'match' => '/admin/reglages/pointage',    'roles' => ['admin']],
            ['group' => 'Équipe',      'label' => 'Trajets',                 'href' => '/admin/reglages/trajets',     'match' => '/admin/reglages/trajets',     'roles' => ['admin']],
            ['group' => 'Messages',    'label' => 'Messages aux clients',    'href' => '/admin/notifications',        'match' => '/admin/notifications',        'roles' => ['admin']],
            ['group' => 'Messages',    'label' => 'Messages envoyés',        'href' => '/admin/messages-envoyes',     'match' => '/admin/messages-envoyes',     'roles' => ['admin']],
            // Le temps du passage à la nouvelle plateforme : l'entrée disparaît quand tout est envoyé.
            ...(empty($_SESSION['launch_done']) || $_knPath === '/admin/lancement'
                ? [['group' => 'Messages', 'label' => 'Lancement',          'href' => '/admin/lancement',            'match' => '/admin/lancement',            'roles' => ['admin']]] : []),
            ['group' => 'Messages',    'label' => 'Apparence des e-mails',   'href' => '/admin/notifications/apparence', 'match' => '/admin/notifications/apparence', 'roles' => ['admin']],
            ['group' => 'Messages',    'label' => 'Brevo',                   'href' => '/admin/brevo',                'match' => '/admin/brevo',                'roles' => ['admin']],
            ['group' => '',            'label' => 'Diagnostic technique',    'href' => '/admin/diagnostic',           'match' => '/admin/diagnostic',           'roles' => ['admin']],
        ]],
    ],
];

// --- Filtrage par rôle : une rubrique sans onglet permis disparaît.
$_knMenu = [];
foreach ($_knSections as $_sec => $_items) {
    foreach ($_items as $_g) {
        $_children = array_values(array_filter(
            $_g['children'],
            static fn (array $c): bool => $_knRole === '' || in_array($_knRole, $c['roles'], true),
        ));
        if ($_children !== []) {
            $_g['children'] = $_children;
            $_g['section'] = $_sec;
            $_knMenu[] = $_g;
        }
    }
}

// --- Page courante : préfixe le plus long, parmi les seuls onglets visibles.
$_knActiveGroup = null;
$_knActiveChild = null;
$_knBest = 0;
foreach ($_knMenu as $_i => $_g) {
    foreach ($_g['children'] as $_c) {
        $_len = strlen($_c['match']);
        if ($_len > $_knBest && str_starts_with($_knPath, $_c['match'])) {
            $_knBest = $_len;
            $_knActiveGroup = $_i;
            $_knActiveChild = $_c['match'];
        }
    }
    foreach ($_g['also'] ?? [] as $_m) {
        $_len = strlen($_m);
        if ($_len > $_knBest && str_starts_with($_knPath, $_m)) {
            $_knBest = $_len;
            $_knActiveGroup = $_i;
            $_knActiveChild = null; // rattachée à la rubrique, sans onglet propre
        }
    }
}

$_knHome = $_knMenu[0]['children'][0]['href'] ?? '/admin/connexion';
$_knCanCreate = $_knRole === '' || in_array($_knRole, $_knOps, true);
$_knRoleLabel = ['admin' => 'Administrateur', 'dispatcher' => 'Planification', 'accountant' => 'Comptabilité'][$_knRole] ?? '';

// Les onglets n'ont de sens qu'à partir de deux pages dans la rubrique.
$_knSub = $_knActiveGroup !== null ? $_knMenu[$_knActiveGroup]['children'] : [];
// Une page plein écran (éditeur) peut s'en passer : $_knNoSub = true avant l'include.
$_knShowSub = count($_knSub) > 1 && empty($_knNoSub);

/**
 * Cibles contextuelles (optionnel). Une vue peut, AVANT d'inclure ce partial,
 * définir $_knTabLinks = [match => href] pour que ses onglets conservent le
 * contexte courant (passer de la semaine au mois en gardant la période et
 * les filtres). L'onglet actif pointe vers l'URL courante.
 */
$_knTabLinks = $_knTabLinks ?? [];

$_knIcon = static fn (string $name, int $size = 20): string =>
    '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . ($_knIcons[$name] ?? '') . '</svg>';

// La cloche : le chiffre de la page précédente, mis à jour aussitôt par push.js.
$_knBell = in_array($_knRole, [...$_knOps, 'accountant'], true);
$bellCount = $_SESSION['cloche'] ?? null;
$bellHref = '/mes-notifications/cloche?depuis=bureau';
?>
<?php if ($_knBell): ?><link rel="stylesheet" href="/assets/cloche.css"><?php endif; ?>
<div class="kn-topbar<?= $_knBell ? ' has-bell' : '' ?>">
    <button type="button" class="kn-topbar-btn" id="kn-side-open" aria-controls="kn-side" aria-expanded="false">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 7h16M4 12h16M4 17h16"/></svg>
        <span class="kn-visually-hidden">Ouvrir le menu</span>
    </button>
    <a href="<?= $e($_knHome) ?>" class="kn-topbar-logo"><img src="/assets/logo-blanc.png" alt="Keepnew, accueil" width="124" height="30"></a>
    <?php if ($_knBell) { include dirname(__DIR__) . '/push/_bell.php'; } ?>
    <?php if ($_knCanCreate): ?>
        <a href="/admin/prestations/nouvelle" class="kn-topbar-btn" title="Nouvelle prestation">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            <span class="kn-visually-hidden">Nouvelle prestation</span>
        </a>
    <?php else: ?>
        <span class="kn-topbar-spacer" aria-hidden="true"></span>
    <?php endif; ?>
</div>

<div class="kn-side-veil" id="kn-side-veil" hidden></div>

<nav class="kn-side" id="kn-side" aria-label="Navigation principale">
    <div class="kn-side-head">
        <a href="<?= $e($_knHome) ?>" class="kn-side-logo"><img src="/assets/logo-blanc.png" alt="Keepnew, accueil" width="140" height="33"></a>
        <?php if ($_knBell) { include dirname(__DIR__) . '/push/_bell.php'; } ?>
        <button type="button" class="kn-side-close" id="kn-side-close" aria-label="Fermer le menu">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>
        </button>
    </div>

    <form class="kn-side-search" action="/admin/prestations" method="get" role="search">
        <label for="kn-side-q" class="kn-visually-hidden">Rechercher une prestation ou un client</label>
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
        <input type="search" id="kn-side-q" name="q" placeholder="Rechercher…" autocomplete="off"
               value="<?= $e($_knPath === '/admin/prestations' ? (string) ($_GET['q'] ?? '') : '') ?>">
        <kbd aria-hidden="true">/</kbd>
    </form>

    <?php if ($_knCanCreate): ?>
        <a href="/admin/prestations/nouvelle" class="kn-side-new">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            Nouvelle prestation
        </a>
    <?php endif; ?>

    <?php foreach (['main' => '', 'config' => 'Configuration'] as $_sec => $_title): ?>
        <?php $_items = array_filter($_knMenu, static fn (array $g): bool => $g['section'] === $_sec); ?>
        <?php if ($_items === []) { continue; } ?>
        <div class="kn-side-group">
            <?php if ($_title !== ''): ?><span class="kn-side-title"><?= $e($_title) ?></span><?php endif; ?>
            <?php foreach ($_items as $_i => $_g): ?>
                <a href="<?= $e($_g['children'][0]['href']) ?>" class="kn-side-link"<?= $_i === $_knActiveGroup ? ' aria-current="page"' : '' ?>>
                    <?= $_knIcon($_g['icon']) ?>
                    <span class="kn-side-label"><?= $e($_g['label']) ?></span>
                    <?php if (isset($_g['badge'])): ?>
                        <span class="kn-side-badge" data-kn-count="<?= $e($_g['badge']) ?>" data-kn-title="<?= $e($_g['badge_title'] ?? 'à planifier') ?>" hidden></span>
                    <?php endif; ?>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>

    <?php if ($_knMine = !empty($_SESSION['user_is_tech'])): ?>
        <a class="kn-side-mine" href="/tech"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><?= $_knIcons['list'] ?></svg><span>Ma journée</span><span aria-hidden="true">›</span></a>
    <?php endif; ?>
    <div class="kn-side-user<?= $_knMine ? ' has-mine' : '' ?>">
        <?php $_knMe = $_knBell ? 'a' : 'span'; // « Mes notifications » ?>
        <<?= $_knMe ?> class="kn-side-me"<?= $_knMe === 'a' ? ' href="/admin/mes-notifications" title="Mes notifications"' : '' ?>>
            <span class="kn-side-avatar" aria-hidden="true"><?= $e(mb_strtoupper(mb_substr($_knUser !== '' ? $_knUser : '?', 0, 1))) ?></span>
            <span class="kn-side-who">
                <span class="kn-side-name"><?= $e($_knUser !== '' ? explode(' ', $_knUser)[0] : 'Connecté') ?></span>
                <?php if ($_knRoleLabel !== ''): ?><span class="kn-side-role"><?= $e($_knRoleLabel) ?></span><?php endif; ?>
            </span>
        </<?= $_knMe ?>>
        <a href="/admin/deconnexion" class="kn-side-quit">Quitter</a>
    </div>
</nav>

<?php if ($_knShowSub && ($_knMenu[$_knActiveGroup]['layout'] ?? '') === 'side'): ?>
    <?php
    // Menu propre à la rubrique : colonne à gauche du contenu sur grand écran,
    // liste dépliable sous la barre du haut ailleurs. Les pages sont rangées
    // par thème ; une page sans thème (Diagnostic) se place à part, en bas.
    $_knGrouped = [];
    foreach ($_knSub as $_c) { $_knGrouped[$_c['group'] ?? ''][] = $_c; }
    $_knApart = $_knGrouped[''] ?? [];
    unset($_knGrouped['']);
    $_knCurLabel = $_knMenu[$_knActiveGroup]['label'];
    foreach ($_knSub as $_c) { if ($_c['match'] === $_knActiveChild) { $_knCurLabel = $_c['label']; } }
    $_knSetLinks = static function (array $list) use ($e, $_knActiveChild): string {
        $out = '';
        foreach ($list as $_c) {
            $out .= '<a href="' . $e($_c['href']) . '"' . ($_c['match'] === $_knActiveChild ? ' aria-current="page"' : '') . '>' . $e($_c['label']) . '</a>';
        }
        return $out;
    };
    $_knSetBody = '';
    foreach ($_knGrouped as $_t => $_list) {
        $_knSetBody .= '<div class="kn-setnav-group"><span class="kn-setnav-title">' . $e($_t) . '</span>' . $_knSetLinks($_list) . '</div>';
    }
    if ($_knApart !== []) { $_knSetBody .= '<div class="kn-setnav-group kn-setnav-apart">' . $_knSetLinks($_knApart) . '</div>'; }
    ?>
    <nav class="kn-setnav" aria-label="<?= $e($_knMenu[$_knActiveGroup]['label']) ?>">
        <span class="kn-setnav-head"><?= $e($_knMenu[$_knActiveGroup]['label']) ?></span>
        <?= $_knSetBody ?>
    </nav>
    <details class="kn-setnav-m">
        <summary>
            <span class="kn-setnav-m-sec"><?= $e($_knMenu[$_knActiveGroup]['label']) ?></span>
            <span class="kn-setnav-m-cur"><?= $e($_knCurLabel) ?></span>
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>
        </summary>
        <div class="kn-setnav-m-list"><?= $_knSetBody ?></div>
    </details>
    <script>document.body.classList.add('kn-has-setnav');</script>
<?php elseif ($_knShowSub): ?>
    <nav class="kn-subnav" aria-label="<?= $e($_knMenu[$_knActiveGroup]['label']) ?>">
        <div class="kn-subnav-inner">
            <?php foreach ($_knSub as $_c): ?>
                <?php
                $_isActive = $_c['match'] === $_knActiveChild;
                $_href = $_isActive ? $_knPath . (($_q = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_QUERY)) ? '?' . $_q : '')
                    : ($_knTabLinks[$_c['match']] ?? $_c['href']);
                ?>
                <a href="<?= $e($_href) ?>"<?= $_isActive ? ' aria-current="page"' : '' ?>><?= $e($_c['label']) ?></a>
            <?php endforeach; ?>
        </div>
    </nav>
<?php endif; ?>

<script>
(function () {
    document.body.classList.add('kn-has-side');
    var side = document.getElementById('kn-side');
    var veil = document.getElementById('kn-side-veil');
    var openBtn = document.getElementById('kn-side-open');
    var closeBtn = document.getElementById('kn-side-close');
    if (!side || !openBtn) return;

    function setOpen(open) {
        side.classList.toggle('is-open', open);
        veil.hidden = !open;
        openBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        document.documentElement.classList.toggle('kn-side-locked', open);
        if (open) { closeBtn.focus(); } else if (side.contains(document.activeElement)) { openBtn.focus(); }
    }
    openBtn.addEventListener('click', function () { setOpen(true); });
    closeBtn.addEventListener('click', function () { setOpen(false); });
    veil.addEventListener('click', function () { setOpen(false); });
    document.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape' && side.classList.contains('is-open')) { setOpen(false); return; }
        // « / » place le curseur dans la recherche, sauf pendant une saisie.
        var t = ev.target;
        var typing = t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName));
        if (ev.key === '/' && !typing && !ev.ctrlKey && !ev.metaKey && !ev.altKey) {
            ev.preventDefault();
            if (window.matchMedia('(max-width: 1023px)').matches) setOpen(true);
            document.getElementById('kn-side-q').focus();
        }
    });

    // Pastilles (« 13 à planifier ») : chargées après la page, sans la ralentir.
    // Le même appel dit aussi si les envois aux clients sont en pause : un
    // bandeau le rappelle alors en haut de chaque page.
    var badges = side.querySelectorAll('[data-kn-count]');
    if (window.fetch) {
        fetch('/admin/nav-compteurs', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (data) {
                if (!data) return;
                if (data.mode_test !== null && data.mode_test !== undefined && !document.querySelector('.kn-pause-band') && !document.getElementById('envois')) {
                    // Mode test : prioritaire sur le bandeau « en pause » (qu'il inclut).
                    var tb = document.createElement('a');
                    tb.className = 'kn-pause-band kn-test-band';
                    tb.href = '/admin/notifications#mode-test';
                    var who = document.createElement('b');
                    who.textContent = data.mode_test || 'adresse manquante';
                    tb.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M9 3h6M10 3v6L4.5 19a1.5 1.5 0 0 0 1.3 2h12.4a1.5 1.5 0 0 0 1.3-2L14 9V3"/></svg>'
                        + '<span><b>Mode test.</b> Aucun message ne part vers les clients : les e-mails arrivent chez </span><span class="kn-pause-band-go">Réglages</span>';
                    tb.children[1].appendChild(who);
                    tb.children[1].appendChild(document.createTextNode(', aucun SMS.'));
                    var m = document.querySelector('main');
                    if (m) m.insertBefore(tb, m.firstChild); else document.body.appendChild(tb);
                }
                if (data.envois_en_pause && !document.querySelector('.kn-pause-band') && !document.getElementById('envois')) {
                    var band = document.createElement('a');
                    band.className = 'kn-pause-band';
                    band.href = '/admin/notifications#envois';
                    band.innerHTML = '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M9 6v12M15 6v12"/></svg>'
                        + '<span><b>Envois aux clients en pause.</b> Rappels, relances et Brevo ne partent pas.</span><span class="kn-pause-band-go">Réactiver</span>';
                    var main = document.querySelector('main');
                    if (main) main.insertBefore(band, main.firstChild); else document.body.appendChild(band);
                }
                badges.forEach(function (b) {
                    var n = parseInt(data[b.getAttribute('data-kn-count')], 10) || 0;
                    if (n > 0) {
                        b.textContent = n > 99 ? '99+' : String(n);
                        b.setAttribute('title', n + ' ' + (b.getAttribute('data-kn-title') || 'à planifier'));
                        b.hidden = false;
                    }
                });
            })
            .catch(function () {});
    }
})();
</script>
<?php if ($_knBell): ?><script src="/assets/push.js" defer></script><?php endif; ?>
<script src="/assets/admin-ask.js" defer></script>
<?php
// Après une suppression, on atterrit sur une liste : le message s'affiche en
// haut de n'importe quelle page.
foreach (['erase_ok' => 'kn-alert-ok', 'erase_error' => 'kn-alert-error'] as $_knKey => $_knClass):
    if (!empty($_SESSION['_flash_' . $_knKey])): ?>
<template data-kn-told="<?= $_knClass ?>"><?= $e((string) $_SESSION['_flash_' . $_knKey]) ?></template>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var t = document.querySelector('template[data-kn-told]'), m = document.querySelector('main');
    if (!t || !m) return;
    var p = document.createElement('p');
    p.className = 'kn-alert ' + t.getAttribute('data-kn-told');
    p.setAttribute('role', 'status');
    p.textContent = t.content.textContent;
    m.insertBefore(p, m.firstChild);
    t.remove();
});
</script>
<?php   unset($_SESSION['_flash_' . $_knKey]);
    endif;
endforeach; ?>
