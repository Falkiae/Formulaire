<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * File d'envoi. Une notification est écrite pendant l'action, puis part juste
 * après la réponse (PushAfterRequest) ou au passage de la tâche planifiée :
 * personne n'attend Apple ou Google à l'écran.
 */
final class PushQueue
{
    /** Silence la nuit : de 21 h à 7 h, heure belge. */
    public const QUIET_FROM = 21;
    public const QUIET_TO = 7;

    /** À partir de trois du même type, une seule notification les résume. */
    public const GROUP_FROM = 3;

    /** Minutes avant de réessayer quand un service ne répond pas. */
    private const RETRY = [1, 5, 15, 60];

    private readonly Bell $bell;

    public function __construct(
        private readonly Database $db,
        private readonly WebPush $push,
        private readonly PushTransport $transport,
        private readonly PushDevices $devices,
    ) {
        $this->bell = new Bell($db);
    }

    /**
     * Écrit la nouvelle dans la cloche de chacun, et la prépare pour le
     * téléphone de ceux qui l'ont activé.
     *
     * @param array<int, array{quiet:bool, push:bool}> $to comptes (PushDevices::listeners)
     * @param array{dedupe?:string, known_start?:?string, delay?:int} $opts
     *   dedupe : une seule fois par personne · known_start : horaire que la
     *   personne connaît déjà · delay : attendre quelques secondes
     */
    public function add(array $to, string $type, string $title, string $body, string $url, string $tag, array $opts = [], ?\DateTimeImmutable $now = null): void
    {
        $now ??= Clock::nowUtc();
        foreach ($to as $userId => $who) {
            // La version d'avant, pas encore partie, n'a plus lieu d'être.
            $this->drop((int) $userId, $tag);
            $at = $now->modify('+' . (int) ($opts['delay'] ?? 0) . ' seconds');
            $n = [
                'type' => $type, 'title' => mb_strimwidth($title, 0, 120, '…'), 'body' => mb_strimwidth($body, 0, 250, '…'),
                'url' => $url, 'tag' => $tag, 'dedupe' => $opts['dedupe'] ?? null, 'known' => $opts['known_start'] ?? null,
            ];
            $pushId = null;
            if ($who['push']) {
                $done = $this->db->run(
                    'INSERT IGNORE INTO push_queue (user_id, type, title, body, url, tag, dedupe, known_start, not_before, created_at)
                     VALUES (:u, :type, :title, :body, :url, :tag, :dedupe, :known, :at, :now)',
                    $n + ['u' => (int) $userId, 'at' => ($who['quiet'] ? self::afterNight($at) : $at)->format('Y-m-d H:i:s'), 'now' => $now->format('Y-m-d H:i:s')],
                );
                $pushId = $done->rowCount() === 1 ? (int) $this->db->pdo()->lastInsertId() : null;
            }
            // Dans la cloche tout de suite, même la nuit.
            $this->bell->add((int) $userId, $n + ['at' => $at->format('Y-m-d H:i:s')], $pushId);
        }
    }

    /** Retire une notification pas encore partie, et pas encore vue dans la cloche. */
    public function drop(int $userId, string $tag): void
    {
        $this->bell->drop($userId, $tag);
        $this->db->run("DELETE FROM push_queue WHERE user_id = :u AND tag = :t AND status = 'waiting' AND dedupe IS NULL", ['u' => $userId, 't' => $tag]);
    }

    /**
     * Ce que la personne ne sait pas encore : la notification qui attend, ou la
     * ligne de la cloche qu'elle n'a ni entendue ni ouverte.
     *
     * @return array<string, mixed>|null « rings » : elle va sonner
     */
    public function waiting(int $userId, string $tag): ?array
    {
        $push = $this->db->selectOne("SELECT * FROM push_queue WHERE user_id = :u AND tag = :t AND status = 'waiting' ORDER BY id DESC LIMIT 1", ['u' => $userId, 't' => $tag]);
        if ($push !== null) {
            return $push + ['rings' => true];
        }
        $news = $this->bell->unheard($userId, $tag);

        return $news === null ? null : $news + ['rings' => false];
    }

