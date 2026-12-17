<?php

namespace App\Modules\Catalogue\Http\Controllers;

use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * POST /v1/catalogue/articles/classer {ids: [...], type_article} : change le type de plusieurs articles d'un coup
 * (classer les outils en « Outillage » pour qu'ils se prêtent). Chaque changement est tracé au journal.
 */
class ClasserArticlesController
{
    public function __invoke(Request $request, Journal $journal): JsonResponse
    {
        $d = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:500'],
            'ids.*' => ['uuid'],
            'type_article' => ['required', 'in:CONSOMMABLE,EQUIPEMENT,OUTILLAGE,PIECE_VEHICULE'],
        ]);
        $c = Connecte::depuis($request);

        $n = DB::transaction(function () use ($d, $c, $journal) {
            $avant = DB::table('catalogue.articles')->whereIn('id', $d['ids'])->where('type_article', '<>', $d['type_article'])
                ->lockForUpdate()->get(['id', 'reference', 'type_article']);
            foreach ($avant as $a) {
                DB::table('catalogue.articles')->where('id', $a->id)->update(['type_article' => $d['type_article'], 'modifie_le' => now()]);
                $journal->ecrire($c->id(), 'MODIFICATION', 'article', $a->id, ['type_article' => $a->type_article],
                    ['type_article' => $d['type_article']]);
            }

            return $avant->count();
        });

        return response()->json(['modifies' => $n]);
    }
}
