<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Abonné aux événements de notification (ex. synchronisation Brevo).
 *
 * Appelé pour CHAQUE déclenchement, même quand aucun modèle n'est actif pour
 * l'événement : un scénario Brevo peut vouloir réagir à un événement dont
 * l'application n'envoie elle-même aucun message.
 *
 * Un abonné ne doit jamais faire échouer une réservation : NotificationService
 * avale ses exceptions.
 */
interface NotificationListener
{
    public function onBookingEvent(string $eventKey, int $bookingId): void;

    /**
     * @param array<string, mixed> $context contexte de rendu du panier (NotificationService::cartContext())
     */
    public function onCartEvent(string $eventKey, int $cartId, array $context): void;
}
