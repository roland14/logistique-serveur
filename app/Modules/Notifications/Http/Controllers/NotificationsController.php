<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Http\Pagination;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** /v1/notifications : chacun ne voit que les siennes. */
class NotificationsController
{
    /** ?non_lues=1&niveau=INFO|ALERTE|URGENT&type=&page=&taille= (les plus récentes d'abord) */
    public function index(Request $request): JsonResponse
    {
        $f = $request->validate([
            'non_lues' => ['nullable', 'boolean'],
            'niveau' => ['nullable', 'in:INFO,ALERTE,URGENT'],
            'type' => ['nullable', 'string', 'max:40'],
        ]);
        $q = DB::table('notifications.notifications as n')->leftJoin('socle.sites as s', 's.id', '=', 'n.site_id')
            ->where('n.utilisateur_id', Connecte::depuis($request)->id())
            ->select('n.*', 's.code as site');
        if ($request->boolean('non_lues')) {
            $q->whereNull('n.lue_le');
        }
        foreach (['niveau', 'type'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("n.{$champ}", strtoupper($v));
            }
        }

        return Pagination::reponse($q->orderByDesc('n.cree_le')->orderBy('n.id'), $request, fn ($n) => self::ressource($n));
    }

    /** Pour la pastille de l'écran : nombre de non lues, dont urgentes. */
    public function compteur(Request $request): JsonResponse
    {
        $r = DB::table('notifications.notifications')->where('utilisateur_id', Connecte::depuis($request)->id())->whereNull('lue_le')
            ->selectRaw("count(*) as non_lues, count(*) filter (where niveau = 'URGENT') as urgentes")->first();

        return response()->json(['non_lues' => (int) $r->non_lues, 'urgentes' => (int) $r->urgentes]);
    }

    public function lue(Request $request, string $notification): JsonResponse
    {
        $moi = Connecte::depuis($request)->id();
        $n = DB::table('notifications.notifications')->where('id', $notification)->where('utilisateur_id', $moi)->first();
        if ($n === null) {
            throw ErreurMetier::introuvable('Notification introuvable.');
        }
        if ($n->lue_le === null) {
            DB::table('notifications.notifications')->where('id', $n->id)->whereNull('lue_le')->update(['lue_le' => now()]);
        }

        return response()->json(self::ressource(DB::table('notifications.notifications as n')
            ->leftJoin('socle.sites as s', 's.id', '=', 'n.site_id')->where('n.id', $n->id)->first(['n.*', 's.code as site'])));
    }

    public function toutLire(Request $request): JsonResponse
    {
        $n = DB::table('notifications.notifications')->where('utilisateur_id', Connecte::depuis($request)->id())->whereNull('lue_le')
            ->update(['lue_le' => now()]);

        return response()->json(['marquees' => $n]);
    }

    private static function ressource(object $n): array
    {
        return [
            'id' => $n->id, 'type' => $n->type, 'niveau' => $n->niveau, 'titre' => $n->titre, 'message' => $n->message,
            'entite' => $n->entite, 'entite_id' => $n->entite_id, 'site_id' => $n->site_id, 'site' => $n->site ?? null,
            'cree_le' => Carbon::parse($n->cree_le)->toIso8601String(),
            'lue' => $n->lue_le !== null,
            'lue_le' => $n->lue_le ? Carbon::parse($n->lue_le)->toIso8601String() : null,
        ];
    }
}
