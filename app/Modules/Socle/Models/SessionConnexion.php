<?php

namespace App\Modules\Socle\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Session de connexion : jeton d'accès court et jeton de renouvellement, stockés sous forme d'empreinte. */
class SessionConnexion extends Modele
{
    public const UPDATED_AT = null;

    protected $table = 'socle.sessions_connexion';

    protected $casts = [
        'acces_expire_le' => 'datetime',
        'renouvellement_expire_le' => 'datetime',
        'revoquee_le' => 'datetime',
    ];

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }
}
