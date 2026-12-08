<?php

namespace App\Modules\Socle\Services;

use App\Modules\Socle\Models\SessionConnexion;
use App\Modules\Socle\Models\Utilisateur;
use Illuminate\Support\Str;

/**
 * Jetons de connexion opaques (aléatoires) : seule leur empreinte est enregistrée.
 * - jeton d'accès : court (30 min), envoyé à chaque requête ;
 * - jeton de renouvellement : plus long (7 jours), sert une seule fois à obtenir une nouvelle paire.
 */
class Sessions
{
    /** @return array{jeton_acces: string, jeton_renouvellement: string, type_jeton: string, expire_dans: int, doit_changer_mdp: bool, session: SessionConnexion} */
    public function ouvrir(Utilisateur $u, ?string $ip, ?string $appareil): array
    {
        $acces = Str::random(64);
        $renouvellement = Str::random(80);
        $minutes = config('socle.acces_minutes', 30);

        $session = SessionConnexion::create([
            'utilisateur_id' => $u->id,
            'empreinte_acces' => hash('sha256', $acces),
            'acces_expire_le' => now()->addMinutes($minutes),
            'empreinte_renouvellement' => hash('sha256', $renouvellement),
            'renouvellement_expire_le' => now()->addDays(config('socle.renouvellement_jours', 7)),
            'adresse_ip' => $ip,
            'appareil' => $appareil ? Str::limit($appareil, 240, '') : null,
        ]);

        return [
            'jeton_acces' => $acces,
            'jeton_renouvellement' => $renouvellement,
            'type_jeton' => 'Bearer',
            'expire_dans' => $minutes * 60,
            'doit_changer_mdp' => $u->doit_changer_mdp,
            'session' => $session,
        ];
    }

    public function parRenouvellement(string $jeton): ?SessionConnexion
    {
        return SessionConnexion::with('utilisateur')->where('empreinte_renouvellement', hash('sha256', $jeton))->lockForUpdate()->first();
    }

    /** Ferme toutes les sessions ouvertes d'un utilisateur (désactivation, changement de mot de passe, vol de jeton). */
    public function fermerTout(string $utilisateurId, ?string $sauf = null): void
    {
        SessionConnexion::where('utilisateur_id', $utilisateurId)
            ->whereNull('revoquee_le')
            ->when($sauf, fn ($q) => $q->where('id', '!=', $sauf))
            ->update(['revoquee_le' => now()]);
    }
}
