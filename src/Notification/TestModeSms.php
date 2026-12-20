<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;

/**
 * Enveloppe du fournisseur SMS : en mode test, aucun SMS ne part.
 */
final class TestModeSms implements SmsProviderInterface
{
    public function __construct(
        private readonly SmsProviderInterface $inner,
        private readonly Database $db,
    ) {
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function send(string $to, string $message): string
    {
        if (TestMode::isActive($this->db)) {
            throw new \RuntimeException(TestMode::SMS_REASON);
        }

        return $this->inner->send($to, $message);
    }
}
