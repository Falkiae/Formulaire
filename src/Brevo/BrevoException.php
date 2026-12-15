<?php

declare(strict_types=1);

namespace Keepnew\Brevo;

/**
 * Erreur renvoyée par l'API Brevo (ou réseau). `$retryable` distingue une
 * panne passagère (réseau, 429, 5xx : on réessaie plus tard) d'un refus
 * définitif (400 : données refusées, inutile d'insister).
 */
final class BrevoException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly string $brevoCode = '',
    ) {
        parent::__construct($message, $status);
    }

    public function retryable(): bool
    {
        return $this->status === 0 || $this->status === 429 || $this->status >= 500;
    }
}
