<?php

declare(strict_types=1);

namespace Keepnew\Brevo;

use Keepnew\Notification\AttachmentMailerInterface;
use Keepnew\Notification\TemplateMailerInterface;

/**
 * E-mails transactionnels envoyés par Brevo (POST /smtp/email).
 *
 * Deux façons d'envoyer :
 *  - send() : le HTML rendu par l'application (modèles de Admin → Notifications) ;
 *  - sendTemplate() : un modèle conçu dans Brevo, alimenté par les variables
 *    de l'application ({{ params.customer.first_name }}…).
 *
 * L'identifiant renvoyé (messageId) est conservé dans notifications_log :
 * c'est lui que les retours de Brevo (délivré, ouvert, rebond…) citent.
 */
final class BrevoMailer implements TemplateMailerInterface, AttachmentMailerInterface
{
    public function __construct(
        private readonly BrevoClient $client,
        private readonly string $fromAddress,
        private readonly string $fromName,
        private readonly string $replyTo = '',
    ) {
    }

    public function name(): string
    {
        return 'brevo';
    }

    public function supportsTemplates(): bool
    {
        return true;
    }

    public function send(string $to, string $subject, string $htmlBody): string
    {
        return $this->post([
            'to' => [['email' => $to]],
            'subject' => $subject,
            'htmlContent' => $htmlBody,
        ]);
    }

    public function sendWithAttachments(string $to, string $subject, string $htmlBody, array $attachments, ?string $fromAddress = null): string
    {
        return $this->post([
            'to' => [['email' => $to]],
            'subject' => $subject,
            'htmlContent' => $htmlBody,
            'attachment' => array_map(
                static fn (array $a): array => ['name' => $a['name'], 'content' => base64_encode($a['content'])],
                $attachments,
            ),
        ], $fromAddress);
    }

    public function sendTemplate(string $to, int $templateId, array $params, string $subject = ''): string
    {
        $body = [
            'to' => [['email' => $to]],
            'templateId' => $templateId,
            'params' => (object) $params,
        ];
        if ($subject !== '') {
            // Le sujet de l'application l'emporte : il est déjà rendu
            // (« Rappel — votre rendez-vous Keepnew mardi 15 décembre »).
            $body['subject'] = $subject;
        }

        return $this->post($body);
    }

    /** @param array<string, mixed> $body */
    private function post(array $body, ?string $fromAddress = null): string
    {
        $body['sender'] = ['email' => $fromAddress ?: $this->fromAddress, 'name' => $this->fromName];
        if ($this->replyTo !== '') {
            $body['replyTo'] = ['email' => $this->replyTo];
        }
        $body['tags'] = ['keepnew'];
        $data = $this->client->post('/smtp/email', $body);

        return (string) ($data['messageId'] ?? 'brevo:ok');
    }
}
