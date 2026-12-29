<?php
/**
 * Fin commune des fenêtres tapis : Annuler et le bouton qui enregistre.
 *
 * @var array<string,mixed> $data
 * @var string $_go  texte du bouton (HTML)
 * @var bool|null $_danger
 * @var string|null $_keep  texte du bouton qui ferme
 * @var callable $e
 */
?>
        </div>
        <footer>
            <a class="kn-btn kn-btn-ghost" href="<?= $e($data['page']) ?>" data-ask-close><?= $e($_keep ?? 'Annuler') ?></a>
            <button type="submit" class="kn-btn kn-ask-go<?= empty($_danger) ? ' is-plain' : '' ?>"><?= $_go ?></button>
        </footer>
    </form>
</<?= $_tag ?>>
