<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * La cloche : ce qui est arrivé à chacun ces 30 derniers jours, vu ou pas.
 *
 * Remplie en même temps que la file d'envoi (PushQueue), mais pour tout le
 * monde : un téléphone éteint, pas activé ou une notification effacée par
 * mégarde ne font plus rien manquer.
 */
final class Bell
{
    public const KEEP_DAYS = 30;

    private const MAX = 300;

    /**
     * Une nouvelle version remplace celle que la personne n'a pas encore vue.
     * Le bureau, lui, garde chaque étape d'une commande (réservée, puis
     * déplacée par le client).
     */
    private const REPLACED = ['rdv', 'souci'];

    public function __construct(private readonly Database $db)
    {
    }

    /** Migration 036 importée ? Sinon, pas de cloche et rien ne change. */
    public static function enabled(Database $db): bool
    {
        return SchemaStatus::hasColumn($db, 'user_news', 'seen_at');
    }

    /** Le chiffre sur la cloche ; null : pas de cloche. */
    public static function badge(Database $db, int $userId): ?int
    {
        return self::enabled($db) ? (new self($db))->count($userId) : null;
    }

    /**
     * @param array{type:string, title:string, body:string, url:string, tag:string, dedupe:?string, known:?string, at:string} $n
     * @param ?int $pushId l'envoi sur le téléphone, s'il y en a un
     */
    public function add(int $userId, array $n, ?int $pushId): void
    {
        if (!self::enabled($this->db)) {
            return;
        }
        if ($n['dedupe'] !== null) {
            // Le programme d'hier n'est plus une nouveauté quand celui de demain arrive.
            $this->db->run('UPDATE user_news SET seen_at = :at WHERE user_id = :u AND tag = :t AND seen_at IS NULL AND dedupe <> :d', ['at' => $n['at'], 'u' => $userId, 't' => $n['tag'], 'd' => $n['dedupe']]);
        }
        $this->db->run(
            'INSERT IGNORE INTO user_news (user_id, type, title, body, url, tag, dedupe, known_start, push_id, created_at)
             VALUES (:u, :type, :title, :body, :url, :tag, :dedupe, :known, :push, :at)',
            $n + ['u' => $userId, 'push' => $pushId],
        );
    }

    /**
     * Retire ce que la personne n'a ni vu ni reçu sur son téléphone. À appeler
     * avant d'effacer l'envoi lui-même.
     */
    public function drop(int $userId, string $tag): void
    {
        $what = explode('-', $tag)[0];
        if (!in_array($what, self::REPLACED, true) || !self::enabled($this->db)) {
            return;
        }
        // « Un souci » corrigé disparaît même s'il a déjà sonné : il n'y a personne à rappeler.
        $this->db->run(
            "DELETE n FROM user_news n LEFT JOIN push_queue q ON q.id = n.push_id AND q.user_id = n.user_id
              WHERE n.user_id = :u AND n.tag = :t AND n.seen_at IS NULL AND n.dedupe IS NULL"
            . ($what === 'souci' ? '' : " AND (n.push_id IS NULL OR q.status = 'waiting')"),
            ['u' => $userId, 't' => $tag],
        );
    }

    /** @return array<string, mixed>|null la dernière pas encore vue, et qui n'a pas sonné */
    public function unheard(int $userId, string $tag): ?array
    {
        return self::enabled($this->db) ? $this->db->selectOne(
            'SELECT * FROM user_news WHERE user_id = :u AND tag = :t AND seen_at IS NULL AND push_id IS NULL ORDER BY id DESC LIMIT 1',
            ['u' => $userId, 't' => $tag],
        ) : null;
    }

    /** Ajoute une précision à la dernière ligne de cette commande. */
    public function append(int $userId, string $tag, string $more): void
    {
        if (self::enabled($this->db)) {
            $this->db->run('UPDATE user_news SET body = LEFT(CONCAT(body, :more), 255) WHERE user_id = :u AND tag = :t ORDER BY id DESC LIMIT 1', ['more' => $more, 'u' => $userId, 't' => $tag]);
        }
    }

    public function has(int $userId, string $dedupe): bool
    {
        return self::enabled($this->db) && $this->db->scalar('SELECT 1 FROM user_news WHERE user_id = :u AND dedupe = :d', ['u' => $userId, 'd' => $dedupe]) !== null;
    }

    /** Lignes pas encore vues, telles qu'elles s'afficheront. */
    public function count(int $userId, ?\DateTimeImmutable $now = null): int
    {
        return count(self::group($this->db->select(
            'SELECT id, type, created_at, seen_at FROM user_news WHERE user_id = :u AND seen_at IS NULL AND created_at BETWEEN :old AND :now ORDER BY created_at DESC, id DESC LIMIT ' . self::MAX,
            ['u' => $userId] + self::window($now),
        )));
    }