    /** Ajoute une précision à ce qui attend encore. */
    public function append(int $userId, string $tag, string $more): void
    {
        $this->db->run("UPDATE push_queue SET body = LEFT(CONCAT(body, :more), 255) WHERE user_id = :u AND tag = :t AND status = 'waiting'", ['more' => $more, 'u' => $userId, 't' => $tag]);
        $this->bell->append($userId, $tag, $more);
    }

    /** Ce message « une fois par jour » a-t-il déjà été écrit pour cette personne ? */
    public function done(int $userId, string $dedupe): bool
    {
        return $this->bell->has($userId, $dedupe)
            || $this->db->scalar('SELECT 1 FROM push_queue WHERE user_id = :u AND dedupe = :d', ['u' => $userId, 'd' => $dedupe]) !== null;
    }

    /** Le même instant, ou 7 h du matin s'il tombe la nuit. */
    public static function afterNight(\DateTimeImmutable $utc): \DateTimeImmutable
    {
        $local = Clock::toDisplay($utc);
        $h = (int) $local->format('G');
        if ($h >= self::QUIET_TO && $h < self::QUIET_FROM) {
            return $utc;
        }

        return Clock::toUtc($local->modify($h >= self::QUIET_FROM ? '+1 day' : '+0 day')->setTime(self::QUIET_TO, 0));
    }

    /**
     * Envoie tout ce qui est dû.
     *
     * @return array{sent:int, failed:int}
     */
    public function flush(?\DateTimeImmutable $now = null): array
    {
        $out = ['sent' => 0, 'failed' => 0];
        // Un seul envoi à la fois : la tâche planifiée et une page peuvent
        // arriver ensemble, et personne ne doit recevoir deux fois la même.
        if ((int) $this->db->scalar("SELECT GET_LOCK(CONCAT(DATABASE(), '.push'), 8)") !== 1) {
            return $out;
        }
        try {
            for ($round = 0; $round < 10; $round++) {
                $at = $now ?? Clock::nowUtc();
                $t = $at->format('Y-m-d H:i:s');
                // Tâche planifiée arrêtée depuis longtemps : trop tard pour prévenir.
                $this->db->run("UPDATE push_queue SET status = 'failed' WHERE status = 'waiting' AND not_before < :old", ['old' => $at->modify('-12 hours')->format('Y-m-d H:i:s')]);
                $rows = $this->db->select("SELECT * FROM push_queue WHERE status = 'waiting' AND not_before <= :now ORDER BY id LIMIT 300", ['now' => $t]);
                if ($rows === []) {
                    break;
                }
                $this->send($rows, $at, $out);
            }
        } finally {
            $this->db->scalar("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.push'))");
        }

        return $out;
    }

    /**
     * Un essai, tout de suite, sur un seul appareil.
     *
     * @param array<string, mixed> $device
     */
    public function test(array $device, string $url): bool
    {
        $m = $this->push->message($device, self::payload('Les notifications sont activées', 'Voici à quoi elles ressemblent.', $url, 'test'), 'test', 600);
        $code = $this->transport->send([$m])[0] ?? 0;
        $this->after((int) $device['id'], $code, Clock::nowUtc());

        return $code >= 200 && $code < 300;
    }

