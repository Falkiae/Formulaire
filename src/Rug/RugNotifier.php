<?php

declare(strict_types=1);

namespace Keepnew\Rug;

use Keepnew\Notification\EmailLayout;
use Keepnew\Notification\EntityNotifier;
use Keepnew\Notification\ShortLinks;
use Keepnew\Support\Money;

/**
 * Contexte des messages d'une commande de tapis : demande reçue, heure de
 * passage (SMS), tapis collectés (mesures et prix), prêts (choisir le retour),
 * relance, heure de retour (SMS).
 */
final class RugNotifier implements EntityNotifier
{
    public function __construct(
        private readonly RugService $rugs,
        private readonly ShortLinks $links,
        private readonly string $appUrl,
    ) {
    }

    public function context(int $id, string $eventKey): ?array
    {
        $o = $this->rugs->find($id);
        if ($o === null) {
            return null;
        }
        $code = $this->links->refCode(ShortLinks::RUG, $id);
        $url = rtrim($this->appUrl, '/') . '/tapis/' . $o['manage_token'];
        $isReturn = in_array($eventKey, ['rug_return_time', 'rug_ready', 'rug_return_reminder'], true);
        $stop = $this->rugs->stop($id, $isReturn ? 'return' : 'pickup');
        $detail = $this->rugs->priceDetail($id);
        $rugs = $this->rugs->rugs($id);

        $whenLabel = '';
        if ($isReturn ? $o['return_on'] !== null : $o['dropoff_on'] !== null) {
            $col = $isReturn ? 'return' : 'dropoff';
            $whenLabel = RugTourService::whenLabel((string) $o[$col . '_on'], (string) $o[$col . '_from'], (string) $o[$col . '_to']);
            if ($o['mode'] === 'atelier') {
                $whenLabel = ($isReturn ? 'Retrait à l\'atelier : ' : 'Dépôt à l\'atelier : ') . $whenLabel;
            }
        }
        $smsWhen = '';
        if ($stop !== null && $stop['eta'] !== null) {
            $slot = (string) ($stop['notified_slot'] ?: RugTourService::halfHour((string) $stop['eta']));
            $smsWhen = RugTourService::dayLabel((string) $stop['tour_date'], true) . ' ' . RugTourService::halfHourLabel($slot);
        }

        return [
            '_customer_id' => (int) $o['customer_id'],
            '_unsubscribed' => false,
            '_order_status' => (string) $o['status'],
            '_mode' => (string) $o['mode'],
            '_return_chosen' => $o['return_on'] !== null,
            '_stop_status' => $stop['status'] ?? null,
            '_overline' => $this->overline($eventKey),
            '_parts' => $this->parts($eventKey, $o, $rugs, $detail, $whenLabel, $url),
            'customer' => [
                'first_name' => (string) ($o['first_name'] ?: ($o['company_name'] ?: '')),
                'last_name' => (string) $o['last_name'],
                'email' => (string) $o['email'],
                'phone' => (string) $o['phone'],
                'company' => (string) ($o['company_name'] ?? ''),
                'unsubscribe_url' => '',
                'stop_link' => '',
            ],
            'rug' => [
                'count' => (string) count($rugs),
                'numbers' => implode(', ', array_filter(array_map(static fn (array $r): string => (string) ($r['number'] ?? ''), $rugs))),
                'total' => Money::format($detail['due']),
                'when_label' => $whenLabel,
                'sms_when' => $smsWhen,
                'sms_amount' => $eventKey === 'rug_return_time' && $detail['due'] > 0 ? self::smsMoney($detail['due']) . ' à régler sur place.' : '',
                'short_link' => $this->links->display($code),
                'url' => $url,
                'place' => RugService::place($o),
            ],
            'booking' => ['reference' => '', 'total' => Money::format($detail['due']), 'manage_url' => $url, 'short_link' => $this->links->display($code)],
        ];
    }

    public function staleReason(string $eventKey, array $context): ?string
    {
        if ($context['_order_status'] === 'cancelled') {
            return 'Commande annulée';
        }
        switch ($eventKey) {
            case 'rug_pickup_time':
            case 'rug_return_time':
                if ($context['_mode'] !== 'home') {
                    return 'Dépôt à l\'atelier : pas de passage';
                }

                return $context['_stop_status'] !== 'planned' ? 'Plus de passage prévu' : null;
            case 'rug_ready':
            case 'rug_return_reminder':
                if ($context['_order_status'] !== 'open') {
                    return 'Tapis déjà rendus';
                }

                return $context['_return_chosen'] ? 'Le client a déjà choisi son retour' : null;
        }

        return null;
    }

