<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Modules\Socle\Http\Requests\ChangementMotDePasseRequest;
use App\Modules\Socle\Http\Requests\ConnexionRequest;
use App\Modules\Socle\Http\Requests\RenouvellementRequest;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Authentification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** /v1/auth/... : connexion, renouvellement, déconnexion, changement de mot de passe. */
class AuthController
{
    public function __construct(private readonly Authentification $auth) {}

    public function connexion(ConnexionRequest $request): JsonResponse
    {
        return $this->paire($this->auth->connecter((string) $request->input('identifiant'), (string) $request->input('mot_de_passe'),
            $request->ip(), $request->userAgent()));
    }

    public function renouveler(RenouvellementRequest $request): JsonResponse
    {
        return $this->paire($this->auth->renouveler((string) $request->input('jeton_renouvellement'), $request->ip(), $request->userAgent()));
    }

    public function deconnexion(RenouvellementRequest $request): Response
    {
        $this->auth->deconnecter((string) $request->input('jeton_renouvellement'));

        return response()->noContent();
    }

    public function deconnexionPartout(Request $request): Response
    {
        $this->auth->deconnecterPartout(Connecte::depuis($request));

        return response()->noContent();
    }

    public function motDePasse(ChangementMotDePasseRequest $request): JsonResponse
    {
        return $this->paire($this->auth->changerMotDePasse(Connecte::depuis($request), (string) $request->input('ancien_mot_de_passe'),
            (string) $request->input('nouveau_mot_de_passe'), $request->ip(), $request->userAgent()));
    }

    private function paire(array $p): JsonResponse
    {
        unset($p['session']);

        return response()->json($p);
    }
}
