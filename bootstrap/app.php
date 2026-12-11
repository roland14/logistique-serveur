<?php

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Erreurs\RenduErreur;
use App\Commun\Http\Middleware\EnTetesSecurite;
use App\Commun\Http\Middleware\IdentifierRequete;
use App\Commun\Http\Middleware\LimiterTentatives;
use App\Commun\Http\Middleware\MesurerRequete;
use App\Modules\Socle\Securite\AuthentifierJeton;
use App\Modules\Socle\Securite\ExigerPermission;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        // API seulement : pas de pages web (le frontend React est un projet séparé).
        api: __DIR__.'/../routes/api.php',
        // Pas de préfixe "/api" : les adresses sont /sante et /v1/...
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
    )
    // Commandes des modules : chaque dossier app/Modules/<Module>/Console (socle:installer, notifications:alertes…)
    ->withCommands(glob(__DIR__.'/../app/Modules/*/Console', GLOB_ONLYDIR) ?: [])
    // Tâches planifiées. En production : une seule ligne dans le cron du serveur,
    // « * * * * * cd /chemin/du/projet && php artisan schedule:run ». Sur un poste Windows : php artisan schedule:work.
    ->withSchedule(function (Schedule $planning): void {
        $planning->command('notifications:alertes')->dailyAt('06:30')->timezone('Africa/Brazzaville')->withoutOverlapping();
        $planning->command('notifications:courriels')->everyFiveMinutes()->withoutOverlapping();
        if (config('analyses.actif')) {
            $planning->command('analyses:lancer')->dailyAt(config('analyses.heure'))->timezone('Africa/Brazzaville')->withoutOverlapping();
        }
        $planning->command('notifications:purger')->weeklyOn(0, '03:00')->timezone('Africa/Brazzaville');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // En premier : toute requête reçoit un identifiant, même si elle échoue ensuite.
        $middleware->prepend(IdentifierRequete::class);
        // Temps de chaque requête (en-tête Server-Timing) et journal des requêtes lentes.
        $middleware->append(MesurerRequete::class);
        // Sécurité : en-têtes sur toutes les réponses ; limite de demandes par IP (connexion surtout).
        $middleware->append(EnTetesSecurite::class);
        $middleware->append(LimiterTentatives::class);

        // Derrière un relais (Vercel, Nginx) : l'adresse IP réelle du poste vient de X-Forwarded-For. À n'activer que derrière
        // un relais (PROXIES_DE_CONFIANCE=* sur Vercel). L'en-tête X-Forwarded-Prefix n'est jamais pris en compte.
        if ($relais = env('PROXIES_DE_CONFIANCE')) {
            $middleware->trustProxies(at: $relais === '*' ? '*' : explode(',', $relais),
                headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT
                    | Request::HEADER_X_FORWARDED_PROTO);
        }

        // ->middleware('connecte') : utilisateur connecté ; ->middleware('permission:code') : droit exigé.
        $middleware->alias([
            'connecte' => AuthentifierJeton::class,
            'permission' => ExigerPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Toujours répondre en JSON, même si le client oublie l'en-tête Accept.
        $exceptions->shouldRenderJsonWhen(fn () => true);

        // Une erreur métier est un refus normal, pas une panne : on ne la journalise pas comme erreur.
        $exceptions->dontReport(ErreurMetier::class);

        // Format d'erreur unique.
        $exceptions->render(fn (Throwable $e, Request $request) => RenduErreur::reponse($e, $request));
    })->create();
