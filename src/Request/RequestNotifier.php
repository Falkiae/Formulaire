<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Notification\EmailLayout;
use Keepnew\Notification\EntityNotifier;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;

/**
 * Contexte des e-mails d'une demande : accusé de réception, devis (PDF
 * joint), relances, devis accepté.
 */
final class RequestNotifier implements EntityNotifier
{
    public function __construct(
        private readonly RequestService $requests,
        private readonly QuoteService $quotes,
        private readonly QuotePdf $pdf,
    ) {
    }

    public function context(int $id, string $eventKey): ?array
    {
        $r = $this->requests->find($id);
        if ($r === null) {
            return null;
        }
        $q = $this->quoteFor($id, $eventKey);
        $place = RequestService::place($r);
        $nextStep = match ((string) $r['kind']) {
            'terrace' => 'Nous vous appelons sous 2 jours ouvrables pour fixer la date ensemble.',
            'callback' => 'Nous vous rappelons sous 2 jours ouvrables.',
            'message' => 'Nous vous répondons au plus vite, en général sous 2 jours ouvrables.',
            default => 'Nous préparons votre devis et vous l\'envoyons sous 48 h.',
        };
        $quote = [
            'number' => (string) ($q['number'] ?? ''),
            'total' => $q !== null ? Money::format((int) $q['total_cents']) : '',
            'valid_until' => $q !== null && $q['valid_until'] !== null ? DateFmt::eu($q['valid_until']) : '',
            'note' => trim((string) ($q['note'] ?? '')),
            'url' => $q !== null && $q['status'] !== 'draft' ? $this->pdf->acceptUrl($q) : '',
        ];

        return [
            '_customer_id' => (int) $r['customer_id'],
            '_unsubscribed' => false,
            '_request_id' => $id,
            '_request_status' => (string) $r['status'],
            '_quote_id' => $q !== null ? (int) $q['id'] : null,
            '_quote_status' => $q['status'] ?? null,
            '_quote_question' => $q !== null && $q['question_at'] !== null,
            '_overline' => $this->overline($eventKey),
            '_parts' => $this->parts($eventKey, $r, $quote, $place),
            'customer' => [
                'first_name' => (string) ($r['first_name'] ?: ($r['company_name'] ?: '')),
                'last_name' => (string) $r['last_name'],
                'email' => (string) $r['email'],
                'phone' => (string) $r['phone'],
                'company' => (string) ($r['company_name'] ?? ''),
                'unsubscribe_url' => '',
                'stop_link' => '',
            ],
            'request' => [
                'title' => (string) $r['title'],
                'kind' => (string) $r['kind'],
                'place' => $place,
                'next_step' => $nextStep,
                'estimate' => (int) ($r['estimate_cents'] ?? 0) > 0 ? Money::format((int) $r['estimate_cents']) : '',
            ],
            'quote' => $quote,
            'reply' => ['body' => (string) ($r['last_reply'] ?? '')],
            'booking' => ['reference' => '', 'total' => $quote['total'], 'manage_url' => $quote['url'], 'short_link' => ''],
        ];
    }

    public function staleReason(string $eventKey, array $context): ?string
    {
        $status = $context['_quote_status'];
        switch ($eventKey) {
            case 'quote_sent':
                return $status === null || $status === 'draft' ? 'Devis non envoyé' : null;
            case 'quote_reminder':
            case 'quote_reminder_last':
                if ($status !== 'sent') {
                    return 'Le client a déjà répondu';
                }

                return $context['_quote_question'] ? 'Question du client en attente de réponse' : null;
            case 'quote_accepted':
                return $status !== 'accepted' ? 'Devis non accepté' : null;
            case 'request_received':
                return in_array($context['_request_status'], ['closed'], true) ? 'Demande classée' : null;
            case 'request_reply':
                return trim((string) ($context['reply']['body'] ?? '')) === '' ? 'Réponse vide' : null;
        }

        return null;
    }

