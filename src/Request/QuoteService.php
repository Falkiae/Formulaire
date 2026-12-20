<?php

declare(strict_types=1);

namespace Keepnew\Request;

use Keepnew\Core\Database;
use Keepnew\Core\Exception\NotFoundException;
use Keepnew\Core\Exception\ValidationException;
use Keepnew\Notification\NotificationService;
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
    ) {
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
     * @param list<array{label?: string, quantity?: string|float, price?: string}> $lines
     */
    public function saveDraft(int $quoteId, array $lines, int $durationMin, string $note, ?string $validUntil = null): void
    {
        $q = $this->find($quoteId);
        if ($q === null) {
            throw new NotFoundException('Devis introuvable.');
        }
        if ($q['status'] !== 'draft') {
            throw new ValidationException(['quote' => 'Ce devis est déjà envoyé : faites-en un nouveau pour le modifier.'], 'Ce devis est déjà envoyé : faites-en un nouveau pour le modifier.');
        }
        $clean = [];
        foreach ($lines as $l) {
            $label = trim((string) ($l['label'] ?? ''));
            $price = self::parseEuros((string) ($l['price'] ?? ''));
            if ($label === '' && $price === 0) {
                continue;
            }
            if ($label === '') {
                throw new ValidationException(['lines' => 'Chaque ligne a besoin d\'un libellé.'], 'Chaque ligne a besoin d\'un libellé.');
            }
            $qty = (float) str_replace(',', '.', (string) ($l['quantity'] ?? '1'));
            $qty = $qty > 0 ? min(9999, round($qty, 2)) : 1.0;
            $clean[] = ['label' => mb_substr($label, 0, 255), 'quantity' => $qty, 'unit' => $price, 'total' => (int) round($price * $qty)];
        }
        if ($clean === []) {
            throw new ValidationException(['lines' => 'Ajoutez au moins une ligne.'], 'Ajoutez au moins une ligne.');
        }
        $valid = null;
        if ($validUntil !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $validUntil)) {
            $valid = $validUntil;
        }

        $this->db->transaction(function (Database $db) use ($quoteId, $clean, $durationMin, $note, $valid): void {
            $db->run('DELETE FROM quote_lines WHERE quote_id = :q', ['q' => $quoteId]);
            foreach ($clean as $i => $l) {
                $db->insert('quote_lines', [
                    'quote_id' => $quoteId, 'position' => $i + 1, 'label' => $l['label'],
                    'quantity' => $l['quantity'], 'unit_price_cents' => $l['unit'], 'total_cents' => $l['total'],
                ]);
            }
            $db->run(
                'UPDATE quotes SET duration_min = :d, note = :n, valid_until = :v WHERE id = :id',
                ['d' => max(0, min(65535, $durationMin)), 'n' => trim($note) ?: null, 'v' => $valid, 'id' => $quoteId],
            );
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
            $id = $db->insert('quotes', [
                'request_id' => (int) $old['request_id'],
                'status' => 'draft',
                'duration_min' => (int) $old['duration_min'],
                'note' => $old['note'],
                'token' => bin2hex(random_bytes(24)),
                'created_by' => $userId,
            ]);
            foreach ($old['lines'] as $l) {
                $db->insert('quote_lines', [
                    'quote_id' => $id, 'position' => (int) $l['position'], 'label' => $l['label'],
                    'quantity' => $l['quantity'], 'unit_price_cents' => (int) $l['unit_price_cents'], 'total_cents' => (int) $l['total_cents'],
                ]);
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
        if ($q['lines'] === [] || (int) $q['total_cents'] <= 0) {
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
        $this->requests->addEvent((int) $q['request_id'], 'quote_sent', 'Devis ' . $number . ' envoyé (' . Money::format((int) $q['total_cents']) . ')', $userId);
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

    public function accept(array $quote, string $ip, NotificationService $notifications): void
    {
        if (!self::isOpen($quote)) {
            throw new ValidationException(['quote' => 'Ce devis n\'est plus valable. Contactez-nous pour en recevoir un nouveau.'], 'Ce devis n\'est plus valable.');
        }
        $this->db->transaction(function (Database $db) use ($quote, $ip): void {
            $db->run(
                "UPDATE quotes SET status = 'accepted', accepted_at = UTC_TIMESTAMP(), accepted_ip = :ip WHERE id = :id AND status = 'sent'",
                ['ip' => mb_substr($ip, 0, 45), 'id' => (int) $quote['id']],
            );
            $db->run("UPDATE requests SET status = 'accepted' WHERE id = :r AND status IN ('quote_sent','no_answer','new')", ['r' => (int) $quote['request_id']]);
        });
        $this->requests->addEvent((int) $quote['request_id'], 'quote_accepted', 'Devis ' . $quote['number'] . ' accepté en ligne');
        $notifications->triggerEntity('request', 'quote_accepted', (int) $quote['request_id']);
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

    private function recompute(Database $db, int $quoteId): void
    {
        $vatBp = (int) ($this->setting('finance.vat_rate_bp') ?: 2100);
        $total = (int) $db->scalar('SELECT COALESCE(SUM(total_cents), 0) FROM quote_lines WHERE quote_id = :q', ['q' => $quoteId]);
        $net = Money::removeVat($total, $vatBp);
        $db->run(
            'UPDATE quotes SET total_cents = :t, subtotal_cents = :s, vat_cents = :v WHERE id = :id',
            ['t' => $total, 's' => $net, 'v' => $total - $net, 'id' => $quoteId],
        );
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
