<?php

namespace App\Modules\Socle\Securite;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * ->middleware('permission:admin.roles.gerer') : l'utilisateur doit posséder toutes les permissions indiquées
 * (sur au moins un site pour une permission par site ; le contrôle du site précis se fait dans le service).
 */
class ExigerPermission
{
    public function handle(Request $request, Closure $next, string ...$permissions): Response
    {
        $droits = Connecte::depuis($request)->droits();
        foreach ($permissions as $p) {
            $droits->exiger($p);
        }

        return $next($request);
    }
}
