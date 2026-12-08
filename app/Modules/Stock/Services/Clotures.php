<?php

namespace App\Modules\Stock\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Clôture de période (fin de mois, fin d'exercice) : après clôture, plus aucun mouvement ne peut être daté
 * d'un jour clôturé. Une clôture vaut pour tous les sites ; elle ne s'annule pas.
 *
 * Contrôles avant clôture :
 *  - bloquants : la date doit être passée et postérieure à la dernière clôture ;
 *  - à régler normalement (le responsable peut passer outre, c'est alors tracé) : transferts encore en route,
 *    inventaires en cours, sites avec du stock sans inventaire complet validé dans l'année.
 */
class Clotures
{
    public function __construct(private readonly Journal $journal) {}

    /** @return array{bloquants: array<int, string>, avertissements: array<int, string>} */
    public function controles(Connecte $c, string $jour): array
    {
        $c->droits()->exiger('stock.cloture');
        $bloquants = [];
        if ($jour >= Dates::aujourdhui()->toDateString()) {
            $bloquants[] = 'La date de clôture doit être passée.';
        }
        $derniere = Verrous::derniereCloture();
        if ($derniere !== null && $jour <= $derniere) {
            $bloquants[] = 'La période est déjà clôturée jusqu\'au '.date('d/m/Y', strtotime($derniere)).'.';
        }

        $avertissements = [];
        $enRoute = DB::table('stock.transferts')->where('statut', 'EN_TRANSIT')->where('date_expedition', '<=', $jour)
            ->orderBy('numero')->pluck('numero');
        if ($enRoute->isNotEmpty()) {
            $avertissements[] = 'Transfert(s) encore en route : '.$enRoute->take(10)->implode(', ').($enRoute->count() > 10 ? ' …' : '').'.';
        }
        $ouverts = DB::table('stock.inventaires')->where('statut', 'EN_COURS')->orderBy('numero')->pluck('numero');
        if ($ouverts->isNotEmpty()) {
            $avertissements[] = 'Inventaire(s) en cours : '.$ouverts->implode(', ').'.';
        }
        // Inventaire physique annuel : chaque site actif qui a du stock doit avoir un inventaire complet validé dans l'année.
        $debut = Dates::jour($jour)->subDays(365)->toDateString();
        $sansInventaire = DB::table('socle.sites as si')
            ->where('si.actif', true)
            ->whereExists(fn ($q) => $q->select(DB::raw(1))->from('stock.stocks as s')->whereColumn('s.site_id', 'si.id')->where('s.quantite', '>', 0))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('stock.inventaires as i')->whereColumn('i.site_id', 'si.id')
                ->where('i.type_inventaire', 'COMPLET')->where('i.statut', 'VALIDE')
                ->where('i.date_inventaire', '>', $debut)->where('i.date_inventaire', '<=', $jour))
            ->orderBy('si.code')->pluck('si.code');
        if ($sansInventaire->isNotEmpty()) {
            $avertissements[] = 'Site(s) sans inventaire complet validé dans l\'année : '.$sansInventaire->implode(', ').'.';
        }

        return ['bloquants' => $bloquants, 'avertissements' => $avertissements];
    }

    public function cloturer(Connecte $c, array $d): array
    {
        $jour = $d['date_cloture'];
        $forcer = (bool) ($d['forcer'] ?? false);

        return DB::transaction(function () use ($c, $d, $jour, $forcer) {
            DB::statement('lock table stock.clotures in exclusive mode');     // deux clôtures simultanées : l'une attend l'autre
            ['bloquants' => $bloquants, 'avertissements' => $avertissements] = $this->controles($c, $jour);
            if ($bloquants !== [] || ($avertissements !== [] && ! $forcer)) {
                throw ErreurMetier::regle('CLOTURE_IMPOSSIBLE', 'La clôture n\'est pas possible : '.implode(' ', [...$bloquants, ...$avertissements]),
                    ['bloquants' => $bloquants, 'avertissements' => $avertissements]);
            }
            $id = (string) Str::uuid();
            DB::table('stock.clotures')->insert([
                'id' => $id,
                'date_cloture' => $jour,
                'motif' => Texte::nettoyer($d['motif'] ?? null),
                'controles_forces' => $avertissements ? implode("\n", $avertissements) : null,
                'cloture_par' => $c->id(),
            ]);
            $this->journal->ecrire($c->id(), 'CLOTURE', 'periode', $id,
                apres: ['date_cloture' => $jour, 'controles_forces' => $avertissements]);

            return $this->lister()[0];
        });
    }

    public function lister(): array
    {
        return DB::table('stock.clotures as c')->join('socle.utilisateurs as u', 'u.id', '=', 'c.cloture_par')
            ->orderByDesc('c.date_cloture')
            ->get(['c.id', 'c.date_cloture', 'c.motif', 'c.controles_forces', 'u.nom_complet as cloture_par', 'c.cree_le'])
            ->map(fn ($r) => [
                'id' => $r->id, 'date_cloture' => substr($r->date_cloture, 0, 10), 'motif' => $r->motif,
                'controles_forces' => $r->controles_forces ? explode("\n", $r->controles_forces) : [],
                'cloture_par' => $r->cloture_par,
            ])->all();
    }
}
