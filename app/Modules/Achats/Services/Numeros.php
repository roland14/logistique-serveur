<?php

namespace App\Modules\Achats\Services;

use App\Commun\Dates;
use App\Modules\Socle\Models\Site;
use Illuminate\Support\Facades\DB;

/** Numéros sans trou des documents d'achat : DA (demande d'achat), CF (consultation), RF (retour fournisseur). */
class Numeros
{
    public static function prochain(string $type, Site $site): string
    {
        $jour = Dates::aujourdhui();
        $n = DB::selectOne(
            'insert into achats.compteurs_documents (type_document, site_id, annee, dernier_numero) values (?, ?, ?, 1)
             on conflict (type_document, site_id, annee) do update set dernier_numero = achats.compteurs_documents.dernier_numero + 1
             returning dernier_numero', [$type, $site->id, $jour->year])->dernier_numero;

        return sprintf('%s-%s-%02d-%05d', $type, $site->code, $jour->year % 100, $n);
    }
}
