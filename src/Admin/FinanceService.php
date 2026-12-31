<?php

declare(strict_types=1);

namespace Keepnew\Admin;

use Keepnew\Cash\CashService;
use Keepnew\Core\Database;
use Keepnew\Invoice\InvoiceService;
use Keepnew\Support\Clock;

/**
 * Finances : ce qu'il reste à facturer, les factures et leur paiement, et les
 * chiffres d'une période.
 *
 * Deux règles tiennent toute la page :
 *  - le paiement d'une facture se lit dans `payments` (le technicien l'y écrit
 *    en fin d'intervention, le bureau le pointe ici) ; `invoices.status = paid`
 *    n'est qu'un reflet ;
 *  - le chiffre d'affaires compte les commandes TERMINÉES, à la date de la
 *    prestation (pas à la date de réservation) : c'est ce qui a été réalisé.
 */
final class FinanceService
{
    /** Libellés des modes de paiement, tels que les lit le bureau. */
    public const METHODS = [
        'qr' => 'QR code',
        'transfer' => 'virement',
        'cash' => 'cash',
        'invoice' => 'sur facture',
        'bancontact' => 'Bancontact',
        'card' => 'carte',
    ];

    /** Modes proposés quand le bureau pointe un paiement reçu. */
    public const MARK_METHODS = ['transfer' => 'Virement', 'qr' => 'QR code', 'cash' => 'Cash'];

    /** Modes proposés à la clôture d'une prestation (app technicien et fiche admin). */
    public const RECORD_METHODS = ['qr' => 'QR code', 'transfer' => 'Virement', 'cash' => 'Cash', 'invoice' => 'Sur facture'];

    public const FILTERS = [
        'toutes' => 'Toutes',
        'a-encaisser' => 'À encaisser',
        'payees' => 'Payées',
        'annulees' => 'Annulées',
    ];

    /** Anciens filtres (liens enregistrés) : ils mènent au filtre qui les remplace. */
    public const FILTER_ALIASES = ['en-attente' => 'a-encaisser', 'non-pointees' => 'a-encaisser'];

    /** Type de facture (paramètre `type` de la liste) → valeur en base. */
    public const TYPES = [
        'F' => ['full', 'Factures complètes'],
        'T' => ['simplified', 'Tickets'],
        'NC' => ['credit_note', 'Notes de crédit'],
    ];

