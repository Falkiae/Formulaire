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
        $vatBp = $this->quotes->vatBp();
        $quote = [
            'number' => (string) ($q['number'] ?? ''),
            // « 690,00 € ou 940,00 € » quand le client a deux formules au choix.
            'total' => $q !== null ? QuoteService::totalLabel($q, $vatBp, false) : '',
            '_summary' => $q !== null ? QuoteService::summary($q, $vatBp) : null,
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
            'quote' => array_diff_key($quote, ['_summary' => true]),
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
                foreach (array_slice(RequestService::details($r), 0, 6) as [$k, $v]) {
                    if (!in_array(mb_strtolower($k), ['commune', 'estimation du simulateur', 'lieu'], true) && trim($v) !== '') {
                        $rows[] = [$e($k), $e(mb_strimwidth($v, 0, 120, '…'))];
                    }
                }
                if ($place !== '') {
                    $rows[] = ['Où', $e($place)];
                }
                $pricing = RequestService::pricing($r);
                if ($pricing !== null) {
                    $rows[] = ['Prix annoncé', $e($this->fleetMonthly($pricing)) . '<br><span style="font-weight:400;">HTVA par mois, confirmé dans votre devis</span>'];
                } elseif ((int) ($r['estimate_cents'] ?? 0) > 0) {
                    $rows[] = ['Prix estimé', $e(Money::format((int) $r['estimate_cents'])) . '<br><span style="font-weight:400;">TVAC, confirmé dans votre devis</span>'];
                }
                $steps = $r['kind'] === 'callback'
                    ? ['Nous vous rappelons sous 2 jours ouvrables.', 'Nous faisons le point ensemble sur ce dont vous avez besoin.', 'Vous recevez un prix ferme, sans surprise.']
                    : ['Nous étudions votre demande' . (RequestService::details($r) !== [] ? ' et vos réponses' : '') . '.', 'Vous recevez votre devis par e-mail, sous 48 h, avec un prix ferme et sans surprise.', 'Vous l\'acceptez en un clic, puis nous fixons la date ensemble.'];

                return ['blocks' => [
                    EmailLayout::recap($rows),
                    EmailLayout::tips('La suite', array_map($e, $steps), true, 'Une précision ou une photo à ajouter ? Répondez simplement à cet e-mail.'),
                ]];

            case 'quote_sent':
                $sum = $quote['_summary'];
                $two = $sum !== null && count($sum['options']) > 1;
                $ht = $sum !== null && $sum['ht'];
                $rows = [['Devis', $e($quote['number'])], ['Objet', $e((string) $r['title'])]];
                if ($two) {
                    foreach ($sum['options'] as $o) {
                        $rows[] = [$e($o['label']) . ($o['recommended'] ? '<br><span style="font-weight:400;color:#1F6B3A;">conseillée</span>' : ''),
                            $e(Money::format($ht ? $o['subtotal'] : $o['total'])) . '<br><span style="font-weight:400;">' . ($ht ? 'HTVA' : 'TVAC') . '</span>'];
                    }
                } else {
                    $rows[] = ['Total', $e($quote['total']) . '<br><span style="font-weight:400;">' . ($ht ? 'HTVA · TVA 21 % en sus' : 'TVAC · paiement après la prestation') . '</span>'];
                }
                $rows[] = ['Valable jusqu\'au', $e($quote['valid_until'])];
                $rows[] = ['Document', 'PDF joint à cet e-mail'];

                return [
                    'blocks' => [
                        EmailLayout::recap($rows),
                        EmailLayout::included('<b>Prix ferme et sans surprise</b>' . ($ht ? '' : ', TVA comprise') . ' · déplacement offert.'),
                        EmailLayout::paragraph($two
                            ? 'Deux formules vous sont proposées : choisissez la vôtre en acceptant le devis, nous vous appelons ensuite pour fixer la date ensemble. Une question ? Répondez simplement à cet e-mail.'
                            : 'Un clic suffit pour l\'accepter : nous vous appelons ensuite pour fixer la date ensemble. Une question ? Répondez simplement à cet e-mail.'),
                    ],
                    'button' => $two ? ['label' => 'Choisir ma formule et accepter', 'url' => $quote['url']] : $accept,
                ];

            case 'quote_reminder':
            case 'quote_reminder_last':
                $sum = $quote['_summary'];
                $two = $sum !== null && count($sum['options']) > 1;

                return [
                    'blocks' => [EmailLayout::recap([
                        ['Devis', $e($quote['number'])],
                        ['Objet', $e((string) $r['title'])],
                        ['Total', $e($quote['total']) . ' ' . ($sum !== null && $sum['ht'] ? 'HTVA' : 'TVAC')],
                        ['Valable jusqu\'au', $e($quote['valid_until'])],
                    ])],
                    'button' => $two ? ['label' => 'Choisir ma formule et accepter', 'url' => $quote['url']] : $accept,
                ];

            case 'quote_accepted':
                $sum = $quote['_summary'];
                $chosen = '';
                foreach ($sum['options'] ?? [] as $o) {
                    if ($sum['chosen'] !== null && $o['no'] === $sum['chosen']) {
                        $chosen = (string) $o['label'];
                    }
                }

                return ['blocks' => [EmailLayout::recap([
                    ['Devis', $e($quote['number'])],
                    ['Objet', $e((string) $r['title'])],
                    ['Formule', $e($chosen)],
                    ['Total', $e($quote['total']) . ' ' . ($sum !== null && $sum['ht'] ? 'HTVA' : 'TVAC')],
                    ['Prochaine étape', 'Nous vous appelons sous 2 jours ouvrables pour fixer la date.'],
                ])]];
        }

        return [];
    }

    /** « 918,27 € » : prix mensuel HTVA du calculateur flotte. */
    private function fleetMonthly(array $p): string
    {
        $count = array_sum(array_map(static fn (array $v): int => (int) $v['qty'], $p['vehicles']));
        $base = array_sum(array_map(static fn (array $v): int => (int) $v['qty'] * (int) $v['unit_cents'], $p['vehicles']));
        $fleet = $count >= (int) ($p['fleet_threshold'] ?? 0) ? (float) $p['fleet_pct'] : 0.0;
        $perPass = (int) round(round($base * (1 - $fleet / 100)) * (1 - (float) $p['eng_pct'] / 100));

        return Money::format($perPass * (int) $p['per_month']);
    }
}
