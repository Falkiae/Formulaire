<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Notification\NotificationService;
use Keepnew\Push\OfficeNews;
use Keepnew\Support\Clock;
use Keepnew\Support\Money;

/**
 * Devis d'une demande.
 *
 *  - Brouillon sans numéro, lignes libres en TVAC (préremplies depuis le
 *    service du catalogue), durée prévue, mot pour le client.
 *  - À l'envoi : numéro DEV / AAAA / NNNNN (suite sans trou), validité
 *    (30 jours par défaut), e-mail avec le PDF et le lien d'acceptation.
 *  - Le client accepte, refuse ou pose une question sur /d/{token}.
 *  - Relances automatiques à J+3 et J+10, « sans réponse » à J+17.
 *  - Deux formules au choix possibles (lignes communes + lignes propres à la
 *    formule 1 ou 2) : le client choisit la sienne en acceptant.
 *  - Devis en HTVA pour les professionnels (prices_ht) : les prix des lignes
 *    sont alors hors TVA, la TVA s'ajoute au total.
 */
final class QuoteService
{
    public const STATUSES = [
        'draft' => 'Brouillon',
        'sent' => 'Envoyé',
        'accepted' => 'Accepté',
        'refused' => 'Refusé',
        'expired' => 'Expiré',
    ];

    public function __construct(
        private readonly Database $db,
        private readonly RequestService $requests,
        private readonly ?OfficeNews $news = null,
    ) {
    }

    /** @var array<string, bool> */
    private static array $v2 = [];

    /** Migration 029 importée (formules au choix, devis HTVA) ? */
    public static function v2(Database $db): bool
    {
        $key = spl_object_hash($db);
        if (!isset(self::$v2[$key])) {
            try {
                self::$v2[$key] = $db->selectOne("SHOW COLUMNS FROM quotes LIKE 'prices_ht'") !== null;
            } catch (\Throwable) {
                self::$v2[$key] = false;
            }
        }

        return self::$v2[$key];
    }

    /**
     * Formules au choix du devis : [] si une seule proposition.
     *
     * @return list<array{no:int, label:string, recommended:bool}>
     */
    public static function optionsOf(array $q): array
    {
        $raw = json_decode((string) ($q['options'] ?? ''), true);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $o) {
            $no = (int) ($o['no'] ?? 0);
            $label = trim((string) ($o['label'] ?? ''));
            if (in_array($no, [1, 2], true) && $label !== '') {
                $out[] = ['no' => $no, 'label' => $label, 'recommended' => !empty($o['recommended'])];
            }
        }

