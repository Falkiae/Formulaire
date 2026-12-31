<?php

declare(strict_types=1);

namespace Keepnew\Launch;

use Keepnew\Core\Database;
use Keepnew\Notification\EmailLayout;
use Keepnew\Notification\EntityNotifier;
use Keepnew\Notification\NotificationService;
use Keepnew\Subscription\SubscriptionService;

/**
 * Contenu de l'e-mail de bienvenue : un rendez-vous (récapitulatif et bouton),
 * plusieurs (la liste, un lien par date) ou un abonnement (prochains passages).
 */
final class WelcomeNotifier implements EntityNotifier
{
    private const PASSAGES_SHOWN = 3;

    public function __construct(
        private readonly Database $db,
        private readonly NotificationService $notifications,
        private readonly SubscriptionService $subscriptions,
        private readonly string $appUrl,
    ) {
    }

    public function context(int $id, string $eventKey): ?array
    {
        $c = $this->db->selectOne('SELECT * FROM customers WHERE id = :id AND anonymized_at IS NULL', ['id' => $id]);
        // Aperçu et test : même si le client a déjà reçu un lien.
        $content = $c === null ? null : (Welcome::contentFor($this->db, $id) ?? Welcome::contentFor($this->db, $id, true));
        if ($content === null) {
            return null;
        }
        $visits = array_map(fn (array $v): array => $this->visit($v), $content['visits']);
        $first = $visits[0] ?? null;
        $sub = $content['subscriptions'][0] ?? null;

        return [
            '_customer_id' => $id,
            '_unsubscribed' => false,
            '_overline' => 'Du nouveau chez Keepnew',
            '_parts' => match ($content['event']) {
                Welcome::SUBSCRIPTION => $this->subscriptionParts($content['subscriptions'], $visits),
                Welcome::ONE => $this->oneParts($first),
                default => ['blocks' => [$this->listBlock('Vos ' . count($visits) . ' rendez-vous', $visits)]],
            },
            'customer' => [
                'first_name' => (string) ($c['first_name'] ?: ($c['company_name'] ?? '')),
                'last_name' => (string) $c['last_name'],
                'email' => (string) $c['email'],
                'phone' => (string) $c['phone'],
                'company' => (string) ($c['company_name'] ?? ''),
                'unsubscribe_url' => '',
                'stop_link' => '',
            ],
            'launch' => [
                'count' => (string) count($visits),
                'when' => (string) ($first['when'] ?? ''),
                'url' => $sub !== null ? $this->url('/abonnement/' . $sub['manage_token']) : (string) ($first['url'] ?? ''),
            ],
            'booking' => ['reference' => '', 'total' => '', 'manage_url' => (string) ($first['url'] ?? ''), 'short_link' => (string) ($first['url'] ?? '')],
        ];
    }

    public function staleReason(string $eventKey, array $context): ?string
    {
        return null;
    }

    public function attachments(string $eventKey, array $context): array
    {
        return [];
    }

    /** @return array{when:string, services:string, address:string, total:string, url:string, calendar:string} */
    private function visit(array $v): array
    {
        $ctx = $this->notifications->context((int) $v['booking_id'], (string) $v['scheduled_start']) ?? [];

        return [
            'when' => Welcome::when((string) $v['scheduled_start'], (string) $v['mode']),
            'services' => (string) ($ctx['job']['services'] ?? ''),
            'address' => (string) ($ctx['job']['address'] ?? ''),
            'total' => (string) ($ctx['booking']['total'] ?? ''),
            'url' => $this->url('/rdv/' . $v['manage_token']),
            'calendar' => (string) ($ctx['booking']['calendar_url'] ?? ''),
        ];
    }

    /** @return array<string, mixed> */
    private function oneParts(array $v): array
    {
        $total = str_replace(',00', '', $v['total']);

        return [
            'blocks' => [EmailLayout::recap([
                ['Quand', self::e($v['when'])],
                ['Où', self::e($v['address'])],
                ['Prestation', self::e($v['services'])],
                ['Total', self::e($total) . '<br><span style="font-weight:400;">À régler après l\'intervention : cash, QR code ou virement</span>'],
            ])],
            'button' => ['label' => 'Gérer ma réservation', 'url' => $v['url']],
            'secondary' => $v['calendar'] !== '' ? ['label' => 'Ajouter à mon agenda', 'url' => $v['calendar']] : null,
        ];
    }

    private function listBlock(string $title, array $visits): string
    {
        return EmailLayout::linkList($title, array_map(static fn (array $v): array => [
            'title' => $v['when'], 'text' => $v['services'], 'label' => 'Gérer', 'url' => $v['url'],
        ], $visits));
    }

    /** @return array<string, mixed> */
    private function subscriptionParts(array $subs, array $visits): array
    {
        $blocks = [];
        $dates = [];
        $rest = 0;
        try {
            $s = $this->subscriptions->summary((int) $subs[0]['id']);
            foreach ($s['passages'] as $p) {
                if (!$p['upcoming'] || $p['start'] === null) {
                    continue;
                }
                if (count($dates) < self::PASSAGES_SHOWN) {
                    $dates[] = ['date' => $p['date_label'], 'window' => $p['window'], 'cars' => SubscriptionService::cars($p['cars'])];
                } else {
                    $rest++;
                }
            }
        } catch (\Throwable) {
            // Sans le détail, l'e-mail garde son texte et son bouton.
        }
        if ($dates !== []) {
            $blocks[] = EmailLayout::dateList(
                count($dates) > 1 ? 'Prochains passages' : 'Prochain passage',
                $dates,
                $rest > 0 ? ($rest > 1 ? 'Et ' . $rest . ' autres passages, visibles' : 'Et 1 autre passage, visible') . ' sur votre page.' : '',
            );
        }
        if (count($subs) > 1) {
            $blocks[] = EmailLayout::linkList('Vos autres abonnements', array_map(fn (array $s): array => [
                'title' => (string) $s['label'],
                'text' => $s['next_start'] !== null ? 'Prochain passage : ' . lcfirst(Welcome::day(\Keepnew\Support\Clock::toDisplay(new \DateTimeImmutable((string) $s['next_start'], new \DateTimeZone('UTC'))))) : '',
                'label' => 'Voir', 'url' => $this->url('/abonnement/' . $s['manage_token']),
            ], array_slice($subs, 1)));
        }
        if ($visits !== []) {
            $blocks[] = $this->listBlock(count($visits) > 1 ? 'Vos autres rendez-vous' : 'Votre autre rendez-vous', $visits);
        }

        return ['blocks' => $blocks, 'button' => ['label' => 'Voir mon abonnement', 'url' => $this->url('/abonnement/' . $subs[0]['manage_token'])]];
    }

    private function url(string $path): string
    {
        return rtrim($this->appUrl, '/') . $path;
    }

    private static function e(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
