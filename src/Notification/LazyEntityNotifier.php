<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Notifieur résolu au premier usage (évite les dépendances circulaires du
 * conteneur : NotificationService ↔ services métier).
 */
final class LazyEntityNotifier implements EntityNotifier
{
    private ?EntityNotifier $inner = null;

    /** @param \Closure(): EntityNotifier $factory */
    public function __construct(private readonly \Closure $factory)
    {
    }

    public function context(int $id, string $eventKey): ?array
    {
        return $this->inner()->context($id, $eventKey);
    }

    public function staleReason(string $eventKey, array $context): ?string
    {
        return $this->inner()->staleReason($eventKey, $context);
    }

    public function attachments(string $eventKey, array $context): array
    {
        return $this->inner()->attachments($eventKey, $context);
    }

    private function inner(): EntityNotifier
    {
        return $this->inner ??= ($this->factory)();
    }
}