    /**
     * La liste, la plus récente d'abord.
     *
     * @param bool $manager va aussi sur la route : on précise ce qui touche son propre planning
     * @return list<array{id:int, type:string, title:string, body:string, url:string, at:string, day:string, time:string, new:bool}>
     */
    public function lines(int $userId, bool $manager = false, ?\DateTimeImmutable $now = null): array
    {
        $rows = $this->db->select(
            'SELECT * FROM user_news WHERE user_id = :u AND created_at BETWEEN :old AND :now ORDER BY created_at DESC, id DESC LIMIT ' . self::MAX,
            ['u' => $userId] + self::window($now),
        );
        $mine = $this->mine($userId, $rows);
        $out = [];
        foreach (self::group($rows) as $group) {
            $r = $group[0];
            $n = count($group);
            [$kind, , $many, $list] = Kinds::TYPES[$r['type']] ?? ['', 0, '', '/tech'];
            // Dans un groupe, la première écrite est la plus proche dans le temps.
            $body = $n > 1 ? rtrim((string) $group[$n - 1]['body'], '.') . '. Et ' . ($n - 1) . ' autres.' : (string) $r['body'];
            $at = Clock::toDisplay(new \DateTimeImmutable((string) $r['created_at'], new \DateTimeZone('UTC')));
            $out[] = [
                'id' => (int) max(array_column($group, 'id')), 'type' => (string) $r['type'],
                'title' => $n > 1 ? sprintf($many, $n) : (string) $r['title'],
                'body' => $manager && $n === 1 && in_array($r['type'], ['job_moved', 'job_gone'], true) ? 'Votre planning. ' . $body : $body,
                'url' => match (true) {
                    $n > 1 => $list,
                    // Confié depuis à quelqu'un d'autre : sa fiche ne s'ouvrirait plus.
                    $kind === 'planning' && !isset($mine[(string) $r['url']]) && str_starts_with((string) $r['url'], '/tech/job/') => '/tech/agenda',
                    default => (string) $r['url'],
                },
                'at' => (string) $r['created_at'], 'day' => $at->format('Y-m-d'), 'time' => $at->format('H:i'),
                'new' => $r['seen_at'] === null,
            ];
        }

        return $out;
    }

    /**
     * Vu. Ce qui devait encore sonner (à 7 h, après la nuit) ne sonnera plus.
     *
     * @param ?int $upTo jusqu'à cette ligne (null : tout)
     * @param bool $planning seulement les changements de son planning (« J'ai vu »)
     */
    public function seen(int $userId, ?int $upTo = null, bool $planning = false, ?\DateTimeImmutable $now = null): void
    {
        if (!self::enabled($this->db)) {
            return;
        }
        $types = array_keys(array_filter(Kinds::TYPES, static fn (array $t): bool => $t[0] === 'planning'));
        $this->db->run(
            'UPDATE user_news SET seen_at = :now WHERE user_id = :u AND seen_at IS NULL AND created_at <= :now AND id <= :max'
            . ($planning ? " AND type IN ('" . implode("','", $types) . "')" : ''),
            ['now' => ($now ?? Clock::nowUtc())->format('Y-m-d H:i:s'), 'u' => $userId, 'max' => $upTo ?? PHP_INT_MAX],
        );
        $this->db->run(
            "UPDATE push_queue q JOIN user_news n ON n.push_id = q.id AND n.user_id = q.user_id SET q.status = 'sent'
              WHERE q.user_id = :u AND q.status = 'waiting' AND n.seen_at IS NOT NULL",
            ['u' => $userId],
        );
    }

    public function prune(): void
    {
        if (self::enabled($this->db)) {
            $this->db->run('DELETE FROM user_news WHERE created_at < :old', ['old' => self::window(null)['old']]);
        }
    }

    /**
     * Beaucoup d'un coup (une série de rendez-vous) : une seule ligne, comme
     * sur l'écran du téléphone.
     *
     * @param list<array<string, mixed>> $rows la plus récente d'abord
     * @return list<non-empty-list<array<string, mixed>>>
     */
    private static function group(array $rows): array
    {
        $groups = [];
        $last = null;
        foreach ($rows as $r) {
            $same = $last !== null && $last['type'] === $r['type'] && (Kinds::TYPES[$r['type']][2] ?? '') !== ''
                && ($last['seen_at'] === null) === ($r['seen_at'] === null)
                && strtotime((string) $last['created_at']) - strtotime((string) $r['created_at']) <= 60;
            if ($same) {
                $groups[count($groups) - 1][] = $r;
            } else {
                $groups[] = [$r];
            }
            $last = $r;
        }
        $out = [];
        foreach ($groups as $g) {
            array_push($out, ...(count($g) >= PushQueue::GROUP_FROM ? [$g] : array_map(static fn (array $r): array => [$r], $g)));
        }

        return $out;
    }

    /**
     * Les fiches de rendez-vous qui s'ouvrent encore pour cette personne.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, true> par adresse
     */
    private function mine(int $userId, array $rows): array
    {
        $ids = [];
        foreach ($rows as $r) {
            if (preg_match('#^/tech/job/(\d+)$#', (string) $r['url'], $m) === 1) {
                $ids[] = (int) $m[1];
            }
        }
        $out = [];
        if ($ids !== []) {
            foreach ($this->db->select(
                'SELECT j.id FROM jobs j JOIN technicians t ON t.id = j.technician_id WHERE t.user_id = :u AND j.id IN (' . implode(',', array_unique($ids)) . ')',
                ['u' => $userId],
            ) as $r) {
                $out['/tech/job/' . (int) $r['id']] = true;
            }
        }

        return $out;
    }

    /** @return array{old:string, now:string} */
    private static function window(?\DateTimeImmutable $now): array
    {
        $now ??= Clock::nowUtc();

        return ['old' => $now->modify('-' . self::KEEP_DAYS . ' days')->format('Y-m-d H:i:s'), 'now' => $now->format('Y-m-d H:i:s')];
    }
}
