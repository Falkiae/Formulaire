<?php
/**
 * Partial : « Qui a l'argent ? », montré seulement quand « Cash » est choisi
 * dans le même formulaire (CSS :has, voir .kn-cash-holder).
 *
 * @var array{choices: array<int, string>, selected: ?int} $_cash
 */
if ($_cash['choices'] !== []): ?>
    <label class="kn-cash-holder">
        <span>Qui a l'argent ?</span>
        <select name="cash_holder">
            <?php foreach ($_cash['choices'] as $_id => $_label): ?>
                <option value="<?= (int) $_id ?>"<?= $_id === (int) ($_cash['selected'] ?? 0) ? ' selected' : '' ?>><?= htmlspecialchars($_label, ENT_QUOTES, 'UTF-8') ?></option>
            <?php endforeach; ?>
        </select>
    </label>
<?php endif;
