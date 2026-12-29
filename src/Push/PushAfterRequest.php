<?php

declare(strict_types=1);

namespace Keepnew\Push;

use Keepnew\Core\Request;

/**
 * Juste après chaque page qui enregistre quelque chose : ce qui a changé dans
 * le planning est relevé, puis les notifications partent. La réponse est déjà
 * arrivée au navigateur : personne n'attend.
 */
final class PushAfterRequest
{
    public function __construct(
        private readonly PushDevices $devices,
        private readonly JobWatcher $watcher,
        private readonly PushQueue $queue,
    ) {
    }

    public function run(Request $request): void
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return;
        }
        try {
            if (!$this->devices->watching()) {
                return;
            }
            // Celui qui vient d'agir, s'il est connecté (l'API publique n'ouvre pas de session).
            $actor = session_status() === PHP_SESSION_ACTIVE && is_int($_SESSION['user_id'] ?? null) ? $_SESSION['user_id'] : null;
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close(); // sa page suivante ne doit pas attendre la nôtre
            }
            ignore_user_abort(true);
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            $this->watcher->sweep($actor);
            $this->queue->flush();
        } catch (\Throwable $e) {
            error_log('[keepnew] notifications : ' . $e->getMessage());
        }
    }
}