    /** Efface l'historique de plus de 7 jours (prénoms et communes). */
    public function prune(): void
    {
        $this->db->run('DELETE FROM push_queue WHERE created_at < :old AND not_before < :old', ['old' => Clock::nowUtc()->modify('-7 days')->format('Y-m-d H:i:s')]);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param array{sent:int, failed:int} $out
     */
    private function send(array $rows, \DateTimeImmutable $at, array &$out): void
    {
        $batches = [];
        foreach ($rows as $r) {
            $batches[$r['user_id'] . '/' . $r['type']][] = $r;
        }
        $messages = $of = [];
        $byUser = $unseen = [];
        $n = 0;
        foreach ($batches as $batch) {
            // Beaucoup d'un coup (une série de rendez-vous, un retour de nuit) :
            // une seule ligne sur l'écran.
            foreach (count($batch) >= self::GROUP_FROM && Kinds::TYPES[$batch[0]['type']][2] !== '' ? [$batch] : array_map(static fn (array $r): array => [$r], $batch) as $group) {
                $first = $group[0];
                $userId = (int) $first['user_id'];
                $byUser[$userId] ??= $this->devices->of($userId);
                // Le chiffre sur l'icône de l'app.
                $unseen[$userId] ??= Bell::enabled($this->db) ? $this->bell->count($userId, $at) : -1;
                [, $ttl, $many, $list] = Kinds::TYPES[$first['type']];
                $payload = count($group) > 1
                    ? self::payload(sprintf($many, count($group)), rtrim((string) $first['body'], '.') . '. Et ' . (count($group) - 1) . ' autres.', $list, $first['type'], $unseen[$userId])
                    : self::payload((string) $first['title'], (string) $first['body'], (string) $first['url'], (string) $first['tag'], $unseen[$userId]);
                foreach ($byUser[$userId] as $d) {
                    try {
                        $messages[$n . ':' . $d['id']] = $this->push->message($d, $payload, count($group) > 1 ? (string) $first['type'] : (string) $first['tag'], $ttl);
                    } catch (\Throwable $e) {
                        error_log('[keepnew] notification, appareil ' . $d['id'] . ' : ' . $e->getMessage());
                    }
                }
                $of[$n++] = $group;
            }
        }
        $codes = $messages !== [] ? $this->transport->send($messages) : [];

        $ok = $again = [];
        foreach ($codes as $key => $code) {
            [$g, $deviceId] = array_map('intval', explode(':', (string) $key));
            $this->after($deviceId, $code, $at);
            if ($code >= 200 && $code < 300) {
                $ok[$g] = true;
            } elseif ($code === 0 || $code === 429 || $code >= 500) {
                $again[$g] = true;
            }
        }
        foreach ($of as $g => $group) {
            foreach ($group as $r) {
                $wait = self::RETRY[(int) $r['attempts']] ?? null;
                if (isset($ok[$g])) {
                    $this->db->run("UPDATE push_queue SET status = 'sent' WHERE id = :id", ['id' => (int) $r['id']]);
                    $out['sent']++;
                } elseif (isset($again[$g]) && $wait !== null) {
                    $this->db->run('UPDATE push_queue SET attempts = attempts + 1, not_before = :at WHERE id = :id', ['at' => $at->modify("+{$wait} minutes")->format('Y-m-d H:i:s'), 'id' => (int) $r['id']]);
                } else {
                    $this->db->run("UPDATE push_queue SET status = 'failed' WHERE id = :id", ['id' => (int) $r['id']]);
                    $out['failed']++;
                }
            }
        }
    }

    private function after(int $deviceId, int $code, \DateTimeImmutable $at): void
    {
        if ($code === 404 || $code === 410) {
            $this->devices->gone($deviceId);
        } elseif ($code >= 200 && $code < 300) {
            $this->db->run('UPDATE push_devices SET last_sent_at = :at WHERE id = :id', ['at' => $at->format('Y-m-d H:i:s'), 'id' => $deviceId]);
        } else {
            error_log('[keepnew] notification refusée, appareil ' . $deviceId . ' : code ' . $code);
        }
    }

    private static function payload(string $title, string $body, string $url, string $tag, int $unseen = -1): string
    {
        return (string) json_encode(['title' => $title, 'body' => $body, 'url' => $url, 'tag' => $tag] + ($unseen >= 0 ? ['count' => $unseen] : []), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
