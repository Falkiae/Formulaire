<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;

/**
 * Enregistrement des messages modifiés depuis l'admin, avec un historique :
 * chaque enregistrement qui change quelque chose garde une version (date,
 * auteur, ce qui a changé). Le texte d'origine Keepnew est toujours gardé et
 * peut être restauré ; seules les 20 dernières autres versions sont conservées.
 */
final class MessageEditor
{
    public const KEEP = 20;

    /** Champs suivis dans une version. */
    private const FIELDS = ['subject', 'headline', 'preheader', 'body', 'offset_minutes', 'send_time', 'is_active'];

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Applique les champs reçus au modèle et garde une version si quelque
     * chose a changé. Renvoie la note de version, ou null si rien n'a changé.
     *
     * @param array<string, mixed> $changes sous-ensemble de FIELDS (+ brevo_template_id)
     */
    public function save(int $templateId, array $changes, ?int $userId): ?string
    {
        $tpl = $this->db->selectOne('SELECT * FROM notification_templates WHERE id = :id', ['id' => $templateId]);
        if ($tpl === null) {
            return null;
        }
        $this->ensureOrigin($tpl);

        $next = $tpl;
        foreach ($changes as $k => $v) {
            if (in_array($k, self::FIELDS, true) || $k === 'brevo_template_id') {
                $next[$k] = $v;
            }
        }
        $note = self::note($tpl, $next);
        $brevoChanged = array_key_exists('brevo_template_id', $changes)
            && (string) ($tpl['brevo_template_id'] ?? '') !== (string) ($changes['brevo_template_id'] ?? '');
        if ($note === null && !$brevoChanged) {
            return null;
        }

        $this->db->run(
            'UPDATE notification_templates SET subject = :subject, headline = :headline, preheader = :preheader, body = :body,
                    offset_minutes = :offset, send_time = :send_time, is_active = :active, brevo_template_id = :brevo,
                    updated_at = UTC_TIMESTAMP()
              WHERE id = :id',
            [
                'subject' => $next['subject'],
                'headline' => $next['headline'],
                'preheader' => $next['preheader'],
                'body' => (string) $next['body'],
                'offset' => (int) $next['offset_minutes'],
                'send_time' => self::timeOrNull($next['send_time'] ?? null),
                'active' => (int) (bool) $next['is_active'],
                'brevo' => ($next['brevo_template_id'] ?? null) ?: null,
                'id' => $templateId,
            ],
        );
        if ($note !== null) {
            $this->snapshot($templateId, $note, $userId);
        }

        return $note ?? 'Modèle Brevo modifié';
    }

