<?php

namespace App\Modules\Accueil\Services;

use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Barre de recherche de l'application web, aussi utilisée par la douchette et l'appareil photo.
 *
 * Ce qui est tapé ou scanné peut être : une référence ou un code-barres d'article, une étiquette de carton (REF*CODE),
 * un numéro de série, un numéro de bon (BE-, BS-, BT-…), de demande, de commande, ou une immatriculation.
 * Si un code correspond exactement à un seul élément, « exact » vaut true : l'écran ouvre directement sa fiche.
 * Chaque famille de résultats n'apparaît que si la personne a le droit de la voir.
 *
 * Toutes les familles sont cherchées en UNE seule requête (union) : la base est loin (Supabase), chaque aller-retour
 * coûte cher ; avant, une recherche en faisait jusqu'à neuf.
 */
final class Recherche
{
    private const PAR_FAMILLE = 6;

    /** Colonnes communes à toutes les familles : source, id, puis six textes libres (a…f) selon la source. */
    private static function colonnes(string $source, string $id, array $champs): array
    {
        $cols = [DB::raw("'{$source}' as source"), DB::raw("{$id}::text as id")];
        foreach (['a', 'b', 'c', 'd', 'e', 'f'] as $i => $nom) {
            $cols[] = DB::raw(($champs[$i] ?? 'null').'::text as '.$nom);
        }

        return $cols;
    }

