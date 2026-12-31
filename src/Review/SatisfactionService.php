<?php

declare(strict_types=1);

namespace Keepnew\Review;

use Keepnew\Core\Database;
use Keepnew\Notification\NotificationService;
use Keepnew\Notification\SendingPause;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Satisfaction du client, notée d'un visage par le technicien à la fin.
 *
 *  - Ravi : la demande d'avis part toute seule, une fois : le soir même si la
 *    prestation est terminée avant 13 h, sinon le lendemain matin ;
 *  - Correct : rien ne part ;
 *  - Un souci : rien ne part, le bureau rappelle (page Aujourd'hui) ;
 *  - pas de réponse : rien ne part.
 *
 * Un client reçoit au plus une demande par an, et une seule pour toute une
 * série de rendez-vous récurrents. Les passages d'abonnement ne sont pas notés.
 */
final class SatisfactionService
{
    public const REASONS = ['result' => 'Résultat', 'late' => 'Retard', 'price' => 'Prix', 'damage' => 'Dégât', 'other' => 'Autre'];
    public const NOTE_MAX = 500;

    /**
     * Qui a écrit le commentaire : le technicien de la prestation, même si le
     * bureau a changé le visage ensuite.
     */
    private const NOTE_AUTHOR = "(SELECT t.first_name FROM jobs a JOIN technicians t ON t.id = a.technician_id
        WHERE a.booking_id = s.booking_id AND a.status = 'completed' ORDER BY t.user_id <=> s.rated_by DESC, a.id DESC LIMIT 1)";

    /** Le technicien peut noter jusqu'à trois jours après la fin. */
    private const RATE_DAYS = 3;

    /** Réglages → Entreprise → Demande d'avis : clé => heure par défaut. */
    public const HOURS = ['review.before_hour' => 13, 'review.evening_hour' => 19, 'review.morning_hour' => 10];

    public function __construct(
        private readonly Database $db,
        private readonly NotificationService $notifications,
        private readonly ?\Keepnew\Push\OfficeNews $news = null,
    ) {
    }

    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'booking_satisfaction', 'face');
    }

    /** @return array<string, mixed>|null */
    public function find(int $bookingId): ?array
    {
        return self::row($this->db, $bookingId);
    }

    /**
     * Enregistre le visage. Ravi programme la demande d'avis ; les autres
     * annulent celle qui attendait.
     *
     * @param string|null $note le commentaire ; null : celui déjà écrit reste
     */
    public function rate(int $bookingId, string $face, ?int $userId, string $reason = '', ?string $note = null): void
    {
        if (!isset(Face::LABELS[$face])) {
            throw new \DomainException('Choisissez un visage.');
        }
        $before = $this->find($bookingId);
        $row = [
            'face' => $face,
            'reason' => $face === 'ko' && isset(self::REASONS[$reason]) ? $reason : null,
            'note' => $note !== null ? self::cleanNote($note) : ($before['note'] ?? null),
            'rated_by' => $userId,
            'rated_at' => Clock::nowUtc()->format('Y-m-d H:i:s'),
        ];
        if ($before === null) {
            $this->db->run(
                'INSERT INTO booking_satisfaction (booking_id, face, reason, note, rated_by, rated_at)
                 VALUES (:booking_id, :face, :reason, :note, :rated_by, :rated_at)
                 ON DUPLICATE KEY UPDATE face = VALUES(face), reason = VALUES(reason), note = VALUES(note), rated_by = VALUES(rated_by), rated_at = VALUES(rated_at)',
                ['booking_id' => $bookingId] + $row,
            );
        } else {
            // Même visage : on complète (la raison d'un souci), sans rouvrir.
            $reset = $before['face'] !== $face ? ', resolved_by = NULL, resolved_at = NULL, review_blocked = 0' : '';
            $this->db->run(
                'UPDATE booking_satisfaction SET face = :face, reason = :reason, note = :note, rated_by = :rated_by, rated_at = :rated_at' . $reset . ' WHERE booking_id = :booking_id',
                ['booking_id' => $bookingId] + $row,
            );
        }
        if ($face === 'top') {
            $this->planIfDelighted($bookingId);
        } else {
            $this->cancel($bookingId, 'Client noté « ' . Face::LABELS[$face] . ' »');
        }
        $this->news?->rated($bookingId, $face, $row['reason'], $userId);
    }

    /**
     * Le commentaire seul (Ravi, Correct ou Un souci) : ni le visage, ni la
     * demande d'avis, ni l'alerte au bureau ne changent. Il s'affiche aussi
     * sur la fiche du client (CustomerRepository::notesFor) et, au rendez-vous
     * suivant, dans l'app du technicien (history).
     */
    public function comment(int $bookingId, string $note): void
    {
        $this->db->run('UPDATE booking_satisfaction SET note = :n WHERE booking_id = :b', ['n' => self::cleanNote($note), 'b' => $bookingId]);
    }

    private static function cleanNote(string $note): ?string
    {
        return mb_substr(trim((string) preg_replace('/\s+/u', ' ', $note)), 0, self::NOTE_MAX) ?: null;
    }

    /** « C'est réglé » : le client a été rappelé. */
    public function resolve(int $bookingId, ?int $userId): void
    {
        $this->db->run(
            "UPDATE booking_satisfaction SET resolved_at = :at, resolved_by = :by WHERE booking_id = :b AND face = 'ko' AND resolved_at IS NULL",
            ['at' => Clock::nowUtc()->format('Y-m-d H:i:s'), 'by' => $userId, 'b' => $bookingId],
        );
    }

    /** « Ne pas envoyer » : le client reste « Ravi », mais rien ne part. */
    public function block(int $bookingId): void
    {
        $this->db->run('UPDATE booking_satisfaction SET review_blocked = 1 WHERE booking_id = :b', ['b' => $bookingId]);
        $this->cancel($bookingId, 'Arrêtée par le bureau');
    }

    /** « Envoyer maintenant » ou « Demander quand même ». */
    public function sendNow(int $bookingId): bool
    {
        return $this->notifications->sendReviewRequestNow($bookingId);
    }

    /** Programme la demande d'avis d'un client « Ravi », si rien ne s'y oppose. */
    public function planIfDelighted(int $bookingId): void
    {
        if (($this->find($bookingId)['face'] ?? '') !== 'top' || $this->queuedAt($bookingId) !== null || $this->obstacle($bookingId) !== null) {
            return;
        }
        $this->notifications->queueReviewRequest($bookingId, $this->sendAt($this->finishedAt($bookingId) ?? Clock::nowUtc()));
    }

    /**
     * Heure d'envoi : le soir même si la fin est avant 13 h, sinon le
     * lendemain matin. Client noté plus tard que prévu : même règle, à partir
     * de maintenant.
     */
    public function sendAt(\DateTimeImmutable $finishedUtc, ?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        $now ??= Clock::nowUtc();
        $at = $this->slotAfter($finishedUtc);

        return $at > $now ? $at : $this->slotAfter($now);
    }

    private function slotAfter(\DateTimeImmutable $utc): \DateTimeImmutable
    {
        $local = Clock::toDisplay($utc);
        [$before, $evening, $morning] = array_values(self::hours($this->db));

        return Clock::fromDisplay((int) $local->format('G') < $before
            ? $local->format('Y-m-d') . sprintf(' %02d:00:00', $evening)
            : $local->modify('+1 day')->format('Y-m-d') . sprintf(' %02d:00:00', $morning));
    }

    /** @return array<string, int> heures réglées, ou celles par défaut */
    public static function hours(Database $db): array
    {
        $out = self::HOURS;
        foreach ($db->select("SELECT `key`, value FROM settings WHERE `key` IN ('review.before_hour', 'review.evening_hour', 'review.morning_hour')") as $r) {
            if (is_numeric($r['value'])) {
                $out[$r['key']] = (int) $r['value'];
            }
        }

        return $out;
    }

    /** La règle en une phrase (Messages aux clients). */
    public static function whenSentence(Database $db): string
    {
        [$before, $evening, $morning] = array_values(self::hours($db));

        return "Client « Ravi » : le soir même à {$evening} h si la prestation est terminée avant {$before} h, sinon le lendemain à {$morning} h";
    }

    /**
     * Pourquoi une demande programmée ne doit plus partir (revérifié juste
     * avant l'envoi), ou null.
     */
    public static function refusal(Database $db, int $bookingId): ?string
    {
        if (!self::enabled($db)) {
            return null;
        }
        $s = self::row($db, $bookingId);

        return match (true) {
            $s === null => 'Client pas noté « Ravi »',
            $s['face'] !== 'top' => 'Client noté « ' . Face::LABELS[$s['face']] . ' »',
            (int) $s['review_blocked'] === 1 => 'Arrêtée par le bureau',
            self::openVisits($db, $bookingId) => 'Rendez-vous rouvert',
            default => null,
        };
    }

    /**
     * Ce qu'il faut pour la carte « Satisfaction » de la fiche, au bureau.
     *
     * @return array<string, mixed>|null null : rien à montrer
     */
    public function officeCard(int $bookingId): ?array
    {
        if (!$this->rateable($bookingId)) {
            return null;
        }
        $s = $this->find($bookingId);
        $review = $this->review($bookingId, $s);

        return [
            'booking_id' => $bookingId,
            'face' => $s['face'] ?? null,
            'label' => $s !== null ? Face::LABELS[$s['face']] : '',
            'by' => $s !== null ? 'Noté par ' . (trim((string) $s['by_first']) ?: 'l\'équipe') . ' ' . self::stamp((string) $s['rated_at']) : '',
            'reason' => self::REASONS[$s['reason'] ?? ''] ?? '',
            'note' => (string) ($s['note'] ?? ''),
            'note_by' => trim((string) ($s['note_first'] ?? '')) !== trim((string) ($s['by_first'] ?? '')) ? trim((string) ($s['note_first'] ?? '')) : '',
            'resolved' => ($s['resolved_at'] ?? null) !== null
                ? 'Réglé par ' . (trim((string) $s['resolved_first']) ?: 'l\'équipe') . ' ' . self::stamp((string) $s['resolved_at'])
                : '',
            'review' => $review['text'],
            'send' => $review['send'],
            'stop' => $review['stop'],
        ];
    }

    /**
     * Où en est la demande d'avis, en mots, et les boutons possibles.
     *
     * @param array<string, mixed>|null $s
     * @return array{text:string, send:?string, stop:bool, code:string}
     */
    private function review(int $bookingId, ?array $s): array
    {
        $r = static fn (string $code, string $text, ?string $send = null, bool $stop = false): array => ['code' => $code, 'text' => $text, 'send' => $send, 'stop' => $stop];
        $queued = $this->queuedAt($bookingId);
        if ($queued !== null && ($s['face'] ?? '') === 'top') {
            return $r('queued', self::moment($queued) . (SendingPause::isPaused($this->db) ? ', si les envois ont repris d\'ici là' : ''), 'Envoyer maintenant', true);
        }
        $o = $this->obstacle($bookingId);
        if ($o !== null && $o['code'] === 'sent') {
            return $r('sent', 'envoyée le ' . self::day($o['at']));
        }
        if ($s === null) {
            return $r('unrated', 'non, sauf si vous choisissez « Ravi »');
        }
        if ($o !== null && $o['code'] === 'muted' && $s['face'] !== 'ko') {
            return $r('muted', 'non, notifications coupées pour ce rendez-vous', 'Demander quand même');
        }
        if ($o !== null && in_array($o['code'], ['off', 'no_contact'], true)) {
            return $r($o['code'], $o['code'] === 'off' ? 'non, ce message est coupé dans Messages aux clients' : 'non, pas d\'adresse e-mail pour ce client');
        }
        if ($s['face'] === 'ko') {
            return $r('no', 'non');
        }
        if ($o !== null && $o['code'] === 'recent') {
            return $r('recent', $o['queued'] ? 'non, déjà prévue pour une autre prestation' : 'non, déjà envoyée le ' . self::day($o['at']), 'Demander quand même');
        }
        if ($s['face'] === 'ok') {
            return $r('no', 'non', 'Demander quand même');
        }
        if ($o !== null && $o['code'] === 'blocked') {
            return $r('blocked', 'non, arrêtée par le bureau', 'Demander quand même');
        }
        if ($o !== null) {
            return $r('open', 'après le dernier rendez-vous de cette commande');
        }
        // Ravi, rien ne s'y oppose et rien n'est programmé : un envoi a échoué,
        // ou l'adresse e-mail est arrivée après coup.
        $why = trim((string) $this->db->scalar(
            "SELECT error FROM notifications_log WHERE booking_id = :b AND event_key = :k AND status IN ('failed', 'skipped') ORDER BY id DESC LIMIT 1",
            ['b' => $bookingId, 'k' => NotificationService::REVIEW_REQUEST],
        ));

        return $r('failed', 'pas partie' . ($why !== '' ? ' (' . $why . ')' : ''), 'Envoyer maintenant');
    }

    /**
     * Ce qu'il faut pour la question posée au technicien, ou null si elle n'a
     * pas lieu d'être (abonnement, autre rendez-vous à venir, trop tard).
     *
     * @return array<string, mixed>|null
     */
    public function techCard(int $bookingId, int $jobId, string $back): ?array
    {
        if (!$this->rateable($bookingId) || self::openVisits($this->db, $bookingId)) {
            return null;
        }
        $s = $this->find($bookingId);
        $editable = $this->withinReach($bookingId) && ($s['resolved_at'] ?? null) === null;
        if ($s === null && !$editable) {
            return null;
        }
        $review = $this->review($bookingId, $s);
        $o = $this->obstacle($bookingId);

        return [
            'job_id' => $jobId, 'back' => $back, 'face' => $s['face'] ?? null, 'editable' => $editable,
            'told' => ($s['reason'] ?? null) !== null, 'reason' => (string) ($s['reason'] ?? ''), 'note' => (string) ($s['note'] ?? ''),
            'resolved' => ($s['resolved_at'] ?? null) !== null,
            'hint' => match ($o['code'] ?? '') {
                'sent', 'recent' => 'Ce client a déjà été sollicité : « Ravi » n\'envoie pas d\'autre demande d\'avis.',
                'no_contact' => 'Ce client n\'a pas d\'adresse e-mail : aucune demande d\'avis ne part.',
                'off' => 'Les demandes d\'avis sont coupées au bureau : rien ne part au client.',
                'muted' => 'Notifications coupées pour ce rendez-vous : aucune demande d\'avis ne part.',
                default => '« Ravi » envoie une demande d\'avis Google au client.',
            },
            'sent_line' => match (($s['face'] ?? '') === 'top' ? $review['code'] : '') {
                'queued' => 'La demande d\'avis part ' . $review['text'] . '.',
                'sent', 'recent' => 'C\'est noté. Ce client a déjà été sollicité : pas de nouvelle demande d\'avis.',
                'no_contact' => 'C\'est noté. Pas de demande d\'avis : ce client n\'a pas d\'adresse e-mail.',
                'blocked' => 'C\'est noté. Le bureau a arrêté la demande d\'avis.',
                'muted' => 'C\'est noté. Pas de demande d\'avis : les notifications sont coupées pour ce rendez-vous.',
                default => 'C\'est noté. Pas de demande d\'avis pour ce client.',
            },
        ];
    }

    /** Le technicien peut encore répondre pour cette commande. */
    public function canRate(int $bookingId): bool
    {
        return $this->rateable($bookingId) && !self::openVisits($this->db, $bookingId)
            && $this->withinReach($bookingId) && ($this->find($bookingId)['resolved_at'] ?? null) === null;
    }

    /**
     * Clients qu'un technicien a terminés sans les noter (aujourd'hui et les
     * trois jours d'avant), le plus récent d'abord.
     *
     * @return list<array{job_id:int, customer:string, detail:string}>
     */
    public function toRate(int $technicianId): array
    {
        if (!self::enabled($this->db)) {
            return [];
        }
        $rows = $this->db->select(
            "SELECT j.id, j.booking_id, j.scheduled_start, c.first_name, c.last_name, c.company_name,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
               FROM jobs j
               JOIN bookings b ON b.id = j.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN booking_satisfaction s ON s.booking_id = b.id
              WHERE j.technician_id = :t AND j.status = 'completed' AND j.scheduled_start >= :since AND s.booking_id IS NULL
                AND b.status <> 'cancelled' AND b.subscription_id IS NULL AND b.reference NOT LIKE 'KN-DEMO-%'
                AND b.reference NOT LIKE '" . \Keepnew\Invoice\InvoiceService::HISTORY_PREFIX . "%'
                AND NOT EXISTS (SELECT 1 FROM jobs o WHERE o.booking_id = b.id AND (o.status IN ('unscheduled','scheduled','en_route','in_progress') OR (o.status = 'completed' AND o.id > j.id)))
                AND NOT EXISTS (SELECT 1 FROM notifications_log n WHERE n.booking_id = b.id AND n.event_key = 'review_request' AND n.status = 'sent')
              ORDER BY j.scheduled_start DESC",
            ['t' => $technicianId, 'since' => Clock::nowUtc()->modify('-30 days')->format('Y-m-d H:i:s')],
        );
        $out = [];
        foreach ($rows as $r) {
            if (!$this->withinReach((int) $r['booking_id'])) {
                continue;
            }
            $at = Clock::toDisplay(new \DateTimeImmutable((string) $r['scheduled_start'], new \DateTimeZone('UTC')));
            $today = $at->format('Y-m-d') === Clock::format(Clock::nowUtc(), 'Y-m-d');
            $out[] = [
                'job_id' => (int) $r['id'],
                'customer' => trim((string) $r['company_name']) ?: trim($r['first_name'] . ' ' . $r['last_name']),
                'detail' => ($today ? '' : $at->format('d/m') . ' à ') . $at->format('H:i') . ($r['services'] !== null ? ' · ' . $r['services'] : ''),
            ];
        }

        return $out;
    }

    /**
     * Page Aujourd'hui : les clients « Un souci » que personne n'a encore
     * réglés, le plus récent d'abord.
     *
     * @return list<array<string, mixed>>
     */
    public static function openIssues(Database $db): array
    {
        if (!self::enabled($db)) {
            return [];
        }
        $rows = $db->select(
            "SELECT s.booking_id, s.reason, s.note, s.rated_at, u.first_name AS by_first, c.first_name, c.last_name, c.company_name, c.phone,
                    (SELECT MAX(j.id) FROM jobs j WHERE j.booking_id = s.booking_id AND j.status = 'completed') AS job_id,
                    (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.booking_id = s.booking_id) AS services
               FROM booking_satisfaction s
               JOIN bookings b ON b.id = s.booking_id
               JOIN customers c ON c.id = b.customer_id
               LEFT JOIN users u ON u.id = s.rated_by
              WHERE s.face = 'ko' AND s.resolved_at IS NULL
              ORDER BY s.rated_at DESC",
        );

        return array_map(static fn (array $r): array => [
            'booking_id' => (int) $r['booking_id'], 'job_id' => (int) $r['job_id'], 'phone' => trim((string) $r['phone']),
            'title' => (trim((string) $r['company_name']) ?: trim($r['first_name'] . ' ' . $r['last_name'])) . ($r['services'] !== null ? ' · ' . $r['services'] : ''),
            'problem' => (self::REASONS[$r['reason'] ?? ''] ?? 'Un souci') . (trim((string) $r['note']) !== '' ? ' : « ' . $r['note'] . ' »' : ''),
            'by' => 'Noté par ' . (trim((string) $r['by_first']) ?: 'l\'équipe') . ' ' . self::stamp((string) $r['rated_at'], true),
        ], $rows);
    }

    /**
     * Les commentaires laissés sur un client, le plus récent d'abord. Lus en
     * direct : corrigés, ou supprimés avec la prestation, ils le sont aussi sur
     * la fiche du client.
     *
     * @return list<array{body:string, created_at:string, first_name:?string, face:string, job_id:int}>
     */
    public static function comments(Database $db, int $customerId, int $exceptBooking = 0): array
    {
        return !self::enabled($db) ? [] : $db->select(
            "SELECT s.note AS body, s.rated_at AS created_at, " . self::NOTE_AUTHOR . " AS first_name, s.face,
                    (SELECT MAX(j.id) FROM jobs j WHERE j.booking_id = s.booking_id AND j.status = 'completed') AS job_id
               FROM booking_satisfaction s JOIN bookings b ON b.id = s.booking_id
              WHERE b.customer_id = :c AND b.id <> :x AND s.note IS NOT NULL
              ORDER BY s.rated_at DESC",
            ['c' => $customerId, 'x' => $exceptBooking],
        );
    }

    /**
     * Ce que le technicien doit savoir avant de retourner chez un client : les
     * commentaires des fois précédentes et les soucis, même sans commentaire.
     * Les notes internes du bureau n'y sont pas.
     *
     * @param int $exceptBooking la commande du rendez-vous affiché
     * @return list<array{face:string, title:string, note:string, resolved:string, by:string}>
     */
    public static function history(Database $db, int $customerId, int $exceptBooking = 0): array
    {
        if ($customerId <= 0 || !self::enabled($db)) {
            return [];
        }

        return array_map(static function (array $r): array {
            $reason = self::REASONS[$r['reason'] ?? ''] ?? '';
            $services = trim((string) $r['services']);

            return [
                'face' => (string) $r['face'],
                'title' => Face::LABELS[$r['face']] . ($r['face'] === 'ko' && $reason !== '' ? ' : ' . mb_strtolower($reason) : ''),
                'note' => trim((string) $r['note']),
                'resolved' => $r['face'] === 'ko' && $r['resolved_at'] !== null ? 'Réglé par le bureau le ' . self::day((string) $r['resolved_at']) : '',
                'by' => implode(' · ', array_filter([
                    self::day((string) $r['rated_at']),
                    trim((string) $r['first_name']),
                    mb_strlen($services) > 60 ? rtrim(mb_substr($services, 0, 59)) . '…' : $services,
                ])),
            ];
        }, $db->select(
            "SELECT s.face, s.reason, s.note, s.rated_at, s.resolved_at, " . self::NOTE_AUTHOR . " AS first_name,
                    (SELECT GROUP_CONCAT(i.label_snapshot ORDER BY i.id SEPARATOR ' + ') FROM booking_items i WHERE i.booking_id = s.booking_id) AS services
               FROM booking_satisfaction s JOIN bookings b ON b.id = s.booking_id
              WHERE b.customer_id = :c AND b.id <> :x AND (s.note IS NOT NULL OR s.face = 'ko')
              ORDER BY s.rated_at DESC, s.booking_id DESC LIMIT 10",
            ['c' => $customerId, 'x' => $exceptBooking],
        ));
    }

    /** @return array<string, mixed>|null */
    private static function row(Database $db, int $bookingId): ?array
    {
        return $db->selectOne(
            'SELECT s.*, u.first_name AS by_first, r.first_name AS resolved_first, ' . self::NOTE_AUTHOR . ' AS note_first FROM booking_satisfaction s
               LEFT JOIN users u ON u.id = s.rated_by LEFT JOIN users r ON r.id = s.resolved_by WHERE s.booking_id = :b',
            ['b' => $bookingId],
        );
    }

    /** Une commande terminée, hors abonnement, une fois la migration importée. */
    private function rateable(int $bookingId): bool
    {
        return self::enabled($this->db) && $this->db->scalar(
            "SELECT 1 FROM bookings b WHERE b.id = :b AND b.status <> 'cancelled' AND b.subscription_id IS NULL
                AND EXISTS (SELECT 1 FROM jobs j WHERE j.booking_id = b.id AND j.status = 'completed')",
            ['b' => $bookingId],
        ) !== null;
    }

    private static function openVisits(Database $db, int $bookingId): bool
    {
        return $db->scalar(
            "SELECT 1 FROM jobs WHERE booking_id = :b AND status IN ('unscheduled','scheduled','en_route','in_progress') LIMIT 1",
            ['b' => $bookingId],
        ) !== null;
    }

    private function withinReach(int $bookingId): bool
    {
        $at = $this->finishedAt($bookingId);
        $since = Clock::fromDisplay(Clock::toDisplay(Clock::nowUtc())->modify('-' . self::RATE_DAYS . ' days')->format('Y-m-d') . ' 00:00:00');

        return $at !== null && $at >= $since;
    }

    /** Fin de la prestation. L'historique est daté par la base : ramené en UTC. */
    private function finishedAt(int $bookingId): ?\DateTimeImmutable
    {
        $at = $this->db->scalar(
            "SELECT TIMESTAMPADD(SECOND, TIMESTAMPDIFF(SECOND, NOW(), UTC_TIMESTAMP()), MAX(created_at))
               FROM booking_status_history WHERE booking_id = :b AND new_status = 'completed' AND job_id IS NOT NULL",
            ['b' => $bookingId],
        );

        return $at !== null ? new \DateTimeImmutable((string) $at, new \DateTimeZone('UTC')) : null;
    }

    private function queuedAt(int $bookingId): ?string
    {
        $at = $this->db->scalar(
            "SELECT MIN(scheduled_at) FROM notifications_log WHERE booking_id = :b AND event_key = :k AND status = 'queued'",
            ['b' => $bookingId, 'k' => NotificationService::REVIEW_REQUEST],
        );

        return $at !== null ? (string) $at : null;
    }

    /**
     * Ce qui empêche l'envoi automatique : déjà envoyée, arrêtée, client déjà
     * sollicité (un an, ou la même série), message coupé, aucune adresse.
     *
     * @return array{code:string, at:string, queued:bool}|null
     */
    private function obstacle(int $bookingId): ?array
    {
        $r = static fn (string $code, string $at = '', bool $queued = false): array => ['code' => $code, 'at' => $at, 'queued' => $queued];
        $sent = $this->db->scalar(
            "SELECT MAX(sent_at) FROM notifications_log WHERE booking_id = :b AND event_key = :k AND status = 'sent'",
            ['b' => $bookingId, 'k' => NotificationService::REVIEW_REQUEST],
        );
        if ($sent !== null) {
            return $r('sent', (string) $sent);
        }
        if ((int) ($this->find($bookingId)['review_blocked'] ?? 0) === 1) {
            return $r('blocked');
        }
        $sameSeries = SchemaStatus::hasColumn($this->db, 'bookings', 'series_id') ? ' OR o.series_id = b.series_id' : '';
        $recent = $this->db->selectOne(
            "SELECT n.status, COALESCE(n.sent_at, n.scheduled_at) AS at
               FROM bookings b
               JOIN bookings o ON o.customer_id = b.customer_id AND o.id <> b.id
               JOIN notifications_log n ON n.booking_id = o.id AND n.event_key = :k
                AND (n.status = 'sent' OR (n.status = 'queued' AND EXISTS (SELECT 1 FROM booking_satisfaction s WHERE s.booking_id = o.id AND s.face = 'top')))
              WHERE b.id = :b AND (COALESCE(n.sent_at, n.scheduled_at) >= :since{$sameSeries})
              ORDER BY n.status = 'sent' DESC, at DESC LIMIT 1",
            ['b' => $bookingId, 'k' => NotificationService::REVIEW_REQUEST, 'since' => Clock::nowUtc()->modify('-1 year')->format('Y-m-d H:i:s')],
        );
        if ($recent !== null) {
            return $r('recent', (string) $recent['at'], $recent['status'] === 'queued');
        }
        if (self::openVisits($this->db, $bookingId)) {
            return $r('open');
        }
        $reach = $this->notifications->reviewRequestReach($bookingId);

        return $reach !== null ? $r($reach) : null;
    }

    private function cancel(int $bookingId, string $why): void
    {
        $this->db->run(
            "UPDATE notifications_log SET status = 'skipped', error = :e WHERE booking_id = :b AND event_key = :k AND status = 'queued'",
            ['e' => $why, 'b' => $bookingId, 'k' => NotificationService::REVIEW_REQUEST],
        );
    }

    /** « ce soir à 19 h », « demain à 10 h », « le 30/12 à 10 h ». */
    private static function moment(string $utc): string
    {
        $at = Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
        $today = Clock::toDisplay(Clock::nowUtc());
        $hour = $at->format('G') . ' h' . ($at->format('i') !== '00' ? ' ' . $at->format('i') : '');
        $day = match ($at->format('Y-m-d')) {
            $today->format('Y-m-d') => (int) $at->format('G') >= 17 ? 'ce soir' : 'aujourd\'hui',
            $today->modify('+1 day')->format('Y-m-d') => 'demain',
            default => 'le ' . $at->format('d/m'),
        };

        return $day . ' à ' . $hour;
    }

    /** « à 10:42 » le jour même, « le 28/12 à 10:42 » ensuite. */
    private static function stamp(string $utc, bool $sayToday = false): string
    {
        $at = Clock::toDisplay(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')));
        $today = $at->format('Y-m-d') === Clock::format(Clock::nowUtc(), 'Y-m-d');

        return ($today ? ($sayToday ? 'aujourd\'hui ' : '') : 'le ' . $at->format('d/m') . ' ') . 'à ' . $at->format('H:i');
    }

    private static function day(string $utc): string
    {
        return Clock::format(new \DateTimeImmutable($utc, new \DateTimeZone('UTC')), 'd/m/Y');
    }
}