    /**
     * Remet une version (texte et délai) sur son modèle. Garde une nouvelle
     * version « Restauré : … ». Renvoie l'id du modèle, ou null.
     */
    public function restore(int $versionId, ?int $userId): ?int
    {
        $v = $this->db->selectOne('SELECT * FROM notification_template_versions WHERE id = :id', ['id' => $versionId]);
        if ($v === null) {
            return null;
        }
        $templateId = (int) $v['template_id'];
        $when = (new \DateTimeImmutable((string) $v['created_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Europe/Brussels'));
        $label = (int) $v['is_original'] === 1 ? 'texte d\'origine' : 'version du ' . $when->format('d/m/Y à H:i');
        $tpl = $this->db->selectOne('SELECT * FROM notification_templates WHERE id = :id', ['id' => $templateId]);
        if ($tpl === null) {
            return null;
        }
        $next = $tpl;
        foreach (['subject', 'headline', 'preheader', 'body', 'offset_minutes', 'send_time'] as $k) {
            $next[$k] = $v[$k];
        }
        if (self::note($tpl, $next) === null) {
            return $templateId;
        }
        $this->db->run(
            'UPDATE notification_templates SET subject = :subject, headline = :headline, preheader = :preheader, body = :body,
                    offset_minutes = :offset, send_time = :send_time, updated_at = UTC_TIMESTAMP()
              WHERE id = :id',
            [
                'subject' => $v['subject'], 'headline' => $v['headline'], 'preheader' => $v['preheader'],
                'body' => (string) $v['body'], 'offset' => (int) $v['offset_minutes'],
                'send_time' => self::timeOrNull($v['send_time']), 'id' => $templateId,
            ],
        );
        $this->snapshot($templateId, 'Restauré : ' . $label, $userId);

        return $templateId;
    }

    /**
     * Versions d'un événement, plus récentes d'abord, avec le canal et
     * l'auteur.
     *
     * @return list<array<string, mixed>>
     */
    public function history(int $eventId): array
    {
        return $this->db->select(
            "SELECT v.*, t.channel, TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS author
               FROM notification_template_versions v
               JOIN notification_templates t ON t.id = v.template_id
               LEFT JOIN users u ON u.id = v.user_id
              WHERE t.event_id = :e
              ORDER BY v.is_original ASC, v.created_at DESC, v.id DESC",
            ['e' => $eventId],
        );
    }

    /** Texte d'origine d'un modèle (créé à la volée s'il manque). */
    public function origin(int $templateId): ?array
    {
        $tpl = $this->db->selectOne('SELECT * FROM notification_templates WHERE id = :id', ['id' => $templateId]);
        if ($tpl === null) {
            return null;
        }
        $this->ensureOrigin($tpl);

        return $this->db->selectOne(
            'SELECT * FROM notification_template_versions WHERE template_id = :t AND is_original = 1 ORDER BY id LIMIT 1',
            ['t' => $templateId],
        );
    }

    /** Active ou coupe un événement entier. */
    public function setEventActive(int $eventId, bool $active): void
    {
        $this->db->run(
            'UPDATE notification_events SET is_active = :a, updated_at = UTC_TIMESTAMP() WHERE id = :id AND is_active <> :a2',
            ['a' => $active ? 1 : 0, 'a2' => $active ? 1 : 0, 'id' => $eventId],
        );
    }

    /**
     * Ce qui a changé, en une courte phrase (« Objet modifié », « SMS
     * raccourci (2 SMS → 1 SMS) »), ou null.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    public static function note(array $before, array $after): ?string
    {
        $same = static fn (string $k): bool => trim((string) ($before[$k] ?? '')) === trim((string) ($after[$k] ?? ''));
        $parts = [];
        if (($before['channel'] ?? 'email') === 'sms') {
            if (!$same('body')) {
                $a = SmsLength::count((string) ($before['body'] ?? ''));
                $b = SmsLength::count((string) ($after['body'] ?? ''));
                $parts[] = match (true) {
                    $b < $a => sprintf('SMS raccourci (%d SMS → %d SMS)', $a, $b),
                    $b > $a => sprintf('SMS allongé (%d SMS → %d SMS)', $a, $b),
                    default => 'SMS modifié',
                };
            }
        } else {
            if (!$same('subject')) {
                $parts[] = 'Objet modifié';
            }
            if (!$same('headline')) {
                $parts[] = 'Titre modifié';
            }
            if (!$same('preheader')) {
                $parts[] = 'Aperçu boîte de réception modifié';
            }
            if (!$same('body')) {
                $parts[] = 'Texte modifié';
            }
        }
        if ((int) ($before['offset_minutes'] ?? 0) !== (int) ($after['offset_minutes'] ?? 0)
            || self::timeOrNull($before['send_time'] ?? null) !== self::timeOrNull($after['send_time'] ?? null)) {
            $parts[] = 'Délai modifié (' . MessageCatalog::delayLabelFor($after) . ')';
        }
        if ((int) (bool) ($before['is_active'] ?? 1) !== (int) (bool) ($after['is_active'] ?? 1)) {
            $parts[] = (bool) $after['is_active'] ? 'Activé' : 'Désactivé';
        }
        if ($parts === []) {
            return null;
        }
        $first = array_shift($parts);

        return $first . ($parts !== [] ? ', ' . implode(', ', array_map('lcfirst', $parts)) : '');
    }

    /** @param array<string, mixed> $tpl */
    private function ensureOrigin(array $tpl): void
    {
        $has = $this->db->scalar(
            'SELECT COUNT(*) FROM notification_template_versions WHERE template_id = :t AND is_original = 1',
            ['t' => (int) $tpl['id']],
        );
        if ((int) $has > 0) {
            return;
        }
        $this->db->run(
            "INSERT INTO notification_template_versions
                    (template_id, subject, headline, preheader, body, offset_minutes, send_time, is_active, is_original, note, user_id, created_at)
             VALUES (:t, :s, :h, :p, :b, :o, :st, :a, 1, 'Texte d''origine Keepnew', NULL, UTC_TIMESTAMP())",
            [
                't' => (int) $tpl['id'], 's' => $tpl['subject'], 'h' => $tpl['headline'] ?? null, 'p' => $tpl['preheader'] ?? null,
                'b' => (string) $tpl['body'], 'o' => (int) $tpl['offset_minutes'], 'st' => self::timeOrNull($tpl['send_time'] ?? null),
                'a' => (int) $tpl['is_active'],
            ],
        );
    }

    private function snapshot(int $templateId, string $note, ?int $userId): void
    {
        $this->db->run(
            'INSERT INTO notification_template_versions
                    (template_id, subject, headline, preheader, body, offset_minutes, send_time, is_active, is_original, note, user_id, created_at)
             SELECT id, subject, headline, preheader, body, offset_minutes, send_time, is_active, 0, :n, :u, UTC_TIMESTAMP()
               FROM notification_templates WHERE id = :t',
            ['n' => mb_substr($note, 0, 250), 'u' => $userId, 't' => $templateId],
        );
        $old = $this->db->select(
            'SELECT id FROM notification_template_versions WHERE template_id = :t AND is_original = 0
              ORDER BY created_at DESC, id DESC LIMIT 1000 OFFSET ' . self::KEEP,
            ['t' => $templateId],
        );
        foreach ($old as $row) {
            $this->db->run('DELETE FROM notification_template_versions WHERE id = :id', ['id' => (int) $row['id']]);
        }
    }

    private static function timeOrNull(mixed $value): ?string
    {
        $raw = trim((string) ($value ?? ''));

        return preg_match('/^(\d{1,2}):(\d{2})/', $raw, $m) === 1 && (int) $m[1] < 24 && (int) $m[2] < 60
            ? sprintf('%02d:%02d:00', (int) $m[1], (int) $m[2])
            : null;
    }
}
