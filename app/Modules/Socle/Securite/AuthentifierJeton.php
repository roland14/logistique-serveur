<?php

namespace App\Modules\Socle\Securite;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Models\SessionConnexion;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Intercepteur des routes réservées aux utilisateurs connectés.
 *   ->middleware('connecte')             : compte prêt à travailler (mot de passe provisoire déjà changé)
 *   ->middleware('connecte:provisoire')  : accepté même avec un mot de passe provisoire (/moi, changement de mot de passe)
 */
class AuthentifierJeton
{
    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        $jeton = $request->bearerToken();
        if (! $jeton) {
            throw ErreurMetier::nonAuthentifie();
        }

        $session = SessionConnexion::with('utilisateur')->where('empreinte_acces', hash('sha256', $jeton))->first();
        if ($session === null) {
            throw ErreurMetier::nonAuthentifie('Jeton de connexion invalide.', 'JETON_INVALIDE');
        }
        if ($session->revoquee_le !== null) {
            throw ErreurMetier::nonAuthentifie("Votre session n'est plus valable, veuillez vous reconnecter.", 'SESSION_REVOQUEE');
        }
        if ($session->acces_expire_le->isPast()) {
            throw ErreurMetier::nonAuthentifie('Votre session a expiré.', 'SESSION_EXPIREE');
        }

        $utilisateur = $session->utilisateur;
        if (! $utilisateur->actif) {
            throw ErreurMetier::nonAuthentifie('Ce compte est désactivé. Contactez l\'administrateur.', 'COMPTE_INACTIF');
        }
        if ($utilisateur->doit_changer_mdp && $mode !== 'provisoire') {
            throw ErreurMetier::interdit('Vous devez d\'abord remplacer votre mot de passe provisoire.', 'MOT_DE_PASSE_A_CHANGER');
        }

        $request->attributes->set('connecte', new Connecte($utilisateur, $session));
        Context::add('utilisateur_id', $utilisateur->id);

        return $next($request);
    }
}
