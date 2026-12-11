<?php

namespace App\Commun\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de sécurité sur toutes les réponses de l'API :
 *  - pas d'interprétation du type de contenu par le navigateur (nosniff) ;
 *  - jamais affichée dans un cadre d'un autre site (clic détourné) ;
 *  - aucune page de l'API ne charge de script (CSP « default-src 'none' ») ;
 *  - pas de mise en cache des données d'un utilisateur connecté (poste partagé) ;
 *  - en HTTPS, le navigateur retient de ne plus jamais passer en HTTP (HSTS).
 */
class EnTetesSecurite
{
    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);
        $h = $reponse->headers;
        $h->set('X-Content-Type-Options', 'nosniff');
        $h->set('X-Frame-Options', 'DENY');
        $h->set('Referrer-Policy', 'no-referrer');
        $h->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        if (! $h->has('Content-Security-Policy') && str_contains((string) $h->get('Content-Type'), 'json')) {
            $h->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; sandbox");
        }
        if ($request->headers->has('Authorization')) {
            $h->set('Cache-Control', 'no-store, private');
        }
        if ($request->isSecure()) {
            $h->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }
        $h->remove('X-Powered-By');

        return $reponse;
    }
}
