<?php

namespace App\Modules\Socle\Console;

use App\Modules\Socle\Services\CatalogueDroits;
use Illuminate\Console\Command;

/** php artisan socle:permissions : à lancer après chaque « migrate » qui ajoute un module. */
class SynchroniserPermissions extends Command
{
    protected $signature = 'socle:permissions';

    protected $description = 'Recopie en base le catalogue des permissions et met à jour les rôles standards';

    public function handle(CatalogueDroits $catalogue): int
    {
        $catalogue->synchroniser();
        $this->info('Catalogue des permissions et rôles standards à jour.');

        return self::SUCCESS;
    }
}
