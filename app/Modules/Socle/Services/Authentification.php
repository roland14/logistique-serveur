<?php

namespace App\Modules\Socle\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Securite\MotDePasse;
use App\Modules\Socle\Models\Utilisateur;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** Connexion, renouvellement de session, déconnexion, changement de mot de passe. */
class Authentification
{
    private const MESSAGE_ECHEC = 'Identifiant ou mot de passe incorrect.';   // identique dans tous les cas

    public function __construct(private readonly Sessions $sessions, private readonly Journal $journal) {}

    public function connecter(string $identifiant, string $motDePasse, ?string $ip, ?string $appareil): array
    {
        $cle = mb_strtolower(trim($identifiant));
        $u = Utilisateur::where('identifiant', $cle)->orWhereRaw('lower(email) = ?', [$cle])->first();

        if ($u === null) {
            static $leurre = null;                         // même durée de réponse qu'un compte existant
            Hash::check($motDePasse, $leurre ??= Hash::make('leurre-de-comparaison'));
            throw ErreurMetier::nonAuthentifie(self::MESSAGE_ECHEC, 'CONNEXION_REFUSEE');
        }
        if ($u->verrouille_jusqu?->isFuture()) {
            $minutes = (int) ceil(now()->diffInSeconds($u->verrouille_jusqu) / 60);
            throw ErreurMetier::nonAuthentifie("Compte bloqué après plusieurs essais incorrects. Réessayez dans {$minutes} minute(s) "
                ."ou demandez à l'administrateur de le débloquer.", 'COMPTE_VERROUILLE');
        }
        if (! Hash::check($motDePasse, $u->mot_de_passe)) {
            $u->echecs_connexion++;
            if ($u->echecs_connexion >= config('socle.echecs_avant_verrouillage', 5)) {
                $u->verrouille_jusqu = now()->addMinutes(config('socle.verrouillage_minutes', 15));
                $u->echecs_connexion = 0;
                $this->journal->ecrire(null, 'COMPTE_VERROUILLE', 'utilisateur', $u->id);
            }
            $u->save();                                   // enregistré même si la connexion est refusée
            throw ErreurMetier::nonAuthentifie(self::MESSAGE_ECHEC, 'CONNEXION_REFUSEE');
        }
        if (! $u->actif) {
            throw ErreurMetier::nonAuthentifie('Ce compte est désactivé. Contactez l\'administrateur.', 'COMPTE_INACTIF');
        }

        return DB::transaction(function () use ($u, $ip, $appareil) {
            $u->forceFill(['echecs_connexion' => 0, 'verrouille_jusqu' => null, 'derniere_connexion' => now()])->save();
            $this->journal->ecrire($u->id, 'CONNEXION', 'utilisateur', $u->id);

            return $this->sessions->ouvrir($u, $ip, $appareil);
        });
    }

    /**
     * Échange le jeton de renouvellement contre une nouvelle paire ; l'ancien devient inutilisable.
     * S'il est présenté une seconde fois (vol probable), toutes les sessions du compte sont fermées.
     */
    public function renouveler(string $jeton, ?string $ip, ?string $appareil): array
    {
        $resultat = DB::transaction(function () use ($jeton, $ip, $appareil) {
            $s = $this->sessions->parRenouvellement($jeton);
            if ($s === null) {
                return ErreurMetier::nonAuthentifie('Session inconnue, veuillez vous reconnecter.', 'SESSION_INCONNUE');
            }
            if ($s->revoquee_le !== null) {
                if ($s->remplacee_par !== null) {
                    $this->sessions->fermerTout($s->utilisateur_id);
                    $this->journal->ecrire($s->utilisateur_id, 'REUTILISATION_JETON', 'utilisateur', $s->utilisateur_id);
                }

                return ErreurMetier::nonAuthentifie('Session fermée, veuillez vous reconnecter.', 'SESSION_REVOQUEE');
            }
            if ($s->renouvellement_expire_le->isPast()) {
                return ErreurMetier::nonAuthentifie('Votre session a expiré, veuillez vous reconnecter.', 'SESSION_EXPIREE');
            }
            $u = $s->utilisateur;
            if (! $u->actif) {
                return ErreurMetier::nonAuthentifie('Ce compte est désactivé.', 'COMPTE_INACTIF');
            }
            $paire = $this->sessions->ouvrir($u, $ip, $appareil);
            $s->forceFill(['revoquee_le' => now(), 'remplacee_par' => $paire['session']->id])->save();

            return $paire;
        });

        // Les refus sont levés après la transaction, pour que la fermeture des sessions (vol) soit bien enregistrée.
        if ($resultat instanceof ErreurMetier) {
            throw $resultat;
        }

        return $resultat;
    }

    public function deconnecter(string $jeton): void
    {
        $s = $this->sessions->parRenouvellement($jeton);
        if ($s !== null && $s->revoquee_le === null) {
            $s->forceFill(['revoquee_le' => now()])->save();
        }
    }

    public function deconnecterPartout(Connecte $c): void
    {
        $this->sessions->fermerTout($c->id());
        $this->journal->ecrire($c->id(), 'DECONNEXION_PARTOUT', 'utilisateur', $c->id());
    }

    /** Le nouveau mot de passe ferme les sessions des autres appareils ; l'appareil courant reçoit une nouvelle paire. */
    public function changerMotDePasse(Connecte $c, string $ancien, string $nouveau, ?string $ip, ?string $appareil): array
    {
        $u = $c->utilisateur;
        if (! Hash::check($ancien, $u->mot_de_passe)) {
            throw ErreurMetier::regle('ANCIEN_MOT_DE_PASSE', "L'ancien mot de passe est incorrect.");
        }
        if ($ancien === $nouveau) {
            throw ErreurMetier::regle('MOT_DE_PASSE_IDENTIQUE', 'Le nouveau mot de passe doit être différent de l\'ancien.');
        }
        MotDePasse::controlerRobustesse($nouveau);

        return DB::transaction(function () use ($u, $nouveau, $ip, $appareil) {
            $u->forceFill(['mot_de_passe' => Hash::make($nouveau), 'doit_changer_mdp' => false])->save();
            $this->sessions->fermerTout($u->id);
            $this->journal->ecrire($u->id, 'CHANGEMENT_MOT_DE_PASSE', 'utilisateur', $u->id);

            return $this->sessions->ouvrir($u, $ip, $appareil);
        });
    }
}
