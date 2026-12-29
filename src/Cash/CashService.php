<?php

declare(strict_types=1);

namespace Keepnew\Cash;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Suivi du cash : chaque ouvrier a un portefeuille, le bureau a une caisse.
 *
 *  - Entrées automatiques : chaque paiement en cash reçu (rendez-vous,
 *    atelier, tapis) va à celui qui a l'argent (payments.cash_technician_id,
 *    NULL = le bureau).
 *  - Le reste se note : dépôt en banque, remise au bureau, fond de base,
 *    dépense, correction (cash_movements). Rien ne s'efface : on annule.
 *  - Le suivi commence à une date choisie (cash.start_date), avec le montant
 *    réel de chacun ce jour-là. Les paiements d'avant ne comptent pas.
 *
 * Le fond de base est la monnaie que l'ouvrier garde sur lui : il est dans
 * son solde, jamais dans « à remettre ».
 */
final class CashService
{
    public const KINDS = [
        'bank' => 'Déposé en banque',
        'handover' => 'Remis au bureau',
        'float' => 'Fond de base donné',
        'expense' => 'Dépense payée en cash',
        'correction' => 'Correction',
        'opening' => 'Montant de départ',
    ];

    /** Le bureau, dans les tableaux indexés par ouvrier. */
    public const OFFICE = 0;

    private const MAX_CENTS = 10_000_000;

    /** @var list<array<string, mixed>>|null */
    private ?array $entries = null;

    public function __construct(private readonly Database $db)
    {
    }

