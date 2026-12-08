<?php

namespace App\Modules\Stock\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/**
 * Audit du stock : vérifie que les données sont cohérentes entre elles.
 *  1. soldes : chaque solde de la table « stocks » est égal à la somme des mouvements (rien n'a été modifié en direct) ;
 *  2. numérotation : pour chaque compteur, le nombre de bons émis est égal au dernier numéro (aucun trou) ;
 *  3. numéros de série : pour un article suivi par série, solde = nombre d'appareils en stock à cet emplacement ;
 *  4. transferts en retard : marchandise en transit depuis plus de N jours (perte possible, réception oubliée).
 * Un rapport sans anomalie est la preuve attendue par un auditeur.
 */
class Controle
{
    private const PERM = 'stock.audit';

    public function rapport(Connecte $c, ?string $siteId, int $joursTransit): array
    {
        $sites = $c->droits()->sites(self::PERM);
        if ($siteId !== null) {
            $siteId = strtolower($siteId);
            if (! $c->droits()->aSurSite(self::PERM, $siteId) || ! DB::table('socle.sites')->where('id', $siteId)->exists()) {
                throw ErreurMetier::introuvable('Site introuvable.');
            }
            $sites = [$siteId];
        }
        [$filtre, $liaisons] = self::filtre($sites);

        $ecarts = DB::select(<<<SQL
            with calcule as (
                select site_id, emplacement_id, article_id, coalesce(lot_id, '00000000-0000-0000-0000-000000000000'::uuid) as lot_id,
                       sum(sens * quantite) as quantite
                  from stock.mouvements group by 1, 2, 3, 4
            ), comparaison as (
                select coalesce(s.site_id, c.site_id) as site_id, coalesce(s.emplacement_id, c.emplacement_id) as emplacement_id,
                       coalesce(s.article_id, c.article_id) as article_id, coalesce(s.lot_id, c.lot_id) as lot_id,
                       coalesce(s.quantite, 0) as solde, coalesce(c.quantite, 0) as calcule
                  from stock.stocks s
                  full join calcule c on c.site_id = s.site_id and c.emplacement_id = s.emplacement_id
                                     and c.article_id = s.article_id and c.lot_id = s.lot_id
            )
            select si.code as site, e.code as emplacement, a.reference, l.numero as lot, x.solde, x.calcule
              from comparaison x
              join socle.sites si on si.id = x.site_id
              join stock.emplacements e on e.id = x.emplacement_id
              join catalogue.articles a on a.id = x.article_id
              left join stock.lots l on l.id = x.lot_id
             where x.solde <> x.calcule {$filtre('x.site_id')}
             order by si.code, a.reference, e.code, l.numero
            SQL, $liaisons);

        // Articles suivis par série : le solde de chaque emplacement doit égaler le nombre d'appareils « en stock » qui s'y trouvent.
        $series = DB::select(<<<SQL
            with soldes as (
                select s.site_id, s.emplacement_id, s.article_id, sum(s.quantite) as quantite
                  from stock.stocks s join catalogue.articles a on a.id = s.article_id and a.mode_suivi = 'SERIE'
                 group by 1, 2, 3
            ), appareils as (
                select site_id, emplacement_id, article_id, count(*) as nombre
                  from stock.series where statut = 'EN_STOCK' group by 1, 2, 3
            ), comparaison as (
                select coalesce(s.site_id, x.site_id) as site_id, coalesce(s.emplacement_id, x.emplacement_id) as emplacement_id,
                       coalesce(s.article_id, x.article_id) as article_id, coalesce(s.quantite, 0) as solde,
                       coalesce(x.nombre, 0) as appareils
                  from soldes s
                  full join appareils x on x.site_id = s.site_id and x.emplacement_id = s.emplacement_id and x.article_id = s.article_id
            )
            select si.code as site, e.code as emplacement, a.reference, c.solde, c.appareils
              from comparaison c
              join socle.sites si on si.id = c.site_id
              join stock.emplacements e on e.id = c.emplacement_id
              join catalogue.articles a on a.id = c.article_id
             where c.solde <> c.appareils {$filtre('c.site_id')}
             order by si.code, a.reference, e.code
            SQL, $liaisons);

        // Numéros émis par compteur : bons (stock.pieces) ou inventaires (INV).
        $trous = DB::select(<<<SQL
            select * from (
                select c.type_piece, si.code as site, c.annee, c.dernier_numero,
                       case when c.type_piece = 'INV'
                            then (select count(*) from stock.inventaires i
                                   where i.site_id = c.site_id and extract(year from i.date_inventaire) = c.annee)
                            else (select count(*) from stock.pieces p
                                   where p.type_piece = c.type_piece and p.site_id = c.site_id and extract(year from p.date_piece) = c.annee)
                       end as bons_emis
                  from stock.compteurs_pieces c
                  join socle.sites si on si.id = c.site_id
                 where true {$filtre('c.site_id')}
            ) x
             where x.bons_emis <> x.dernier_numero
             order by x.site, x.annee, x.type_piece
            SQL, $liaisons);

        // Valorisation : la quantité suivie pour le CUMP doit être égale au stock réel, site par site, article par article.
        $couts = DB::select(<<<SQL
            with reel as (select site_id, article_id, sum(quantite) as quantite from stock.stocks group by 1, 2)
            select si.code as site, a.reference, coalesce(r.quantite, 0) as stock, coalesce(co.quantite, 0) as valorise
              from reel r
              full join stock.couts co on co.site_id = r.site_id and co.article_id = r.article_id
              join socle.sites si on si.id = coalesce(r.site_id, co.site_id)
              join catalogue.articles a on a.id = coalesce(r.article_id, co.article_id)
             where coalesce(r.quantite, 0) <> coalesce(co.quantite, 0) {$filtre('coalesce(r.site_id, co.site_id)')}
             order by si.code, a.reference
            SQL, $liaisons);

        $limite = Dates::aujourdhui()->subDays($joursTransit)->toDateString();
        $retards = DB::select(<<<SQL
            select t.id, t.numero, sd.code as depart, sa.code as arrivee, t.date_expedition
              from stock.transferts t
              join socle.sites sd on sd.id = t.site_depart_id
              join socle.sites sa on sa.id = t.site_arrivee_id
             where t.statut = 'EN_TRANSIT' and t.date_expedition < ?
               {$filtre('t.site_depart_id', 't.site_arrivee_id')}
             order by t.date_expedition
            SQL, [$limite, ...$liaisons, ...($sites === '*' ? [] : $liaisons)]);

        $nbSoldes = DB::table('stock.stocks')->when($sites !== '*', fn ($q) => $q->whereIn('site_id', $sites))->count();

        return [
            'conforme' => $ecarts === [] && $trous === [] && $series === [] && $couts === [],
            'genere_le' => now()->toIso8601String(),
            'soldes' => [
                'verifies' => $nbSoldes,
                'ecarts' => array_map(fn ($r) => [
                    'site' => $r->site, 'emplacement' => $r->emplacement, 'reference' => $r->reference, 'lot' => $r->lot,
                    'solde' => Quantites::nombre($r->solde), 'selon_mouvements' => Quantites::nombre($r->calcule),
                ], $ecarts),
            ],
            'series' => [
                'ecarts' => array_map(fn ($r) => [
                    'site' => $r->site, 'emplacement' => $r->emplacement, 'reference' => $r->reference,
                    'solde' => Quantites::nombre($r->solde), 'appareils_en_stock' => (int) $r->appareils,
                ], $series),
            ],
            'valorisation' => [
                'ecarts' => array_map(fn ($r) => ['site' => $r->site, 'reference' => $r->reference,
                    'stock' => Quantites::nombre($r->stock), 'quantite_valorisee' => Quantites::nombre($r->valorise)], $couts),
            ],
            'numerotation' => [
                'trous' => array_map(fn ($r) => [
                    'type_piece' => $r->type_piece, 'site' => $r->site, 'annee' => (int) $r->annee,
                    'dernier_numero' => (int) $r->dernier_numero, 'bons_emis' => (int) $r->bons_emis,
                ], $trous),
            ],
            'transferts_en_retard' => [
                'plus_de_jours' => $joursTransit,
                'liste' => array_map(fn ($r) => [
                    'id' => $r->id, 'numero' => $r->numero, 'depart' => $r->depart, 'arrivee' => $r->arrivee,
                    'date_expedition' => substr($r->date_expedition, 0, 10),
                ], $retards),
            ],
        ];
    }

    /**
     * Filtre SQL sur le périmètre : '*' -> aucun filtre ; sinon « and (col in (?, ?…) or col2 in (…)) ».
     *
     * @return array{0: callable(string...): string, 1: array<int, string>}
     */
    private static function filtre(array|string $sites): array
    {
        if ($sites === '*') {
            return [fn (string ...$colonnes) => '', []];
        }
        if ($sites === []) {
            return [fn (string ...$colonnes) => 'and false', []];
        }
        $marques = implode(', ', array_fill(0, count($sites), '?'));

        return [
            fn (string ...$colonnes) => 'and ('.implode(' or ', array_map(fn ($col) => "{$col} in ({$marques})", $colonnes)).')',
            array_values($sites),
        ];
    }
}