    public function attachments(string $eventKey, array $context): array
    {
        return [];
    }

    /** « 148 € », « 148,50 € » avec des espaces simples (un SMS reste en GSM). */
    public static function smsMoney(int $cents): string
    {
        $euros = intdiv($cents, 100);
        $rest = $cents % 100;

        return $euros . ($rest !== 0 ? ',' . sprintf('%02d', $rest) : '') . ' €';
    }

    private function overline(string $eventKey): string
    {
        return match ($eventKey) {
            'rug_received' => 'Demande reçue',
            'rug_collected' => 'Tapis collectés',
            'rug_ready' => 'Tapis prêts',
            'rug_return_reminder' => 'Petit rappel',
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $o
     * @param list<array<string, mixed>> $rugs
     * @param array<string, mixed> $detail
     * @return array<string, mixed>
     */
    private function parts(string $eventKey, array $o, array $rugs, array $detail, string $whenLabel, string $url): array
    {
        $e = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        $atelier = $o['mode'] === 'atelier';
        $rugLines = [];
        foreach ($rugs as $i => $r) {
            $label = ($r['number'] ? $e((string) $r['number']) : 'Tapis ' . ($i + 1));
            $rugLines[] = [$label, $e(RugService::size($r)) . ' · ' . $e(Money::format((int) $r['price_cents']))];
        }
        $priceRows = [];
        if ($detail['minimum'] > 0) {
            $priceRows[] = ['Minimum', $e('Complément au minimum de commande : ' . Money::format($detail['minimum']))];
        }
        if ($detail['discount'] > 0) {
            $priceRows[] = ['Remise', $e('− ' . Money::format($detail['discount']) . ' (dépôt et retrait à l\'atelier)')];
        }
        if ($detail['fee'] > 0) {
            $priceRows[] = ['Frais', $e('Déplacement (absence) : ' . Money::format($detail['fee']))];
        }
        $total = ['Total', $e(Money::format($detail['due'])) . '<br><span style="font-weight:400;">TVAC · à régler au retour</span>'];
        $choose = ['label' => 'Choisir mon retour', 'url' => $url];
        $follow = ['label' => 'Suivre mes tapis', 'url' => $url];

        switch ($eventKey) {
            case 'rug_received':
                $rows = array_merge($rugLines, $priceRows, [
                    ['Prix estimé', $e(Money::format($detail['due'])) . '<br><span style="font-weight:400;">TVAC · confirmé après mesure</span>'],
                    [$atelier ? 'Dépôt' : 'Enlèvement', $e($whenLabel !== '' ? $whenLabel : 'Nous vous appelons pour fixer le jour')],
                ]);
                if (!$atelier) {
                    $rows[] = ['Adresse', $e(RugService::place($o))];
                }
                $blocks = [EmailLayout::recap($rows)];
                $blocks[] = $atelier
                    ? EmailLayout::tipBox('Apportez vos tapis roulés, sans les plier. Nous les mesurons devant vous.')
                    : EmailLayout::tipBox('La veille, nous vous envoyons un SMS avec l\'heure de passage, à la demi-heure près. Roulez vos tapis sans les plier.');

                return ['blocks' => $blocks, 'button' => $follow];

            case 'rug_collected':
                $blocks = [EmailLayout::recap(array_merge($rugLines, $priceRows, [$total]))];
                $old = (int) $o['announced_cents'];
                if ($old !== (int) $detail['total']) {
                    $blocks[] = EmailLayout::paragraph('Le prix a été ajusté selon les mesures réelles (estimé à la demande : ' . $e(Money::format($old)) . ').', true);
                }
                $blocks[] = EmailLayout::paragraph('Notez le numéro de vos tapis : il est inscrit sur leur étiquette.', true);

                return ['blocks' => $blocks, 'button' => $follow];

            case 'rug_ready':
            case 'rug_return_reminder':
                return [
                    'blocks' => [EmailLayout::recap(array_merge($rugLines, $priceRows, [$total]))],
                    'button' => $choose,
                ];
        }

        return [];
    }
}
