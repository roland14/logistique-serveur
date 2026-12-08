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

        if ($e instanceof QueryException) {
            // Codes PostgreSQL : 23505 unicité, 23503 clé étrangère, 23514 contrainte de vérification
            return match ($e->getCode()) {
                '23505' => [409, 'DOUBLON', 'Cet enregistrement existe déjà (une valeur unique est déjà utilisée).', null],
                '23503' => [409, 'REFERENCE', "Opération impossible : l'élément est lié à d'autres données.", null],
                '23514' => [400, 'CONTRAINTE', 'Opération refusée par une règle de la base de données.', null],
                default => self::panne($e),
            };
        }

        if ($e instanceof HttpExceptionInterface) {
            return [$e->getStatusCode(), 'ERREUR_HTTP', $e->getMessage() ?: 'Requête refusée.', null];
        }

        return self::panne($e);
    }

    /** Erreur imprévue : on ne montre jamais le détail technique en production. */
    private static function panne(Throwable $e): array
    {
        $details = config('app.debug') ? ['exception' => $e::class, 'message' => $e->getMessage()] : null;

        return [500, 'ERREUR_INTERNE', "Une erreur inattendue s'est produite. Si elle se répète, transmettez l'identifiant de requête à l'administrateur.", $details];
    }
}
