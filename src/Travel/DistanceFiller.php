<?php

declare(strict_types=1);

namespace Keepnew\Travel;

use Keepnew\Core\Database;
use Keepnew\Support\Clock;

/**
 * Mesure d'avance les distances de la page Trajets, à chaque passage de la
 * tâche planifiée : OpenRouteService n'accepte que 40 trajets par minute, et la
 * page serait incomplète à la première ouverture du mois.
 */
final class DistanceFiller
{
    private const SETTING = 'travel.retry_at';

    /** Clé refusée, limite du jour, panne : inutile de réessayer chaque minute. */
    private const PAUSE = '+1 hour';

    public function __construct(
        private readonly Database $db,
        private readonly TravelMonth $travel,
        private readonly RoadDistances $roads,
    ) {
    }

    /** @return array{left:int, problem:?string}|null null = rien à faire pour le moment */
    public function run(): ?array
    {
        if (!TravelMonth::enabled($this->db) || $this->roads->apiKey() === '') {
            return null;
        }
        $now = Clock::nowUtc();
        if ((string) $this->db->scalar('SELECT `value` FROM settings WHERE `key` = :k', ['k' => self::SETTING]) > $now->format('Y-m-d H:i:s')) {
            return null;
        }
        $month = new \DateTimeImmutable(Clock::toDisplay($now)->format('Y-m-01'));
        foreach ([$month, $month->modify('-1 month')] as $m) {
            $data = $this->travel->month($m->format('Y-m'));
            if ($data['problem'] !== null || $data['left'] > 0) {
                break; // le reste au passage suivant
            }
        }
        if (!in_array($data['problem'], [null, 'busy'], true)) {
            $this->db->run(
                "INSERT INTO settings (`key`, `value`, value_type, `group`, label) VALUES (:k, :v, 'string', 'system', 'Trajets : prochain essai du calcul des distances')
                 ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)",
                ['k' => self::SETTING, 'v' => $now->modify(self::PAUSE)->format('Y-m-d H:i:s')],
            );
        }

        return ['left' => $data['left'], 'problem' => $data['problem']];
    }

    /** Une autre clé vient d'être enregistrée : plus de raison d'attendre. */
    public static function resume(Database $db): void
    {
        $db->run('DELETE FROM settings WHERE `key` = :k', ['k' => self::SETTING]);
    }
}
