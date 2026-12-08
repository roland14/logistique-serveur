<?php

namespace App\Modules\Socle\Securite;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Permissions\Registre;
use App\Modules\Socle\Models\Affectation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Droits effectifs d'un utilisateur : permission -> liste de sites, ou « tous les sites ».
 *
 * Règle : un utilisateur a une permission sur un site si une de ses affectations en cours lui donne un rôle
 * contenant cette permission, sur ce site ou sur tous les sites. Les permissions globales ne dépendent pas du site.
 */
class Droits
{
    public const TOUS = '*';

    /** @param  array<string, array<int, string>|string>  $permissions */
    private function __construct(private array $permissions) {}

    public static function calculer(string $utilisateurId, ?Carbon $jour = null): self
    {
        $permissions = [];
        $affectations = Affectation::query()
            ->with(['role.permissions', 'sites'])
            ->where('utilisateur_id', $utilisateurId)
            ->enCours($jour)
            ->get();

        foreach ($affectations as $a) {
            $sites = $a->tous_sites ? self::TOUS : $a->sites->pluck('id')->all();
            foreach ($a->role->permissions as $p) {
                $actuel = $permissions[$p->code] ?? [];
                $permissions[$p->code] = ($actuel === self::TOUS || $sites === self::TOUS)
                    ? self::TOUS
                    : array_values(array_unique([...$actuel, ...$sites]));
            }
        }
        ksort($permissions);

        return new self($permissions);
    }

    /** Possède la permission (sur au moins un site pour une permission par site). */
    public function a(string $permission): bool
    {
        if (! array_key_exists($permission, $this->permissions)) {
            return false;
        }
        $valeur = $this->permissions[$permission];

        return $valeur === self::TOUS || ! Registre::parSite($permission) || $valeur !== [];
    }

    public function aSurSite(string $permission, string $siteId): bool
    {
        if (! array_key_exists($permission, $this->permissions)) {
            return false;
        }
        $valeur = $this->permissions[$permission];

        return $valeur === self::TOUS || ! Registre::parSite($permission) || in_array($siteId, $valeur, true);
    }

    /** @return array<int, string>|string  liste de sites, ou TOUS */
    public function sites(string $permission): array|string
    {
        return $this->permissions[$permission] ?? [];
    }

    /** Tous les sites visibles par l'utilisateur, toutes permissions par site confondues. */
    public function perimetre(): array|string
    {
        $total = [];
        foreach ($this->permissions as $code => $valeur) {
            if (! Registre::parSite($code)) {
                continue;
            }
            if ($valeur === self::TOUS) {
                return self::TOUS;
            }
            $total = [...$total, ...$valeur];
        }

        return array_values(array_unique($total));
    }

    public function exiger(string $permission): void
    {
        if (! $this->a($permission)) {
            throw ErreurMetier::interdit(details: ['permission' => $permission]);
        }
    }

    public function exigerSite(string $permission, string $siteId): void
    {
        if (! $this->aSurSite($permission, $siteId)) {
            throw ErreurMetier::interdit('Ce site ne fait pas partie de votre périmètre pour cette action.', 'SITE_NON_AUTORISE',
                ['permission' => $permission, 'site_id' => $siteId]);
        }
    }

    /** Limite une requête aux sites autorisés : $droits->filtrerSites($requete, 'stock.consulter', 'site_id') */
    public function filtrerSites(Builder|\Illuminate\Database\Query\Builder $requete, string $permission, string $colonne): mixed
    {
        $sites = $this->sites($permission);
        if ($sites === self::TOUS) {
            return $requete;
        }

        return $sites === [] ? $requete->whereRaw('false') : $requete->whereIn($colonne, $sites);
    }

    /** @return array<string, array<int, string>|string> */
    public function enTableau(): array
    {
        return $this->permissions;
    }
}
