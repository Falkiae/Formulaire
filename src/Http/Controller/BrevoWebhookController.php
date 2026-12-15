<?php

declare(strict_types=1);

namespace Keepnew\Http\Controller;

use Keepnew\Brevo\BrevoWebhook;
use Keepnew\Core\Config;
use Keepnew\Core\Request;
use Keepnew\Core\Response;

/**
 * POST /webhooks/brevo/{clé} — retours de Brevo.
 *
 * Brevo ne signe pas ses webhooks : l'adresse elle-même porte un secret
 * (dérivé de APP_KEY). Une clé fausse répond 404 sans rien révéler.
 * Une erreur interne répond quand même 200 : Brevo réessaierait en boucle un
 * événement que l'application ne saura pas mieux traiter la fois suivante.
 */
final class BrevoWebhookController
{
    public function __construct(
        private readonly BrevoWebhook $webhook,
        private readonly Config $config,
    ) {
    }

    public function receive(Request $request): Response
    {
        $appKey = (string) $this->config->get('app.key', '');
        if ($appKey === '' || !hash_equals(BrevoWebhook::key($appKey), (string) $request->attribute('key'))) {
            return Response::json(['error' => 'not_found'], 404);
        }
        try {
            $handled = $this->webhook->handle($request->all());
        } catch (\Throwable $e) {
            error_log('Webhook Brevo : ' . $e->getMessage());

            return Response::json(['ok' => false]);
        }

        return Response::json(['ok' => true, 'handled' => $handled]);
    }
}
