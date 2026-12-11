<?php

namespace App\Modules\Socle\Securite;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

/**
 * Mémoire courte des sessions et des droits, pour ne pas les relire en base à chaque requête
 * (la base est distante : chaque lecture coûte un aller-retour réseau).
 *
 * Tout est oublié d'un coup (« version ») dès qu'une requête modifie les comptes, les rôles, les affectations
 * ou les sessions (/v1/admin/..., /v1/auth/...) : une déconnexion ou un retrait de droit est pris en compte
 * immédiatement. Sinon, la mémoire expire seule après quelques secondes.
 */
class Memoire
{
    public static function active(): bool
    {
        // Pas de mémoire pendant les tests (chaque test change les droits en base), sauf le test de la mémoire elle-même
        return app()->runningUnitTests() ? (bool) config('socle.memoire_tests', false) : (bool) config('socle.memoire_droits', true);
    }

    public static function magasin(): Repository
    {
        return Cache::store(config('socle.memoire_magasin', 'file'));
    }

    public static function cle(string $nature, string $id): string
    {
        return "logistique:{$nature}:".self::version().":{$id}";
    }

    public static function duree(): int
    {
        return (int) config('socle.memoire_secondes', 60);
    }

    public static function version(): int
    {
        return (int) self::magasin()->get('logistique:version', 1);
    }

    /** Après toute modification des comptes, rôles, affectations ou sessions. */
    public static function oublierTout(): void
    {
        $m = self::magasin();
        $m->forever('logistique:version', self::version() + 1);
    }

    public static function droits(string $utilisateurId): Droits
    {
        if (! self::active()) {
            return Droits::calculer($utilisateurId);
        }

        // Les droits dépendent aussi du jour (affectations datées) : la clé contient la date.
        // On garde un simple tableau (pas d'objet PHP dans le cache), puis on refait l'objet.
        $permissions = self::magasin()->remember(self::cle('droits', $utilisateurId.':'.now()->toDateString()), self::duree(),
            fn () => (fn () => $this->permissions)->call(Droits::calculer($utilisateurId)));
        $droits = (new \ReflectionClass(Droits::class))->newInstanceWithoutConstructor();

        return (function (array $p) {
            $this->permissions = $p;

            return $this;
        })->call($droits, $permissions);
    }
}
