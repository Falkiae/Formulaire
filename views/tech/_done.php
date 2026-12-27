<?php
/**
 * Résumé d'une clôture : coche, document parti ou préparé, paiement.
 *
 * @var string $doneTitle
 * @var array<string,mixed> $doc  InvoiceDispatcher::settle()
 * @var array<string,mixed>|null $payment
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
    <?php if ($payment !== null): ?><p class="tk-muted"><?= $e(Ui::eur((int) $payment['amount_cents']) . ' · ' . (Ui::METHODS[$payment['method']] ?? $payment['method']) . ' · ' . ($payment['status'] === 'paid' ? 'payé' : 'pas encore payé')) ?></p><?php endif; ?>
</section>
