<?php

namespace App\Modules\Achats\Http\Controllers;

use App\Modules\Referentiels\Services\Codes;
use App\Commun\Http\Pagination;
use App\Modules\Achats\Http\Requests\FournisseurRequest;
use App\Modules\Achats\Models\Fournisseur;
use App\Modules\Achats\Services\Fournisseurs;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/achats/fournisseurs */
class FournisseursController
{
    public function __construct(private readonly Fournisseurs $fournisseurs) {}

    private static function sortie(Fournisseur $f): array
    {
        return $f->only(['id', 'code', 'nom', 'nif', 'telephone', 'email', 'adresse', 'contact', 'delai_jours', 'actif']);
    }

    /** ?recherche=&actif=oui|non|tous&page=&taille= */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate(['recherche' => ['nullable', 'string', 'max:100'], 'actif' => ['nullable', 'in:oui,non,tous']]);

        return Pagination::reponse($this->fournisseurs->lister($f), $request, fn ($x) => self::sortie($x));
    }

    public function show(Fournisseur $fournisseur): JsonResponse
    {
        return response()->json(self::sortie($fournisseur));
    }

    public function store(FournisseurRequest $request): JsonResponse
    {
        $d = $request->validated();
        if (trim((string) ($d['code'] ?? '')) === '') {
            $d['code'] = Codes::proposer('fournisseur', $d['nom']);
        }

        return response()->json(self::sortie($this->fournisseurs->creer(Connecte::depuis($request), $d)), 201);
    }

    public function update(FournisseurRequest $request, Fournisseur $fournisseur): JsonResponse
    {
        return response()->json(self::sortie($this->fournisseurs->modifier(Connecte::depuis($request), $fournisseur, $request->validated())));
    }
}
