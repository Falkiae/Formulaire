<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;
use Keepnew\Support\SchemaStatus;

/**
 * Prévient un technicien quand un rendez-vous à venir lui est confié, change
 * d'heure ou lui est retiré.
 *
 * Le planning se modifie à une quinzaine d'endroits (planning du bureau,
 * fiche, app, série, client, abonnement…). Plutôt que d'y penser à chacun, on
 * compare après coup les rendez-vous à venir avec leur dernier état connu
 * (push_job_state) : aucun changement ne peut passer inaperçu.
 */
final class JobWatcher
{
    private const LIVE = "'scheduled','en_route','in_progress'";

    /** Réglage : depuis quand le planning est suivi pour la cloche. */
    private const SINCE = 'cloche.since';

    public function __construct(
        private readonly Database $db,
        private readonly PushDevices $devices,
        private readonly PushQueue $queue,
    ) {
    }

    /** Prend l'état actuel sans rien annoncer (premier appareil activé). */
    public function seed(): void
    {
        $this->db->run('DELETE FROM push_job_state');
        $this->absorb(0);
    }

    /**
     * Prend note, sans les annoncer, des rendez-vous créés après celui-ci :
     * les dates qu'une série « sans fin » ajoute toute seule pour dans six mois.
     */
    public function absorb(int $afterJobId): void
    {
        $series = $afterJobId > 0 && SchemaStatus::hasColumn($this->db, 'bookings', 'series_id')
            ? 'JOIN bookings b ON b.id = j.booking_id AND b.series_id IS NOT NULL' : '';
        $this->db->run(
            'INSERT IGNORE INTO push_job_state (job_id, technician_id, scheduled_start)
             SELECT j.id, j.technician_id, j.scheduled_start FROM jobs j ' . $series . '
              WHERE j.id > :after AND j.status IN (' . self::LIVE . ') AND j.technician_id IS NOT NULL AND j.scheduled_start > :now',
            ['after' => $afterJobId, 'now' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        );
    }

    /**
     * @param ?int $actor compte qui vient d'agir : on ne lui annonce pas ses propres changements
     * @param bool $settled seulement ce qui n'a plus bougé depuis 30 secondes
     *   (tâche planifiée : elle ne sait pas qui a agi, la page le dira elle-même)
     * @return int changements vus
     */
    public function sweep(?int $actor = null, bool $settled = false): int
    {
        if (!$this->devices->watching()) {
            return 0;
        }
        if ((int) $this->db->scalar("SELECT GET_LOCK(CONCAT(DATABASE(), '.push_jobs'), 5)") !== 1) {
            return 0;
        }
        try {
            if ($this->starting()) {
                $this->seed();

                return 0;
            }

            return $this->compare($actor, $settled);
        } finally {
            $this->db->scalar("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.push_jobs'))");
        }
    }

    /**
     * Premier passage avec la cloche : personne n'avait activé de téléphone,
     * donc rien n'était suivi. On part du planning tel qu'il est, sinon chaque
     * rendez-vous à venir serait annoncé comme nouveau.
     */
    private function starting(): bool
    {
        if (!Bell::enabled($this->db) || $this->db->scalar('SELECT 1 FROM settings WHERE `key` = :k', ['k' => self::SINCE]) !== null) {
            return false;
        }
        $this->db->run(
            "INSERT IGNORE INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'string', 'system', 'Cloche : planning suivi depuis')",
            ['k' => self::SINCE, 'v' => Clock::nowUtc()->format('Y-m-d H:i:s')],
        );

        return !$this->devices->hasAny();
    }

    private function compare(?int $actor, bool $settled): int
    {
        $now = Clock::nowUtc()->format('Y-m-d H:i:s');
        $live = [];
        foreach ($this->db->select(
            'SELECT id, technician_id, scheduled_start FROM jobs
              WHERE status IN (' . self::LIVE . ') AND technician_id IS NOT NULL AND scheduled_start > :now',
            ['now' => $now],
        ) as $r) {
            $live[(int) $r['id']] = [(int) $r['technician_id'], (string) $r['scheduled_start']];
        }
        $known = [];
        foreach ($this->db->select('SELECT job_id, technician_id, scheduled_start FROM push_job_state') as $r) {
            $known[(int) $r['job_id']] = [(int) $r['technician_id'], (string) $r['scheduled_start']];
        }

        $changed = [];
        foreach ($live as $id => $state) {
            if (($known[$id] ?? null) !== $state) {
                $changed[$id] = [$known[$id] ?? null, $state];
            }
        }
        foreach ($known as $id => $state) {
            if (isset($live[$id])) {
                continue;
            }
            if ($state[1] <= $now) {
                // Son heure est passée : plus rien à surveiller.
                $this->db->run('DELETE FROM push_job_state WHERE job_id = :id', ['id' => $id]);
            } else {
                $changed[$id] = [$state, null];
            }
        }
        if ($changed === []) {
            return 0;
        }

        $jobs = $this->details(array_keys($changed));
        $listeners = [];
        foreach ($this->devices->listeners('planning') as $userId => $who) {
            $listeners[$who['tech']] = [$userId => $who];
        }
        $names = array_column($this->db->select('SELECT id, first_name FROM technicians'), 'first_name', 'id');
        // Dans l'ordre des dates : la première citée est la prochaine.
        uasort($changed, static fn (array $a, array $b): int => ($a[1][1] ?? $a[0][1]) <=> ($b[1][1] ?? $b[0][1]));

        $seen = 0;
        foreach ($changed as $id => [$before, $after]) {
            $job = $jobs[$id] ?? null;
            if ($settled && (int) ($job['fresh'] ?? 0) === 1) {
                continue; // La page qui vient de le changer s'en occupe.
            }
            $seen++;
            if ($after !== null) {
                $this->db->run('REPLACE INTO push_job_state (job_id, technician_id, scheduled_start) VALUES (:id, :t, :s)', ['id' => $id, 't' => $after[0], 's' => $after[1]]);
            } else {
                $this->db->run('DELETE FROM push_job_state WHERE job_id = :id', ['id' => $id]);
                if ($job !== null && in_array($job['status'], ['completed', 'no_show'], true)) {
                    continue; // Fait plus tôt que prévu.
                }
            }
            if ($before !== null && ($after === null || $after[0] !== $before[0])) {
                $this->tell($listeners[$before[0]] ?? [], $actor, $id, $job, $before[1], null, $after !== null ? (string) ($names[$after[0]] ?? '') : '');
            }
            if ($after !== null) {
                $this->tell($listeners[$after[0]] ?? [], $actor, $id, $job, $before !== null && $before[0] === $after[0] ? $before[1] : null, $after[1], '');
            }
        }

        return $seen;
    }

    /**
     * @param array<int, array{quiet:bool, tech:int, push:bool}> $to
     * @param array<string, mixed>|null $job null : le rendez-vous n'existe plus
     * @param ?string $from horaire que la personne avait (null : pas à elle avant)
     * @param ?string $start horaire actuel (null : plus à elle)
     */
    private function tell(array $to, ?int $actor, int $jobId, ?array $job, ?string $from, ?string $start, string $givenTo): void
    {
        $userId = array_key_first($to);
        if ($userId === null) {
            return;
        }
        $tag = 'rdv-' . $jobId;
        if ($userId === $actor) {
            $this->queue->drop($userId, $tag); // Il vient de le faire : il sait.

            return;
        }
        // Une première notification attend encore (la nuit), ou une ligne de la
        // cloche n'a pas été vue : on repart de ce que la personne sait
        // vraiment, pas de l'étape intermédiaire.
        $waiting = $this->queue->waiting($userId, $tag);
        if ($waiting !== null) {
            $from = $waiting['known_start'];
            if ($from === $start) {
                $this->queue->drop($userId, $tag); // Revenu au point de départ.

                return;
            }
        }
        if ($job !== null && $this->alreadyTold($userId, $to[$userId]['push'], (int) $job['booking_id'], $start !== null)) {
            return;
        }
        $who = $job === null ? '' : Words::who($job['first_name'], $job['company_name'], Words::place($job['city'], $job['mode']));
        [$type, $title, $body, $url] = match (true) {
            $start === null => [
                'job_gone',
                $givenTo !== '' ? 'Rendez-vous confié à ' . $givenTo : 'Rendez-vous annulé',
                Words::line(Words::when((string) $from), $who),
                '/tech/agenda?date=' . Clock::format(new \DateTimeImmutable((string) $from, new \DateTimeZone('UTC')), 'Y-m-d'),
            ],
            $from === null => ['job_new', 'Nouveau rendez-vous pour vous', Words::line(Words::when($start), $who, (string) ($job['services'] ?? '')), '/tech/job/' . $jobId],
            default => ['job_moved', 'Rendez-vous déplacé', $who . ' : ' . Words::moved($from, $start) . '.', '/tech/job/' . $jobId],
        };
        $this->queue->add($to, $type, $title, $body, $url, $tag, ['known_start' => $from]);
    }

    /**
     * Un gérant qui va aussi sur la route vient de recevoir l'événement côté
     * bureau (réservation en ligne, changement par le client) : une seule
     * notification, qui dit que c'est pour lui.
     */
    private function alreadyTold(int $userId, bool $rings, int $bookingId, bool $still): bool
    {
        $tag = 'commande-' . $bookingId;
        $office = $this->queue->waiting($userId, $tag);
        if ($office === null || $office['created_at'] < Clock::nowUtc()->modify('-1 minute')->format('Y-m-d H:i:s')) {
            return false;
        }
        if ($rings && !$office['rings']) {
            return false; // Côté bureau, son téléphone reste muet : son planning doit sonner.
        }
        if ($still && !str_ends_with((string) $office['body'], OfficeNews::FOR_YOU)) {
            $this->queue->append($userId, $tag, OfficeNews::FOR_YOU);
        }

        return true;
    }

    /**
     * @param list<int> $ids
     * @return array<int, array<string, mixed>>
     */
    private function details(array $ids): array
    {
        $out = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($this->db->select(
                "SELECT j.id, j.booking_id, j.mode, j.status, (j.updated_at > NOW() - INTERVAL 30 SECOND) AS fresh,
                        c.first_name, c.company_name, a.city,
                        (SELECT GROUP_CONCAT(bi.label_snapshot ORDER BY bi.id SEPARATOR ' + ') FROM booking_items bi WHERE bi.job_id = j.id) AS services
                   FROM jobs j JOIN bookings b ON b.id = j.booking_id JOIN customers c ON c.id = b.customer_id
                   LEFT JOIN addresses a ON a.id = j.address_id
                  WHERE j.id IN (" . implode(',', array_map('intval', $chunk)) . ')',
            ) as $r) {
                $out[(int) $r['id']] = $r;
            }
        }

        return $out;
    }
}
