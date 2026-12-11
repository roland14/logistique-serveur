<?php

namespace App\Modules\AchatsSuivi\Http\Controllers;

use App\Modules\AchatsSuivi\Services\SuiviAchats;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SuiviAchatsController
{
    public function __construct(private readonly SuiviAchats $suivi) {}

    /** ?article_id= ou ?article_ids=a,b,c ; &site_id= facultatif */
    public function enCommande(Request $request): JsonResponse
    {
        $d = $request->validate([
            'article_id' => ['sometimes', 'uuid'],
            'article_ids' => ['sometimes', 'string', 'max:20000'],
            'site_id' => ['sometimes', 'nullable', 'uuid'],
        ]);
        $ids = array_filter([...($d['article_id'] ?? null ? [$d['article_id']] : []), ...explode(',', $d['article_ids'] ?? '')],
            fn ($x) => preg_match('/^[0-9a-fA-F-]{36}$/', trim($x)) === 1);

        return response()->json($this->suivi->enCommande(Connecte::depuis($request), array_map('trim', array_slice($ids, 0, 300)),
            $d['site_id'] ?? null));
    }

    public function proposition(Request $request): JsonResponse
    {
        $d = $request->validate(['site_id' => ['required', 'uuid']]);

        return response()->json($this->suivi->propositionDemande(Connecte::depuis($request), $d['site_id']));
    }
}
