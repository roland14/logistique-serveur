<?php

namespace App\Modules\Systeme\Services;

use App\Commun\Permissions\Registre;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Diagnostic de l'installation : serveur PHP, configuration, base de données, migrations, protections en base
 * (déclencheurs), permissions, comptes, stockage, planificateur, cohérence du stock et des numéros, données d'essai.
 * Chaque vérification renvoie OK, ATTENTION (à regarder) ou ERREUR (à corriger avant la mise en service).
 */
class Verifications
{
    public const SCHEMAS = ['socle', 'catalogue', 'stock', 'demandes', 'achats', 'transport', 'parc', 'equipements', 'notifications'];

    public const EXTENSIONS = ['pdo_pgsql' => true, 'mbstring' => true, 'openssl' => true, 'fileinfo' => true, 'zlib' => true, 'zip' => false];

    /** @var list<array{groupe: string, libelle: string, niveau: string, detail: string}> */
    private array $resultats = [];

    /** @return list<array{groupe: string, libelle: string, niveau: string, detail: string}> */
    public function executer(): array
    {
        $this->resultats = [];
        $this->serveur();
        $this->configuration();
        if ($this->base()) {
            $this->migrations();
            $this->schemas();
            $this->declencheurs();
            $this->permissions();
            $this->comptes();
            $this->planificateur();
            $this->coherenceStock();
            $this->numeros();
            $this->donneesEssai();
        }
        $this->stockage();

        return $this->resultats;
    }

    private function noter(string $groupe, string $libelle, string $niveau, string $detail = ''): void
    {
        $this->resultats[] = compact('groupe', 'libelle', 'niveau', 'detail');
    }

    /** Une vérification qui plante devient une ligne ERREUR, sans arrêter les autres. */
    private function proteger(string $groupe, string $libelle, callable $verification): void
    {
        try {
            $verification();
        } catch (Throwable $e) {
            $this->noter($groupe, $libelle, 'ERREUR', mb_substr($e->getMessage(), 0, 300));
        }
    }

    // ------------------------------------------------------------------ serveur et configuration

    private function serveur(): void
    {
        $this->noter('Serveur', 'Version de PHP', version_compare(PHP_VERSION, '8.3.0', '>=') ? 'OK' : 'ERREUR', PHP_VERSION);
        foreach (self::EXTENSIONS as $extension => $obligatoire) {
            $chargee = extension_loaded($extension);
            $this->noter('Serveur', "Extension {$extension}", $chargee ? 'OK' : ($obligatoire ? 'ERREUR' : 'ATTENTION'),
                $chargee ? '' : ($extension === 'zip' ? 'Sans elle, les imports Excel (.xlsx) ne marchent pas (CSV oui).' : 'Activez-la dans php.ini.'));
        }
        $memoire = ini_get('memory_limit');
        $this->noter('Serveur', 'Mémoire PHP', $memoire === '-1' || self::octets($memoire) >= 256 * 1024 * 1024 ? 'OK' : 'ATTENTION',
            "memory_limit = {$memoire} (256M conseillés pour les gros imports et les PDF)");
        $televersement = ini_get('upload_max_filesize');
        $this->noter('Serveur', 'Taille des fichiers envoyés', self::octets($televersement) >= 10 * 1024 * 1024 ? 'OK' : 'ATTENTION',
            "upload_max_filesize = {$televersement} (10M pour les pièces jointes)");
    }

    private function configuration(): void
    {
        $this->noter('Configuration', 'Clé de l\'application (APP_KEY)', config('app.key') ? 'OK' : 'ERREUR',
            config('app.key') ? 'Pensez à la régénérer avant la production (php artisan key:generate).' : 'Lancez php artisan key:generate.');
        $production = app()->environment('production');
        $this->noter('Configuration', 'Environnement', 'OK', app()->environment());
        $this->noter('Configuration', 'Mode débogage', $production && config('app.debug') ? 'ERREUR' : 'OK',
            config('app.debug') ? ($production ? 'APP_DEBUG=true en production : les erreurs montreraient des détails internes.' : 'activé (normal hors production)')
                : 'désactivé');
        if (config('notifications.courriel')) {
            $this->noter('Configuration', 'Envoi des courriels', in_array(config('mail.default'), ['log', 'array'], true) ? 'ATTENTION' : 'OK',
                'MAIL_MAILER = '.config('mail.default'));
        }
    }

    // ------------------------------------------------------------------ base de données

    private function base(): bool
    {
        try {
            $debut = microtime(true);
            for ($i = 0; $i < 5; $i++) {
                DB::select('select 1');
            }
            $ms = (int) round((microtime(true) - $debut) * 1000 / 5);
            $version = DB::selectOne('show server_version')->server_version;
            $this->noter('Base', 'Connexion', 'OK', 'PostgreSQL '.$version.' — '.config('database.connections.'.config('database.default').'.host'));
            $this->noter('Base', 'Temps de réponse', $ms <= 30 ? 'OK' : 'ATTENTION',
                "{$ms} ms par requête".($ms > 30 ? ' : les écrans et les tests seront lents (base distante). Une base locale est conseillée pour les tests.' : ''));

            return true;
        } catch (Throwable $e) {
            $this->noter('Base', 'Connexion', 'ERREUR', mb_substr($e->getMessage(), 0, 300));

            return false;
        }
    }

