<?php

declare(strict_types=1);

namespace Keepnew\Http\Middleware;

use Keepnew\Core\Middleware;
use Keepnew\Core\Request;
use Keepnew\Core\Response;
use Keepnew\Core\Session;

/**
 * Exige une session authentifiée pour accéder aux routes back-office.
 *
 * Non authentifié : redirige vers /admin/connexion (HTML) ou renvoie 401 (JSON).
 */
final class AuthMiddleware implements Middleware
{
    public function __construct(private readonly Session $session)
    {
    }

    private const INACTIVITY_LIMIT = 7200; // 2 heures en secondes

    public function handle(Request $request, callable $next): Response
    {
        if (!$this->session->isAuthenticated()) {
            return $request->isJson()
                ? Response::json(['error' => 'Authentification requise.'], 401)
                : Response::redirect('/admin/connexion' . self::backTo($request));
        }

        if ($this->session->isInactive(self::INACTIVITY_LIMIT)) {
            $this->session->logout();

            return $request->isJson()
                ? Response::json(['error' => 'Session expirée, veuillez vous reconnecter.'], 401)
                : Response::redirect('/admin/connexion?expired=1' . str_replace('?', '&', self::backTo($request)));
        }

        $this->session->touchActivity();

        return $next($request);
    }

    /**
     * Page demandée, retrouvée après la connexion : une notification touchée
     * deux heures plus tard ouvre bien son rendez-vous.
     */
    private static function backTo(Request $request): string
    {
        if ($request->method() !== 'GET' || in_array($request->path(), ['/admin', '/admin/accueil', '/tech'], true)) {
            return '';
        }
        $query = http_build_query($request->queryParams());
        $to = self::safeReturn($request->path() . ($query !== '' ? '?' . $query : ''));

        return $to !== '' ? '?vers=' . rawurlencode($to) : '';
    }

    /** Une page de l'app ou du bureau, jamais une autre adresse. */
    public static function safeReturn(string $to): string
    {
        return preg_match('#^/(tech|admin)(/[A-Za-z0-9_-]+)*(\?[A-Za-z0-9_=&%.+-]*)?$#D', $to) === 1
            && preg_match('#^/admin/(connexion|deconnexion)#', $to) !== 1 && strlen($to) < 300 ? $to : '';
    }
}
