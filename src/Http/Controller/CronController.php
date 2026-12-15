<?php

declare(strict_types=1);

namespace Keepnew\Http\Controller;

use Keepnew\Core\Config;
use Keepnew\Core\Container;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Support\CronTasks;

/**
 * GET /cron/{clé} — exécute les tâches planifiées par HTTP.
 *
 * Pour un hébergement dont le cron ne descend pas sous l'heure (c'est le cas
 * des hébergements mutualisés courants) : un service externe gratuit
 * (cron-job.org…) appelle cette adresse chaque minute. Sans ça, un rappel
 * « 2 h avant » peut partir avec une heure de retard.
 *
 * La clé vient de CRON_KEY dans .env ; tant qu'elle est vide (ou trop courte
 * pour être une vraie clé), l'adresse répond 404, comme si elle n'existait pas.
 */
final class CronController
{
    public function __construct(
        private readonly Container $container,
        private readonly Config $config,
    ) {
    }

    public function run(Request $request): Response
    {
        $expected = (string) $this->config->get('cron.key', '');
        $given = (string) $request->attribute('key');
        if (strlen($expected) < 24 || !hash_equals($expected, $given)) {
            return Response::html('Not found', 404);
        }

        $lines = [];
        $log = static function (string $msg) use (&$lines): void {
            $lines[] = '[' . gmdate('c') . '] ' . $msg;
        };
        try {
            (new CronTasks($this->container))->run($log);
        } catch (\Throwable $e) {
            $lines[] = 'ÉCHEC : ' . $e->getMessage();

            return Response::html('<pre>' . htmlspecialchars(implode("\n", $lines)) . '</pre>', 500);
        }

        return Response::html('<pre>' . htmlspecialchars(implode("\n", $lines)) . '</pre>');
    }
}
