<?php

declare(strict_types=1);

namespace Keepnew\Funnel;

use Keepnew\Core\Database;
use Keepnew\Geo\PostalNames;
use Keepnew\Support\Clock;

/**
 * Finances → Parcours : de la visite du site à la réservation, sur une
 * semaine, un mois ou une année.
 *
 * Une ouverture du formulaire compte à l'étape la plus loin qu'elle a
 * atteinte : revenir en arrière ne change rien, et une demande de devis, qui
 * n'a pas de date à choisir, passe l'étape du rendez-vous d'office.
 */
final class FunnelStats
{
    public const PERIODS = ['semaine' => 'Semaine', 'mois' => 'Mois', 'annee' => 'Année'];
    public const DEVICES = ['tous' => 'Tous', 'phone' => 'Téléphone', 'desktop' => 'Ordinateur'];

    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    private const SOURCES = [
        'google-ads' => 'Google Ads', 'google' => 'Google, gratuit', 'direct' => 'Accès direct ou inconnu',
        'meta' => 'Facebook et Instagram', 'mails' => 'E-mails et SMS', 'autres' => 'Autres sites',
    ];

    /** Pages du site, telles qu'on les nomme ; les autres sont déduites de leur adresse. */
    private const PAGES = [
        '' => 'Directement sur le formulaire', '/' => 'Accueil', '/tarifs' => 'Tarifs',
        '/nettoyage-canape-domicile' => 'Nettoyage canapé', '/nettoyage-matelas-domicile' => 'Nettoyage matelas',
        '/nettoyage-voiture-domicile' => 'Nettoyage voiture', '/polissage-voiture-liege' => 'Polissage voiture',
        '/nettoyage-camping-car-et-caravane' => 'Camping-car et caravane',
        '/offre-professionnelle-de-nettoyage-voiture-entreprises-independants' => 'Offre professionnelle voiture',
        '/entreprise-keepnew' => 'L\'entreprise', '/contactez-nous' => 'Contact',
    ];

    /** Une période est comparable si les chiffres ont commencé, à peu de jours près, avec elle. */
    private const TOLERANCE = ['semaine' => 0, 'mois' => 3, 'annee' => 15];

    private readonly \DateTimeImmutable $today;

    public function __construct(private readonly Database $db, ?\DateTimeImmutable $now = null)
    {
        $this->today = new \DateTimeImmutable(Clock::toDisplay($now ?? Clock::nowUtc())->format('Y-m-d'));
    }

    /**
     * @return array{kind:string, from:\DateTimeImmutable, to:\DateTimeImmutable, label:string, when:string, before:string}
     */
    public function period(string $kind, string $day): array
    {
        $kind = array_key_exists($kind, self::PERIODS) ? $kind : 'mois';
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);
        if ($d === false || $d->format('Y-m-d') !== $day || $d > $this->today || (int) $d->format('Y') < 2020) {
            $d = $this->today;
        }
        $from = match ($kind) {
            'semaine' => $d->modify('monday this week'),
            'annee' => new \DateTimeImmutable($d->format('Y') . '-01-01'),
            default => new \DateTimeImmutable($d->format('Y-m') . '-01'),
        };

