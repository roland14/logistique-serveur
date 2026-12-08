<?php

namespace App\Modules\Socle\Models;

use App\Commun\BaseDeDonnees\Modele;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/** Un rôle donné à un utilisateur, sur des sites ou sur tous les sites, pour une période (intérim : date de fin). */
class Affectation extends Modele
{
    protected $table = 'socle.affectations';

    protected $casts = [
        'tous_sites' => 'boolean',
        'date_debut' => 'date',
        'date_fin' => 'date',
    ];

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function sites(): BelongsToMany
    {
        return $this->belongsToMany(Site::class, 'socle.affectation_sites', 'affectation_id', 'site_id');
    }

    /** Affectations valables ce jour-là. */
    public function scopeEnCours(Builder $q, ?Carbon $jour = null): Builder
    {
        $jour = ($jour ?? today())->toDateString();

        return $q->whereDate('date_debut', '<=', $jour)
            ->where(fn (Builder $q) => $q->whereNull('date_fin')->orWhereDate('date_fin', '>=', $jour));
    }

    public function estEnCours(): bool
    {
        $jour = today();

        return $this->date_debut->lte($jour) && ($this->date_fin === null || $this->date_fin->gte($jour));
    }
}
