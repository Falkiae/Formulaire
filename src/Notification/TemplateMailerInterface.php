<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Expéditeur capable d'utiliser un modèle conçu chez le fournisseur (Brevo),
 * en lui passant les variables du message.
 */
interface TemplateMailerInterface extends MailerInterface
{
    public function supportsTemplates(): bool;

    /**
     * @param array<string, mixed> $params
     */
    public function sendTemplate(string $to, int $templateId, array $params, string $subject = ''): string;
}
