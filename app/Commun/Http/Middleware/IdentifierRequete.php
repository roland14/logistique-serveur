<?php

namespace App\Commun\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Donne un identifiant à chaque requête : il figure dans tous les journaux et dans chaque réponse
 * (en-tête X-Requete-Id), pour retrouver facilement une erreur signalée par un utilisateur.
 */
class IdentifierRequete
{
    public function handle(Request $request, Closure $next): Response
    {
        $recu = (string) $request->header('X-Requete-Id', '');
        $id = preg_match('/^[A-Za-z0-9-]{8,64}$/', $recu) ? $recu : (string) Str::uuid();
        Context::add('requete_id', $id);

        $reponse = $next($request);
        $reponse->headers->set('X-Requete-Id', $id);

        return $reponse;
    }
}
