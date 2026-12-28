<?php

declare(strict_types=1);

namespace Keepnew\Booking;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Notification\EmailLayout;
use Keepnew\Notification\EntityNotifier;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\Money;

/**
 * Contexte des e-mails d'une série de rendez-vous récurrents : toutes les
 * dates (à la création), les dates modifiées, la série arrêtée.
 */
final class SeriesNotifier implements EntityNotifier
{
    private const MAX_DATES = 12;

    public function __construct(
        private readonly SeriesService $series,
        private readonly Database $db,
        private readonly string $appUrl,
    ) {
    }

    public function context(int $id, string $eventKey): ?array
    {
        try {
            $s = $this->series->find($id);
        } catch (NotFoundException) {
            return null;
        }
        $rule = $this->series->rule($s);
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $dates = [];
        $next = null;
        foreach ($this->series->visits($id) as $v) {
            if ($v['job_status'] !== 'scheduled' || $v['status'] === 'cancelled' || $v['scheduled_start'] <= $now) {
                continue;
            }
            $next ??= $v;
            $local = Clock::toDisplay(new \DateTimeImmutable((string) $v['scheduled_start'], new \DateTimeZone('UTC')));
            $dates[] = [
                'date' => DateFmt::long($local->format('Y-m-d')),
                'window' => SeriesService::hour($local->format('H:i')),
                'cars' => '',
                'cents' => (int) $v['total_cents'],
                'mode' => (string) $v['mode'],
            ];
        }
        $n = count($dates);
        $endless = $s['end_mode'] === 'endless';
        $workshop = ($next['mode'] ?? 'onsite') === 'workshop';
        $url = $next !== null ? rtrim($this->appUrl, '/') . '/rdv/' . $next['manage_token'] : '';
        $prices = array_unique(array_column($dates, 'cents'));
        $price = count($prices) === 1 ? self::euros((int) reset($prices)) : '';

        return [
            '_customer_id' => (int) $s['customer_id'],
            '_unsubscribed' => false,
            '_dates' => $n,
            '_overline' => $eventKey === 'series_stopped' ? 'Série arrêtée' : 'Vos rendez-vous',
            '_parts' => $eventKey === 'series_stopped' ? [] : $this->parts($dates, $price, $url, $endless),
            'customer' => [
                'first_name' => (string) ($s['first_name'] ?: ($s['company_name'] ?: '')),
                'last_name' => (string) $s['last_name'],
                'email' => (string) $s['email'],
                'phone' => (string) $s['phone'],
                'company' => (string) ($s['company_name'] ?? ''),
                'unsubscribe_url' => '',
                'stop_link' => '',
            ],
            'series' => [
                'count' => (string) $n,
                'fixed_label' => match (true) {
                    $n === 1 => 'Votre rendez-vous est fixé',
                    $endless => 'Vos rendez-vous sont fixés',
                    default => "Vos {$n} rendez-vous sont fixés",
                },
                'services' => (string) $s['label'],
                'rhythm' => SeriesService::rhythm($rule),
                'place' => $this->place($next, $workshop),
                'price' => $price,
                'url' => $url,
            ],
            'booking' => ['reference' => '', 'total' => $price, 'manage_url' => $url, 'short_link' => $url],
        ];
    }

    public function staleReason(string $eventKey, array $context): ?string
    {
        return $eventKey !== 'series_stopped' && $context['_dates'] === 0 ? 'Plus aucune date à venir' : null;
    }

    public function attachments(string $eventKey, array $context): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    private function parts(array $dates, string $price, string $url, bool $endless): array
    {
        $shown = array_slice($dates, 0, self::MAX_DATES);
        $rest = count($dates) - count($shown);
        $more = $rest > 0 ? '… et ' . $rest . ' autre' . ($rest > 1 ? 's' : '') . ' date' . ($rest > 1 ? 's' : '') . ', visibles avec le bouton ci-dessous.' : '';
        if ($endless) {
            $more = trim($more . ' Les dates suivantes s\'ajoutent au même rythme.');
        }

        return [
            'blocks' => array_values(array_filter([
                EmailLayout::dateList('Vos dates', $shown, $more),
                EmailLayout::tipBox($price !== ''
                    ? '<b>' . htmlspecialchars($price, ENT_QUOTES | ENT_HTML5, 'UTF-8') . ' par rendez-vous</b>, à payer le jour de la prestation. Prix ferme et sans surprise !'
                    : 'Chaque rendez-vous se paie le jour de la prestation. Prix ferme et sans surprise !'),
            ])),
            'button' => $url !== '' ? ['label' => 'Gérer mes rendez-vous', 'url' => $url] : null,
            'note' => 'Vous recevrez un rappel avant chaque date.',
        ];
    }

    private function place(?array $visit, bool $workshop): string
    {
        if ($visit === null) {
            return '';
        }
        $row = $this->db->selectOne(
            'SELECT a.street, a.number, a.postal_code, a.city, l.address_line, l.postal_code AS l_postal, l.city AS l_city
               FROM jobs j LEFT JOIN addresses a ON a.id = j.address_id LEFT JOIN locations l ON l.id = j.location_id WHERE j.id = :j',
            ['j' => (int) $visit['job_id']],
        ) ?? [];
        if ($workshop) {
            $line = trim(($row['address_line'] ?? '') . ', ' . trim(($row['l_postal'] ?? '') . ' ' . ($row['l_city'] ?? '')), ', ');

            return 'à notre atelier' . ($line !== '' ? ', ' . $line : '');
        }
        $line = trim(trim(($row['street'] ?? '') . ' ' . ($row['number'] ?? '')) . ', ' . trim(($row['postal_code'] ?? '') . ' ' . ($row['city'] ?? '')), ', ');

        // Adresse saisie par le client : jamais transformée en lien.
        return $line !== '' ? 'à l\'adresse ' . strtr($line, ['[' => '(', ']' => ')', '://' => ' ']) : 'chez vous';
    }

    /** « 140 € », « 148,50 € ». */
    public static function euros(int $cents): string
    {
        return str_replace(',00', '', Money::format($cents));
    }
}
