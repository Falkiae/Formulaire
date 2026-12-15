<?php

declare(strict_types=1);

namespace Keepnew\Notification;

/**
 * Fournisseur SMS Brevo (ex-Sendinblue). Activé par configuration.
 */
final class BrevoSmsProvider implements SmsProviderInterface
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $sender,
    ) {
    }

    public function name(): string
    {
        return 'brevo';
    }

    public function send(string $to, string $message): string
    {
        // Brevo attend le numéro international sans « + » (32470123456) :
        // « 0470 12 34 56 » saisi par un client serait refusé tel quel.
        $e164 = \Keepnew\Support\Phone::e164($to);
        if ($e164 === null) {
            throw new \RuntimeException('Numéro de téléphone inutilisable pour un SMS : ' . $to);
        }
        $ch = curl_init('https://api.brevo.com/v3/transactionalSMS/sms');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HTTPHEADER => ['api-key: ' . $this->apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode([
                'sender' => mb_substr($this->sender !== '' ? $this->sender : 'Keepnew', 0, 11),
                'recipient' => ltrim($e164, '+'),
                'content' => $message,
                'type' => 'transactional',
                'tag' => 'keepnew',
            ], JSON_THROW_ON_ERROR),
        ]);
        $response = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $status < 200 || $status >= 300) {
            throw new \RuntimeException('Échec envoi Brevo (HTTP ' . $status . ').');
        }

        $data = json_decode((string) $response, true);

        return (string) ($data['messageId'] ?? $data['reference'] ?? 'brevo:ok');
    }
}
