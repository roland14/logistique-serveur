<?php

namespace App\Modules\Analyses\Console;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

/** php artisan analyses:lancer : lance le programme d'analyse Python (chaque nuit par le planificateur). */
class LancerAnalyse extends Command
{
    protected $signature = 'analyses:lancer {--simulation : Calculer sans rien écrire}';

    protected $description = 'Lance le module d\'analyse M10 (Python) : prévisions, ABC/XYZ, couverture, seuils recommandés, coûts du parc';

    public function handle(): int
    {
        $commande = [config('analyses.python'), '-m', 'm10'];
        if ($this->option('simulation')) {
            $commande[] = '--simulation';
        }
        $dossier = config('analyses.dossier');
        if (! is_dir($dossier)) {
            $this->error("Projet d'analyse introuvable : {$dossier}. Indiquez ANALYSE_DOSSIER dans le .env.");

            return self::FAILURE;
        }
        $process = new Process($commande, $dossier, null, null, (float) config('analyses.delai_secondes'));
        $process->run(fn ($type, $texte) => $this->output->write($texte));
        if (! $process->isSuccessful()) {
            $this->error('Le module d\'analyse a échoué (code '.$process->getExitCode().'). Vérifiez ANALYSE_PYTHON et le LISEZMOI '
                .'du projet d\'analyse.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
