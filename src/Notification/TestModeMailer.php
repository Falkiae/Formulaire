<?php

declare(strict_types=1);

namespace Keepnew\Notification;

use Keepnew\Core\Database;

/**
 * Enveloppe de l'expéditeur d'e-mails : en mode test, chaque e-mail part vers
 * l'adresse de test avec un bandeau « destinataire réel ». Sans adresse de
 * test valable, rien ne part (l'envoi échoue, il n'atteint jamais le client).
 */
final class TestModeMailer implements TemplateMailerInterface, AttachmentMailerInterface
{
    public function __construct(
        private readonly MailerInterface $inner,
        private readonly Database $db,
    ) {
    }

    public function inner(): MailerInterface
    {
        return $this->inner;
    }

    public function name(): string
    {
        return $this->inner->name();
    }

    public function supportsTemplates(): bool
    {
        return $this->inner instanceof TemplateMailerInterface && $this->inner->supportsTemplates();
    }

    public function send(string $to, string $subject, string $htmlBody): string
    {
        [$to, $subject, $htmlBody, $tag] = $this->route($to, $subject, $htmlBody);

        return $tag . $this->inner->send($to, $subject, $htmlBody);
    }

    public function sendTemplate(string $to, int $templateId, array $params, string $subject = ''): string
    {
        if (!$this->inner instanceof TemplateMailerInterface) {
            throw new \RuntimeException('Les modèles Brevo ne sont pas disponibles avec ce mode d\'envoi.');
        }
        if (TestMode::isActive($this->db)) {
            // Le modèle Brevo ne peut pas recevoir le bandeau : le texte de
            // l'application part à la place (NotificationService retombe
            // sur send()), avec le bandeau.
            throw new \RuntimeException('Mode test : modèle Brevo remplacé par le texte de l\'application.');
        }

        return $this->inner->sendTemplate($to, $templateId, $params, $subject);
    }

    public function sendWithAttachments(string $to, string $subject, string $htmlBody, array $attachments, ?string $fromAddress = null): string
    {
        if (!$this->inner instanceof AttachmentMailerInterface) {
            throw new \RuntimeException('L\'envoi de pièces jointes n\'est pas disponible avec ce mode d\'envoi.');
        }
        [$to, $subject, $htmlBody, $tag] = $this->route($to, $subject, $htmlBody);

        return $tag . $this->inner->sendWithAttachments($to, $subject, $htmlBody, $attachments, $fromAddress);
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: string}
     */
    private function route(string $to, string $subject, string $htmlBody): array
    {
        if (!TestMode::isActive($this->db)) {
            return [$to, $subject, $htmlBody, ''];
        }
        $test = TestMode::email($this->db);
        if ($test === '') {
            throw new \RuntimeException('Mode test sans adresse de test : e-mail non envoyé.');
        }
        $banner = TestMode::banner($to);
        $body = preg_match('/<body[^>]*>/i', $htmlBody) === 1
            ? (string) preg_replace('/(<body[^>]*>)/i', '$1' . str_replace(['\\', '$'], ['\\\\', '\\$'], $banner), $htmlBody, 1)
            : $banner . $htmlBody;

        return [$test, '[TEST] ' . $subject, $body, 'test:'];
    }
}
