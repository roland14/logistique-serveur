<?php

namespace App\Modules\Notifications\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Création des notifications. Avec une « clé », la même alerte n'est envoyée qu'une fois à chaque personne
 * (par exemple une fois par jour pour le stock sous le minimum).
 */
class Notifier
{
    public const NIVEAUX = ['INFO', 'ALERTE', 'URGENT'];

    /**
     * @param  iterable<string|null>  $utilisateurs  les doublons et les null sont ignorés
     * @param  array{type: string, titre: string, niveau?: string, message?: string|null, entite?: string|null,
     *               entite_id?: string|null, site_id?: string|null, cle?: string|null}  $n
     * @param  string|null  $sauf  l'auteur de l'action : on ne se prévient pas soi-même
     * @return int nombre de notifications créées
     */
    public static function envoyer(iterable $utilisateurs, array $n, ?string $sauf = null): int
    {
        $ids = [];
        foreach ($utilisateurs as $u) {
            if ($u !== null && $u !== $sauf) {
                $ids[$u] = true;
            }
        }
        if ($ids === []) {
            return 0;
        }
        $niveau = in_array($n['niveau'] ?? 'INFO', self::NIVEAUX, true) ? ($n['niveau'] ?? 'INFO') : 'INFO';
        $lignes = array_map(fn (string $u) => [
            'id' => (string) Str::uuid(),
            'utilisateur_id' => $u,
            'type' => $n['type'],
            'niveau' => $niveau,
            'titre' => mb_substr($n['titre'], 0, 200),
            'message' => $n['message'] ?? null,
            'entite' => $n['entite'] ?? null,
            'entite_id' => $n['entite_id'] ?? null,
            'site_id' => $n['site_id'] ?? null,
            'cle' => $n['cle'] ?? null,
        ], array_keys($ids));

        // « on conflict do nothing » : une alerte déjà envoyée (même clé) n'est pas recréée
        return DB::table('notifications.notifications')->insertOrIgnore($lignes);
    }
}