        return self::describe($kind, $from) + ['when' => match (true) {
            $kind === 'semaine' => $from == $this->today->modify('monday this week') ? 'cette semaine' : 'cette semaine-là',
            $kind === 'annee' => 'en ' . $from->format('Y'),
            default => 'en ' . self::MONTHS[(int) $from->format('n') - 1],
        }];
    }

    /** @return array{kind:string, from:\DateTimeImmutable, to:\DateTimeImmutable, label:string, before:string} */
    private function describe(string $kind, \DateTimeImmutable $from): array
    {
        $month = self::MONTHS[(int) $from->format('n') - 1];
        $year = $from->format('Y');
        $prev = $from->modify('-1 ' . ['semaine' => 'week', 'mois' => 'month', 'annee' => 'year'][$kind]);

        return [
            'kind' => $kind,
            'from' => $from,
            'to' => $from->modify('+1 ' . ['semaine' => 'week', 'mois' => 'month', 'annee' => 'year'][$kind]),
            'label' => match ($kind) {
                'semaine' => 'Semaine du ' . ($from->format('j') === '1' ? '1er' : $from->format('j')) . ' ' . $month
                    . ($year === $this->today->format('Y') ? '' : ' ' . $year),
                'annee' => $year,
                default => ucfirst($month) . ' ' . $year,
            },
            // La période d'avant, telle qu'on la nomme dans une comparaison.
            'before' => match ($kind) {
                'semaine' => 'la semaine d\'avant',
                'annee' => 'en ' . $prev->format('Y'),
                default => 'en ' . self::MONTHS[(int) $prev->format('n') - 1],
            },
        ];
    }

    /**
     * Tout ce que la page affiche.
     *
     * @return array<string, mixed>
     */
    public function report(string $kind = 'mois', string $day = ''): array
    {
        $p = $this->period($kind, $day);
        $start = $this->db->scalar('SELECT MIN(day) FROM funnel_visits');
        $siteStart = $this->db->scalar('SELECT MIN(day) FROM site_visits');
        $first = min(array_filter([$start, $siteStart]) ?: [null]);
        $anchor = $p['from'] <= $this->today && $this->today < $p['to'] ? $this->today : $p['to']->modify('-1 day');
        $links = [];
        foreach (array_keys(self::PERIODS) as $k) {
            $links[$k] = $this->link($k, $anchor);
        }

        $now = $this->totals($p, $siteStart);
        $prev = null;
        $prevFrom = $p['from']->modify('-1 ' . ['semaine' => 'week', 'mois' => 'month', 'annee' => 'year'][$p['kind']]);
        $limit = $prevFrom->modify('+' . self::TOLERANCE[$p['kind']] . ' days')->format('Y-m-d');
        $before = self::describe($p['kind'], $prevFrom);
        if ($start !== null && $start <= $limit) {
            $prev = $this->totals($before, $siteStart);
            if ($siteStart === null || $siteStart > $limit) {
                $prev['visits'] = $prev['visit_rate'] = null; // visites pas encore comptées à ce moment-là
            } elseif ($this->today < $p['to']) {
                // Période en cours : on compare le même nombre de jours.
                $days = (int) $p['from']->diff($this->today)->format('%a') + 1;
                $until = $prevFrom->modify("+{$days} days");
                if ($until < $before['to']) {
                    $prev['visits'] = $this->visits($prevFrom, $until);
                    $prev['same_day'] = true;
                }
            }
        }

        return [
            'p' => $p,
            'first' => $first !== null ? new \DateTimeImmutable((string) $first) : null,
            'links' => $links,
            'prev_link' => $first !== null && $first < $p['from']->format('Y-m-d') ? $this->link($p['kind'], $p['from']->modify('-1 day')) : null,
            'next_link' => $p['to'] <= $this->today ? $this->link($p['kind'], $p['to']) : null,
            'now' => $now,
            'prev' => $prev,
            'funnel' => $this->funnel($p),
            'zones' => $this->zones($p),
            'sources' => $this->origins($p, 'source'),
            'pages' => $this->origins($p, 'page'),
        ];
    }

    private function link(string $kind, \DateTimeImmutable $day): string
    {
        return '/admin/parcours?' . http_build_query(['periode' => $kind, 'du' => $day->format('Y-m-d')]);
    }

    private function visits(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return (int) $this->db->scalar(
            'SELECT COALESCE(SUM(visits), 0) FROM site_visits WHERE day >= :f AND day < :t',
            ['f' => $from->format('Y-m-d'), 't' => $to->format('Y-m-d')],
        );
    }

    /**
     * @param array{from:\DateTimeImmutable, to:\DateTimeImmutable} $p
     * @return array{visits:?int, visit_rate:?int, opened:int, done:int, bookings:int, quotes:int, cents:int}
     */
    private function totals(array $p, ?string $siteStart): array
    {
        $r = $this->db->selectOne(
            "SELECT COUNT(*) AS opened, COALESCE(SUM(step = 7), 0) AS done, COALESCE(SUM(outcome = 'booking'), 0) AS bookings,
                    COALESCE(SUM(outcome = 'quote'), 0) AS quotes, COALESCE(SUM(IF(outcome = 'booking', total_cents, 0)), 0) AS cents,
                    COALESCE(SUM(day >= :s), 0) AS counted
               FROM funnel_visits WHERE day >= :f AND day < :t",
            ['s' => $siteStart ?? '9999-12-31', 'f' => $p['from']->format('Y-m-d'), 't' => $p['to']->format('Y-m-d')],
        ) ?? [];
        $visits = $siteStart === null || $siteStart >= $p['to']->format('Y-m-d') ? null : $this->visits($p['from'], $p['to']);
        // Part des visites : seulement les ouvertures des jours où les visites étaient comptées.
        $rate = $visits !== null && $visits > 0 && (int) $r['counted'] <= $visits ? (int) round((int) $r['counted'] / $visits * 100) : null;

        return [
            'visits' => $visits, 'visit_rate' => $rate, 'opened' => (int) $r['opened'], 'done' => (int) $r['done'],
            'bookings' => (int) $r['bookings'], 'quotes' => (int) $r['quotes'], 'cents' => (int) $r['cents'],
        ];
    }

    /**
     * Étape par étape, pour tous les appareils puis pour chacun.
     *
     * reached[1..7] : combien arrivent à l'étape ; stopped[1..6] : combien s'y
     * arrêtent ; why[1..6] : pour quelle raison, la somme faisant stopped.
     *
     * @param array{from:\DateTimeImmutable, to:\DateTimeImmutable} $p
     * @return array<string, array<string, mixed>>
     */
    private function funnel(array $p): array
    {
        $bounds = ['f' => $p['from']->format('Y-m-d'), 't' => $p['to']->format('Y-m-d')];
        $empty = [
            'reached' => array_fill(1, 7, 0), 'stopped' => array_fill(1, 6, 0), 'worst' => null,
            'why' => array_fill(1, 6, []), 'bookings' => 0, 'quotes' => 0, 'leave_days' => null, 'book_days' => null, 'services' => [],
        ];
        $out = array_fill_keys(array_keys(self::DEVICES), $empty);

        foreach ($this->db->select(
            "SELECT device, step, out_postal IS NOT NULL AS outside, no_utilities, in_cart, COALESCE(slots, '') AS slots,
                    contact_error, submit_error, COALESCE(outcome, '') AS outcome, COUNT(*) AS n
               FROM funnel_visits WHERE day >= :f AND day < :t GROUP BY 1, 2, 3, 4, 5, 6, 7, 8, 9",
            $bounds,
        ) as $r) {
            $n = (int) $r['n'];
            $step = (int) $r['step'];
            foreach (['tous', $r['device']] as $d) {
                for ($i = 1; $i <= $step; $i++) {
                    $out[$d]['reached'][$i] += $n;
                }
                if ($step === FunnelRecorder::DONE) {
                    $out[$d][$r['outcome'] === 'quote' ? 'quotes' : 'bookings'] += $n;
                    continue;
                }
                $out[$d]['stopped'][$step] += $n;
                $why = self::reason($step, $r);
                $out[$d]['why'][$step][$why] = ($out[$d]['why'][$step][$why] ?? 0) + $n;
            }
        }

        // Le premier créneau proposé, selon qu'on part ou qu'on réserve.
        $days = [];
        foreach ($this->db->select(
            "SELECT device, step = 4 AS leaving, SUM(first_slot_days) AS s, COUNT(*) AS n
               FROM funnel_visits
              WHERE day >= :f AND day < :t AND first_slot_days IS NOT NULL AND (step = 4 OR outcome = 'booking')
              GROUP BY 1, 2",
            $bounds,
        ) as $r) {
            foreach (['tous', $r['device']] as $d) {
                $k = (int) $r['leaving'] === 1 ? 'leave_days' : 'book_days';
                $days[$d][$k] = [($days[$d][$k][0] ?? 0) + (int) $r['s'], ($days[$d][$k][1] ?? 0) + (int) $r['n']];
            }
        }
        foreach ($days as $d => $both) {
            foreach ($both as $k => [$sum, $n]) {
                $out[$d][$k] = (int) round($sum / $n);
            }
        }

        // Devant le calendrier, prestation par prestation (la première du panier).
        foreach ($this->db->select(
            "SELECT v.device, c.name, COUNT(*) AS n, SUM(v.step = 4) AS stopped
               FROM funnel_visits v JOIN service_categories c ON c.id = v.category_id
              WHERE v.day >= :f AND v.day < :t AND (v.step = 4 OR v.slots IS NOT NULL)
              GROUP BY v.device, c.id, c.name",
            $bounds,
        ) as $r) {
            foreach (['tous', $r['device']] as $d) {
                $s = &$out[$d]['services'][(string) $r['name']];
                $s = ['name' => (string) $r['name'], 'n' => ($s['n'] ?? 0) + (int) $r['n'], 'stopped' => ($s['stopped'] ?? 0) + (int) $r['stopped']];
                unset($s);
            }
        }
        foreach ($out as &$f) {
            $f['services'] = array_values($f['services']);
            usort($f['services'], static fn (array $a, array $b): int => [$b['stopped'], $b['n'], $a['name']] <=> [$a['stopped'], $a['n'], $b['name']]);
            $most = max($f['stopped']);
            $f['worst'] = $most > 0 ? array_search($most, $f['stopped'], true) : null;
            foreach ($f['why'] as &$w) {
                uksort($w, static fn (string $a, string $b): int => array_search($a, self::REASONS, true) <=> array_search($b, self::REASONS, true));
            }
            unset($w);
        }
        unset($f);

        return $out;
    }

    /** Raisons, dans l'ordre d'affichage : la cause précise d'abord, le simple départ ensuite. */
    public const REASONS = ['zone', 'where', 'what', 'water', 'cart', 'price', 'full', 'unseen', 'slots', 'error', 'form', 'refused', 'recap'];

    /** @param array<string, mixed> $r */
    private static function reason(int $step, array $r): string
    {
        return match ($step) {
            1 => (int) $r['outside'] === 1 ? 'zone' : 'where',
            2 => 'what',
            3 => (int) $r['no_utilities'] === 1 ? 'water' : ((int) $r['in_cart'] === 1 ? 'cart' : 'price'),
            4 => ['none' => 'full', 'some' => 'slots'][$r['slots']] ?? 'unseen',
            5 => (int) $r['contact_error'] === 1 ? 'error' : 'form',
            default => (int) $r['submit_error'] === 1 ? 'refused' : 'recap',
        };
    }

    /**
     * Codes postaux demandés hors de nos zones. Ceux qui continuent quand même
     * ont choisi l'atelier : c'est la seule suite possible.
     *
     * @param array{from:\DateTimeImmutable, to:\DateTimeImmutable} $p
     * @return array{people:int, workshop:int, towns:list<array{label:string, n:int}>}
     */
    private function zones(array $p): array
    {
        $out = ['people' => 0, 'workshop' => 0, 'towns' => []];
        foreach ($this->db->select(
            'SELECT out_postal, COUNT(*) AS n, SUM(step > 1) AS workshop FROM funnel_visits
              WHERE day >= :f AND day < :t AND out_postal IS NOT NULL GROUP BY out_postal ORDER BY n DESC, out_postal',
            ['f' => $p['from']->format('Y-m-d'), 't' => $p['to']->format('Y-m-d')],
        ) as $r) {
            $out['people'] += (int) $r['n'];
            $out['workshop'] += (int) $r['workshop'];
            $out['towns'][] = ['label' => trim($r['out_postal'] . ' ' . PostalNames::of((string) $r['out_postal'])), 'n' => (int) $r['n']];
        }

        return $out;
    }

    /**
     * D'où viennent ceux qui ouvrent le formulaire : de quelle source, ou
     * depuis quelle page du site.
     *
     * @param array{from:\DateTimeImmutable, to:\DateTimeImmutable} $p
     * @return list<array{label:string, opened:int, done:int, cents:int}>
     */
    private function origins(array $p, string $column): array
    {
        $rows = [];
        foreach ($this->db->select(
            "SELECT {$column} AS k, COUNT(*) AS opened, SUM(step = 7) AS done, SUM(IF(outcome = 'booking', total_cents, 0)) AS cents
               FROM funnel_visits WHERE day >= :f AND day < :t GROUP BY {$column} ORDER BY opened DESC, done DESC, k",
            ['f' => $p['from']->format('Y-m-d'), 't' => $p['to']->format('Y-m-d')],
        ) as $r) {
            $rows[] = [
                'label' => $column === 'source' ? (self::SOURCES[$r['k']] ?? 'Autres sites') : self::pageName((string) $r['k']),
                'opened' => (int) $r['opened'], 'done' => (int) $r['done'], 'cents' => (int) $r['cents'],
            ];
        }
        if ($column === 'page' && count($rows) > 6) {
            $rest = array_splice($rows, 5);
            $rows[] = ['label' => 'Autres pages'] + array_map('array_sum', [
                'opened' => array_column($rest, 'opened'), 'done' => array_column($rest, 'done'), 'cents' => array_column($rest, 'cents'),
            ]);
        }

        return $rows;
    }

    /** « /nettoyage-terrasse » → « Nettoyage terrasse ». */
    private static function pageName(string $path): string
    {
        return self::PAGES[$path] ?? (str_starts_with($path, '/blog/') ? 'Blog : ' : '') . ucfirst(str_replace('-', ' ', basename($path)));
    }
}
