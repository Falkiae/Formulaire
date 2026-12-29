<?php

declare(strict_types=1);

namespace Keepnew\Receipts;

use Keepnew\Cash\CashService;
use Keepnew\Core\Database;
use Keepnew\Invoice\TicketRecap;
use Keepnew\Push\Words;
use Keepnew\Support\Clock;
use Keepnew\Support\DateFmt;
use Keepnew\Support\SchemaStatus;

/**
 * Finances → Recettes : un montant par jour, à recopier dans le journal des
 * recettes d'Accountable. Le journal officiel est là-bas ; ici, le calcul du
 * montant et le suivi de ce qui est déjà recopié (receipt_days, migration 037).
 *
 * Ce qui compte : les tickets payés, le jour (belge) où l'argent est reçu.
 *  - Ticket pas encore payé (virement attendu) : il s'ajoute au jour où
 *    l'argent arrive.
 *  - Facture complète : jamais, elle est déjà dans Accountable.
 *  - Ticket émis avant la date de départ : jamais, il est dans le récap
 *    mensuel. Payé avant la date de départ mais émis après : le jour du ticket.
 *
 * Un jour déjà reporté dont le montant change (paiement corrigé, note de
 * crédit) repasse « À corriger », avec l'ancien et le nouveau montant.
 */
final class ReceiptJournal
{
    /** Le type de journée, avec les mots d'Accountable. */
    public const KINDS = ['sales' => 'Recettes journalières', 'none' => 'Aucune vente', 'closed' => 'Magasin fermé'];

    public const START_KEY = 'receipts.start_date';
    public const HOUR_KEY = 'receipts.reminder_hour';

    /** @var array<string, array<string, array<string, mixed>>> */
    private array $cache = [];

