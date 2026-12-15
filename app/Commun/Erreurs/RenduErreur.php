<?php

namespace App\Commun\Erreurs;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Validation\ValidationException;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Format d'erreur unique de l'API :
 * {"erreur": {"code": "...", "message": "...", "details": ..., "requete_id": "..."}}
 */
class RenduErreur
{
    public static function reponse(Throwable $e, Request $request): JsonResponse
    {
        [$statut, $code, $message, $details] = self::traduire($e);
        if ($statut >= 500 && $details === null && self::voitLeDetail($request)) {
            $details = self::detailTechnique($e);
        }

        return response()->json([
            'erreur' => [
                'code' => $code,
                'message' => $message,
                'details' => $details,
                'requete_id' => Context::get('requete_id'),
            ],
        ], $statut);
    }

    /** @return array{0: int, 1: string, 2: string, 3: mixed} */
    private static function traduire(Throwable $e): array
    {
        if ($e instanceof ErreurMetier) {
            return [$e->statut, $e->codeErreur, $e->getMessage(), $e->details ?: null];
        }

        if ($e instanceof ValidationException) {
            $champs = [];
            foreach ($e->errors() as $champ => $messages) {
                $champs[] = ['champ' => $champ, 'message' => $messages[0]];
            }

            return [422, 'DONNEES_INVALIDES', 'Certaines informations sont incorrectes ou manquantes.', $champs];
        }

        if ($e instanceof AuthenticationException) {
            return [401, 'NON_AUTHENTIFIE', 'Veuillez vous connecter.', null];
        }

        if ($e instanceof ModelNotFoundException || $e instanceof NotFoundHttpException) {
            return [404, 'NON_TROUVE', "L'adresse ou l'élément demandé est introuvable.", null];
        }

        if ($e instanceof MethodNotAllowedHttpException) {
            return [405, 'METHODE_NON_AUTORISEE', 'Cette opération n\'est pas permise à cette adresse.', null];
        }

        if ($e instanceof ThrottleRequestsException) {
            return [429, 'TROP_DE_REQUETES', 'Trop de demandes en peu de temps. Patientez un instant.', null];
        }

        if ($e instanceof FatalError || $e instanceof \Error) {
            $texte = $e->getMessage();
            if (str_contains($texte, 'Maximum execution time')) {
                preg_match('/(\d+) seconds?/', $texte, $m);

                return [503, 'TEMPS_DEPASSE', 'Le traitement a dépassé le temps permis'.(isset($m[1]) ? " ({$m[1]} secondes)" : '')
                    .' et a été interrompu : rien n\'a été enregistré. Pour un import, découpez le fichier en morceaux plus petits.', null];
            }
            if (str_contains($texte, 'Allowed memory size')) {
                return [503, 'MEMOIRE_INSUFFISANTE', 'Le serveur a manqué de mémoire pour ce traitement : rien n\'a été enregistré. '
                    .'Pour un import, découpez le fichier en morceaux plus petits.', null];
            }
        }

        if ($e instanceof QueryException) {
            // Codes PostgreSQL (SQLSTATE) : on dit ce qui s'est passé sans montrer la requête
            $etat = (string) $e->getCode();

            return match (true) {
                $etat === '23505' => [409, 'DOUBLON', 'Cet enregistrement existe déjà (une valeur unique est déjà utilisée).', null],
                $etat === '23503' => [409, 'REFERENCE', "Opération impossible : l'élément est lié à d'autres données.", null],
                $etat === '23514' => [400, 'CONTRAINTE', 'Opération refusée par une règle de la base de données.', null],
                $etat === '23502' => [400, 'VALEUR_OBLIGATOIRE', 'Une information obligatoire est vide.', null],
                $etat === '22001' => [400, 'VALEUR_TROP_LONGUE', 'Un texte saisi est trop long pour la base de données.', null],
                in_array($etat, ['22P02', '22007', '22008', '22003'], true) => [400, 'VALEUR_INVALIDE', 'Une valeur saisie (nombre ou date) est invalide.', null],
                $etat === '57014' => [503, 'TEMPS_DEPASSE', 'La base de données a mis trop de temps à répondre : rien n\'a été enregistré. Réessayez, ou découpez le traitement.', null],
                in_array($etat, ['40001', '40P01', '55P03'], true) => [409, 'CONFLIT_ACCES', 'Une autre opération utilisait les mêmes données au même moment. Réessayez.', null],
                str_starts_with($etat, '08') || str_starts_with($etat, '53') || str_contains($e->getMessage(), 'could not connect')
                    || str_contains($e->getMessage(), 'Connection refused') || str_contains($e->getMessage(), 'timeout expired')
                    => [503, 'BASE_INJOIGNABLE', 'La base de données ne répond pas pour le moment. Réessayez dans un instant.', null],
                default => self::panne($e),
            };
        }

        if ($e instanceof HttpExceptionInterface) {
            return [$e->getStatusCode(), 'ERREUR_HTTP', $e->getMessage() ?: 'Requête refusée.', null];
        }

        return self::panne($e);
    }

    /**
     * Le détail technique d'une panne (type d'erreur, message, fichier) est montré aux administrateurs (droit de consulter le
     * journal d'audit) pour qu'ils puissent agir sans aller lire les journaux du serveur ; jamais aux autres utilisateurs.
     */
    private static function voitLeDetail(Request $request): bool
    {
        try {
            $connecte = $request->attributes->get('connecte');

            return $connecte !== null && $connecte->droits()->a('admin.journal.consulter');
        } catch (Throwable) {
            return false;
        }
    }

    private static function detailTechnique(Throwable $e): array
    {
        $racine = base_path().DIRECTORY_SEPARATOR;

        return ['exception' => class_basename($e), 'message' => mb_substr($e->getMessage(), 0, 500),
            'fichier' => str_replace($racine, '', $e->getFile()).':'.$e->getLine()];
    }

    /** Erreur imprévue : jamais de détail technique pour les utilisateurs (sauf administrateurs, voir voitLeDetail). */
    private static function panne(Throwable $e): array
    {
        $details = config('app.debug') ? ['exception' => $e::class, 'message' => $e->getMessage()] : null;

        return [500, 'ERREUR_INTERNE', "Une erreur inattendue s'est produite. Si elle se répète, transmettez l'identifiant de requête à l'administrateur.", $details];
    }
}
