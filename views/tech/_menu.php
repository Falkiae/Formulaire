<?php
/**
 * Menu du compte (rond avec les initiales), en haut à droite.
 *
 * @var array{tech:array<string,mixed>, role:string, cash:bool} $data
 * @var callable $e
 */
use Keepnew\Support\TechColor;
use Keepnew\Tech\AgendaService;
use Keepnew\Tech\Ui;

$menuFirst = trim((string) ($data['tech']['first_name'] ?? ''));
$menuLast = trim((string) ($data['tech']['last_name'] ?? ''));
$menuBoss = AgendaService::isManager((string) $data['role']);
?>
<details class="tk-menu">
    <summary class="tk-avatar" aria-label="Mon compte"><?= $e(TechColor::initials($menuFirst, $menuLast) ?: '?') ?></summary>
    <div class="tk-menu-pop">
        <span><b><?= $e(trim($menuFirst . ' ' . $menuLast)) ?></b><?= $menuBoss ? $data['role'] === 'admin' ? 'Administrateur' : 'Planification' : 'Technicien' ?></span>
        <?php if ($menuBoss): ?><a class="is-main" href="/admin/accueil"><?= Ui::icon('building', 20) ?> Passer au bureau</a><?php endif; ?>
        <?php if (!empty($data['push'])): ?><a href="/tech/notifications"><?= Ui::icon('bell', 20) ?> Mes notifications</a><?php endif; ?>
        <?php if ($data['cash']): ?><a href="/tech/cash"><?= Ui::icon('cash', 20) ?> Mon cash</a><?php endif; ?>
        <button type="button" data-refresh-now><?= Ui::icon('refresh', 20) ?> Actualiser</button>
        <a href="/admin/deconnexion"><?= Ui::icon('out', 20) ?> Se déconnecter</a>
    </div>
</details>
