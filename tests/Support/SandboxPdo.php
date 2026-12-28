<?php

declare(strict_types=1);

namespace Keepnew\Tests\Support;

/**
 * Connexion de test : tout se passe dans une grande transaction, annulée à la
 * fin. Les transactions du code testé deviennent des points de sauvegarde :
 * elles s'annulent toujours pour de vrai en cas de refus.
 */
final class SandboxPdo extends \PDO
{
    private int $depth = 0;

    public function open(): void
    {
        parent::beginTransaction();
    }

    public function close(): void
    {
        if (parent::inTransaction()) {
            parent::rollBack();
        }
        $this->depth = 0;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    public function beginTransaction(): bool
    {
        $this->exec('SAVEPOINT kn_test_' . ++$this->depth);

        return true;
    }

    public function commit(): bool
    {
        $this->exec('RELEASE SAVEPOINT kn_test_' . $this->depth--);

        return true;
    }

    public function rollBack(): bool
    {
        $this->exec('ROLLBACK TO SAVEPOINT kn_test_' . $this->depth--);

        return true;
    }
}