    public function __construct(private readonly Database $db)
    {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'receipt_days', 'day');
    }

    /** Premier jour tenu dans Accountable (Y-m-d), ou null : pas de suivi. */
    public static function startDate(Database $db): ?string
    {
        if (!self::enabled($db)) {
            return null;
        }
        $day = trim((string) ($db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => self::START_KEY]) ?? ''));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 ? $day : null;
    }

    /** Heure du rappel : le montant du jour est prêt à ce moment-là. */
    public function hour(): int
    {
        $hour = (int) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => self::HOUR_KEY]) ?? 19);

        return $hour >= 12 && $hour <= 20 ? $hour : 19;
    }

    // ------------------------------------------------------------------
    // Les jours
    // ------------------------------------------------------------------

    /**
     * Tous les jours depuis le départ, aujourd'hui compris, du plus ancien au
     * plus récent.
     *
     * kind    sales | none | closed
     * amount  montant payé (TVAC), en centimes
     * paid    tickets payés ce jour-là : n° => centimes
     * waiting tickets émis ce jour-là, pas encore payés : n° => centimes
     * state   open (en cours) | todo (à reporter) | fix (à corriger) | done
     * was     montant recopié (jours reportés)
     *
     * @return array<string, array{day:string, kind:string, amount:int, paid:array<string,int>, rates:array<int,int>,
     *               waiting:array<string,int>, state:string, was:?int, was_tickets:array<string,int>}>
     */
    public function days(?\DateTimeImmutable $now = null): array
    {
        $local = Clock::toDisplay($now ?? Clock::nowUtc());
        $today = $local->format('Y-m-d');
        $start = self::startDate($this->db);
        if ($start === null || $start > $today) {
            return [];
        }
        $key = $local->format('Y-m-d H');
        if (isset($this->cache[$key])) {
            return $this->cache[$key];
        }

        $days = [];
        for ($d = new \DateTimeImmutable($start); $d->format('Y-m-d') <= $today; $d = $d->modify('+1 day')) {
            $day = $d->format('Y-m-d');
            $days[$day] = ['day' => $day, 'kind' => 'closed', 'amount' => 0, 'paid' => [], 'rates' => [], 'waiting' => [], 'state' => 'todo', 'was' => null, 'was_tickets' => []];
        }
        foreach ($this->tickets($start) as $t) {
            $issued = max($start, self::localDay((string) $t['issued_at']));
            if ($t['paid_at'] === null) {
                if (isset($days[$issued])) {
                    $days[$issued]['waiting'][(string) $t['number']] = (int) $t['total_cents'];
                }
                continue;
            }
            $day = self::localDay((string) $t['paid_at']);
            $day = $day < $start ? $issued : $day;
            if (!isset($days[$day])) {
                continue;
            }
            $cents = (int) $t['amount_cents'];
            $days[$day]['amount'] += $cents;
            $days[$day]['paid'][(string) $t['number']] = ($days[$day]['paid'][(string) $t['number']] ?? 0) + $cents;
            $days[$day]['rates'][(int) $t['vat_rate_bp']] = ($days[$day]['rates'][(int) $t['vat_rate_bp']] ?? 0) + $cents;
        }
        $worked = $this->workedDays($start, $today);
        $reported = array_column($this->db->select('SELECT * FROM receipt_days WHERE day BETWEEN :a AND :b', ['a' => $start, 'b' => $today]), null, 'day');
        foreach ($days as $day => &$d) {
            $d['kind'] = $d['amount'] !== 0 ? 'sales' : (isset($worked[$day]) || $d['paid'] !== [] || $d['waiting'] !== [] ? 'none' : 'closed');
            if (isset($reported[$day])) {
                $d['was'] = (int) $reported[$day]['amount_cents'];
                $d['was_tickets'] = array_map('intval', (array) json_decode((string) ($reported[$day]['tickets'] ?? ''), true));
                // « Aucune vente » devenu « Magasin fermé » (ou l'inverse) : même montant, rien à corriger.
                $d['state'] = $d['was'] === $d['amount'] ? 'done' : 'fix';
            } elseif ($day === $today && (int) $local->format('G') < $this->hour()) {
                $d['state'] = 'open';
            }
        }
        unset($d);

        return $this->cache[$key] = $days;
    }

    /**
     * Les tickets en vigueur émis depuis le départ, une ligne par paiement reçu
     * (ou une seule, sans paiement). Un ticket sans rendez-vous a son paiement
     * rattaché directement.
     *
     * @return list<array<string, mixed>>
     */
    private function tickets(string $start): array
    {
        return $this->db->select(
            "SELECT i.number, i.issued_at, i.total_cents, i.vat_rate_bp,
                    COALESCE(p.paid_at, q.paid_at) AS paid_at, COALESCE(p.amount_cents, q.amount_cents) AS amount_cents
               FROM invoices i
               LEFT JOIN payments p ON p.booking_id = i.booking_id AND p.status = 'paid' AND p.paid_at IS NOT NULL
               LEFT JOIN payments q ON i.booking_id IS NULL AND q.invoice_id = i.id AND q.status = 'paid' AND q.paid_at IS NOT NULL
              WHERE i.invoice_type = 'simplified' AND i.status IN ('issued', 'paid') AND i.issued_at >= :from
                AND NOT EXISTS (SELECT 1 FROM invoices x WHERE x.booking_id = i.booking_id AND x.id > i.id
                                   AND x.status NOT IN ('cancelled', 'credited') AND x.invoice_type <> 'credit_note')
              ORDER BY i.issued_at, i.id",
            ['from' => self::utcStart($start)],
        );
    }

    /** @return array<string, true> jours avec au moins un rendez-vous ou une tournée de tapis */
    private function workedDays(string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->select(
            "SELECT DISTINCT DATE_FORMAT(scheduled_start, '%Y-%m-%d %H:00:00') AS at FROM jobs
              WHERE status NOT IN ('cancelled', 'unscheduled') AND scheduled_start >= :a AND scheduled_start < :b",
            ['a' => self::utcStart($from), 'b' => self::utcStart(self::shift($to, 1))],
        ) as $r) {
            $out[self::localDay((string) $r['at'])] = true;
        }
        foreach ($this->db->select(
            "SELECT DISTINCT t.tour_date FROM rug_tours t JOIN rug_tour_stops s ON s.tour_id = t.id
              WHERE s.status <> 'cancelled' AND t.tour_date BETWEEN :a AND :b",
            ['a' => $from, 'b' => $to],
        ) as $r) {
            $out[(string) $r['tour_date']] = true;
        }

        return $out;
    }

    /**
     * Ce qu'il reste à recopier, dans l'ordre. Des jours sans vente qui se
     * suivent n'en font qu'un : Accountable les accepte d'un coup.
     *
     * @return list<array{from:string, to:string, kind:string, days:int, amount:int, tickets:int, rates:array<int,int>, seen:string}>
     */
    public function todo(?\DateTimeImmutable $now = null): array
    {
        $out = [];
        foreach ($this->days($now) as $d) {
            if ($d['state'] !== 'todo') {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $d['kind'] !== 'sales' && $out[$last]['kind'] === $d['kind'] && self::shift($out[$last]['to'], 1) === $d['day']) {
                $out[$last]['to'] = $d['day'];
                $out[$last]['days']++;
                continue;
            }
            $out[] = ['from' => $d['day'], 'to' => $d['day'], 'kind' => $d['kind'], 'days' => 1, 'amount' => $d['amount'], 'tickets' => count($d['paid']), 'rates' => $d['rates'], 'seen' => ''];
        }
        foreach ($out as &$g) {
            $g['seen'] = $g['kind'] . ':' . $g['amount'] . ':' . $g['tickets'];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // La page
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    public function page(string $month, ?\DateTimeImmutable $now = null): array
    {
        $now ??= Clock::nowUtc();
        $local = Clock::toDisplay($now);
        $today = $local->format('Y-m-d');
        $start = self::startDate($this->db);
        $out = ['start' => $start, 'today' => $today, 'hour' => $this->hour(), 'started' => $start !== null && $start <= $today];
        if (!$out['started']) {
            return $out;
        }
        $current = substr($today, 0, 7);
        $first = substr((string) $start, 0, 7);
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1 ? min($current, max($first, $month)) : $current;
        $step = static fn (string $by): string => (new \DateTimeImmutable($month . '-01'))->modify($by)->format('Y-m');

        $all = $this->days($now);
        $todo = $this->todo($now);
        $rows = array_reverse(array_filter($all, static fn (array $d): bool => str_starts_with($d['day'], $month)));
        $details = $this->details($rows);
        foreach ($rows as &$r) {
            $r['lines'] = array_values(array_filter(array_map(
                static fn (string $n): ?array => isset($details[$n]) ? ['number' => $n, 'cents' => $r['paid'][$n] ?? null] + $details[$n] : null,
                array_map('strval', array_keys($r['paid'] + $r['waiting'])),
            )));
        }
        unset($r);
        $fixes = [];
        foreach ($all as $d) {
            if ($d['state'] === 'fix') {
                $fixes[] = $d + $this->explain($d);
            }
        }
        $waiting = array_merge(...array_values(array_map(static fn (array $d): array => array_values($d['waiting']), $all)));
        $done = array_filter($all, static fn (array $d): bool => $d['was'] !== null);

        return $out + [
            'month' => $month, 'label' => ucfirst(TicketRecap::monthLabel($month)),
            'prev' => $month > $first ? $step('-1 month') : null, 'next' => $month < $current ? $step('+1 month') : null,
            'rows' => $rows, 'total' => array_sum(array_column($rows, 'amount')),
            'todo' => $todo, 'todo_days' => array_sum(array_column($todo, 'days')),
            'why' => $todo !== [] && $todo[0]['kind'] === 'none' ? $this->why($todo[0]['from'], $todo[0]['to'], $all) : '',
            'fixes' => $fixes, 'waiting' => ['count' => count($waiting), 'cents' => array_sum($waiting)],
            'last' => $done !== [] ? array_key_last($done) : null,
            'old_credits' => $this->oldCredits((string) $start, $month),
            'ready' => (int) $local->format('G') >= $this->hour(),
        ];
    }

    /**
     * Client, service et mode de paiement des tickets montrés.
     *
     * @param array<string, array<string, mixed>> $rows
     * @return array<string, array{id:int, who:string, what:string, method:string}>
     */
    private function details(array $rows): array
    {
        $numbers = [];
        foreach ($rows as $r) {
            $numbers = array_merge($numbers, array_map('strval', array_keys($r['paid'])), array_map('strval', array_keys($r['waiting'])));
        }
        $numbers = array_values(array_unique($numbers));
        $out = [];
        foreach (array_chunk($numbers, 200) as $chunk) {
            $in = implode(', ', array_map(static fn (int $i): string => ':n' . $i, array_keys($chunk)));
            $params = [];
            foreach ($chunk as $i => $n) {
                $params['n' . $i] = $n;
            }
            foreach ($this->db->select(
                "SELECT i.id, i.number, c.first_name, c.last_name, COALESCE(NULLIF(c.company_name, ''), i.bill_name) AS company_name, a.city,
                        COALESCE((SELECT GROUP_CONCAT(label_snapshot ORDER BY id SEPARATOR ' + ') FROM booking_items WHERE booking_id = b.id),
                            (SELECT GROUP_CONCAT(description ORDER BY sort_order, id SEPARATOR ' + ') FROM invoice_lines WHERE invoice_id = i.id AND line_total_cents > 0)) AS what,
                        (SELECT method FROM payments WHERE (booking_id = b.id OR invoice_id = i.id) AND status IN ('paid', 'pending') ORDER BY status = 'paid' DESC, id DESC LIMIT 1) AS method
                   FROM invoices i
                   JOIN customers c ON c.id = i.customer_id
                   LEFT JOIN bookings b ON b.id = i.booking_id
                   LEFT JOIN addresses a ON a.id = b.address_id
                  WHERE i.number IN ({$in})",
                $params,
            ) as $r) {
                $name = trim((string) $r['first_name']) !== '' ? trim((string) $r['first_name']) : trim((string) ($r['company_name'] ?: $r['last_name']));
                $out[(string) $r['number']] = [
                    'id' => (int) $r['id'],
                    'who' => Words::who($name, null, Words::place($r['city'])),
                    'what' => mb_strimwidth((string) ($r['what'] ?? ''), 0, 70, '…'),
                    'method' => ($r['method'] ?? '') !== '' ? (TicketRecap::METHODS[(string) $r['method']] ?? '') : '',
                ];
            }
        }

        return $out;
    }

    /**
     * Pourquoi rien, alors qu'il y avait du travail.
     *
     * @param array<string, array<string, mixed>> $all
     */
    private function why(string $from, string $to, array $all): string
    {
        $range = ['a' => self::utcStart($from), 'b' => self::utcStart(self::shift($to, 1))];
        $full = array_column($this->db->select(
            "SELECT DISTINCT bi.label_snapshot AS label FROM jobs j
               JOIN invoices i ON i.booking_id = j.booking_id AND i.status NOT IN ('cancelled', 'credited') AND i.invoice_type = 'full'
               JOIN booking_items bi ON bi.booking_id = j.booking_id
              WHERE j.status = 'completed' AND j.scheduled_start >= :a AND j.scheduled_start < :b AND bi.label_snapshot IS NOT NULL
              ORDER BY bi.label_snapshot LIMIT 4",
            $range,
        ), 'label');
        $waiting = 0;
        foreach ($all as $d) {
            $waiting += $d['day'] >= $from && $d['day'] <= $to ? count($d['waiting']) : 0;
        }
        $out = [];
        if ($full !== []) {
            $out[] = 'Facture complète ' . ($from === $to ? 'ce jour-là' : 'ces jours-là') . ' (' . implode(', ', array_slice($full, 0, 3)) . (count($full) > 3 ? '…' : '') . ') : rien ne va dans le journal.';
        }
        if ($waiting > 0) {
            $out[] = $waiting === 1 ? '1 ticket n\'est pas encore payé : il s\'ajoutera au jour où l\'argent arrive.' : $waiting . ' tickets ne sont pas encore payés : ils s\'ajouteront au jour où l\'argent arrive.';
        }

        return $out !== [] ? implode(' ', $out) : 'Des rendez-vous étaient prévus, mais aucun ticket n\'a été payé.';
    }

    /**
     * Ce qui a changé dans un jour déjà reporté, et le motif à indiquer.
     *
     * @param array<string, mixed> $d
     * @return array{lines:list<string>, reason:string}
     */
    private function explain(array $d): array
    {
        $lines = [];
        $reasons = [];
        foreach ($d['was_tickets'] as $n => $cents) {
            $n = (string) $n;
            $now = $d['paid'][$n] ?? null;
            if ($now === $cents) {
                continue;
            }
            if ($now !== null) {
                $lines[] = "Le ticket {$n} passe de " . CashService::eur($cents) . ' à ' . CashService::eur($now) . '.';
                $reasons[] = 'paiement corrigé';
                continue;
            }
            $i = $this->db->selectOne(
                "SELECT i.status, (SELECT x.number FROM invoices x WHERE x.credits_invoice_id = i.id ORDER BY x.id DESC LIMIT 1) AS credit,
                        (SELECT p.paid_at FROM payments p WHERE (p.booking_id = i.booking_id OR p.invoice_id = i.id) AND p.status = 'paid' ORDER BY p.id DESC LIMIT 1) AS paid_at
                   FROM invoices i WHERE i.number = :n",
                ['n' => $n],
            );
            if ($i !== null && $i['status'] === 'credited') {
                $lines[] = "Le ticket {$n} (" . CashService::eur($cents) . ') est annulé' . ($i['credit'] !== null ? ' par la note de crédit ' . $i['credit'] : '') . '.';
                $reasons[] = 'ticket annulé';
            } elseif ($i !== null && $i['paid_at'] !== null) {
                $lines[] = "Le paiement du ticket {$n} (" . CashService::eur($cents) . ') est passé au ' . self::label(self::localDay((string) $i['paid_at'])) . '.';
                $reasons[] = 'paiement corrigé';
            } else {
                $lines[] = "Le ticket {$n} (" . CashService::eur($cents) . ') était noté payé, il ne l\'est plus.';
                $reasons[] = 'paiement corrigé';
            }
        }
        foreach (array_diff_key($d['paid'], $d['was_tickets']) as $n => $cents) {
            $lines[] = "Le ticket {$n} (" . CashService::eur($cents) . ') s\'ajoute : il est noté payé ce jour-là.';
            $reasons[] = 'ticket ajouté';
        }

        return ['lines' => $lines, 'reason' => implode(', ', array_unique($reasons)) ?: 'montant corrigé'];
    }

    /**
     * Notes de crédit du mois qui annulent un ticket d'avant la date de départ :
     * il n'est pas dans le journal, mais dans un récap mensuel.
     *
     * @return list<array{number:string, ticket:string, cents:int, month:string}>
     */
    private function oldCredits(string $start, string $month): array
    {
        $next = (new \DateTimeImmutable($month . '-01'))->modify('+1 month')->format('Y-m-d');

        return array_map(static fn (array $r): array => [
            'number' => (string) $r['number'], 'ticket' => (string) $r['ticket'], 'cents' => abs((int) $r['total_cents']),
            'month' => TicketRecap::monthLabel(substr(self::localDay((string) $r['ticket_at']), 0, 7)),
        ], $this->db->select(
            "SELECT nc.number, o.number AS ticket, o.total_cents, o.issued_at AS ticket_at
               FROM invoices nc JOIN invoices o ON o.id = nc.credits_invoice_id
              WHERE nc.invoice_type = 'credit_note' AND nc.status <> 'cancelled' AND o.invoice_type = 'simplified' AND o.issued_at < :start
                AND nc.issued_at >= :a AND nc.issued_at < :b ORDER BY nc.id",
            ['start' => self::utcStart($start), 'a' => self::utcStart(max($start, $month . '-01')), 'b' => self::utcStart($next)],
        ));
    }

    // ------------------------------------------------------------------
    // Reporter, annuler, corriger
    // ------------------------------------------------------------------

    /**
     * « C'est reporté » : le premier jour qui attend (ou la suite de jours sans
     * vente) est noté recopié. Un deuxième clic ne fait rien.
     *
     * @throws \DomainException le montant a changé pendant la saisie, ou un jour plus ancien attend
     */
    public function report(string $from, string $to, string $seen, ?int $userId, ?\DateTimeImmutable $now = null): string
    {
        return $this->db->transaction(function (Database $db) use ($from, $to, $seen, $userId, $now): string {
            $this->cache = [];
            $all = $this->days($now);
            if (isset($all[$from], $all[$to]) && $all[$from]['was'] !== null && $all[$to]['was'] !== null) {
                return self::span($from, $to) . ' : déjà noté comme reporté.';
            }
            $next = $this->todo($now)[0] ?? null;
            if ($next === null || $next['from'] !== $from || $next['to'] !== $to || $next['seen'] !== $seen) {
                throw new \DomainException('Le montant a changé entre-temps. Vérifiez-le dans Accountable avant de continuer.');
            }
            $at = Clock::nowUtc()->format('Y-m-d H:i:s');
            for ($day = $from; $day <= $to; $day = self::shift($day, 1)) {
                $d = $all[$day];
                $db->insert('receipt_days', [
                    'day' => $day, 'kind' => $d['kind'], 'amount_cents' => $d['amount'], 'tickets' => self::json($d['paid']),
                    'reported_at' => $at, 'reported_by' => $userId,
                ]);
                $this->trace('receipt_day.report', $day, $userId, null, $d['amount']);
            }
            $this->cache = [];

            return self::span($from, $to) . ' : noté comme reporté.';
        });
    }

    /** « Annuler le dernier » : les derniers jours notés d'un même clic. */
    public function undo(?int $userId): string
    {
        return $this->db->transaction(function (Database $db) use ($userId): string {
            $last = $db->selectOne('SELECT day, kind, reported_at FROM receipt_days WHERE day >= :s ORDER BY day DESC LIMIT 1 FOR UPDATE', ['s' => self::startDate($db) ?? '9999-12-31']);
            if ($last === null) {
                throw new \DomainException('Aucun jour à annuler.');
            }
            // Un clic peut avoir noté plusieurs jours sans vente à la suite.
            $from = $to = (string) $last['day'];
            foreach ($db->select('SELECT day, kind, amount_cents, reported_at FROM receipt_days WHERE day <= :d ORDER BY day DESC LIMIT 60', ['d' => $to]) as $i => $r) {
                if ($i > 0 && ($last['kind'] === 'sales' || $r['kind'] !== $last['kind'] || $r['reported_at'] !== $last['reported_at'] || self::shift((string) $r['day'], 1) !== $from)) {
                    break;
                }
                $from = (string) $r['day'];
                $db->run('DELETE FROM receipt_days WHERE day = :d', ['d' => $from]);
                $this->trace('receipt_day.undo', $from, $userId, (int) $r['amount_cents'], null);
            }
            $this->cache = [];

            return self::span($from, $to) . ' : à reporter de nouveau.';
        });
    }

    /**
     * « C'est corrigé » : le nouveau montant est aussi dans Accountable.
     *
     * @throws \DomainException le montant a encore changé
     */
    public function correct(string $day, int $amount, ?int $userId, ?\DateTimeImmutable $now = null): string
    {
        return $this->db->transaction(function (Database $db) use ($day, $amount, $userId, $now): string {
            $this->cache = [];
            $d = $this->days($now)[$day] ?? null;
            if ($d === null || $d['was'] === null) {
                throw new \DomainException('Ce jour n\'est pas encore reporté.');
            }
            if ($d['amount'] !== $amount) {
                throw new \DomainException('Le montant a changé entre-temps. Vérifiez-le dans Accountable avant de continuer.');
            }
            if ($d['state'] === 'fix') {
                $db->run('UPDATE receipt_days SET kind = :k, amount_cents = :a, tickets = :t, corrected_at = :at WHERE day = :d', [
                    'k' => $d['kind'], 'a' => $d['amount'], 't' => self::json($d['paid']), 'at' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'd' => $day,
                ]);
                $this->trace('receipt_day.correct', $day, $userId, $d['was'], $d['amount']);
            }
            $this->cache = [];

            return self::span($day, $day) . ' : corrigé.';
        });
    }

    private function trace(string $action, string $day, ?int $userId, ?int $before, ?int $after): void
    {
        $this->db->insert('audit_log', [
            'user_id' => $userId, 'action' => $action, 'entity_type' => 'receipt_day', 'entity_id' => (int) str_replace('-', '', $day),
            'old_values' => $before !== null ? json_encode(['amount_cents' => $before]) : null,
            'new_values' => $after !== null ? json_encode(['amount_cents' => $after]) : null,
            'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ]);
    }

    // ------------------------------------------------------------------
    // Le rappel du soir
    // ------------------------------------------------------------------

    /**
     * Le texte du rappel, ou null : pas encore l'heure, magasin fermé
     * aujourd'hui, ou tout est reporté.
     *
     * @return array{title:string, body:string}|null
     */
    public function reminder(?\DateTimeImmutable $now = null): ?array
    {
        $days = $this->days($now);
        $today = $days !== [] ? $days[array_key_last($days)] : null;
        if ($today === null || $today['state'] === 'open' || $today['kind'] === 'closed') {
            return null;
        }
        $todo = array_values(array_filter($days, static fn (array $d): bool => $d['state'] === 'todo'));
        $fix = count(array_filter($days, static fn (array $d): bool => $d['state'] === 'fix'));
        $fixing = $fix > 0 ? $fix . ' jour' . ($fix > 1 ? 's' : '') . ' à corriger.' : '';
        if ($todo === []) {
            return $fix > 0 ? ['title' => 'Recettes : ' . rtrim($fixing, '.'), 'body' => 'Un montant déjà reporté dans Accountable a changé.'] : null;
        }
        if (count($todo) === 1 && $todo[0]['day'] === $today['day']) {
            $n = count($today['paid']);

            return $today['kind'] === 'sales'
                ? ['title' => 'Recettes du jour : ' . CashService::eur($today['amount']), 'body' => trim($n . ' ticket' . ($n > 1 ? 's' : '') . ' à reporter dans Accountable. ' . $fixing)]
                : ['title' => 'Recettes du jour : aucune vente', 'body' => trim('À noter dans Accountable. ' . $fixing)];
        }
        $total = array_sum(array_column($todo, 'amount'));
        $n = count($todo);

        return [
            'title' => $n . ' jour' . ($n > 1 ? 's' : '') . ' à reporter' . ($total > 0 ? ' : ' . CashService::eur($total) : ''),
            'body' => trim(($n > 1 ? 'Depuis le ' : 'Le ') . self::label($todo[0]['day']) . ', dans Accountable. ' . $fixing),
        ];
    }

    // ------------------------------------------------------------------
    // Dates
    // ------------------------------------------------------------------

    /** « lundi 11 janvier », « vendredi 1er janvier ». */
    public static function label(string $day, bool $month = true): string
    {
        $long = (string) preg_replace('/^(\S+) 1 /u', '$1 1er ', DateFmt::long($day, false));

        return $month ? $long : (string) preg_replace('/ \S+$/u', '', $long);
    }

    /** « Lundi 11 janvier », « Du samedi 2 au dimanche 3 janvier ». */
    public static function span(string $from, string $to): string
    {
        if ($from === $to) {
            $l = self::label($from);

            return mb_strtoupper(mb_substr($l, 0, 1)) . mb_substr($l, 1);
        }

        return 'Du ' . self::label($from, substr($from, 0, 7) !== substr($to, 0, 7)) . ' au ' . self::label($to);
    }

    private static function shift(string $day, int $by): string
    {
        return (new \DateTimeImmutable($day))->modify(($by >= 0 ? '+' : '') . $by . ' days')->format('Y-m-d');
    }

    private static function localDay(string $utc): string
    {
        return Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')))->format('Y-m-d');
    }

    /** Début du jour belge, en UTC. */
    private static function utcStart(string $day): string
    {
        return Clock::toUtc(Clock::fromDisplay($day . ' 00:00:00'))->format('Y-m-d H:i:s');
    }

    /** @param array<string, int> $tickets */
    private static function json(array $tickets): string
    {
        return json_encode((object) $tickets, JSON_THROW_ON_ERROR);
    }
}
