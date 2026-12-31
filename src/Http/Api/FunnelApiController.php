<?php

declare(strict_types=1);

namespace Keepnew\Http\Api;

use Keepnew\Auth\StayConnected;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;
use Keepnew\Funnel\FunnelRecorder;

/**
 * API publique — comptage anonyme pour Finances → Parcours.
 *
 * Appelée par navigator.sendBeacon : le navigateur envoie du JSON en
 * text/plain (pas de requête préalable) et ne lit jamais la réponse. On répond
 * donc toujours 204, compté ou non.
 */
final class FunnelApiController
{
    public function __construct(
        private readonly FunnelRecorder $recorder,
        private readonly Session $session,
    ) {
    }

    /** POST /api/parcours — jusqu'où va cette ouverture du formulaire. */
    public function form(Request $request): Response
    {
        if ($this->counts($request)) {
            $this->recorder->form(self::body($request));
        }

        return Response::noContent();
    }

    /** POST /api/visite — une visite du site commence. */
    public function visit(Request $request): Response
    {
        if ($this->counts($request)) {
            $this->recorder->visit(self::body($request));
        }

        return Response::noContent();
    }

    /** Ni les robots, ni l'équipe connectée à l'admin ou à l'app dans ce navigateur. */
    private function counts(Request $request): bool
    {
        if (FunnelRecorder::isBot($request->header('user-agent')) || $request->cookie(StayConnected::COOKIE) !== '') {
            return false;
        }

        return $request->cookie('kn_session') === '' || !$this->session->isAuthenticated();
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        $raw = $request->rawBody();
        $in = strlen($raw) <= 2000 ? json_decode($raw, true) : null;

        return is_array($in) ? $in : [];
    }
}
