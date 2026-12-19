<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Fournit le contexte des messages qui ne dépendent pas d'une réservation :
 * demandes et devis (request_id), commandes de tapis (rug_order_id).
 *
 * Le contexte rendu doit contenir au moins `customer` (first_name, email,
 * phone…). Les blocs de l'e-mail (récapitulatif, bouton) sont déjà composés
 * dans `_parts` et le sur-titre dans `_overline` : EmailComposer les reprend.
 */
interface EntityNotifier
{
    /** @return array<string, mixed>|null null : l'objet n'existe plus */
    public function context(int $id, string $eventKey): ?array;

    /**
     * Raison d'écarter, au moment de l'envoi, un message devenu faux.
     *
     * @param array<string, mixed> $context
     */
    public function staleReason(string $eventKey, array $context): ?string;

    /**
     * Pièces jointes de l'e-mail (le devis en PDF, par exemple).
     *
     * @param array<string, mixed> $context
     * @return list<array{name: string, content: string}>
     */
    public function attachments(string $eventKey, array $context): array;
}
