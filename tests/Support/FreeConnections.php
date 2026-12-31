<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

use PHPUnit\Event\Test\Finished;
use PHPUnit\Event\Test\FinishedSubscriber;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Ferme la connexion MySQL de chaque test dès qu'il est fini.
 *
 * Un test et ses doublures se tiennent souvent l'un l'autre : PHP ne les libère
 * qu'à son prochain nettoyage, et les connexions s'additionnent jusqu'à la
 * limite du serveur (151 par défaut, « Too many connections »).
 */
final class FreeConnections implements Extension
{
    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $facade->registerSubscriber(new class () implements FinishedSubscriber {
            public function notify(Finished $event): void
            {
                gc_collect_cycles();
            }
        });
    }
}