    /** La migration 030 est-elle importée ? */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'cash_movements', 'id') && SchemaStatus::hasColumn($db, 'payments', 'cash_technician_id');
    }

    /**
     * Colonne à ajouter à un paiement pour dire qui a l'argent (rien tant que
     * la migration n'est pas importée).
     *
     * @return array<string, int|null>
     */
    public static function holderColumn(Database $db, string $method, ?int $technicianId): array
    {
        return SchemaStatus::hasColumn($db, 'payments', 'cash_technician_id')
            ? ['cash_technician_id' => $method === 'cash' ? $technicianId : null]
            : [];
    }

    // ---------------------------------------------------------------------
    // Réglages
    // ---------------------------------------------------------------------

    public function startDate(): ?string
    {
        $v = trim((string) $this->setting('cash.start_date'));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 ? $v : null;
    }

    public function alertCents(): int
    {
        $v = $this->setting('cash.alert_cents');

        return $v !== null && is_numeric($v) && (int) $v > 0 ? (int) $v : 30000;
    }

    public function setAlertCents(int $cents): void
    {
        if ($cents < 100 || $cents > self::MAX_CENTS) {
            throw new \DomainException('Seuil d\'alerte invalide.');
        }
        $this->writeSetting('cash.alert_cents', (string) $cents);
    }

    /**
     * Ouvriers à suivre : les actifs, et ceux qui ont encore un mouvement.
     *
     * @return array<int, array{id:int, name:string, first:string, active:bool}>
     */
    public function technicians(): array
    {
        $out = [];
        $rows = $this->db->select(
            'SELECT id, first_name, last_name, is_active FROM technicians
              WHERE is_active = 1
                 OR id IN (SELECT technician_id FROM cash_movements WHERE technician_id IS NOT NULL AND cancelled_at IS NULL)
              ORDER BY is_active DESC, first_name, last_name',
        );
        $firsts = array_count_values(array_map(static fn (array $r): string => mb_strtolower(trim((string) $r['first_name'])), $rows));
        foreach ($rows as $r) {
            $first = trim((string) $r['first_name']);
            $name = trim($first . ' ' . $r['last_name']);
            $out[(int) $r['id']] = [
                'id' => (int) $r['id'],
                'name' => $name,
                // Deux Karim : on les distingue par l'initiale du nom.
                'first' => ($firsts[mb_strtolower($first)] ?? 0) > 1 ? $first . ' ' . mb_substr((string) $r['last_name'], 0, 1) . '.' : ($first !== '' ? $first : $name),
                'active' => (int) $r['is_active'] === 1,
            ];
        }

        return $out;
    }

    /**
     * « Qui a l'argent ? » dans les formulaires de paiement du bureau : les
     * ouvriers, puis le bureau. Vide tant que la migration 030 manque.
     *
     * @return array<int, string>
     */
    public static function holderChoices(Database $db): array
    {
        if (!self::enabled($db)) {
            return [];
        }
        $out = [];
        foreach ((new self($db))->technicians() as $id => $t) {
            if ($t['active']) {
                $out[$id] = $t['name'];
            }
        }

        return $out + [self::OFFICE => 'Le bureau'];
    }

    // ---------------------------------------------------------------------
    // Écritures
    // ---------------------------------------------------------------------

    /**
     * Toutes les lignes du suivi, de la plus ancienne à la plus récente.
     * `effects` : ce que la ligne change pour chacun (id de l'ouvrier, ou
     * OFFICE), en centimes signés.
     *
     * @return list<array{date:string, kind:string, label:string, detail:string, amount:int, float:int,
     *                     technician_id:?int, effects:array<int,int>, movement_id:?int, job_id:?int,
     *                     receipt:bool, cancelled:bool, sort:string, by:string}>
     */
    public function entries(): array
    {
        if ($this->entries !== null) {
            return $this->entries;
        }
        $start = $this->startDate();
        if ($start === null || !self::enabled($this->db)) {
            return $this->entries = [];
        }
        $out = [];
        // Marge d'un jour : paid_at est en UTC, le jour se lit à l'heure belge.
        $payments = $this->db->select(
            "SELECT p.id, p.amount_cents, p.paid_at, p.cash_technician_id, b.notes,
                    COALESCE(b.reference, (SELECT number FROM invoices WHERE id = p.invoice_id)) AS reference,
                    (SELECT MIN(j.id) FROM jobs j WHERE j.booking_id = p.booking_id) AS job_id,
                    COALESCE((SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.booking_id = p.booking_id),
                             (SELECT GROUP_CONCAT(l.description ORDER BY l.sort_order, l.id SEPARATOR ' + ') FROM invoice_lines l WHERE l.invoice_id = p.invoice_id AND l.line_total_cents > 0)) AS services
               FROM payments p LEFT JOIN bookings b ON b.id = p.booking_id
              WHERE p.method = 'cash' AND p.status = 'paid' AND p.paid_at IS NOT NULL
                AND p.paid_at >= DATE_SUB(:s, INTERVAL 1 DAY)
              ORDER BY p.paid_at, p.id",
            ['s' => $start],
        );
        foreach ($payments as $p) {
            $local = Clock::toDisplay(new \DateTimeImmutable((string) $p['paid_at'], new \DateTimeZone('UTC')));
            if ($local->format('Y-m-d') < $start) {
                continue;
            }
            $isRug = str_starts_with((string) ($p['notes'] ?? ''), 'Tapis · commande');
            $services = trim((string) ($p['services'] ?? ''));
            $tech = $p['cash_technician_id'] !== null ? (int) $p['cash_technician_id'] : null;
            $out[] = [
                'date' => $local->format('Y-m-d'), 'kind' => 'payment', 'label' => $isRug ? 'Tapis' : 'Prestation',
                'detail' => implode(' · ', array_filter([mb_strimwidth($services, 0, 48, '…'), (string) ($p['reference'] ?? '')])),
                'amount' => (int) $p['amount_cents'], 'float' => 0, 'technician_id' => $tech,
                'effects' => [$tech ?? self::OFFICE => (int) $p['amount_cents']],
                'movement_id' => null, 'job_id' => $p['job_id'] !== null ? (int) $p['job_id'] : null,
                'receipt' => false, 'cancelled' => false, 'sort' => $local->format('Y-m-d') . ' 1' . $local->format('His'), 'by' => '',
            ];
        }
        $moves = $this->db->select(
            "SELECT m.*, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name
               FROM cash_movements m LEFT JOIN users u ON u.id = m.created_by ORDER BY m.moved_on, m.id",
        );
        foreach ($moves as $m) {
            $cancelled = $m['cancelled_at'] !== null;
            $tech = $m['technician_id'] !== null ? (int) $m['technician_id'] : null;
            $amount = (int) $m['amount_cents'];
            $me = $tech ?? self::OFFICE;
            $effects = $cancelled ? [] : match ((string) $m['kind']) {
                'handover' => [$me => -$amount, self::OFFICE => $amount],
                'bank', 'expense' => [$me => -$amount],
                // Le fond de base sort de la caisse du bureau.
                'float' => [$me => $amount, self::OFFICE => -$amount],
                default => [$me => $amount], // opening, correction
            };
            $out[] = [
                'date' => (string) $m['moved_on'], 'kind' => (string) $m['kind'],
                'label' => $m['kind'] === 'float' && $amount === 0 ? 'Fond de base modifié' : self::KINDS[$m['kind']],
                'detail' => trim((string) ($m['note'] ?? '')),
                'amount' => $amount, 'float' => $cancelled ? 0 : (int) $m['float_cents'], 'technician_id' => $tech,
                'effects' => $effects, 'movement_id' => (int) $m['id'], 'job_id' => null,
                'receipt' => trim((string) ($m['receipt_path'] ?? '')) !== '', 'cancelled' => $cancelled,
                // Le montant de départ passe avant tout ce qui arrive ce jour-là.
                'sort' => $m['moved_on'] . ($m['kind'] === 'opening' ? ' 0' : ' 1' . Clock::format(new \DateTimeImmutable((string) $m['created_at'], new \DateTimeZone('UTC')), 'His')),
                'by' => (string) ($m['user_name'] ?? ''),
            ];
        }
        usort($out, static fn (array $a, array $b): int => $a['sort'] <=> $b['sort']);

        return $this->entries = $out;
    }

    /** Solde de quelqu'un (ouvrier, ou OFFICE), jusqu'à cette date comprise. */
    public function balance(int $holder, ?string $until = null): int
    {
        $sum = 0;
        foreach ($this->entries() as $e) {
            if ($until === null || $e['date'] <= $until) {
                $sum += $e['effects'][$holder] ?? 0;
            }
        }

        return $sum;
    }

    /** Fond de base d'un ouvrier à cette date. */
    public function floatOf(int $technicianId, ?string $until = null): int
    {
        $sum = 0;
        foreach ($this->entries() as $e) {
            if ($e['technician_id'] === $technicianId && ($until === null || $e['date'] <= $until)) {
                $sum += $e['float'];
            }
        }

        return $sum;
    }

    /**
     * Le mois en un coup d'œil : une ligne par ouvrier, et la caisse du bureau.
     *
     * @return array{month:string, label:string, prev:?string, next:?string, prev_label:string, rows:list<array<string,mixed>>,
     *               total:array<string,int>, office:array<string,int>, bank:int, received:int, floats:int, other:bool}
     */
    public function month(string $month): array
    {
        $m = $this->monthBounds($month);
        $zero = ['report' => 0, 'received' => 0, 'handover' => 0, 'bank' => 0, 'expense' => 0, 'other' => 0, 'balance' => 0, 'float' => 0, 'due' => 0];
        $cols = [self::OFFICE => $zero];
        foreach ($this->technicians() as $id => $t) {
            $cols[$id] = $zero;
        }
        foreach ($this->entries() as $e) {
            foreach ($e['effects'] as $holder => $cents) {
                if (!isset($cols[$holder]) || $e['date'] > $m['to']) {
                    continue;
                }
                $cols[$holder]['balance'] += $cents;
                if ($e['date'] < $m['from'] || $e['kind'] === 'opening') {
                    $cols[$holder]['report'] += $cents;
                    continue;
                }
                $col = ['payment' => 'received', 'handover' => 'handover', 'bank' => 'bank', 'expense' => 'expense'][$e['kind']] ?? 'other';
                $cols[$holder][$col] += $cents;
            }
            if ($e['technician_id'] !== null && $e['date'] <= $m['to'] && isset($cols[$e['technician_id']])) {
                $cols[$e['technician_id']]['float'] += $e['float'];
            }
        }
        $rows = [];
        $total = $zero;
        foreach ($this->technicians() as $id => $t) {
            $c = $cols[$id];
            $c['due'] = $c['balance'] - $c['float'];
            foreach ($c as $k => $v) {
                $total[$k] += $v;
            }
            $rows[] = $c + ['id' => $id, 'name' => $t['name'], 'first' => $t['first'], 'active' => $t['active']];
        }
        $office = $cols[self::OFFICE];

        return $m + [
            'rows' => $rows,
            'total' => $total,
            'office' => $office,
            'bank' => -$total['bank'] - $office['bank'],
            'received' => $total['received'] + $office['received'],
            'floats' => $total['float'],
            'other' => array_filter($rows, static fn (array $r): bool => $r['other'] !== 0) !== [],
        ];
    }

    /**
     * Le détail d'un ouvrier (ou du bureau) pour un mois : lignes avec solde,
     * de la plus récente à la plus ancienne.
     *
     * @return array<string, mixed>
     */
    public function ledger(int $holder, string $month): array
    {
        $m = $this->monthBounds($month);
        $report = 0;
        $balance = 0;
        $lines = [];
        foreach ($this->entries() as $e) {
            $mine = isset($e['effects'][$holder]) || ($e['technician_id'] ?? self::OFFICE) === $holder;
            if (!$mine || $e['date'] > $m['to']) {
                continue;
            }
            $cents = $e['effects'][$holder] ?? 0;
            $balance += $cents;
            if ($e['date'] < $m['from']) {
                $report += $cents;
                continue;
            }
            $lines[] = $e + ['cents' => $e['cancelled'] ? $this->signedFor($e, $holder) : $cents, 'balance' => $balance];
        }

        return $m + [
            'report' => $report,
            'balance' => $balance,
            'float' => $holder !== self::OFFICE ? $this->floatOf($holder, $m['to']) : 0,
            'lines' => array_reverse($lines),
        ];
    }

    /**
     * Mois par mois : solde et « à remettre » à la fin de chacun (6 derniers).
     *
     * @return list<array{month:string, label:string, balance:int, due:int}>
     */
    public function history(int $holder, int $count = 6): array
    {
        $start = $this->startDate();
        if ($start === null) {
            return [];
        }
        $out = [];
        $cursor = new \DateTimeImmutable($this->today());
        $cursor = $cursor->modify('first day of this month');
        for ($i = 0; $i < $count && $cursor->format('Y-m') >= substr($start, 0, 7); $i++) {
            $b = $this->monthBounds($cursor->format('Y-m'));
            $balance = $this->balance($holder, $b['to']);
            $out[] = ['month' => $b['month'], 'label' => $b['label'], 'balance' => $balance,
                'due' => $balance - ($holder !== self::OFFICE ? $this->floatOf($holder, $b['to']) : 0)];
            $cursor = $cursor->modify('-1 month');
        }

        return $out;
    }

    /** Cash reçu par un ouvrier un jour donné (même avant le début du suivi). */
    public static function receivedOn(Database $db, int $technicianId, string $date, ?int $userId = null): int
    {
        $w = \Keepnew\Availability\ScheduleBuilder::windowForDate($date, '00:00', '23:59');
        [$who, $id] = SchemaStatus::hasColumn($db, 'payments', 'cash_technician_id') ? ['cash_technician_id', $technicianId] : ['collected_by', $userId ?? 0];

        return (int) $db->scalar(
            "SELECT COALESCE(SUM(amount_cents), 0) FROM payments
              WHERE method = 'cash' AND status = 'paid' AND {$who} = :t AND paid_at >= :f AND paid_at < DATE_ADD(:u, INTERVAL 1 MINUTE)",
            ['t' => $id, 'f' => $w->start->format('Y-m-d H:i:s'), 'u' => $w->end->format('Y-m-d H:i:s')],
        );
    }

    // ---------------------------------------------------------------------
    // Actions du bureau
    // ---------------------------------------------------------------------

    /**
     * Démarre (ou redémarre) le suivi : la date, et le cash réel de chacun ce
     * jour-là. Un ancien montant de départ est annulé, puis remplacé.
     *
     * @param array<int, array{cash:int, float:int}> $amounts par ouvrier ; OFFICE pour le bureau
     */
    public function start(string $date, array $amounts, ?int $userId): void
    {
        $this->checkDate($date, false);
        foreach ($amounts as $a) {
            if ($a['cash'] < 0 || $a['float'] < 0 || $a['cash'] > self::MAX_CENTS || $a['float'] > self::MAX_CENTS) {
                throw new \DomainException('Un montant de départ est invalide.');
            }
        }
        $first = $this->db->scalar("SELECT MIN(moved_on) FROM cash_movements WHERE cancelled_at IS NULL AND kind <> 'opening'");
        if ($first !== null && (string) $first < $date) {
            throw new \DomainException('Des mouvements sont déjà notés avant cette date (le premier : ' . \Keepnew\Support\DateFmt::eu((string) $first) . '). Choisissez une date plus ancienne ou annulez-les.');
        }
        $this->db->transaction(function (Database $db) use ($date, $amounts, $userId): void {
            $now = Clock::nowUtc()->format('Y-m-d H:i:s');
            $db->run("UPDATE cash_movements SET cancelled_at = :n, cancelled_by = :u WHERE kind = 'opening' AND cancelled_at IS NULL", ['n' => $now, 'u' => $userId]);
            foreach ($amounts as $holder => $a) {
                if ($a['cash'] === 0 && $a['float'] === 0) {
                    continue;
                }
                $db->insert('cash_movements', [
                    'moved_on' => $date, 'kind' => 'opening', 'technician_id' => $holder === self::OFFICE ? null : $holder,
                    'amount_cents' => $a['cash'], 'float_cents' => $holder === self::OFFICE ? 0 : $a['float'],
                    'created_by' => $userId, 'created_at' => $now,
                ]);
            }
            $this->writeSetting('cash.start_date', $date);
        });
        $this->entries = null;
    }

    /**
     * Note un mouvement. $amount : positif, sauf pour une correction (signée).
     *
     * @throws \DomainException message à afficher
     */
    public function add(string $kind, int $holder, string $date, int $amount, string $note, ?string $receipt, ?int $userId): int
    {
        if (!in_array($kind, ['bank', 'handover', 'float', 'expense', 'correction'], true)) {
            throw new \DomainException('Choisissez le type de mouvement.');
        }
        $this->checkDate($date, true);
        if ($holder !== self::OFFICE && !isset($this->technicians()[$holder])) {
            throw new \DomainException('Choisissez qui est concerné.');
        }
        if ($holder === self::OFFICE && in_array($kind, ['handover', 'float'], true)) {
            throw new \DomainException('Choisissez un ouvrier : ce mouvement va de lui au bureau, ou du bureau à lui.');
        }
        if ($amount === 0 || abs($amount) > self::MAX_CENTS || ($amount < 0 && $kind !== 'correction')) {
            throw new \DomainException('Indiquez un montant.');
        }
        $note = mb_substr(trim($note), 0, 255);
        if ($kind === 'correction' && $note === '') {
            throw new \DomainException('Une correction demande une note : dites pourquoi.');
        }

        return $this->insert($kind, $holder, $date, $amount, $kind === 'float' ? $amount : 0, $note, $receipt, $userId);
    }

    /** Fixe le fond de base d'un ouvrier (aucun argent ne change de main). */
    public function setFloat(int $technicianId, int $cents, ?int $userId): void
    {
        $this->checkDate($this->today(), true);
        if (!isset($this->technicians()[$technicianId]) || $cents < 0 || $cents > self::MAX_CENTS) {
            throw new \DomainException('Fond de base invalide.');
        }
        $delta = $cents - $this->floatOf($technicianId);
        if ($delta !== 0) {
            $this->insert('float', $technicianId, $this->today(), 0, $delta, 'Nouveau fond de base : ' . self::eur($cents), null, $userId);
        }
    }

    /**
     * Caisse comptée : l'écart avec le solde attendu devient une correction.
     *
     * @return int écart en centimes (0 = juste)
     */
    public function count(int $holder, int $counted, string $note, ?int $userId): int
    {
        $this->checkDate($this->today(), true);
        if ($counted < 0 || $counted > self::MAX_CENTS || ($holder !== self::OFFICE && !isset($this->technicians()[$holder]))) {
            throw new \DomainException('Indiquez le montant compté.');
        }
        $expected = $this->balance($holder);
        $gap = $counted - $expected;
        $text = 'Caisse comptée : ' . self::eur($counted) . ($gap === 0 ? ', juste' : ' au lieu de ' . self::eur($expected));
        $this->insert('correction', $holder, $this->today(), $gap, 0, mb_substr($text . (trim($note) !== '' ? ' · ' . trim($note) : ''), 0, 255), null, $userId);

        return $gap;
    }

    /** Annule un mouvement : il reste visible, barré, et ne compte plus. */
    public function cancel(int $movementId, ?int $userId): bool
    {
        $done = $this->db->run(
            "UPDATE cash_movements SET cancelled_at = :n, cancelled_by = :u WHERE id = :id AND cancelled_at IS NULL AND kind <> 'opening'",
            ['n' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'u' => $userId, 'id' => $movementId],
        )->rowCount() === 1;
        $this->entries = null;

        return $done;
    }

    /** @return array<string, mixed>|null */
    public function movement(int $id): ?array
    {
        return $this->db->selectOne('SELECT * FROM cash_movements WHERE id = :id', ['id' => $id]);
    }

    /**
     * « 1 240,50 » → 124050 ; null si ce n'est pas un montant.
     */
    public static function parse(string $raw): ?int
    {
        $v = str_replace(["\u{00A0}", "\u{202F}", ' ', '€', '−', ','], ['', '', '', '', '-', '.'], trim($raw));

        return preg_match('/^-?\d{1,7}(\.\d{1,2})?$/', $v) === 1 ? (int) round((float) $v * 100) : null;
    }

    public static function eur(int $cents): string
    {
        return ($cents < 0 ? '− ' : '') . str_replace(',00', '', number_format(abs($cents) / 100, 2, ',', ' ')) . ' €';
    }

    public function today(): string
    {
        return Clock::toDisplay(Clock::nowUtc())->format('Y-m-d');
    }

    // ---------------------------------------------------------------------

    /**
     * Ligne annulée : son montant tel qu'il aurait compté (affiché barré).
     *
     * @param array<string, mixed> $e
     */
    private function signedFor(array $e, int $holder): int
    {
        $own = ($e['technician_id'] ?? self::OFFICE) === $holder;

        return match ($e['kind']) {
            'bank', 'expense', 'handover' => $own ? -$e['amount'] : $e['amount'],
            default => $e['amount'],
        };
    }

    private function insert(string $kind, int $holder, string $date, int $amount, int $float, string $note, ?string $receipt, ?int $userId): int
    {
        $id = $this->db->insert('cash_movements', [
            'moved_on' => $date, 'kind' => $kind, 'technician_id' => $holder === self::OFFICE ? null : $holder,
            'amount_cents' => $amount, 'float_cents' => $float, 'note' => $note !== '' ? $note : null,
            'receipt_path' => $receipt, 'created_by' => $userId, 'created_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ]);
        $this->entries = null;

        return $id;
    }

    private function checkDate(string $date, bool $started): void
    {
        $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($d === false || $d->format('Y-m-d') !== $date) {
            throw new \DomainException('Date invalide.');
        }
        if ($date > $this->today()) {
            throw new \DomainException('La date ne peut pas être dans le futur.');
        }
        if ($started) {
            $start = $this->startDate();
            if ($start === null) {
                throw new \DomainException('Démarrez d\'abord le suivi du cash.');
            }
            if ($date < $start) {
                throw new \DomainException('Le suivi commence le ' . \Keepnew\Support\DateFmt::eu($start) . ' : choisissez une date à partir de ce jour.');
            }
        }
    }

    /** @return array{month:string, from:string, to:string, label:string, prev:?string, next:?string, prev_label:string, current:bool} */
    private function monthBounds(string $month): array
    {
        $now = substr($this->today(), 0, 7);
        $start = $this->startDate();
        $min = $start !== null ? substr($start, 0, 7) : $now;
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1 || $month > $now) {
            $month = $now;
        }
        $month = max($month, $min);
        $first = new \DateTimeImmutable($month . '-01');
        $prev = $first->modify('-1 month');
        $name = static fn (\DateTimeImmutable $d): string => self::MONTHS[(int) $d->format('n') - 1];

        return [
            'month' => $month,
            'from' => $month . '-01',
            'to' => $first->format('Y-m-t'),
            'label' => ucfirst($name($first)) . ' ' . $first->format('Y'),
            'prev' => $month > $min ? $prev->format('Y-m') : null,
            'next' => $month < $now ? $first->modify('+1 month')->format('Y-m') : null,
            'prev_label' => $name($prev),
            'current' => $month === $now,
        ];
    }

    private const MONTHS = ['janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];

    private function setting(string $key): ?string
    {
        $v = $this->db->scalar('SELECT value FROM settings WHERE `key` = :k', ['k' => $key]);

        return $v !== null ? (string) $v : null;
    }

    private function writeSetting(string $key, string $value): void
    {
        $this->db->run('INSERT INTO settings (`key`, `value`) VALUES (:k, :v) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', ['k' => $key, 'v' => $value]);
    }
}
