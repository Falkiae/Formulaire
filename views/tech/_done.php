<?php
/**
 * Résumé d'une clôture : coche, document parti ou préparé, paiement.
 *
 * @var string $doneTitle
 * @var array<string,mixed> $doc  InvoiceDispatcher::settle()
 * @var array<string,mixed>|null $payment
 * @var array{url:string, office:bool, phone:string, trace:string}|null $fix PaymentCorrection::techOffer()
 * @var callable $e
 */
use Keepnew\Tech\EndDocument;
use Keepnew\Tech\Ui;

$to = EndDocument::mask((string) ($doc['recipient'] ?? ''));
$ticketTail = match ((string) ($doc['status'] ?? '')) {
    'sent' => 'envoyé à ' . $to . '.',
    'queued' => 'part à ' . $to . ' dans quelques minutes.',
    'paused' => 'créé. Les envois aux clients sont en pause : le bureau l\'enverra.',
    'failed' => 'créé, mais l\'e-mail n\'est pas parti : le bureau le renverra.',
    default => 'créé, sans e-mail : le bureau l\'imprime ou l\'envoie plus tard.',
};
$docLine = match ((string) $doc['kind']) {
    'ticket' => 'Ticket ' . $doc['number'] . ' ' . $ticketTail,
    'draft' => 'Facture préparée : le bureau la vérifie puis l\'envoie au client.',
    'issued' => 'Facture ' . $doc['number'] . ' déjà envoyée par le bureau.',
    'later' => 'Le ticket ou la facture partira après le dernier rendez-vous de cette commande.',
    default => 'Rien à facturer.',
};
?>
<section class="tk-card tk-done">
    <i><?= Ui::icon('check', 34, 2.6) ?></i>
    <h2><?= $e($doneTitle) ?></h2>
    <p><?= $e($docLine) ?></p>
    <?php if ($payment !== null): ?><p class="tk-done-pay"><b><?= $e(Ui::eur((int) $payment['amount_cents'])) ?></b> · <?= $e((Ui::METHODS[$payment['method']] ?? $payment['method']) . ' · ' . ($payment['status'] === 'paid' ? 'payé' : 'pas encore payé')) ?></p><?php endif; ?>
    <?php if (($fix ?? null) !== null): ?>
        <?php if ($fix['trace'] !== ''): ?><p class="tk-muted"><?= $e($fix['trace']) ?></p><?php endif; ?>
        <?php if ($fix['office']): ?>
            <p class="tk-done-late">Une erreur dans le paiement ? Le lendemain, seul le bureau peut la corriger.</p>
            <?php if ($fix['phone'] !== ''): ?><a class="tk-btn" href="tel:<?= $e((string) preg_replace('/\(0\)|[^\d+]/', '', $fix['phone'])) ?>"><?= Ui::icon('phone') ?> Appeler le bureau</a><?php endif; ?>
        <?php else: ?>
            <a class="tk-btn" href="<?= $e($fix['url']) ?>"><?= Ui::icon('edit') ?> Corriger le paiement</a>
        <?php endif; ?>
    <?php endif; ?>
</section>
