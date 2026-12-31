<?php

declare(strict_types=1);

namespace Keepnew\Invoice;

use Keepnew\Core\Database;
use Keepnew\Notification\AttachmentMailerInterface;
use Keepnew\Notification\MailerInterface;
use Keepnew\Support\Clock;

/**
 * Accountable (logiciel de comptabilité) n'a pas d'API publique : il importe
 * les factures de vente envoyées en PDF à son adresse d'import
 * (revenue@accountable.eu), depuis l'adresse de connexion du compte. Elles
 * arrivent dans « Revenus → Factures à valider ».
 *
 * Partent vers Accountable les factures marquées `to_accountable` à leur
 * émission (InvoiceService) : factures complètes et leurs notes de crédit,
 * quand l'envoi est activé dans Réglages → Comptabilité. Les tickets
 * simplifiés restent dans Keepnew (récap mensuel, TicketRecap).
 *
 * Un envoi raté est retenté par la tâche planifiée (5 essais au plus).
 */
final class AccountableBridge
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly Database $db,
        private readonly MailerInterface $mailer,
        private readonly InvoicePdf $pdf,
    ) {
    }

    /**
     * Envoie le PDF d'une facture à Accountable.
     *
     * @return array{ok: bool, message: string}
     */
    public function push(int $invoiceId): array
    {
        $invoice = $this->db->selectOne('SELECT * FROM invoices WHERE id = :id', ['id' => $invoiceId]);
        if ($invoice === null) {
            return ['ok' => false, 'message' => 'Facture introuvable.'];
        }
        if ($invoice['invoice_type'] === 'simplified') {
            return ['ok' => false, 'message' => 'Les tickets ne partent pas vers Accountable : ils sont dans le récap mensuel.'];
        }

        $to = $this->setting('accountable.address', 'revenue@accountable.eu');
        $from = $this->setting('accountable.from', 'info@keepnew.be');
        try {
            if (!$this->mailer instanceof AttachmentMailerInterface) {
                throw new \RuntimeException('le mode d\'envoi des e-mails ne sait pas joindre de fichier');
            }
            $file = $this->pdf->render($invoiceId);
            if ($file === null) {
                throw new \RuntimeException('PDF impossible à composer');
            }
            $isCredit = $invoice['invoice_type'] === 'credit_note';
            $what = ($isCredit ? 'Note de crédit ' : 'Facture ') . $invoice['number'];
            $subject = $what . ' - ' . (string) ($invoice['bill_name'] ?? '');
            $body = '<p>' . htmlspecialchars($what, ENT_QUOTES) . ' (' . htmlspecialchars((string) ($invoice['bill_name'] ?? ''), ENT_QUOTES)
                . ', ' . number_format((int) $invoice['total_cents'] / 100, 2, ',', ' ') . ' € TVAC), envoyée par Keepnew.</p>';
            $this->mailer->sendWithAttachments($to, $subject, $body, [$file], $from);
        } catch (\Throwable $e) {
            $this->db->run(
                'UPDATE invoices SET to_accountable = 1, accountable_error = :e, accountable_attempts = LEAST(accountable_attempts + 1, 255) WHERE id = :id',
                ['e' => mb_substr($e->getMessage(), 0, 250), 'id' => $invoiceId],
            );

            return ['ok' => false, 'message' => $e->getMessage()];
        }
        $this->db->run(
            'UPDATE invoices SET to_accountable = 1, accountable_sent_at = :at, accountable_error = NULL,
                    accountable_attempts = LEAST(accountable_attempts + 1, 255) WHERE id = :id',
            ['at' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'id' => $invoiceId],
        );

        return ['ok' => true, 'message' => 'envoyée à ' . $to];
    }

    /**
     * Facture qui vient d'être émise : elle part vers Accountable si elle y
     * est destinée. Renvoie la fin de phrase du message affiché (vide si la
     * facture ne va pas vers Accountable).
     *
     * @param array<string, mixed> $invoice
     */
    public function afterIssue(array $invoice): string
    {
        if ((int) ($invoice['to_accountable'] ?? 0) !== 1 || !empty($invoice['accountable_sent_at'])) {
            return '';
        }
        $result = $this->push((int) $invoice['id']);
        $next = '.';
        if ((int) ($invoice['client_via_accountable'] ?? 0) === 1) {
            $next = ' : validez-la et envoyez-la au client ' . (InvoiceService::needsPeppol($invoice) ? 'par Peppol ' : '') . 'depuis Accountable'
                . (($invoice['status'] ?? '') === 'paid' ? ' (elle est déjà payée : notez-le aussi là-bas).' : '.');
        }

        return $result['ok']
            ? ' Transmise à Accountable' . $next
            : ' Envoi à Accountable en échec (' . $result['message'] . ') : nouvel essai automatique.';
    }

    /**
     * Tâche planifiée : renvoie ce qui n'est pas encore parti.
     *
     * @return int nombre de factures transmises
     */
    public function pushPending(int $limit = 20): int
    {
        $rows = $this->db->select(
            'SELECT id FROM invoices
              WHERE to_accountable = 1 AND accountable_sent_at IS NULL AND accountable_attempts < ' . self::MAX_ATTEMPTS . '
              ORDER BY id LIMIT ' . max(1, $limit),
        );
        $sent = 0;
        foreach ($rows as $r) {
            if ($this->push((int) $r['id'])['ok']) {
                $sent++;
            }
        }

        return $sent;
    }

    private function setting(string $key, string $default): string
    {
        $v = trim((string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? ''));

        return $v !== '' ? $v : $default;
    }
}