        return count($out) === 2 ? $out : [];
    }

    /**
     * Totaux du devis, par formule s'il y en a deux : lignes (communes + celles
     * de la formule), HTVA, TVA, TVAC. `chosen` : formule acceptée.
     *
     * @return array{ht: bool, chosen: ?int, options: list<array{no: ?int, label: string, recommended: bool, lines: list<array<string, mixed>>, subtotal: int, vat: int, total: int}>}
     */
    public static function summary(array $q, int $vatBp = 2100): array
    {
        $ht = !empty($q['prices_ht']);
        $opts = self::optionsOf($q);
        $lines = $q['lines'] ?? [];
        $sets = $opts === []
            ? [['no' => null, 'label' => '', 'recommended' => false]]
            : $opts;
        $out = [];
        foreach ($sets as $o) {
            $mine = array_values(array_filter($lines, static fn (array $l): bool => ($l['option_no'] ?? null) === null || $o['no'] === null || (int) $l['option_no'] === $o['no']));
            $sum = array_sum(array_map(static fn (array $l): int => (int) $l['total_cents'], $mine));
            if ($ht) {
                $sub = $sum;
                $vat = (int) round($sum * $vatBp / 10000);
                $total = $sub + $vat;
            } else {
                $total = $sum;
                $sub = Money::removeVat($sum, $vatBp);
                $vat = $total - $sub;
            }
            $out[] = $o + ['lines' => $mine, 'subtotal' => $sub, 'vat' => $vat, 'total' => $total];
        }
        $chosen = isset($q['accepted_option']) && $q['accepted_option'] !== null && $opts !== [] ? (int) $q['accepted_option'] : null;

        return ['ht' => $ht, 'chosen' => $chosen, 'options' => $out];
    }

    /** « 690,00 € » ou « 690,00 € ou 940,00 € » (TVAC, ou HTVA si devis pro). */
    public static function totalLabel(array $q, int $vatBp = 2100, bool $withTax = true): string
    {
        $s = self::summary($q, $vatBp);
        $parts = [];
        foreach ($s['options'] as $o) {
            if ($s['chosen'] === null || $o['no'] === $s['chosen']) {
                $parts[] = Money::format($s['ht'] ? $o['subtotal'] : $o['total']);
            }
        }

        return implode(' ou ', $parts) . ($withTax ? ($s['ht'] ? ' HTVA' : ' TVAC') : '');
    }

    /** Lignes retenues pour la prestation : communes + formule acceptée. */
    public static function chosenLines(array $q): array
    {
        $opts = self::optionsOf($q);
        $chosen = $opts !== [] ? (int) ($q['accepted_option'] ?? 0) ?: $opts[0]['no'] : null;

        return array_values(array_filter($q['lines'] ?? [], static fn (array $l): bool => $chosen === null || ($l['option_no'] ?? null) === null || (int) $l['option_no'] === $chosen));
    }

    // --- Lecture ---------------------------------------------------------------

    /** @return array<string, mixed>|null devis avec ses lignes */
    public function find(int $id): ?array
    {
        $q = $this->db->selectOne('SELECT * FROM quotes WHERE id = :id', ['id' => $id]);

        return $q === null ? null : $q + ['lines' => $this->lines($id)];
    }

    /** @return array<string, mixed>|null */
    public function findByToken(string $token): ?array
    {
        if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        $q = $this->db->selectOne("SELECT * FROM quotes WHERE token = :t AND status <> 'draft'", ['t' => $token]);

        return $q === null ? null : $q + ['lines' => $this->lines((int) $q['id'])];
    }

    /** Dernier devis de la demande (brouillon compris). */
    public function latestFor(int $requestId): ?array
    {
        $id = $this->db->scalar('SELECT MAX(id) FROM quotes WHERE request_id = :r', ['r' => $requestId]);

        return $id !== null ? $this->find((int) $id) : null;
    }

    /** @return list<array<string, mixed>> tous les devis de la demande, du plus récent au plus ancien */
    public function allFor(int $requestId): array
    {
        return $this->db->select('SELECT * FROM quotes WHERE request_id = :r ORDER BY id DESC', ['r' => $requestId]);
    }

    /** @return list<array<string, mixed>> */
    public function lines(int $quoteId): array
    {
        return $this->db->select('SELECT * FROM quote_lines WHERE quote_id = :q ORDER BY position, id', ['q' => $quoteId]);
    }

    public function validDays(): int
    {
        return max(1, (int) ($this->setting('request.quote_valid_days') ?: 30));
    }

    // --- Brouillon ---------------------------------------------------------------

    /**
     * Brouillon de la demande, créé au besoin avec une première ligne tirée du
     * catalogue (service et sa variante la moins chère) ou du prix estimé.
     */
    public function draftFor(int $requestId, ?int $userId): array
    {
        $req = $this->requests->find($requestId);
        if ($req === null) {
            throw new NotFoundException('Demande introuvable.');
        }
        $draft = $this->db->scalar("SELECT MAX(id) FROM quotes WHERE request_id = :r AND status = 'draft'", ['r' => $requestId]);
        if ($draft !== null) {
            return $this->find((int) $draft);
        }

        $label = (string) $req['title'];
        $price = (int) ($req['estimate_cents'] ?? 0);
        $duration = 0;
        if ($req['service_id'] !== null) {
            $svc = $this->db->selectOne('SELECT name, base_price_cents, base_duration_min FROM services WHERE id = :id', ['id' => (int) $req['service_id']]);
            if ($svc !== null) {
                $duration = (int) ($svc['base_duration_min'] ?? 0);
                if ($price === 0) {
                    $vatBp = (int) ($this->setting('finance.vat_rate_bp') ?: 2100);
                    $base = (int) ($svc['base_price_cents'] ?? 0);
                    $variant = $this->db->selectOne(
                        'SELECT COALESCE(price_override_cents, :b + price_delta_cents) AS price,
                                COALESCE(duration_override_min, :d + duration_delta_min) AS duration
                           FROM service_variants WHERE service_id = :s AND is_active = 1 ORDER BY price LIMIT 1',
                        ['s' => (int) $req['service_id'], 'b' => $base, 'd' => $duration],
                    );
                    if ($variant !== null) {
                        $base = (int) $variant['price'];
                        $duration = max(0, (int) $variant['duration']);
                    }
                    $price = $base > 0 ? Money::addVat($base, $vatBp) : 0;
                }
            }
        }

        $id = $this->db->transaction(function (Database $db) use ($requestId, $label, $price, $duration, $userId): int {
            $id = $db->insert('quotes', [
                'request_id' => $requestId,
                'status' => 'draft',
                'duration_min' => max(0, min(65535, $duration)),
                'token' => bin2hex(random_bytes(24)),
                'created_by' => $userId,
            ]);
            $db->insert('quote_lines', [
                'quote_id' => $id, 'position' => 1, 'label' => mb_substr($label, 0, 255),
                'quantity' => 1, 'unit_price_cents' => max(0, $price), 'total_cents' => max(0, $price),
            ]);
            $this->recompute($db, $id);

            return $id;
        });

        return $this->find($id);
    }

    /**
     * Enregistre le brouillon : lignes (libellé, quantité, prix TVAC), durée,
     * mot pour le client, validité.
     *
     * @param list<array{label?: string, quantity?: string|float, price?: string, option?: int|string}> $lines
     * @param array{prices_ht?: bool, options?: list<string>, recommended?: int} $opts devis HTVA, deux formules au choix
     */
    public function saveDraft(int $quoteId, array $lines, int $durationMin, string $note, ?string $validUntil = null, array $opts = []): void
    {
        $q = $this->find($quoteId);
        if ($q === null) {
            throw new NotFoundException('Devis introuvable.');
        }
        if ($q['status'] !== 'draft') {
            throw new ValidationException(['quote' => 'Ce devis est déjà envoyé : faites-en un nouveau pour le modifier.'], 'Ce devis est déjà envoyé : faites-en un nouveau pour le modifier.');
        }
        $v2 = self::v2($this->db);
        $labels = array_values(array_map(static fn ($v): string => mb_substr(trim((string) $v), 0, 120), (array) ($opts['options'] ?? [])));
        $withOptions = $v2 && count($labels) === 2 && $labels[0] !== '' && $labels[1] !== '';
        $clean = [];
        foreach ($lines as $l) {
            $label = trim((string) ($l['label'] ?? ''));
            $price = self::parseSignedEuros((string) ($l['price'] ?? ''));
            if ($label === '' && $price === 0) {
                continue;
            }
            if ($label === '') {
                throw new ValidationException(['lines' => 'Chaque ligne a besoin d\'un libellé.'], 'Chaque ligne a besoin d\'un libellé.');
            }
            $qty = (float) str_replace(',', '.', (string) ($l['quantity'] ?? '1'));
            $qty = $qty > 0 ? min(9999, round($qty, 2)) : 1.0;
            $option = $withOptions && in_array((int) ($l['option'] ?? 0), [1, 2], true) ? (int) $l['option'] : null;
            $clean[] = ['label' => mb_substr($label, 0, 255), 'quantity' => $qty, 'unit' => $price, 'total' => (int) round($price * $qty), 'option' => $option];
        }
        if ($clean === []) {
            throw new ValidationException(['lines' => 'Ajoutez au moins une ligne.'], 'Ajoutez au moins une ligne.');
        }
        $optionsJson = null;
        if ($withOptions) {
            $rec = (int) ($opts['recommended'] ?? 0);
            foreach ([1, 2] as $no) {
                $sum = array_sum(array_map(static fn (array $l): int => $l['option'] === null || $l['option'] === $no ? $l['total'] : 0, $clean));
                if ($sum <= 0) {
                    throw new ValidationException(['lines' => 'La formule « ' . $labels[$no - 1] . ' » est vide ou à 0 €.'], 'La formule « ' . $labels[$no - 1] . ' » est vide ou à 0 €.');
                }
            }
            $optionsJson = json_encode([
                ['no' => 1, 'label' => $labels[0], 'recommended' => $rec === 1],
                ['no' => 2, 'label' => $labels[1], 'recommended' => $rec === 2],
            ], JSON_UNESCAPED_UNICODE);
        }
        $sumAll = array_sum(array_map(static fn (array $l): int => $l['option'] === null || $l['option'] === 1 ? $l['total'] : 0, $clean));
        if ($sumAll < 0) {
            throw new ValidationException(['lines' => 'Le total du devis ne peut pas être négatif.'], 'Le total du devis ne peut pas être négatif.');
        }
        $pricesHt = $v2 && !empty($opts['prices_ht']);
        $valid = null;
        if ($validUntil !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $validUntil)) {
            $valid = $validUntil;
        }

        $this->db->transaction(function (Database $db) use ($quoteId, $clean, $durationMin, $note, $valid, $v2, $pricesHt, $optionsJson): void {
            $db->run('DELETE FROM quote_lines WHERE quote_id = :q', ['q' => $quoteId]);
            foreach ($clean as $i => $l) {
                $db->insert('quote_lines', [
                    'quote_id' => $quoteId, 'position' => $i + 1, 'label' => $l['label'],
                    'quantity' => $l['quantity'], 'unit_price_cents' => $l['unit'], 'total_cents' => $l['total'],
                ] + ($v2 ? ['option_no' => $l['option']] : []));
            }
            $db->run(
                'UPDATE quotes SET duration_min = :d, note = :n, valid_until = :v WHERE id = :id',
                ['d' => max(0, min(65535, $durationMin)), 'n' => trim($note) ?: null, 'v' => $valid, 'id' => $quoteId],
            );
            if ($v2) {
                $db->run('UPDATE quotes SET prices_ht = :h, options = :o WHERE id = :id', ['h' => $pricesHt ? 1 : 0, 'o' => $optionsJson, 'id' => $quoteId]);
            }
            $this->recompute($db, $quoteId);
        });
    }

    /**
     * Nouveau brouillon à partir d'un devis envoyé (pour le corriger) : le
     * précédent est marqué expiré, son lien ne permet plus d'accepter.
     */
    public function revise(int $quoteId, ?int $userId): int
    {
        $old = $this->find($quoteId);
        if ($old === null) {
            throw new NotFoundException('Devis introuvable.');
        }

        return $this->db->transaction(function (Database $db) use ($old, $userId): int {
            if (in_array($old['status'], ['sent'], true)) {
                $db->run("UPDATE quotes SET status = 'expired' WHERE id = :id", ['id' => (int) $old['id']]);
            }
            $v2 = self::v2($db);
            $id = $db->insert('quotes', [
                'request_id' => (int) $old['request_id'],
                'status' => 'draft',
                'duration_min' => (int) $old['duration_min'],
                'note' => $old['note'],
                'token' => bin2hex(random_bytes(24)),
                'created_by' => $userId,
            ] + ($v2 ? ['prices_ht' => (int) ($old['prices_ht'] ?? 0), 'options' => $old['options'] ?? null] : []));
            foreach ($old['lines'] as $l) {
                $db->insert('quote_lines', [
                    'quote_id' => $id, 'position' => (int) $l['position'], 'label' => $l['label'],
                    'quantity' => $l['quantity'], 'unit_price_cents' => (int) $l['unit_price_cents'], 'total_cents' => (int) $l['total_cents'],
                ] + ($v2 ? ['option_no' => $l['option_no'] ?? null] : []));
            }
            $this->recompute($db, $id);

            return $id;
        });
    }

    // --- Envoi ---------------------------------------------------------------------

    /**
     * Numérote le devis, fixe sa validité et l'envoie au client.
     *
     * @return string numéro attribué
     */
    public function send(int $quoteId, NotificationService $notifications, ?int $userId): string
    {
        $q = $this->find($quoteId);
        if ($q === null) {
            throw new NotFoundException('Devis introuvable.');
        }
        if ($q['status'] !== 'draft') {
            throw new ValidationException(['quote' => 'Ce devis est déjà envoyé.'], 'Ce devis est déjà envoyé.');
        }
        $min = min(array_map(static fn (array $o): int => $o['total'], self::summary($q, $this->vatBp())['options']));
        if ($q['lines'] === [] || $min <= 0) {
            throw new ValidationException(['lines' => 'Le devis est vide ou à 0 €.'], 'Le devis est vide ou à 0 €.');
        }
        $req = $this->requests->find((int) $q['request_id']);
        if ($req === null) {
            throw new NotFoundException('Demande introuvable.');
        }
        if (trim((string) $req['email']) === '') {
            throw new ValidationException(['email' => 'Le client n\'a pas d\'adresse e-mail : ajoutez-la sur sa fiche avant d\'envoyer le devis.'], 'Le client n\'a pas d\'adresse e-mail : ajoutez-la sur sa fiche avant d\'envoyer le devis.');
        }

        $number = $this->db->transaction(function (Database $db) use ($q): string {
            $year = (int) Clock::toDisplay(Clock::nowUtc())->format('Y');
            $seq = (int) $db->scalar('SELECT COALESCE(MAX(seq), 0) FROM quotes WHERE year = :y FOR UPDATE', ['y' => $year]) + 1;
            $number = sprintf('DEV / %d / %05d', $year, $seq);
            $valid = $q['valid_until'] !== null && (string) $q['valid_until'] >= Clock::toDisplay(Clock::nowUtc())->format('Y-m-d')
                ? (string) $q['valid_until']
                : Clock::toDisplay(Clock::nowUtc())->modify('+' . $this->validDays() . ' days')->format('Y-m-d');
            $db->run(
                "UPDATE quotes SET status = 'sent', number = :n, year = :y, seq = :s, valid_until = :v, sent_at = UTC_TIMESTAMP() WHERE id = :id",
                ['n' => $number, 'y' => $year, 's' => $seq, 'v' => $valid, 'id' => (int) $q['id']],
            );
            // Un seul devis ouvert par demande.
            $db->run(
                "UPDATE quotes SET status = 'expired' WHERE request_id = :r AND id <> :id AND status = 'sent'",
                ['r' => (int) $q['request_id'], 'id' => (int) $q['id']],
            );
            $db->run("UPDATE requests SET status = 'quote_sent' WHERE id = :r", ['r' => (int) $q['request_id']]);

            return $number;
        });
        $this->requests->addEvent((int) $q['request_id'], 'quote_sent', 'Devis ' . $number . ' envoyé (' . self::totalLabel($q, $this->vatBp()) . ')', $userId);
        $notifications->triggerEntity('request', 'quote_sent', (int) $q['request_id']);

        return $number;
    }

    // --- Réponse du client -----------------------------------------------------------

    /** Page du devis ouverte par le client. */
    public function markViewed(array $quote): void
    {
        $this->db->run(
            'UPDATE quotes SET views = views + 1, viewed_at = COALESCE(viewed_at, UTC_TIMESTAMP()) WHERE id = :id',
            ['id' => (int) $quote['id']],
        );
        if ($quote['viewed_at'] === null) {
            $this->requests->addEvent((int) $quote['request_id'], 'quote_viewed', 'Le client a ouvert le devis');
        }
    }

    /** Le devis peut-il encore être accepté ? */
    public static function isOpen(array $quote): bool
    {
        return $quote['status'] === 'sent'
            && ($quote['valid_until'] === null || (string) $quote['valid_until'] >= Clock::toDisplay(Clock::nowUtc())->format('Y-m-d'));
    }

    public function accept(array $quote, string $ip, NotificationService $notifications, ?int $option = null): void
    {
        if (!self::isOpen($quote)) {
            throw new ValidationException(['quote' => 'Ce devis n\'est plus valable. Contactez-nous pour en recevoir un nouveau.'], 'Ce devis n\'est plus valable.');
        }
        $opts = self::optionsOf($quote);
        $label = '';
        if ($opts !== []) {
            $found = array_values(array_filter($opts, static fn (array $o): bool => $o['no'] === $option));
            if ($found === []) {
                throw new ValidationException(['option' => 'Choisissez votre formule.'], 'Choisissez votre formule.');
            }
            $label = $found[0]['label'];
        }
        $this->db->transaction(function (Database $db) use ($quote, $ip, $opts, $option): void {
            $db->run(
                "UPDATE quotes SET status = 'accepted', accepted_at = UTC_TIMESTAMP(), accepted_ip = :ip WHERE id = :id AND status = 'sent'",
                ['ip' => mb_substr($ip, 0, 45), 'id' => (int) $quote['id']],
            );
            if ($opts !== []) {
                $db->run('UPDATE quotes SET accepted_option = :o WHERE id = :id', ['o' => $option, 'id' => (int) $quote['id']]);
                $this->recompute($db, (int) $quote['id']);
            }
            $db->run("UPDATE requests SET status = 'accepted' WHERE id = :r AND status IN ('quote_sent','no_answer','new')", ['r' => (int) $quote['request_id']]);
        });
        $this->requests->addEvent((int) $quote['request_id'], 'quote_accepted', 'Devis ' . $quote['number'] . ' accepté en ligne' . ($label !== '' ? ' · formule « ' . $label . ' »' : ''));
        $notifications->triggerEntity('request', 'quote_accepted', (int) $quote['request_id']);
        $this->news?->quoteAccepted((int) $quote['id']);
    }

    /** Jours préférés donnés après l'acceptation. */
    public function setPreferredDays(array $quote, string $text): void
    {
        $text = mb_substr(trim($text), 0, 255);
        if ($text === '') {
            return;
        }
        $this->db->run('UPDATE requests SET preferred_days = :p WHERE id = :r', ['p' => $text, 'r' => (int) $quote['request_id']]);
        $this->requests->addEvent((int) $quote['request_id'], 'preference', 'Préférence du client : ' . $text);
    }

    public function refuse(array $quote, string $reason): void
    {
        if ($quote['status'] !== 'sent') {
            return;
        }
        $reason = mb_substr(trim($reason), 0, 500);
        $this->db->transaction(function (Database $db) use ($quote, $reason): void {
            $db->run(
                "UPDATE quotes SET status = 'refused', refused_at = UTC_TIMESTAMP(), refuse_reason = :r WHERE id = :id",
                ['r' => $reason ?: null, 'id' => (int) $quote['id']],
            );
            $db->run("UPDATE requests SET status = 'refused' WHERE id = :r", ['r' => (int) $quote['request_id']]);
        });
        $this->requests->addEvent((int) $quote['request_id'], 'quote_refused', 'Devis refusé par le client' . ($reason !== '' ? ' : ' . $reason : ''));
    }

    public function ask(array $quote, string $question): void
    {
        $question = mb_substr(trim($question), 0, 2000);
        if ($question === '') {
            throw new ValidationException(['question' => 'Écrivez votre question.'], 'Écrivez votre question.');
        }
        $this->db->run(
            'UPDATE quotes SET question = :q, question_at = UTC_TIMESTAMP() WHERE id = :id',
            ['q' => $question, 'id' => (int) $quote['id']],
        );
        $this->requests->addEvent((int) $quote['request_id'], 'question', 'Question du client : ' . mb_substr($question, 0, 450));
    }

    // --- Relances (cron) ---------------------------------------------------------------

    /**
     * Relance à J+3, dernière relance à J+10, « sans réponse » à J+17, et
     * devis expirés. Rien n'est relancé si le client a posé une question
     * (l'équipe doit d'abord répondre).
     *
     * @return array{reminded: int, last: int, no_answer: int}
     */
    public function remindDue(NotificationService $notifications): array
    {
        $out = ['reminded' => 0, 'last' => 0, 'no_answer' => 0];
        $d1 = max(1, (int) ($this->setting('request.reminder1_days') ?: 3));
        $d2 = max($d1 + 1, (int) ($this->setting('request.reminder2_days') ?: 10));
        $d3 = max($d2 + 1, (int) ($this->setting('request.no_answer_days') ?: 17));
        $now = Clock::nowUtc();
        $today = Clock::toDisplay($now)->format('Y-m-d');

        $sent = $this->db->select("SELECT * FROM quotes WHERE status = 'sent' AND sent_at IS NOT NULL ORDER BY id LIMIT 500");
        foreach ($sent as $q) {
            $age = intdiv($now->getTimestamp() - (new \DateTimeImmutable((string) $q['sent_at'] . ' UTC'))->getTimestamp(), 86400);
            $rid = (int) $q['request_id'];
            $expired = $q['valid_until'] !== null && (string) $q['valid_until'] < $today;
            if ($age >= $d3 || $expired) {
                $this->db->run("UPDATE quotes SET status = 'expired' WHERE id = :id", ['id' => (int) $q['id']]);
                $this->db->run("UPDATE requests SET status = 'no_answer' WHERE id = :r AND status = 'quote_sent'", ['r' => $rid]);
                $this->requests->addEvent($rid, 'no_answer', $expired ? 'Devis expiré sans réponse' : 'Pas de réponse après ' . $d3 . ' jours');
                $out['no_answer']++;
                continue;
            }
            if ($q['question_at'] !== null) {
                continue;
            }
            // Relance dont l'échéance tombe avant la reprise des envois : pas
            // de rattrapage (l'expiration ci-dessus s'applique quand même).
            $sentAt = (string) $q['sent_at'];
            if ($age >= $d2 && $q['reminded2_at'] === null) {
                if ($sentAt < \Keepnew\Notification\SendingPause::sentNotBefore($this->db, $d2 . ' days')) {
                    continue;
                }
                $this->db->run('UPDATE quotes SET reminded2_at = UTC_TIMESTAMP(), reminded1_at = COALESCE(reminded1_at, UTC_TIMESTAMP()) WHERE id = :id', ['id' => (int) $q['id']]);
                $notifications->triggerEntity('request', 'quote_reminder_last', $rid);
                $this->requests->addEvent($rid, 'reminder', 'Dernière relance envoyée');
                $out['last']++;
            } elseif ($age >= $d1 && $q['reminded1_at'] === null) {
                if ($sentAt < \Keepnew\Notification\SendingPause::sentNotBefore($this->db, $d1 . ' days')) {
                    continue;
                }
                $this->db->run('UPDATE quotes SET reminded1_at = UTC_TIMESTAMP() WHERE id = :id', ['id' => (int) $q['id']]);
                $notifications->triggerEntity('request', 'quote_reminder', $rid);
                $this->requests->addEvent($rid, 'reminder', 'Relance envoyée');
                $out['reminded']++;
            }
        }

        return $out;
    }

    // --- Outils ----------------------------------------------------------------------------

    /**
     * Totaux enregistrés : la formule acceptée, sinon la première (les écrans
     * affichent les deux avec summary()).
     */
    private function recompute(Database $db, int $quoteId): void
    {
        $q = $db->selectOne('SELECT * FROM quotes WHERE id = :id', ['id' => $quoteId]);
        if ($q === null) {
            return;
        }
        $q['lines'] = $db->select('SELECT * FROM quote_lines WHERE quote_id = :q ORDER BY position, id', ['q' => $quoteId]);
        $s = self::summary($q, $this->vatBp());
        $pick = $s['options'][0];
        foreach ($s['options'] as $o) {
            if ($s['chosen'] !== null && $o['no'] === $s['chosen']) {
                $pick = $o;
            }
        }
        $db->run(
            'UPDATE quotes SET total_cents = :t, subtotal_cents = :s, vat_cents = :v WHERE id = :id',
            ['t' => $pick['total'], 's' => $pick['subtotal'], 'v' => $pick['vat'], 'id' => $quoteId],
        );
    }

    public function vatBp(): int
    {
        return (int) ($this->setting('finance.vat_rate_bp') ?: 2100);
    }

    /** Comme parseEuros, mais accepte un montant négatif (remise) : « -322,20 ». */
    public static function parseSignedEuros(string $raw): int
    {
        $raw = str_replace(["\u{a0}", ' ', '€', '−'], ['', '', '', '-'], trim($raw));
        $neg = str_starts_with($raw, '-');

        return ($neg ? -1 : 1) * self::parseEuros(ltrim($raw, '-+'));
    }

    /** « 1 234,50 » ou « 1234.5 » → 123450 centimes. */
    public static function parseEuros(string $raw): int
    {
        $raw = str_replace(["\u{a0}", ' ', '€'], '', trim($raw));
        if ($raw === '') {
            return 0;
        }
        if (str_contains($raw, ',')) {
            $raw = str_replace('.', '', $raw);
            $raw = str_replace(',', '.', $raw);
        }

        return max(0, (int) round((float) $raw * 100));
    }

    public static function qty(mixed $q): string
    {
        $f = (float) $q;

        return floor($f) === $f ? (string) (int) $f : rtrim(rtrim(number_format($f, 2, ',', ''), '0'), ',');
    }

    private function setting(string $key): string
    {
        return (string) ($this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => $key]) ?? '');
    }
}
