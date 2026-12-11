<?php

namespace App\Commun\Http\Middleware;

use App\Modules\Socle\Securite\Connecte;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Les prix des achats (bons de commande, demandes d'achat, derniers prix des fournisseurs) ne sont envoyés
 * qu'à qui a « achats.prix.voir ». Pour les autres (logistique, magasin), ces champs valent null.
 * Placé après « connecte » sur les routes des achats.
 */
class MasquerPrix
{
    /** Champs de prix, à toute profondeur de la réponse. */
    public const CHAMPS = ['montant', 'montants', 'montant_estime', 'prix_unitaire', 'prix_estime', 'dernier_prix', 'prix_moyen'];

    public function handle(Request $request, Closure $next): Response
    {
        $reponse = $next($request);
        if (! $reponse instanceof JsonResponse || ! $request->attributes->has('connecte')) {
            return $reponse;
        }
        try {
            if (Connecte::depuis($request)->droits()->a('achats.prix.voir')) {
                return $reponse;
            }
        } catch (\Throwable) {
            return $reponse;
        }
        $donnees = $reponse->getData(true);
        if (is_array($donnees)) {
            $reponse->setData(self::masquer($donnees));
        }

        return $reponse;
    }

    public static function masquer(array $d): array
    {
        foreach ($d as $cle => $valeur) {
            if (is_string($cle) && in_array($cle, self::CHAMPS, true)) {
                $d[$cle] = null;
            } elseif (is_array($valeur)) {
                $d[$cle] = self::masquer($valeur);
            }
        }

        return $d;
    }
}
