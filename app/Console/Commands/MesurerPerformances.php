<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * php artisan logistique:mesurer --jeton=...
 *
 * 1. Mesure l'aller-retour vers la base (10 fois « select 1 ») : c'est le coût de CHAQUE requête SQL.
 * 2. Appelle les principaux écrans de l'API avec votre jeton et affiche, pour chacun :
 *    temps total, temps passé en base, nombre de requêtes SQL.
 *
 * Le jeton : dans le navigateur connecté, F12 → Console →  JSON.parse(localStorage['logistique.session']).acces
 */
class MesurerPerformances extends Command
{
    protected $signature = 'logistique:mesurer {--jeton= : jeton d\'accès (voir l\'aide)} {--site= : identifiant d\'un site pour les écrans par site}';

    protected $description = 'Mesure la latence de la base et le coût des principaux écrans de l\'API';

    private const ECRANS = [
        '/v1/moi',
        '/v1/accueil',
        '/v1/notifications/compteur',
        '/v1/stock/etat',
        '/v1/stock/bons',
        '/v1/catalogue/articles',
        '/v1/catalogue/familles',
        '/v1/demandes',
        '/v1/achats/commandes',
        '/v1/achats/demandes-achat',
        '/v1/stock/inventaires',
        '/v1/parc/vehicules',
        '/v1/organisation/arbre',
        '/v1/organisation/demandeurs',
    ];

    public function handle(Kernel $noyau): int
    {
        $this->info('1. Aller-retour vers la base');
        $connexion = DB::connection();
        $debut = microtime(true);
        $connexion->select('select 1');
        $premiere = (microtime(true) - $debut) * 1000;
        $mesures = [];
        for ($i = 0; $i < 10; $i++) {
            $t = microtime(true);
            $connexion->select('select 1');
            $mesures[] = (microtime(true) - $t) * 1000;
        }
        sort($mesures);
        $this->line(sprintf('   Ouverture de la connexion + 1re requête : %d ms', $premiere));
        $this->line(sprintf('   Une requête SQL (médiane de 10)         : %d ms   (min %d, max %d)', $mesures[5], $mesures[0], $mesures[9]));
        $this->line(sprintf('   Serveur : %s:%s', config('database.connections.'.config('database.default').'.host'),
            config('database.connections.'.config('database.default').'.port')));

        $jeton = (string) $this->option('jeton');
        if ($jeton === '') {
            $this->warn('Sans --jeton, les écrans ne sont pas mesurés (voir php artisan help logistique:mesurer).');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info('2. Écrans (chaque écran est appelé deux fois : la 2e montre l\'effet de la mémoire des droits)');
        $lignes = [];
        foreach (self::ECRANS as $adresse) {
            foreach ([1, 2] as $passage) {
                $requete = Request::create($adresse, 'GET', array_filter(['site_id' => $this->option('site')]), [], [], [
                    'HTTP_AUTHORIZATION' => "Bearer {$jeton}", 'HTTP_ACCEPT' => 'application/json',
                ]);
                $t = microtime(true);
                $reponse = $noyau->handle($requete);
                $total = (microtime(true) - $t) * 1000;
                $noyau->terminate($requete, $reponse);
                preg_match('/db;dur=(\d+);desc="Base \((\d+) requ/', (string) $reponse->headers->get('Server-Timing'), $m);
                $lignes[] = [$passage === 1 ? $adresse : '   (2e appel)', $reponse->getStatusCode(), round($total), $m[1] ?? '?', $m[2] ?? '?'];
            }
        }
        $this->table(['Écran', 'Statut', 'Total (ms)', 'Base (ms)', 'Requêtes SQL'], $lignes);
        $this->line('Copiez ce tableau et envoyez-le : il montre où le temps part (réseau vers la base, ou calcul).');

        return self::SUCCESS;
    }
}