    /** Commande sans facture en vigueur (une facture créditée ne compte plus). */
    private const NO_ACTIVE_INVOICE = "NOT EXISTS (SELECT 1 FROM invoices i WHERE i.booking_id = b.id
                     AND i.status NOT IN ('cancelled', 'credited') AND i.invoice_type <> 'credit_note')";

    /**
     * Factures et état de leur paiement (voir PAY_STATE). Sans prestation
     * (abonnement, prestation supprimée), le paiement suit la facture.
     */
    private const LIST_FROM = "FROM invoices i
                 JOIN customers c ON c.id = i.customer_id
                 LEFT JOIN (
                     SELECT COALESCE(CAST(booking_id AS SIGNED), -CAST(invoice_id AS SIGNED)) AS owner,
                            MAX(status = 'paid') AS has_paid,
                            MAX(status = 'pending') AS has_pending,
                            SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN status = 'paid' THEN method END ORDER BY id DESC), ',', 1) AS paid_method,
                            SUBSTRING_INDEX(GROUP_CONCAT(CASE WHEN status = 'pending' THEN method END ORDER BY id DESC), ',', 1) AS pending_method,
                            MAX(paid_at) AS paid_at
                       FROM payments GROUP BY owner
                 ) p ON p.owner = COALESCE(CAST(i.booking_id AS SIGNED), -CAST(i.id AS SIGNED))";

    /** credit = note de crédit ; credited = annulée par une NC ; paid ; pending = paiement attendu ; none = aucun paiement enregistré. */
    private const PAY_STATE = "CASE WHEN i.invoice_type = 'credit_note' THEN 'credit'
                       WHEN i.status = 'credited' THEN 'credited'
                       WHEN i.status = 'paid' OR p.has_paid = 1 THEN 'paid'
                       WHEN p.has_pending = 1 THEN 'pending'
                       ELSE 'none' END";

    public const PERIODS = ['mois' => 'Mois', 'trimestre' => 'Trimestre', 'annee' => 'Année'];

    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    private const MONTHS_SHORT = ['janv.', 'févr.', 'mars', 'avr.', 'mai', 'juin', 'juil.', 'août', 'sept.', 'oct.', 'nov.', 'déc.'];

    public function __construct(private readonly Database $db)
    {
    }

    // =====================================================================
    // Factures
    // =====================================================================

    /**
     * Les trois chiffres du haut de la page Factures.
     *
     * @return array{month_label:string, collected:int, collected_count:int, pending:int, pending_count:int, pending_oldest_days:int, to_invoice:int}
     */
    public function invoiceKpis(): array
    {
        $local = Clock::toDisplay(Clock::nowUtc());
        $from = Clock::fromDisplay($local->format('Y-m-01 00:00:00'));
        $to = Clock::fromDisplay($local->modify('first day of next month')->format('Y-m-01 00:00:00'));

        $collected = $this->db->selectOne(
            "SELECT COALESCE(SUM(amount_cents), 0) AS s, COUNT(*) AS n FROM payments
              WHERE status = 'paid' AND paid_at >= :f AND paid_at < :t",
            ['f' => $from->format('Y-m-d H:i:s'), 't' => $to->format('Y-m-d H:i:s')],
        ) ?? ['s' => 0, 'n' => 0];
        // Même périmètre que le filtre « À encaisser » de la liste : factures
        // émises, ni payées ni annulées, qu'un paiement soit attendu ou pas
        // encore enregistré.
        $pending = $this->db->selectOne(
            'SELECT COALESCE(SUM(i.total_cents), 0) AS s, COUNT(*) AS n, MIN(i.issued_at) AS oldest '
            . self::LIST_FROM . " WHERE i.status NOT IN ('cancelled', 'draft') AND " . self::PAY_STATE . " IN ('pending', 'none')",
        ) ?? ['s' => 0, 'n' => 0, 'oldest' => null];
        $oldestDays = 0;
        if (!empty($pending['oldest'])) {
            $oldestDays = max(0, (int) floor((Clock::nowUtc()->getTimestamp() - (new \DateTimeImmutable($pending['oldest'] . ' UTC'))->getTimestamp()) / 86400));
        }

        return [
            'month_label' => self::MONTHS[(int) $local->format('n') - 1],
            'collected' => (int) $collected['s'],
            'collected_count' => (int) $collected['n'],
            'pending' => (int) $pending['s'],
            'pending_count' => (int) $pending['n'],
            'pending_oldest_days' => $oldestDays,
            // Prestations terminées sans facture émise : brouillon à relire
            // ou facture à préparer.
            'to_invoice' => (int) $this->db->scalar(
                "SELECT COUNT(*) FROM bookings b
                  WHERE b.status = 'completed' AND NOT EXISTS (SELECT 1 FROM invoices i WHERE i.booking_id = b.id
                     AND i.status NOT IN ('draft', 'cancelled', 'credited') AND i.invoice_type <> 'credit_note')
                    AND " . InvoiceService::billableSql($this->db),
            ),
        ];
    }

    /**
     * Commandes terminées sans facture, la plus ancienne d'abord : c'est elle
     * qui attend depuis le plus longtemps.
     *
     * @return list<array<string, mixed>>
     */
    public function toInvoice(int $limit = 100): array
    {
        return $this->db->select(
            "SELECT b.id, b.reference, b.total_cents,
                    COALESCE(NULLIF(c.company_name, ''), TRIM(CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,'')))) AS customer,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.booking_id = b.id) AS services,
                    (SELECT MIN(j.id) FROM jobs j WHERE j.booking_id = b.id) AS job_id,
                    (SELECT MAX(x.number) FROM invoices x WHERE x.booking_id = b.id AND x.invoice_type = 'credit_note') AS credit_number,
                    COALESCE(
                        (SELECT MAX(h.created_at) FROM booking_status_history h WHERE h.booking_id = b.id AND h.new_status = 'completed'),
                        (SELECT MAX(j.scheduled_end) FROM jobs j WHERE j.booking_id = b.id)
                    ) AS done_at
               FROM bookings b
               JOIN customers c ON c.id = b.customer_id
              WHERE b.status = 'completed' AND " . self::NO_ACTIVE_INVOICE . ' AND ' . InvoiceService::billableSql($this->db) . "
              ORDER BY done_at ASC, b.id ASC
              LIMIT " . max(1, $limit),
        );
    }

    /**
     * Brouillons de facture à relire puis émettre, le plus ancien d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public function drafts(int $limit = 100): array
    {
        return $this->db->select(
            "SELECT i.id, i.booking_id, i.total_cents, i.created_at, i.edited_at,
                    COALESCE(NULLIF(i.bill_name, ''), NULLIF(c.company_name, ''), TRIM(CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,'')))) AS customer,
                    (SELECT GROUP_CONCAT(l.description ORDER BY l.sort_order SEPARATOR ' + ') FROM invoice_lines l WHERE l.invoice_id = i.id AND l.line_total_cents > 0) AS services,
                    (SELECT MIN(j.id) FROM jobs j WHERE j.booking_id = i.booking_id) AS job_id,
                    (SELECT MAX(x.number) FROM invoices x WHERE x.booking_id = i.booking_id AND x.invoice_type = 'credit_note') AS credit_number
               FROM invoices i
               JOIN customers c ON c.id = i.customer_id
              WHERE i.status = 'draft'
              ORDER BY i.created_at ASC, i.id ASC
              LIMIT " . max(1, $limit),
        );
    }

    /**
     * Factures émises, avec l'état de leur paiement, la plus récente d'abord.
     * `months` donne, pour chaque mois (heure belge) présent dans la page, le
     * nombre de factures et leur total sur TOUTE la sélection, pas seulement
     * la page : l'en-tête « Décembre 2026 · 24 factures · 2 640 € » reste juste
     * quand le mois déborde sur la page suivante.
     *
     * @return array{rows:list<array<string,mixed>>, total:int, counts:array<string,int>, months:array<string,array{n:int, total:int}>}
     */
    public function invoices(string $q, string $filter, int $limit, int $offset, string $type = ''): array
    {
        $filter = self::FILTER_ALIASES[$filter] ?? $filter;
        $base = self::LIST_FROM;
        $state = self::PAY_STATE;

        $where = ["i.status NOT IN ('cancelled', 'draft')"];
        $params = [];
        $q = trim($q);
        if ($q !== '') {
            $where[] = "(i.number LIKE :q OR i.bill_name LIKE :q OR c.company_name LIKE :q OR c.email LIKE :q
                         OR CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,'')) LIKE :q
                         OR CONCAT(COALESCE(c.last_name,''), ' ', COALESCE(c.first_name,'')) LIKE :q)";
            $params['q'] = '%' . $q . '%';
        }
        if (isset(self::TYPES[$type])) {
            $where[] = 'i.invoice_type = :t';
            $params['t'] = self::TYPES[$type][0];
        }
        $whereSql = implode(' AND ', $where);

        $countRows = $this->db->select("SELECT {$state} AS st, COUNT(*) AS n {$base} WHERE {$whereSql} GROUP BY st", $params);
        $counts = ['toutes' => 0, 'a-encaisser' => 0, 'payees' => 0, 'annulees' => 0];
        $map = ['paid' => 'payees', 'pending' => 'a-encaisser', 'none' => 'a-encaisser', 'credited' => 'annulees', 'credit' => 'annulees'];
        foreach ($countRows as $r) {
            if (isset($map[$r['st']])) {
                $counts[$map[$r['st']]] += (int) $r['n'];
            }
            $counts['toutes'] += (int) $r['n'];
        }

        $filterSql = match ($filter) {
            'a-encaisser' => " AND {$state} IN ('pending', 'none')",
            'payees' => " AND {$state} = 'paid'",
            'annulees' => " AND {$state} IN ('credited', 'credit')",
            default => '',
        };

        $rows = $this->db->select(
            "SELECT i.id, i.number, i.issued_at, i.total_cents, i.invoice_type, i.peppol_status, i.booking_id, i.status, i.note,
                    i.to_accountable, i.client_via_accountable, i.accountable_sent_at, i.accountable_error, i.bill_company, i.bill_vat,
                    (SELECT o.number FROM invoices o WHERE o.id = i.credits_invoice_id) AS credits_number,
                    (SELECT nc.number FROM invoices nc WHERE nc.credits_invoice_id = i.id ORDER BY nc.id DESC LIMIT 1) AS credited_by,
                    (SELECT MIN(j.id) FROM jobs j WHERE j.booking_id = i.booking_id) AS job_id,
                    COALESCE(NULLIF(i.bill_name, ''), NULLIF(c.company_name, ''), TRIM(CONCAT(COALESCE(c.first_name,''), ' ', COALESCE(c.last_name,'')))) AS customer,
                    IF(c.anonymized_at IS NULL, c.id, NULL) AS customer_id, {$state} AS pay_state,
                    p.paid_method, p.pending_method, p.paid_at, IF(c.anonymized_at IS NULL, c.email, '') AS customer_email,
                    i.booking_id IS NULL AND NOT EXISTS (SELECT 1 FROM subscriptions s WHERE s.invoice_id = i.id) AS alone,
                    (SELECT MAX(n.sent_at) FROM notifications_log n
                      WHERE n.booking_id = i.booking_id AND n.status = 'sent' AND n.sent_at >= i.issued_at
                        AND n.event_key = IF(i.invoice_type = 'credit_note', 'credit_note_issued', 'invoice_issued')) AS emailed_at
               {$base}
              WHERE {$whereSql}{$filterSql}
              ORDER BY i.issued_at DESC, i.id DESC
              LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset),
            $params,
        );

        // Totaux par mois (heure belge) pour les mois visibles sur la page.
        $months = [];
        if ($rows !== []) {
            $newest = (string) $rows[0]['issued_at'];
            $oldest = (string) $rows[count($rows) - 1]['issued_at'];
            $from = Clock::fromDisplay(Clock::toDisplay(new \DateTimeImmutable($oldest . ' UTC'))->format('Y-m-01 00:00:00'));
            $to = Clock::fromDisplay(Clock::toDisplay(new \DateTimeImmutable($newest . ' UTC'))->modify('first day of next month')->format('Y-m-01 00:00:00'));
            $span = $this->db->select(
                "SELECT i.issued_at, i.total_cents, i.invoice_type {$base}
                  WHERE {$whereSql}{$filterSql} AND i.issued_at >= :mf AND i.issued_at < :mt",
                $params + ['mf' => $from->format('Y-m-d H:i:s'), 'mt' => $to->format('Y-m-d H:i:s')],
            );
            foreach ($span as $r) {
                $ym = Clock::toDisplay(new \DateTimeImmutable($r['issued_at'] . ' UTC'))->format('Y-m');
                $months[$ym] ??= ['n' => 0, 'total' => 0];
                $months[$ym]['n']++;
                $months[$ym]['total'] += ($r['invoice_type'] === 'credit_note' ? -1 : 1) * (int) $r['total_cents'];
            }
        }

        return [
            'rows' => $rows,
            'total' => $counts[array_key_exists($filter, $counts) ? $filter : 'toutes'],
            'counts' => $counts,
            'months' => $months,
        ];
    }

    /**
     * Pointe une facture comme payée : le paiement en attente passe à « payé »
     * (avec le mode reçu), ou un paiement est créé s'il n'y en avait pas.
     * Sans effet sur une facture déjà payée.
     */
    public function markPaid(int $invoiceId, string $method, ?int $userId, ?int $cashHolder = null): bool
    {
        if (!array_key_exists($method, self::MARK_METHODS)) {
            $method = 'transfer';
        }
        $invoice = $this->db->selectOne('SELECT id, booking_id, total_cents, status, invoice_type FROM invoices WHERE id = :id', ['id' => $invoiceId]);
        if ($invoice === null || in_array($invoice['status'], ['draft', 'cancelled', 'credited'], true) || $invoice['invoice_type'] === 'credit_note') {
            return false;
        }
        $bookingId = $invoice['booking_id'] !== null ? (int) $invoice['booking_id'] : null;

        return (bool) $this->db->transaction(function (Database $db) use ($invoice, $invoiceId, $bookingId, $method, $userId, $cashHolder): bool {
            $now = Clock::nowUtc()->format('Y-m-d H:i:s');
            $holder = CashService::holderColumn($db, $method, $cashHolder);
            [$own, $key] = $bookingId !== null ? ['booking_id = :k', $bookingId] : ['booking_id IS NULL AND invoice_id = :k', $invoiceId];
            $alreadyPaid = $db->scalar("SELECT id FROM payments WHERE {$own} AND status = 'paid' LIMIT 1", ['k' => $key]) !== null;

            if (!$alreadyPaid) {
                $pendingId = $db->scalar("SELECT id FROM payments WHERE {$own} AND status = 'pending' ORDER BY id DESC LIMIT 1", ['k' => $key]);
                if ($pendingId !== null) {
                    $db->run(
                        "UPDATE payments SET status = 'paid', method = :m, paid_at = :now, invoice_id = :i" . ($holder !== [] ? ', cash_technician_id = :cash_technician_id' : '') . ' WHERE id = :id',
                        ['m' => $method, 'now' => $now, 'i' => $invoiceId, 'id' => (int) $pendingId] + $holder,
                    );
                } else {
                    $db->insert('payments', [
                        'booking_id' => $bookingId,
                        'invoice_id' => $invoiceId,
                        'gateway' => 'null',
                        'method' => $method,
                        'amount_cents' => (int) $invoice['total_cents'],
                        'status' => 'paid',
                        'paid_at' => $now,
                        'collected_by' => $userId,
                    ] + $holder);
                }
            }

            $db->run("UPDATE invoices SET status = 'paid' WHERE id = :id", ['id' => $invoiceId]);
            if ($bookingId !== null) {
                $db->run("UPDATE bookings SET payment_status = 'paid' WHERE id = :id", ['id' => $bookingId]);
            }

            return true;
        });
    }

    /**
     * Note le paiement d'une commande, comme l'app technicien : QR code et
     * cash sont reçus tout de suite ; virement et « sur facture » restent en
     * attente, sauf si $received (le bureau a vu l'argent arriver). Un
     * paiement en attente est mis à jour plutôt que doublé.
     *
     * $cashHolder : l'ouvrier qui a l'argent d'un paiement en cash (null = la
     * caisse du bureau).
     *
     * @return 'paid'|'pending'|'already'|'invalid'
     */
    public function recordPayment(int $bookingId, string $method, int $amountCents, ?int $userId, ?bool $received = null, ?int $cashHolder = null): string
    {
        if (!array_key_exists($method, self::RECORD_METHODS) || $amountCents <= 0) {
            return 'invalid';
        }
        $paidNow = $received ?? in_array($method, ['qr', 'cash'], true);

        return (string) $this->db->transaction(function (Database $db) use ($bookingId, $method, $amountCents, $userId, $paidNow, $cashHolder): string {
            if ($db->scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'paid' LIMIT 1", ['b' => $bookingId]) !== null) {
                return 'already';
            }
            $now = Clock::nowUtc()->format('Y-m-d H:i:s');
            $invoice = $db->selectOne(
                'SELECT id FROM invoices WHERE booking_id = :b AND ' . InvoiceService::ISSUED . ' ORDER BY id DESC LIMIT 1',
                ['b' => $bookingId],
            );
            $fields = [
                'method' => $method,
                'amount_cents' => $amountCents,
                'status' => $paidNow ? 'paid' : 'pending',
                'paid_at' => $paidNow ? $now : null,
                'invoice_id' => $invoice !== null ? (int) $invoice['id'] : null,
            ] + CashService::holderColumn($db, $method, $cashHolder);
            $pendingId = $db->scalar("SELECT id FROM payments WHERE booking_id = :b AND status = 'pending' ORDER BY id DESC LIMIT 1", ['b' => $bookingId]);
            if ($pendingId !== null) {
                $db->run(
                    'UPDATE payments SET ' . implode(', ', array_map(static fn (string $c): string => $c . ' = :' . $c, array_keys($fields))) . ' WHERE id = :id',
                    $fields + ['id' => (int) $pendingId],
                );
            } else {
                $db->insert('payments', $fields + ['booking_id' => $bookingId, 'gateway' => 'null', 'collected_by' => $userId]);
            }
            $db->run('UPDATE bookings SET payment_status = :p WHERE id = :id', ['p' => $paidNow ? 'paid' : 'pending', 'id' => $bookingId]);
            if ($paidNow && $invoice !== null) {
                $db->run("UPDATE invoices SET status = 'paid' WHERE id = :id", ['id' => (int) $invoice['id']]);
            }

            return $paidNow ? 'paid' : 'pending';
        });
    }

    // =====================================================================
    // Chiffres
    // =====================================================================

    /**
     * Bornes locales d'une période : [début, fin) et ses voisines.
     *
     * @return array{period:string, from:\DateTimeImmutable, to:\DateTimeImmutable, year:int, label:string, prev:string, next:string, anchor:string, months:list<int>}
     */
    public function period(string $period, string $anchor): array
    {
        $period = array_key_exists($period, self::PERIODS) ? $period : 'mois';
        $tz = new \DateTimeZone('Europe/Brussels');
        $today = Clock::toDisplay(Clock::nowUtc());
        $a = preg_match('/^\d{4}-\d{2}$/', $anchor) === 1
            ? \DateTimeImmutable::createFromFormat('!Y-m', $anchor, $tz)
            : (preg_match('/^\d{4}$/', $anchor) === 1 ? \DateTimeImmutable::createFromFormat('!Y-m', $anchor . '-' . $today->format('m'), $tz) : false);
        if ($a === false || (int) $a->format('Y') < 2000 || (int) $a->format('Y') > 2100) {
            $a = new \DateTimeImmutable($today->format('Y-m-01'), $tz);
        }
        $year = (int) $a->format('Y');
        $month = (int) $a->format('n');

        if ($period === 'annee') {
            $from = new \DateTimeImmutable("{$year}-01-01", $tz);
            $to = $from->modify('+1 year');
            $label = (string) $year;
            $step = '1 year';
            $months = range(1, 12);
        } elseif ($period === 'trimestre') {
            $q = intdiv($month - 1, 3) + 1;
            $first = ($q - 1) * 3 + 1;
            $from = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $first), $tz);
            $to = $from->modify('+3 months');
            $label = ($q === 1 ? '1er' : $q . 'e') . ' trimestre ' . $year;
            $step = '3 months';
            $months = range($first, $first + 2);
        } else {
            $from = new \DateTimeImmutable(sprintf('%d-%02d-01', $year, $month), $tz);
            $to = $from->modify('+1 month');
            $label = ucfirst(self::MONTHS[$month - 1]) . ' ' . $year;
            $step = '1 month';
            $months = [$month];
        }

        return [
            'period' => $period,
            'from' => $from,
            'to' => $to,
            'year' => $year,
            'label' => $label,
            'prev' => $from->modify('-' . $step)->format('Y-m'),
            'next' => $from->modify('+' . $step)->format('Y-m'),
            'anchor' => $from->format('Y-m'),
            'months' => $months,
        ];
    }

    /**
     * Les chiffres d'une période, et le détail mois par mois de son année.
     *
     * @param array{from:\DateTimeImmutable, to:\DateTimeImmutable, year:int, months:list<int>} $p
     * @return array<string, mixed>
     */
    public function report(array $p): array
    {
        $tz = new \DateTimeZone('Europe/Brussels');
        $year = $p['year'];
        $yearFrom = new \DateTimeImmutable("{$year}-01-01", $tz);
        $yearTo = $yearFrom->modify('+1 year');

        // Commandes terminées de l'année, datées par leur prestation.
        $rows = $this->completedBetween($yearFrom, $yearTo);

        $nowLocal = Clock::toDisplay(Clock::nowUtc());
        $byMonth = [];
        for ($m = 1; $m <= 12; $m++) {
            $byMonth[$m] = ['month' => $m, 'label' => self::MONTHS_SHORT[$m - 1], 'name' => self::MONTHS[$m - 1],
                'revenue' => 0, 'count' => 0, 'in_period' => in_array($m, $p['months'], true),
                'current' => (int) $nowLocal->format('Y') === $year && (int) $nowLocal->format('n') === $m,
                'future' => sprintf('%d-%02d', $year, $m) > $nowLocal->format('Y-m')];
        }

        $revenue = 0;
        $count = 0;
        $ids = [];
        $customers = [];
        foreach ($rows as $r) {
            $local = Clock::toDisplay(new \DateTimeImmutable($r['first_start'] . ' UTC'));
            $m = (int) $local->format('n');
            $byMonth[$m]['revenue'] += (int) $r['total_cents'];
            $byMonth[$m]['count']++;
            if ($local >= $p['from'] && $local < $p['to']) {
                $revenue += (int) $r['total_cents'];
                $count++;
                $ids[] = (int) $r['id'];
                $customers[(int) $r['customer_id']] = true;
            }
        }

        // Même période, un an plus tôt.
        $prevRows = $this->completedBetween($p['from']->modify('-1 year'), $p['to']->modify('-1 year'));
        $prevRevenue = array_sum(array_map(static fn (array $r): int => (int) $r['total_cents'], $prevRows));

        // Clients revenus : déjà servis avant le début de la période.
        $returning = 0;
        if ($customers !== []) {
            $in = implode(',', array_map('intval', array_keys($customers)));
            $returning = (int) $this->db->scalar(
                "SELECT COUNT(DISTINCT b.customer_id) FROM bookings b
                  WHERE b.customer_id IN ({$in}) AND b.status = 'completed'
                    AND (SELECT MIN(j.scheduled_start) FROM jobs j WHERE j.booking_id = b.id) < :f",
                ['f' => Clock::toUtc($p['from'])->format('Y-m-d H:i:s')],
            );
        }

        // Déjà réservé d'ici la fin de la période (prestations pas encore faites).
        $booked = ['s' => 0, 'n' => 0];
        $nowUtc = Clock::nowUtc();
        $toUtc = Clock::toUtc($p['to']);
        if ($toUtc > $nowUtc) {
            $fromUtc = max($nowUtc, Clock::toUtc($p['from']));
            $booked = $this->db->selectOne(
                "SELECT COALESCE(SUM(t.total_cents), 0) AS s, COUNT(*) AS n FROM (
                    SELECT b.total_cents, MIN(j.scheduled_start) AS first_start
                      FROM bookings b JOIN jobs j ON j.booking_id = b.id
                     WHERE b.status IN ('pending','confirmed','in_progress') AND j.status <> 'cancelled'
                     GROUP BY b.id
                 ) t WHERE t.first_start >= :f AND t.first_start < :t",
                ['f' => $fromUtc->format('Y-m-d H:i:s'), 't' => $toUtc->format('Y-m-d H:i:s')],
            ) ?? $booked;
        }

        // Réservation en ligne sur la période.
        $fromSql = Clock::toUtc($p['from'])->format('Y-m-d H:i:s');
        $toSql = $toUtc->format('Y-m-d H:i:s');
        $carts = $this->db->selectOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(status = 'converted'), 0) AS ok FROM carts
              WHERE created_at >= :f AND created_at < :t",
            ['f' => $fromSql, 't' => $toSql],
        ) ?? ['n' => 0, 'ok' => 0];
        $cancel = $this->db->selectOne(
            "SELECT COUNT(*) AS n, COALESCE(SUM(status = 'cancelled'), 0) AS c FROM bookings
              WHERE status <> 'draft' AND created_at >= :f AND created_at < :t",
            ['f' => $fromSql, 't' => $toSql],
        ) ?? ['n' => 0, 'c' => 0];

        return [
            'revenue' => $revenue,
            'count' => $count,
            'avg' => $count > 0 ? intdiv($revenue, $count) : 0,
            'prev_revenue' => $prevRevenue,
            'growth' => $prevRevenue > 0 ? (int) round(($revenue - $prevRevenue) / $prevRevenue * 100) : null,
            'customers' => count($customers),
            'returning_pct' => $customers !== [] ? (int) round($returning / count($customers) * 100) : null,
            'booked' => (int) $booked['s'],
            'booked_count' => (int) $booked['n'],
            'by_month' => array_values($byMonth),
            'by_category' => $this->byCategory($ids),
            'by_technician' => $this->byTechnician($ids),
            'carts' => (int) $carts['n'],
            'carts_ok' => (int) $carts['ok'],
            'bookings_made' => (int) $cancel['n'],
            'bookings_cancelled' => (int) $cancel['c'],
        ];
    }

    /**
     * @return list<array{id:int|string, customer_id:int|string, total_cents:int|string, first_start:string}>
     */
    private function completedBetween(\DateTimeImmutable $fromLocal, \DateTimeImmutable $toLocal): array
    {
        return $this->db->select(
            "SELECT t.* FROM (
                SELECT b.id, b.customer_id, b.total_cents, MIN(j.scheduled_start) AS first_start
                  FROM bookings b JOIN jobs j ON j.booking_id = b.id
                 WHERE b.status = 'completed'
                 GROUP BY b.id
             ) t WHERE t.first_start >= :f AND t.first_start < :t",
            ['f' => Clock::toUtc($fromLocal)->format('Y-m-d H:i:s'), 't' => Clock::toUtc($toLocal)->format('Y-m-d H:i:s')],
        );
    }

    /**
     * Chiffre d'affaires par catégorie de service. Les lignes de commande sont
     * HTVA avant remise ; chacune reçoit sa part du total TVAC de sa commande,
     * pour que la somme retombe exactement sur le chiffre d'affaires.
     *
     * @param list<int> $bookingIds
     * @return list<array{name:string, revenue:int}>
     */
    private function byCategory(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }
        $in = implode(',', $bookingIds);

        return array_map(static fn (array $r): array => ['name' => (string) $r['name'], 'revenue' => (int) $r['revenue']], $this->db->select(
            "SELECT COALESCE(pc.name, sc.name, 'Autre') AS name,
                    COALESCE(SUM(ROUND(bi.line_total_cents * b.total_cents / NULLIF(bt.ht_sum, 0))), 0) AS revenue
               FROM booking_items bi
               JOIN bookings b ON b.id = bi.booking_id
               JOIN (SELECT booking_id, SUM(line_total_cents) AS ht_sum FROM booking_items WHERE booking_id IN ({$in}) GROUP BY booking_id) bt ON bt.booking_id = b.id
               LEFT JOIN services s ON s.id = bi.service_id
               LEFT JOIN service_categories sc ON sc.id = s.category_id
               LEFT JOIN service_categories pc ON pc.id = sc.parent_id
              WHERE bi.booking_id IN ({$in})
              GROUP BY name ORDER BY revenue DESC",
        ));
    }

    /**
     * @param list<int> $bookingIds
     * @return list<array{id:int, name:string, revenue:int, jobs:int}>
     */
    private function byTechnician(array $bookingIds): array
    {
        if ($bookingIds === []) {
            return [];
        }
        $in = implode(',', $bookingIds);
        // Une commande peut avoir plusieurs rendez-vous (anciennes commandes) :
        // son total est partagé à parts égales entre ses rendez-vous terminés.
        $rows = $this->db->select(
            "SELECT t.id, t.first_name, t.last_name, COUNT(*) AS jobs,
                    COALESCE(SUM(ROUND(b.total_cents / jc.n)), 0) AS revenue
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN (SELECT booking_id, COUNT(*) AS n FROM jobs WHERE booking_id IN ({$in}) AND status <> 'cancelled' GROUP BY booking_id) jc ON jc.booking_id = b.id
               JOIN technicians t ON t.id = j.technician_id
              WHERE j.booking_id IN ({$in}) AND j.status <> 'cancelled'
              GROUP BY t.id ORDER BY revenue DESC",
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => trim($r['first_name'] . ' ' . mb_substr((string) $r['last_name'], 0, 1) . '.'),
            'revenue' => (int) $r['revenue'],
            'jobs' => (int) $r['jobs'],
        ], $rows);
    }
}
