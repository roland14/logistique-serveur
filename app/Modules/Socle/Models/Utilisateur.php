<?php

namespace App\Modules\Socle\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Utilisateur extends Modele
{
    protected $table = 'socle.utilisateurs';

    protected $hidden = ['mot_de_passe'];

    protected $casts = [
        'actif' => 'boolean',
        'doit_changer_mdp' => 'boolean',
        'echecs_connexion' => 'integer',
        'verrouille_jusqu' => 'datetime',
        'derniere_connexion' => 'datetime',
    ];

    public function affectations(): HasMany
    {
        return $this->hasMany(Affectation::class, 'utilisateur_id');
    }
}
