<?php

namespace App\Modules\Notifications\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** php artisan notifications:purger : efface les notifications lues depuis plus de 90 jours (réglable). */
class Purger extends Command
{
    protected $signature = 'notifications:purger';

    protected $description = 'Efface les notifications lues les plus anciennes';

    public function handle(): int
    {
        $jours = (int) config('notifications.conservation_jours', 90);
        $n = DB::table('notifications.notifications')->whereNotNull('lue_le')->where('lue_le', '<', now()->subDays($jours))->delete();
        $this->info("{$n} notification(s) lue(s) depuis plus de {$jours} jours effacée(s).");

        return self::SUCCESS;
    }
}