    public function attachments(string $eventKey, array $context): array
    {
        if (!in_array($eventKey, ['quote_sent', 'quote_accepted'], true) || $context['_quote_id'] === null) {
            return [];
        }
        $pdf = $this->pdf->render((int) $context['_quote_id']);

        return $pdf !== null ? [$pdf] : [];
    }

    /** Le devis dont parle le message (envoyé, ou le dernier). */
    private function quoteFor(int $requestId, string $eventKey): ?array
    {
        if ($eventKey === 'request_received' || $eventKey === 'request_reply') {
            return null;
        }
        $sentId = null;
        foreach ($this->quotes->allFor($requestId) as $row) {
            if ($row['status'] !== 'draft') {
                $sentId = (int) $row['id'];
                break;
            }
        }

        return $sentId !== null ? $this->quotes->find($sentId) : null;
    }

    private function overline(string $eventKey): string
    {
        return match ($eventKey) {
            'request_received' => 'Demande reçue',
            'request_reply' => 'Réponse à votre message',
            'quote_sent' => 'Votre devis',
            'quote_reminder' => 'Petit rappel',
            'quote_reminder_last' => 'Dernier rappel',
            'quote_accepted' => 'Devis accepté',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $r
     * @param array<string, string> $quote
     * @return array<string, mixed>
     */
    private function parts(string $eventKey, array $r, array $quote, string $place): array
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $accept = ['label' => 'Voir et accepter mon devis', 'url' => $quote['url']];
        switch ($eventKey) {
            case 'request_reply':
                $msg = trim((string) ($r['message'] ?? ''));

                return $msg === '' ? [] : ['blocks' => [EmailLayout::paragraph('<span style="color:#5C6479;">Votre message :</span><br>' . nl2br($e(mb_strimwidth($msg, 0, 600, '…')), false), true)]];

            case 'request_received':
                if ($r['kind'] === 'message') {
                    $msg = trim((string) ($r['message'] ?? ''));

                    return $msg === '' ? [] : ['blocks' => [EmailLayout::paragraph('<span style="color:#5C6479;">Votre message :</span><br>' . nl2br($e(mb_strimwidth($msg, 0, 600, '…')), false), true)]];
                }
                $rows = [['Demande', $e((string) $r['title'])]];
                if ($place !== '') {
                    $rows[] = ['Où', $e($place)];
                }
                if ((int) ($r['estimate_cents'] ?? 0) > 0) {
                    $rows[] = ['Prix estimé', $e(Money::format((int) $r['estimate_cents'])) . '<br><span style="font-weight:400;">TVAC, à confirmer sur place</span>'];
                }

                return ['blocks' => [EmailLayout::recap($rows)]];

            case 'quote_sent':
                return [
                    'blocks' => [
                        EmailLayout::recap([
                            ['Devis', $e($quote['number'])],
                            ['Objet', $e((string) $r['title'])],
                            ['Total', $e($quote['total']) . '<br><span style="font-weight:400;">TVAC · paiement après la prestation</span>'],
                            ['Valable jusqu\'au', $e($quote['valid_until'])],
                            ['Document', 'PDF joint à cet e-mail'],
                        ]),
                        EmailLayout::paragraph('Un clic suffit pour l\'accepter : nous vous appelons ensuite pour fixer la date ensemble. Une question ? Répondez simplement à cet e-mail.'),
                    ],
                    'button' => $accept,
                ];

            case 'quote_reminder':
            case 'quote_reminder_last':
                return [
                    'blocks' => [EmailLayout::recap([
                        ['Devis', $e($quote['number'])],
                        ['Objet', $e((string) $r['title'])],
                        ['Total', $e($quote['total']) . ' TVAC'],
                        ['Valable jusqu\'au', $e($quote['valid_until'])],
                    ])],
                    'button' => $accept,
                ];

            case 'quote_accepted':
                return ['blocks' => [EmailLayout::recap([
                    ['Devis', $e($quote['number'])],
                    ['Objet', $e((string) $r['title'])],
                    ['Total', $e($quote['total']) . ' TVAC'],
                    ['Prochaine étape', 'Nous vous appelons sous 2 jours ouvrables pour fixer la date.'],
                ])]];
        }

        return [];
    }
}
