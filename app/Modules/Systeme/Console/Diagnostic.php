<?php

namespace App\Modules\Systeme\Console;

use App\Modules\Systeme\Services\Verifications;
use Illuminate\Console\Command;

/**
 * php artisan systeme:diagnostic : état de l'installation en une commande (à lancer après chaque mise à jour,
 * avant la mise en service et à chaque doute). --json pour l'enregistrer ou l'envoyer.
 */
class Diagnostic extends Command
{
    protected $signature = 'systeme:diagnostic {--json : Résultat au format JSON}';

    protected $description = 'Vérifie le serveur, la configuration, la base, les protections, les droits et la cohérence des données';

    public function handle(Verifications $verifications): int
    {
        $resultats = $verifications->executer();
        $erreurs = count(array_filter($resultats, fn ($r) => $r['niveau'] === 'ERREUR'));
        $attentions = count(array_filter($resultats, fn ($r) => $r['niveau'] === 'ATTENTION'));

        if ($this->option('json')) {
            $this->line(json_encode(['erreurs' => $erreurs, 'attentions' => $attentions, 'verifications' => $resultats],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return $erreurs > 0 ? self::FAILURE : self::SUCCESS;
        }

        $groupe = null;
        foreach ($resultats as $r) {
            if ($r['groupe'] !== $groupe) {
                $groupe = $r['groupe'];
                $this->newLine();
                $this->line("<options=bold>{$groupe}</>");
            }
            $marque = match ($r['niveau']) {
                'OK' => '<fg=green>  OK       </>',
                'ATTENTION' => '<fg=yellow>  ATTENTION</>',
                default => '<fg=red>  ERREUR   </>',
            };
            $this->line($marque.' '.$r['libelle'].($r['detail'] !== '' ? '  <fg=gray>— '.$r['detail'].'</>' : ''));
        }
        $this->newLine();
        $bilan = "{$erreurs} erreur(s), {$attentions} point(s) d'attention sur ".count($resultats).' vérifications.';
        $erreurs > 0 ? $this->error($bilan) : ($attentions > 0 ? $this->warn($bilan) : $this->info($bilan));

        return $erreurs > 0 ? self::FAILURE : self::SUCCESS;
    }
}
