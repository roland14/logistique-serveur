<?php

namespace App\Modules\Socle\Http\Controllers;

use App\Commun\Http\Pagination;
use App\Modules\Socle\Http\Resources\JournalResource;
use App\Modules\Socle\Models\JournalAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /v1/admin/journal : du plus récent au plus ancien (permission admin.journal.consulter). */
class JournalController
{
    public function __invoke(Request $request): JsonResponse
    {
        $requete = JournalAudit::with('utilisateur')->orderByDesc('id');
        foreach (['entite', 'entite_id', 'utilisateur_id'] as $filtre) {
            if ($v = $request->query($filtre)) {
                $requete->where($filtre, $v);
            }
        }
        if ($action = $request->query('action')) {
            $requete->where('action', mb_strtoupper($action));
        }

        return Pagination::reponse($requete, $request, fn (JournalAudit $j) => (new JournalResource($j))->resolve());
    }
}
