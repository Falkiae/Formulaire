<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Expéditeur principal (Brevo) doublé d'un expéditeur de secours (SMTP ou
 * journal) : une panne ou une clé révoquée chez Brevo ne doit pas priver un
 * client de sa confirmation.
 *
 * Le secours n'est pas utilisé pour un modèle Brevo (sendTemplate) : sa mise
 * en forme n'existe que chez Brevo. NotificationService retombe alors sur le
 * HTML de l'application via send().
 */
final class FallbackMailer implements TemplateMailerInterface, AttachmentMailerInterface
{
    private string $lastUsed = '';

    public function __construct(
        private readonly TemplateMailerInterface $primary,
        private readonly MailerInterface $fallback,
    ) {
    }

    public function name(): string
    {
        return $this->primary->name() . '+' . $this->fallback->name();
    }

    public function supportsTemplates(): bool
    {
        return $this->primary->supportsTemplates();
    }

    public function lastUsed(): string
    {
        return $this->lastUsed;
    }

    public function send(string $to, string $subject, string $htmlBody): string
    {
        try {
            $ref = $this->primary->send($to, $subject, $htmlBody);
            $this->lastUsed = $this->primary->name();

            return $ref;
        } catch (\Throwable $e) {
            $ref = $this->fallback->send($to, $subject, $htmlBody);
            $this->lastUsed = $this->fallback->name();
            error_log('Envoi Brevo en échec, secours ' . $this->fallback->name() . ' utilisé : ' . $e->getMessage());

            return $this->fallback->name() . ':' . $ref;
        }
    }

    public function sendWithAttachments(string $to, string $subject, string $htmlBody, array $attachments, ?string $fromAddress = null): string
    {
        if (!$this->primary instanceof AttachmentMailerInterface) {
            if (!$this->fallback instanceof AttachmentMailerInterface) {
                throw new \RuntimeException('Aucun mode d\'envoi ne sait joindre de fichier.');
            }
            $this->lastUsed = $this->fallback->name();

            return $this->fallback->sendWithAttachments($to, $subject, $htmlBody, $attachments, $fromAddress);
        }
        try {
            $ref = $this->primary->sendWithAttachments($to, $subject, $htmlBody, $attachments, $fromAddress);
            $this->lastUsed = $this->primary->name();

            return $ref;
        } catch (\Throwable $e) {
            if (!$this->fallback instanceof AttachmentMailerInterface) {
                throw $e;
            }
            $ref = $this->fallback->sendWithAttachments($to, $subject, $htmlBody, $attachments, $fromAddress);
            $this->lastUsed = $this->fallback->name();
            error_log('Envoi Brevo en échec, secours ' . $this->fallback->name() . ' utilisé : ' . $e->getMessage());

            return $this->fallback->name() . ':' . $ref;
        }
    }

    public function sendTemplate(string $to, int $templateId, array $params, string $subject = ''): string
    {
        $ref = $this->primary->sendTemplate($to, $templateId, $params, $subject);
        $this->lastUsed = $this->primary->name();

        return $ref;
    }
}
