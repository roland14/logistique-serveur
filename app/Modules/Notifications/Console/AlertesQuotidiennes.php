<?php

namespace App\Modules\Notifications\Console;

use App\Modules\Notifications\Services\Alertes;
use Illuminate\Console\Command;

/** php artisan notifications:alertes : lancée chaque matin par le planificateur ; peut être relancée sans doublon. */
class AlertesQuotidiennes extends Command
{
    protected $signature = 'notifications:alertes';

    protected $description = 'Alertes du jour : stock sous le minimum, péremptions, retards de livraison et de transfert, documents du parc';

    public function handle(Alertes $alertes): int
    {
        $bilan = $alertes->executer();
        if ($bilan === []) {
            $this->info('Aucune alerte aujourd\'hui.');
        }
        foreach ($bilan as $type => $n) {
            $this->line(sprintf('%-22s %d notification(s)', $type, $n));
        }

        return self::SUCCESS;
    }
}
