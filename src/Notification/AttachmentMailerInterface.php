<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Expéditeur capable de joindre des fichiers (la facture PDF, par exemple).
 */
interface AttachmentMailerInterface extends MailerInterface
{
    /**
     * @param list<array{name: string, content: string}> $attachments contenu brut (pas en base64)
     */
    public function sendWithAttachments(string $to, string $subject, string $htmlBody, array $attachments): string;
}
