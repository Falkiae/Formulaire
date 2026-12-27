<?php
/**
 * Fenêtres du suivi du cash : noter un mouvement, compter la caisse, fond de
 * base. $_who : la caisse ouverte (null sur la page du mois). $back : retour.
 *
 * @var array<string,mixed> $data
 * @var callable $e
 */
use Keepnew\Cash\CashService;

$_types = [
    'bank' => ['Déposé en banque', 'l\'argent part sur le compte Keepnew'],
    'handover' => ['Remis au bureau', 'l\'argent passe dans la caisse du bureau'],
    'float' => ['Fond de base donné', 'la monnaie que l\'ouvrier garde sur lui, prise dans la caisse du bureau'],
    'expense' => ['Dépense payée en cash', 'parking, produit, carburant…'],
    'correction' => ['Correction', 'avec une note'],
];
$_slug = $_who === 0 ? 'bureau' : (string) (int) $_who;
?>
<dialog class="kn-cash-dialog" id="kn-cash-add" aria-labelledby="kn-cash-add-t">
    <form method="post" action="/admin/cash/mouvement" enctype="multipart/form-data">
        <?= $data['csrf'] ?>
        <input type="hidden" name="back" value="<?= $e($back) ?>">
        <header><h2 id="kn-cash-add-t">Noter un mouvement</h2><button type="button" data-cash-close aria-label="Fermer">×</button></header>
        <div class="kn-cash-body">
            <fieldset class="kn-cash-types">
                <legend class="kn-sr">Type de mouvement</legend>
                <?php foreach ($_types as $_k => [$_t, $_s]): ?>
                    <label><input type="radio" name="kind" value="<?= $e($_k) ?>"<?= $_k === 'bank' ? ' checked' : '' ?>><span><b><?= $e($_t) ?></b><small><?= $e($_s) ?></small></span></label>
                <?php endforeach; ?>
            </fieldset>
            <div class="kn-cash-2">
                <label class="kn-cash-field"><span>Qui ?</span>
                    <select name="who">
                        <?php foreach ($data['balances'] as $_id => $_b): if ($_id === 0) { continue; } ?>
                            <option value="<?= (int) $_id ?>"<?= $_who === $_id ? ' selected' : '' ?>><?= $e($_b['first']) ?></option>
                        <?php endforeach; ?>
                        <option value="0"<?= $_who === 0 ? ' selected' : '' ?>>Le bureau</option>
                    </select>
                </label>
                <label class="kn-cash-field"><span>Date</span><input type="date" name="date" value="<?= $e($data['today']) ?>" max="<?= $e($data['today']) ?>" required></label>
            </div>
            <fieldset class="kn-cash-sens" hidden>
                <legend>La correction</legend>
                <label><input type="radio" name="sens" value="moins" checked> retire de l'argent</label>
                <label><input type="radio" name="sens" value="plus"> ajoute de l'argent</label>
            </fieldset>
            <label class="kn-cash-field"><span>Montant en euros</span><input type="text" inputmode="decimal" name="amount" required autocomplete="off"></label>
            <button type="button" class="kn-cash-link" data-cash-all hidden></button>
            <div class="kn-cash-2">
                <label class="kn-cash-field"><span data-cash-note>Note (facultatif)</span><input type="text" name="note" maxlength="250"></label>
                <label class="kn-cash-field"><span>Justificatif (facultatif)</span><input type="file" name="receipt" accept="image/jpeg,image/png,image/webp"></label>
            </div>
            <p class="kn-cash-flow" data-cash-flow aria-live="polite"></p>
        </div>
        <footer><button type="button" class="kn-btn kn-btn-ghost" data-cash-close>Annuler</button><button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button></footer>
    </form>
</dialog>

<?php if ($_who !== null): $_b = $data['balances'][$_who]; ?>
<dialog class="kn-cash-dialog is-small" id="kn-cash-count" aria-labelledby="kn-cash-count-t">
    <form method="post" action="/admin/cash/<?= $_slug ?>/compter">
        <?= $data['csrf'] ?>
        <input type="hidden" name="back" value="<?= $e($back) ?>">
        <header><h2 id="kn-cash-count-t">Compter la caisse</h2><button type="button" data-cash-close aria-label="Fermer">×</button></header>
        <div class="kn-cash-body">
            <p class="kn-muted">Comptez les billets et les pièces<?= $_who === 0 ? '' : ' avec ' . $e($_b['first']) ?>, fond de base compris. Si le montant est différent, l'écart est noté et le solde est corrigé.</p>
            <p class="kn-cash-line"><span>Il devrait y avoir</span><b><?= $e(CashService::eur($_b['balance'])) ?></b></p>
            <label class="kn-cash-field"><span>Compté, en euros</span><input type="text" inputmode="decimal" name="amount" required autocomplete="off" data-cash-counted="<?= (int) $_b['balance'] ?>"></label>
            <p class="kn-cash-flow" data-cash-gap aria-live="polite"></p>
            <label class="kn-cash-field"><span>Note (facultatif)</span><input type="text" name="note" maxlength="150"></label>
        </div>
        <footer><button type="button" class="kn-btn kn-btn-ghost" data-cash-close>Annuler</button><button type="submit" class="kn-btn kn-btn-primary">Valider</button></footer>
    </form>
