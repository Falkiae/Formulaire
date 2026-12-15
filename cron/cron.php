<?php

declare(strict_types=1);

/**
 * Tâches planifiées Keepnew (à lancer par cron CLI, idéalement chaque minute :
 * un SMS « rappel » ou une relance ne doit pas attendre 5 minutes de plus) :
 *   php cron/cron.php
 *
 * - Expédie les notifications dues (rappels programmés).
 * - Purge les réservations temporaires de créneaux (holds) expirées.
 * - Facture les commandes terminées non encore facturées.
 *
 * Fallback pseudo-cron : appeler ce script via une requête HTTP protégée si le
 * mutualisé ne fournit pas de cron CLI.
 *
 * Le conteneur vient de config/bootstrap.php : il est déjà entièrement câblé.
 * Ce script en reconstruisait un « léger » et ré-exécutait config/routes.php,
 * qui résout Session dès son chargement — le cron mourait donc sur « Service
 * non enregistré : Session » avant d'avoir rien expédié.
 *
 * Toute erreur est signalée sur stderr avec un code de sortie non nul, pour que
 * le cron de l'hébergeur envoie un e-mail au lieu d'échouer en silence.
 */

use Keepnew\Core\Container;
use Keepnew\Support\CronTasks;

/** @var Container $container */
$container = require dirname(__DIR__) . '/config/bootstrap.php';

$log = static function (string $msg): void {
    echo '[' . gmdate('c') . '] ' . $msg . PHP_EOL;
};

try {
    (new CronTasks($container))->run($log);
} catch (\Throwable $e) {
    fwrite(STDERR, sprintf(
        "[%s] ÉCHEC du cron : %s (%s:%d)\n",
        gmdate('c'),
        $e->getMessage(),
        $e->getFile(),
        $e->getLine(),
    ));
    exit(1);
}
