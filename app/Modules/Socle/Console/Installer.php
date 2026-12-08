<?php

namespace App\Modules\Socle\Console;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Services\CatalogueDroits;
use Illuminate\Console\Command;

/** php artisan socle:installer : crée le premier compte administrateur (une seule fois). */
class Installer extends Command
{
    protected $signature = 'socle:installer
        {--identifiant= : Identifiant de connexion}
        {--nom= : Nom complet}
        {--email= : Adresse e-mail (facultatif)}
        {--mot-de-passe= : Mot de passe (sinon il est demandé sans s\'afficher)}';

    protected $description = 'Crée le premier compte administrateur (seulement si aucun compte n\'existe)';

    public function handle(CatalogueDroits $catalogue): int
    {
        $identifiant = $this->option('identifiant') ?: $this->ask('Identifiant (ex. admin)');
        $nom = $this->option('nom') ?: $this->ask('Nom complet');
        $email = $this->option('email') ?: ($this->option('identifiant') ? null : $this->ask('Adresse e-mail (facultatif)'));
        $mdp = $this->option('mot-de-passe');
        if (! $mdp) {
            $mdp = $this->secret('Mot de passe (8 caractères min., lettres et chiffres)');
            if ($mdp !== $this->secret('Confirmez le mot de passe')) {
                $this->error('Les deux mots de passe sont différents.');

                return self::FAILURE;
            }
        }

        try {
            $u = $catalogue->creerPremierAdministrateur($identifiant, $nom, $mdp, $email ?: null);
        } catch (ErreurMetier $e) {
            $this->error('Refusé : '.$e->getMessage());

            return self::FAILURE;
        }
        $this->info("Compte « {$u->identifiant} » créé avec le rôle Administrateur sur tous les sites.");

        return self::SUCCESS;
    }
}