</dialog>
<?php if ($_who !== 0): ?>
<dialog class="kn-cash-dialog is-small" id="kn-cash-float" aria-labelledby="kn-cash-float-t">
    <form method="post" action="/admin/cash/<?= $_slug ?>/fond">
        <?= $data['csrf'] ?>
        <input type="hidden" name="back" value="<?= $e($back) ?>">
        <header><h2 id="kn-cash-float-t">Modifier le fond de base</h2><button type="button" data-cash-close aria-label="Fermer">×</button></header>
        <div class="kn-cash-body">
            <p class="kn-muted">Change seulement ce que <?= $e($_b['first']) ?> doit garder : aucun argent ne bouge. Si vous lui donnez de la monnaie, notez plutôt « Fond de base donné ».</p>
            <label class="kn-cash-field"><span>Fond de base, en euros</span><input type="text" inputmode="decimal" name="amount" value="<?= $e(number_format($_b['float'] / 100, 2, ',', '')) ?>" required autocomplete="off"></label>
        </div>
        <footer><button type="button" class="kn-btn kn-btn-ghost" data-cash-close>Annuler</button><button type="submit" class="kn-btn kn-btn-primary">Enregistrer</button></footer>
    </form>
</dialog>
<?php endif; endif; ?>
<script>
(function () {
    var holders = <?= json_encode(array_map(static fn (array $b): array => ['n' => $b['first'], 'b' => $b['balance'], 'd' => $b['due']], $data['balances']), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_FORCE_OBJECT) ?>;
    var eur = function (c) {
        var s = (Math.abs(c) / 100).toFixed(2).replace('.', ',').replace(',00', '').replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
        return (c < 0 ? '− ' : '') + s + ' €';
    };
    var cents = function (v) {
        v = String(v).replace(/[\s€]/g, '').replace(',', '.');
        return /^\d{1,7}(\.\d{1,2})?$/.test(v) ? Math.round(parseFloat(v) * 100) : null;
    };
    document.querySelectorAll('[data-cash-open]').forEach(function (b) {
        b.addEventListener('click', function () { document.getElementById(b.dataset.cashOpen).showModal(); });
    });
    document.querySelectorAll('[data-cash-close]').forEach(function (b) {
        b.addEventListener('click', function () { b.closest('dialog').close(); });
    });
    document.querySelectorAll('.kn-cash-dialog form').forEach(function (f) {
        f.addEventListener('submit', function () { f.querySelector('[type=submit]').disabled = true; });
    });

    var f = document.querySelector('#kn-cash-add form');
    var flow = f.querySelector('[data-cash-flow]'), all = f.querySelector('[data-cash-all]');
    var office = f.who.querySelector('option[value="0"]'), sens = f.querySelector('.kn-cash-sens');
    var sync = function () {
        var kind = f.kind.value, needsTech = kind === 'handover' || kind === 'float';
        office.disabled = needsTech;
        if (needsTech && f.who.value === '0') { f.who.selectedIndex = 0; }
        var h = holders[f.who.value];
        sens.hidden = kind !== 'correction';
        f.querySelector('[data-cash-note]').textContent = kind === 'correction' ? 'Note (obligatoire)' : 'Note (facultatif)';
        f.note.required = kind === 'correction';
        all.hidden = !((kind === 'bank' || kind === 'handover') && h && h.d > 0);
        if (!all.hidden) { all.textContent = 'Tout ce qui est à remettre : ' + eur(h.d); all.dataset.cents = h.d; }
        var a = cents(f.amount.value);
        if (!h || a === null) { flow.textContent = h ? (f.who.value === '0' ? 'Caisse du bureau : ' : 'Cash de ' + h.n + ' : ') + eur(h.b) : ''; return; }
        var plus = kind === 'float' || (kind === 'correction' && f.sens.value === 'plus');
        flow.textContent = (f.who.value === '0' ? 'Caisse du bureau : ' : 'Cash de ' + h.n + ' : ') + eur(h.b) + ' → ' + eur(h.b + (plus ? a : -a));
    };
    f.addEventListener('input', sync);
    f.addEventListener('change', sync);
    all.addEventListener('click', function () { f.amount.value = (all.dataset.cents / 100).toFixed(2).replace('.', ','); sync(); });
    sync();

    var counted = document.querySelector('[data-cash-counted]');
    if (counted) {
        counted.addEventListener('input', function () {
            var a = cents(counted.value), out = document.querySelector('[data-cash-gap]');
            if (a === null) { out.textContent = ''; return; }
            var gap = a - Number(counted.dataset.cashCounted);
            out.textContent = gap === 0 ? 'C\'est juste.' : 'Écart : ' + (gap > 0 ? '+ ' : '') + eur(gap) + '. Il sera noté comme « Correction ».';
        });
    }
})();
</script>
