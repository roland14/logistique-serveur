<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Referentiels\Services\Codes;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;
use App\Modules\Catalogue\Http\Requests\FamilleRequest;
use App\Modules\Catalogue\Models\Famille;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** /v1/catalogue/familles : arbre famille > sous-famille. */
class FamillesController
{
    public function __construct(private readonly Catalogue $catalogue) {}

    /** Arbre des familles, avec le préfixe de chacune et celui des références de ses articles (famille + sous-famille). */
    public function index(Request $request): JsonResponse
    {
        $prefixes = DB::table('catalogue.familles')->pluck('prefixe', 'id');
        $ajouter = function (array $f, ?array $parent = null) use (&$ajouter, $prefixes) {
            $f['prefixe'] = $prefixes[$f['id']] ?: Codes::initiale($f['nom']);
            $f['prefixe_reference'] = ($parent['prefixe'] ?? '').$f['prefixe'];
            $f['sous_familles'] = array_map(fn ($sf) => $ajouter($sf, $f), $f['sous_familles'] ?? []);

            return $f;
        };

        return response()->json(array_map(fn ($f) => $ajouter($f), $this->catalogue->arbreFamilles($request->boolean('actives_seulement', true))));
    }

    public function store(FamilleRequest $request): JsonResponse
    {
        $d = $request->validated();
        $f = DB::transaction(function () use ($request, $d) {
            if (trim((string) ($d['code'] ?? '')) === '') {
                $d['code'] = Codes::proposer('famille', $d['nom'], $d['parent_id'] ?? null);
            }
            $f = $this->catalogue->creerFamille(Connecte::depuis($request), $d);
            $this->prefixe($request, $f, ($d['prefixe'] ?? null) ?: Codes::initiale($d['nom']));

            return $f;
        });

        return response()->json(self::sortie($f->refresh()), 201);
    }

    public function update(FamilleRequest $request, Famille $famille): JsonResponse
    {
        $d = $request->validated();
        $f = DB::transaction(function () use ($request, $famille, $d) {
            $f = $this->catalogue->modifierFamille(Connecte::depuis($request), $famille, $d);
            if (trim((string) ($d['code'] ?? '')) !== '' && Texte::code($d['code']) !== $f->code) {
                $this->changerCode($request, $f, Texte::code($d['code']));
            }
            if (array_key_exists('prefixe', $d)) {
                $this->prefixe($request, $f, $d['prefixe'] ?: Codes::initiale($f->nom));
            }

            return $f;
        });

        return response()->json(self::sortie($f->refresh()));
    }

    /** Le code d'une famille peut changer : les articles y sont liés par identifiant, pas par code. */
    private function changerCode(Request $request, Famille $f, string $code): void
    {
        if (DB::table('catalogue.familles')->where('code', $code)->where('id', '<>', $f->id)->exists()) {
            throw ErreurMetier::conflit("Le code « {$code} » est déjà pris par une autre famille.", 'FAMILLE_EXISTANTE');
        }
        $avant = $f->code;
        DB::table('catalogue.familles')->where('id', $f->id)->update(['code' => $code]);
        app(Journal::class)->ecrire(Connecte::depuis($request)->id(), 'MODIFICATION', 'famille', $f->id, ['code' => $avant], ['code' => $code]);
    }

    private function prefixe(Request $request, Famille $f, string $prefixe): void
    {
        $prefixe = strtoupper($prefixe);
        $avant = DB::table('catalogue.familles')->where('id', $f->id)->value('prefixe');
        if ($avant === $prefixe) {
            return;
        }
        DB::table('catalogue.familles')->where('id', $f->id)->update(['prefixe' => $prefixe]);
        app(Journal::class)->ecrire(Connecte::depuis($request)->id(), 'MODIFICATION', 'famille', $f->id, ['prefixe' => $avant], ['prefixe' => $prefixe]);
    }

    private static function sortie(Famille $f): array
    {
        return ['id' => $f->id, 'code' => $f->code, 'nom' => $f->nom, 'parent_id' => $f->parent_id, 'actif' => $f->actif,
            'prefixe' => $f->prefixe, 'prefixe_reference' => Codes::prefixeReference($f->id)];
    }
}
