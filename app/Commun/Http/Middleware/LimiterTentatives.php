<?php

namespace App\Commun\Http\Middleware;

use App\Commun\Erreurs\ErreurMetier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Limite le nombre de demandes par adresse IP, contre les essais de mots de passe en masse et les abus :
 *  - connexion : socle.limite_connexion_minute (10) par minute et par IP, en plus du verrouillage du compte
 *    après 5 échecs (qui protège un compte précis, mais pas l'essai de nombreux identifiants) ;
 *  - renouvellement du jeton : 30 par minute et par IP ;
 *  - toute l'API : socle.limite_api_minute (600) par minute et par IP.
 * Au-delà : réponse 429 avec le délai d'attente.
 */
class LimiterTentatives
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->runningUnitTests() && ! config('socle.limites_tests', false)) {
            return $next($request);
        }
        // Compteurs dans des fichiers (comme la mémoire des droits) : pas de requête vers la base distante pour ça
        $limiteur = new RateLimiter(Cache::store(config('socle.memoire_magasin', 'file')));
        $ip = (string) $request->ip();
        [$cle, $max] = match (true) {
            $request->isMethod('post') && $request->is('v1/auth/connexion') => ["connexion|{$ip}", (int) config('socle.limite_connexion_minute', 10)],
            $request->isMethod('post') && $request->is('v1/auth/renouveler') => ["renouveler|{$ip}", 30],
            default => ["api|{$ip}", (int) config('socle.limite_api_minute', 600)],
        };
        if ($limiteur->tooManyAttempts($cle, $max)) {
            $attente = $limiteur->availableIn($cle);
            throw new ErreurMetier('TROP_DE_TENTATIVES', "Trop de demandes depuis ce poste. Réessayez dans {$attente} secondes.", 429, null,
                ['attente_secondes' => $attente]);
        }
        $limiteur->hit($cle, 60);

        return $next($request);
    }
}