    private function migrations(): void
    {
        $this->proteger('Base', 'Migrations', function () {
            $migrator = app('migrator');
            $fichiers = array_keys($migrator->getMigrationFiles([database_path('migrations')]));
            $passees = $migrator->getRepository()->getRan();
            $enAttente = array_values(array_diff($fichiers, $passees));
            $this->noter('Base', 'Migrations', $enAttente === [] ? 'OK' : 'ERREUR',
                $enAttente === [] ? count($fichiers).' migrations appliquées' : 'En attente : '.implode(', ', $enAttente).' — lancez php artisan migrate.');
        });
    }

    private function schemas(): void
    {
        $this->proteger('Base', 'Schémas des modules', function () {
            $presents = DB::table('information_schema.schemata')->whereIn('schema_name', self::SCHEMAS)->pluck('schema_name')->all();
            $manquants = array_values(array_diff(self::SCHEMAS, $presents));
            $this->noter('Base', 'Schémas des modules', $manquants === [] ? 'OK' : 'ERREUR',
                $manquants === [] ? implode(', ', self::SCHEMAS) : 'Manquants : '.implode(', ', $manquants));
        });
    }

    /** Protections en base : chaque déclencheur créé par les migrations doit exister (une restauration partielle les perd). */
    private function declencheurs(): void
    {
        $this->proteger('Base', 'Protections (déclencheurs)', function () {
            $attendus = [];
            foreach (glob(database_path('migrations/*.php')) as $fichier) {
                preg_match_all('/create\s+trigger\s+(\w+)\s+before\s+[\w\s,]+?\s+on\s+(\w+)\.(\w+)\b/i', file_get_contents($fichier), $m, PREG_SET_ORDER);
                foreach ($m as [, $nom, $schema, $table]) {
                    $attendus["{$schema}.{$table}.{$nom}"] = true;
                }
            }
            $existants = collect(DB::select("select n.nspname || '.' || c.relname || '.' || t.tgname as cle
                                               from pg_trigger t join pg_class c on c.oid = t.tgrelid
                                               join pg_namespace n on n.oid = c.relnamespace
                                              where not t.tgisinternal and t.tgenabled <> 'D'"))->pluck('cle')->flip();
            $manquants = array_values(array_filter(array_keys($attendus), fn ($cle) => ! isset($existants[$cle])));
            $this->noter('Base', 'Protections (déclencheurs)', $manquants === [] ? 'OK' : 'ERREUR',
                $manquants === [] ? count($attendus).' protections actives (immuabilité, numérotation, stock…)'
                    : 'Absentes ou désactivées : '.implode(', ', array_slice($manquants, 0, 15)).(count($manquants) > 15 ? '…' : ''));
        });
    }

    private function permissions(): void
    {
        $this->proteger('Droits', 'Catalogue des permissions', function () {
            $declarees = array_keys(Registre::permissions());
            $enBase = DB::table('socle.permissions')->pluck('code')->all();
            $manquantes = array_values(array_diff($declarees, $enBase));
            $obsoletes = array_values(array_diff($enBase, $declarees));
            $this->noter('Droits', 'Catalogue des permissions', $manquantes === [] && $obsoletes === [] ? 'OK' : 'ATTENTION',
                $manquantes === [] && $obsoletes === [] ? count($declarees).' permissions'
                    : trim(($manquantes ? 'À ajouter : '.implode(', ', $manquantes).'. ' : '').($obsoletes ? 'Obsolètes : '.implode(', ', $obsoletes).'. ' : ''))
                        .' Lancez php artisan socle:permissions.');
        });
    }

    private function comptes(): void
    {
        $this->proteger('Droits', 'Administrateurs', function () {
            $jour = now('Africa/Brazzaville')->toDateString();
            $n = DB::table('socle.affectations as a')->join('socle.roles as r', 'r.id', '=', 'a.role_id')
                ->join('socle.utilisateurs as u', 'u.id', '=', 'a.utilisateur_id')
                ->where('r.code', 'ADMIN')->where('u.actif', true)->where('a.date_debut', '<=', $jour)
                ->where(fn ($w) => $w->whereNull('a.date_fin')->orWhere('a.date_fin', '>=', $jour))->distinct()->count('u.id');
            $this->noter('Droits', 'Administrateurs', $n === 0 ? 'ERREUR' : ($n === 1 ? 'ATTENTION' : 'OK'),
                $n === 0 ? 'Aucun administrateur actif : personne ne peut gérer les comptes.'
                    : ($n === 1 ? 'Un seul administrateur actif : prévoyez un second compte de secours.' : "{$n} administrateurs actifs"));
        });
    }

    private function planificateur(): void
    {
        $this->proteger('Exploitation', 'Alertes du matin', function () {
            $derniere = DB::table('notifications.notifications')->whereNotNull('cle')->max('cree_le');
            $this->noter('Exploitation', 'Alertes du matin', $derniere !== null && now()->diffInHours($derniere, true) < 48 ? 'OK' : 'ATTENTION',
                $derniere ? 'Dernière alerte le '.substr((string) $derniere, 0, 16)
                    : 'Aucune alerte encore produite. Le planificateur doit tourner : php artisan schedule:work (poste) ou une ligne cron (serveur).');
        });
    }

    // ------------------------------------------------------------------ cohérence des données

    private function coherenceStock(): void
    {
        $this->proteger('Données', 'Stock = somme des mouvements', function () {
            $ecarts = DB::selectOne(<<<'SQL'
                with calcule as (
                    select site_id, emplacement_id, article_id, coalesce(lot_id, '00000000-0000-0000-0000-000000000000'::uuid) as lot_id,
                           sum(sens * quantite) as quantite
                      from stock.mouvements group by 1, 2, 3, 4
                )
                select count(*) as n from stock.stocks s
                  full join calcule c on c.site_id = s.site_id and c.emplacement_id = s.emplacement_id
                                     and c.article_id = s.article_id and c.lot_id = s.lot_id
                 where coalesce(s.quantite, 0) <> coalesce(c.quantite, 0)
                SQL)->n;
            $this->noter('Données', 'Stock = somme des mouvements', $ecarts == 0 ? 'OK' : 'ERREUR',
                $ecarts == 0 ? 'Aucun écart' : "{$ecarts} solde(s) différent(s) de leurs mouvements : voir l'audit du stock.");
        });
        $this->proteger('Données', 'Valorisation = stock', function () {
            $ecarts = DB::selectOne(<<<'SQL'
                select count(*) as n from stock.couts co
                  full join (select site_id, article_id, sum(quantite) as quantite from stock.stocks group by 1, 2) s
                         on s.site_id = co.site_id and s.article_id = co.article_id
                 where coalesce(co.quantite, 0) <> coalesce(s.quantite, 0)
                SQL)->n;
            $this->noter('Données', 'Valorisation = stock', $ecarts == 0 ? 'OK' : 'ERREUR',
                $ecarts == 0 ? 'Quantités valorisées identiques au stock' : "{$ecarts} article(s) dont la quantité valorisée diffère du stock.");
        });
    }

    /** Numéros sans trou : le compteur de chaque type, site et année = nombre de documents numérotés. */
    private function numeros(): void
    {
        $this->proteger('Données', 'Numérotation sans trou', function () {
            $trous = DB::select(<<<'SQL'
                select c.type_piece as type, si.code as site, c.annee, c.dernier_numero,
                       (select count(*) from stock.pieces p where p.type_piece = c.type_piece and p.site_id = c.site_id
                           and p.numero like c.type_piece || '-' || si.code || '-' || lpad((c.annee % 100)::text, 2, '0') || '-%') as nombre
                  from stock.compteurs_pieces c join socle.sites si on si.id = c.site_id
                SQL);
            $ecarts = array_values(array_filter($trous, fn ($t) => (int) $t->nombre !== (int) $t->dernier_numero));
            $this->noter('Données', 'Numérotation sans trou', $ecarts === [] ? 'OK' : 'ERREUR',
                $ecarts === [] ? count($trous).' séries de numéros complètes'
                    : implode(', ', array_map(fn ($t) => "{$t->type}-{$t->site}-{$t->annee} : compteur {$t->dernier_numero}, {$t->nombre} bon(s)", $ecarts)));
        });
    }

    /** Données des tests restées en base (test interrompu, coupure réseau) : sites ESS…, articles ESSTK… */
    private function donneesEssai(): void
    {
        $this->proteger('Données', 'Données d\'essai', function () {
            $sites = DB::table('socle.sites')->where('code', 'like', 'ESS%')->count();
            $articles = DB::table('catalogue.articles')->where('reference', 'like', 'ESSTK%')->count();
            $this->noter('Données', 'Données d\'essai', $sites + $articles === 0 ? 'OK' : 'ATTENTION',
                $sites + $articles === 0 ? 'Aucune' : "{$sites} site(s) ESS… et {$articles} article(s) ESSTK… laissés par des tests interrompus : "
                    .'à nettoyer avant la mise en service.');
        });
    }

    // ------------------------------------------------------------------ stockage

    private function stockage(): void
    {
        $dossier = storage_path('app/private');
        if (! is_dir($dossier)) {
            @mkdir($dossier, 0775, true);
        }
        $this->noter('Stockage', 'Dossier des pièces jointes', is_writable($dossier) ? 'OK' : 'ERREUR', $dossier);
        $libre = @disk_free_space($dossier);
        if ($libre !== false) {
            $go = round($libre / 1024 ** 3, 1);
            $this->noter('Stockage', 'Espace disque libre', $go >= 2 ? 'OK' : 'ATTENTION', str_replace('.', ',', (string) $go).' Go');
        }
    }

    private static function octets(string $valeur): int
    {
        $valeur = trim($valeur);
        $n = (int) $valeur;

        return match (strtoupper(substr($valeur, -1))) {
            'G' => $n * 1024 ** 3,
            'M' => $n * 1024 ** 2,
            'K' => $n * 1024,
            default => $n,
        };
    }
}