    /** @return array{q: string, exact: bool, resultats: array<int, array>} */
    public static function executer(Connecte $c, string $saisie, ?string $siteId): array
    {
        $droits = $c->droits();
        $q = trim($saisie);
        // Étiquette de carton « REF*CODE » : on cherche l'article par sa référence
        $code = str_contains($q, '*') ? trim(explode('*', $q, 2)[0]) : $q;
        $codeMaj = mb_strtoupper($code);
        $motif = '%'.addcslashes(Texte::pourRecherche($code), '%_\\').'%';
        $prefixe = addcslashes($codeMaj, '%_\\').'%';
        $contient = '%'.addcslashes($codeMaj, '%_\\').'%';

        /** @var Builder[] $parties */
        $parties = [];

        // ---------------------------------------------------------------- Articles (visibles par tous)
        $parties[] = DB::table('catalogue.articles as a')->where('a.actif', true)
            ->where(fn ($w) => $w->whereRaw('upper(a.reference) = ?', [$codeMaj])->orWhere('a.code_barres', $code)
                ->orWhereIn('a.id', DB::table('catalogue.codes_articles')->whereRaw('upper(code) = ?', [$codeMaj])->select('article_id'))
                ->orWhereIn('a.id', DB::table('catalogue.conditionnements')->where('code_barres', $code)->select('article_id')))
            ->orderBy('a.reference')->limit(2)
            ->select(self::colonnes('article_exact', 'a.id', ['a.reference', 'a.designation']));
        $parties[] = DB::table('catalogue.articles as a')->where('a.actif', true)
            ->where('a.texte_recherche', 'like', $motif)->orderBy('a.reference')->limit(self::PAR_FAMILLE)
            ->select(self::colonnes('article', 'a.id', ['a.reference', 'a.designation']));

        // ---------------------------------------------------------------- Stock : numéros de série, bons, transferts
        // (whereRaw('true') : un groupe vide serait ignoré par Laravel, et « ou tous les sites » disparaîtrait)
        if ($droits->a('stock.consulter')) {
            $parties[] = DB::table('stock.series as s')->join('catalogue.articles as a', 'a.id', '=', 's.article_id')
                ->leftJoin('socle.sites as si', 'si.id', '=', 's.site_id')
                ->whereRaw('upper(s.numero) like ?', [$prefixe])
                ->where(fn ($w) => $w->whereNull('s.site_id')->orWhere(fn ($x) => Perimetre::limiter($x->whereRaw('true'), $droits, 'stock.consulter', 's.site_id', null)))
                ->orderBy('s.numero')->limit(self::PAR_FAMILLE)
                ->select(self::colonnes('serie', 's.id', ['s.numero', 's.statut', 'a.reference', 'a.designation', 'si.code']));

            $parties[] = Perimetre::limiter(DB::table('stock.pieces as p')->join('socle.sites as si', 'si.id', '=', 'p.site_id')
                ->whereRaw('upper(p.numero) like ?', [$contient]), $droits, 'stock.consulter', 'p.site_id', $siteId)
                ->orderByDesc('p.date_piece')->limit(self::PAR_FAMILLE)
                ->select(self::colonnes('bon', 'p.id', ['p.numero', 'p.nature', 'p.statut', 'p.date_piece', 'si.code']));

            $parties[] = Perimetre::limiterDeux(DB::table('stock.transferts as t')
                ->join('socle.sites as d', 'd.id', '=', 't.site_depart_id')->join('socle.sites as r', 'r.id', '=', 't.site_arrivee_id')
                ->whereRaw('upper(t.numero) like ?', [$contient]),
                $droits, 'stock.consulter', 't.site_depart_id', 't.site_arrivee_id', $siteId)
                ->orderByDesc('t.date_expedition')->limit(self::PAR_FAMILLE)
                ->select(self::colonnes('transfert', 't.id', ['t.numero', 't.statut', 'd.code', 'r.code']));
        }

        // ---------------------------------------------------------------- Demandes de matériel
        if ($droits->a('demandes.consulter') || $droits->a('demandes.saisir')) {
            $parties[] = DB::table('demandes.demandes as d')->join('socle.sites as si', 'si.id', '=', 'd.site_id')
                ->whereRaw('upper(d.numero) like ?', [$contient])
                ->where(fn ($w) => $w->where('d.saisie_par', $c->id())
                    ->orWhere(fn ($x) => Perimetre::limiter($x->whereRaw('true'), $droits, 'demandes.consulter', 'd.site_id', $siteId)))
                ->orderByDesc('d.date_demande')->limit(self::PAR_FAMILLE)
                ->select(self::colonnes('demande', 'd.id', ['d.numero', 'd.objet', 'd.statut', 'si.code']));
        }

        // ---------------------------------------------------------------- Achats
        if ($droits->a('achats.consulter')) {
            foreach ([['achats.commandes', 'commande'], ['achats.demandes_achat', 'demande_achat']] as [$table, $type]) {
                $parties[] = Perimetre::limiter(DB::table("{$table} as x")->join('socle.sites as si', 'si.id', '=', 'x.site_id')
                    ->whereRaw('upper(x.numero) like ?', [$contient]), $droits, 'achats.consulter', 'x.site_id', $siteId)
                    ->orderByDesc('x.numero')->limit(self::PAR_FAMILLE)
                    ->select(self::colonnes($type, 'x.id', ['x.numero', 'x.objet', 'x.statut', 'si.code']));
            }
        }

        // ---------------------------------------------------------------- Véhicules (immatriculation sans espaces ni tirets)
        $immat = preg_replace('/[^A-Z0-9]/', '', $codeMaj);
        if ($droits->a('parc.consulter') && strlen($immat) >= 2) {
            $parties[] = Perimetre::limiter(DB::table('parc.vehicules as v')->join('socle.sites as si', 'si.id', '=', 'v.site_id')
                ->whereRaw("regexp_replace(upper(v.immatriculation), '[^A-Z0-9]', '', 'g') like ?", ['%'.$immat.'%']),
                $droits, 'parc.consulter', 'v.site_id', $siteId)
                ->orderBy('v.immatriculation')->limit(self::PAR_FAMILLE)
                ->select(self::colonnes('vehicule', 'v.id', ['v.immatriculation', 'v.marque', 'v.modele', 'v.statut', 'si.code']));
        }

        // Une seule requête pour tout
        $requete = array_shift($parties);
        foreach ($parties as $p) {
            $requete->unionAll($p);
        }
        $lignes = collect($requete->get())->groupBy('source');

        $resultats = [];
        $exacts = [];
        $ajouter = function (array $r, bool $exact) use (&$resultats, &$exacts) {
            $resultats[] = $r;
            if ($exact) {
                $exacts[] = count($resultats) - 1;
            }
        };

        $exactsArticles = $lignes->get('article_exact', collect());
        $articles = $exactsArticles->isNotEmpty() ? $exactsArticles : $lignes->get('article', collect());
        foreach ($articles as $a) {
            $ajouter(['type' => 'article', 'id' => $a->id, 'titre' => $a->a, 'detail' => $a->b, 'lien' => "/articles/{$a->id}"],
                $exactsArticles->count() === 1);
        }
        $series = $lignes->get('serie', collect());
        foreach ($series as $s) {
            $ajouter(['type' => 'serie', 'id' => $s->id, 'titre' => "N° de série {$s->a}",
                'detail' => "{$s->c} {$s->d} — ".self::statutSerie($s->b).($s->e ? " ({$s->e})" : ''),
                'lien' => '/stock/series/'.rawurlencode($s->a)], mb_strtoupper($s->a) === $codeMaj && $series->count() === 1);
        }
        foreach ($lignes->get('bon', collect()) as $p) {
            $ajouter(['type' => 'bon', 'id' => $p->id, 'titre' => "Bon {$p->a}",
                'detail' => self::libelle($p->b).' du '.self::date($p->d)." ({$p->e})".($p->c === 'ANNULE' ? ' — annulé' : ''),
                'lien' => "/stock/bons/{$p->id}"], mb_strtoupper($p->a) === $codeMaj);
        }
        foreach ($lignes->get('transfert', collect()) as $t) {
            $ajouter(['type' => 'transfert', 'id' => $t->id, 'titre' => "Transfert {$t->a}",
                'detail' => "{$t->c} → {$t->d} — ".self::libelle($t->b), 'lien' => "/stock/transferts/{$t->id}"], mb_strtoupper($t->a) === $codeMaj);
        }
        foreach ($lignes->get('demande', collect()) as $d) {
            $ajouter(['type' => 'demande', 'id' => $d->id, 'titre' => "Demande {$d->a}",
                'detail' => "{$d->b} — ".self::libelle($d->c)." ({$d->d})", 'lien' => "/demandes/{$d->id}"], mb_strtoupper($d->a) === $codeMaj);
        }
        foreach ([['commande', 'Bon de commande', '/achats/commandes/'], ['demande_achat', "Demande d'achat", '/achats/demandes/']] as [$type, $nom, $lien]) {
            foreach ($lignes->get($type, collect()) as $l) {
                $ajouter(['type' => $type, 'id' => $l->id, 'titre' => "{$nom} {$l->a}",
                    'detail' => "{$l->b} — ".self::libelle($l->c)." ({$l->d})", 'lien' => $lien.$l->id], mb_strtoupper($l->a) === $codeMaj);
            }
        }
        $vehicules = $lignes->get('vehicule', collect());
        foreach ($vehicules as $v) {
            $ajouter(['type' => 'vehicule', 'id' => $v->id, 'titre' => $v->a,
                'detail' => trim("{$v->b} {$v->c}").' — '.self::libelle($v->d)." ({$v->e})", 'lien' => "/parc/vehicules/{$v->id}"],
                preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($v->a)) === $immat && $vehicules->count() === 1);
        }

        // Un seul élément correspond exactement : c'est lui qu'on ouvre (cas du scan). On le met en tête.
        $exact = count($exacts) === 1;
        if ($exact) {
            $trouve = $resultats[$exacts[0]];
            array_splice($resultats, $exacts[0], 1);
            array_unshift($resultats, $trouve);
        }

        return ['q' => $q, 'exact' => $exact, 'resultats' => $resultats];
    }

    private static function libelle(?string $code): string
    {
        return ucfirst(mb_strtolower(str_replace('_', ' ', (string) $code)));
    }

    private static function statutSerie(?string $statut): string
    {
        return match ($statut) {
            'EN_STOCK' => 'en stock', 'EN_TRANSIT' => 'en transit', 'SORTI' => 'sorti', 'REBUT' => 'au rebut',
            'PERDU' => 'perdu', default => 'hors stock',
        };
    }

    private static function date(?string $d): string
    {
        return implode('/', array_reverse(explode('-', substr((string) $d, 0, 10))));
    }
}
