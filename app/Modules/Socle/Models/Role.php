<?php

namespace App\Modules\Socle\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Modele
{
    protected $table = 'socle.roles';

    protected $casts = ['systeme' => 'boolean'];

    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(PermissionCatalogue::class, 'socle.role_permissions', 'role_id', 'permission_code',
            'id', 'code');
    }

    public function affectations(): HasMany
    {
        return $this->hasMany(Affectation::class, 'role_id');
    }

    /** Permissions et nombre d'attributions en cours (pour l'écran des rôles). */
    public function scopeAvecDetails(Builder $q): Builder
    {
        return $q->with('permissions')->withCount(['affectations as nb_utilisateurs' => fn (Builder $a) => $a->enCours()]);
    }

    /** @return array<int, string> */
    public function codesPermissions(): array
    {
        return $this->permissions->pluck('code')->sort()->values()->all();
    }
}
