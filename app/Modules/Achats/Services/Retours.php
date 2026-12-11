<?php

namespace App\Modules\Achats\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Equipements\Services\Garanties;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Emplacements;
use App\Modules\Stock\Services\Mouvements;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Retours fournisseur (RF) : du matériel non conforme, abîmé, livré par erreur ou sous garantie repart chez le fournisseur.
 * Le retour crée un bon de sortie « Retour au fournisseur » (il peut prendre du matériel en quarantaine).
 * Il reste « en attente » jusqu'à son règlement :
 *  - avoir ou sans suite : on note la référence (et le montant de l'avoir) ;
 *  - remplacement ou réparation : le matériel revient, avec un bon d'entrée au même coût que ce qui était parti.
 */
class Retours
{
    public const MOTIFS = ['NON_CONFORME' => 'Non conforme à la commande', 'ENDOMMAGE' => 'Endommagé',
        'ERREUR_LIVRAISON' => 'Erreur de livraison', 'GARANTIE' => 'Sous garantie (panne)', 'AUTRE' => 'Autre motif'];

    public const REGLEMENTS = ['AVOIR' => 'Avoir', 'REMPLACEMENT' => 'Remplacement', 'REPARATION' => 'Réparation', 'SANS_SUITE' => 'Sans suite'];

    public function __construct(private readonly Journal $journal, private readonly Mouvements $mouvements,
                                private readonly Consultation $consultation) {}

    /** $d : site_id, fournisseur_id, commande_id, motif, description, date_retour, ignorer_reservations, lignes (comme un bon de sortie) */
    public function creer(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('achats.retours.saisir', $siteId);
        $site = Emplacements::siteActif($siteId);
        $f = DB::table('achats.fournisseurs')->where('id', $d['fournisseur_id'])->first() ?? throw ErreurMetier::introuvable('Fournisseur introuvable.');
        $commande = null;
        if ($d['commande_id'] ?? null) {
            $commande = DB::table('achats.commandes')->where('id', $d['commande_id'])->first();
            if ($commande === null || $commande->fournisseur_id !== $f->id || $commande->site_id !== $site->id) {
                throw ErreurMetier::regle('COMMANDE_INVALIDE', 'Le bon de commande cité doit être de ce fournisseur et de ce site.');
            }
        }

        // Retour « sous garantie » : chaque appareil doit l'être encore (sauf accord écrit du fournisseur : forcer_garantie)
        if ($d['motif'] === 'GARANTIE' && ! ($d['forcer_garantie'] ?? false)) {
            $hors = [];
            foreach ($d['lignes'] as $l) {
                foreach ($l['series'] ?? [] as $numero) {
                    if (! Garanties::etat($l['article_id'], $numero)['sous_garantie']) {
                        $hors[] = $numero;
                    }
                }
            }
            if ($hors !== []) {
                throw ErreurMetier::regle('HORS_GARANTIE', 'Ces appareils ne sont plus (ou pas) sous garantie : '.implode(', ', $hors)
                    .'. Si le fournisseur accepte quand même, cochez « forcer la garantie ».', ['series' => $hors]);
            }
        }

        return DB::transaction(function () use ($c, $d, $site, $f, $commande) {
            $id = (string) Str::uuid();
            $numero = Numeros::prochain('RF', $site);
            $bs = $this->mouvements->saisirSortie($c, [
                'site_id' => $site->id, 'nature' => 'RETOUR_FOURNISSEUR', 'date_piece' => $d['date_retour'] ?? null,
                'fournisseur' => $f->nom, 'beneficiaire' => $f->nom, 'reference_externe' => $numero,
                'projet' => $commande?->numero, 'commentaire' => trim(self::MOTIFS[$d['motif']].'. '.($d['description'] ?? '')),
                'confirmer_doublon' => true, 'ignorer_reservations' => (bool) ($d['ignorer_reservations'] ?? false),
                'lignes' => $d['lignes'],
            ]);
            DB::table('achats.retours')->insert([
                'id' => $id, 'numero' => $numero, 'site_id' => $site->id, 'fournisseur_id' => $f->id, 'commande_id' => $commande?->id,
                'motif' => $d['motif'], 'description' => Texte::nettoyer($d['description'] ?? null),
                'date_retour' => substr((string) $bs->date_piece, 0, 10), 'piece_sortie_id' => $bs->id, 'statut' => 'EN_ATTENTE',
                'saisi_par' => $c->id(),
            ]);
            $this->journal->ecrire($c->id(), 'CREATION', 'retour', $id,
                apres: ['numero' => $numero, 'fournisseur' => $f->code, 'bon_sortie' => $bs->numero, 'motif' => $d['motif']]);

            return $id;
        });
    }

    /** Avoir reçu, ou retour sans suite. */
    public function regler(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $r = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.retours.saisir', $r->site_id);
            if (! in_array($d['reglement'], ['AVOIR', 'SANS_SUITE'], true)) {
                throw ErreurMetier::regle('REGLEMENT_INVALIDE', 'Un remplacement ou une réparation se règle en réceptionnant le matériel qui revient.');
            }
            if ($d['reglement'] === 'AVOIR' && (($d['reference'] ?? null) === null || trim($d['reference']) === '')) {
                throw ErreurMetier::regle('REFERENCE_OBLIGATOIRE', 'Indiquez le numéro de l\'avoir du fournisseur.');
            }
            DB::table('achats.retours')->where('id', $id)->update(['statut' => 'REGLE', 'reglement' => $d['reglement'],
                'reference_reglement' => Texte::nettoyer($d['reference'] ?? null),
                'montant_avoir' => $d['reglement'] === 'AVOIR' ? ($d['montant'] ?? null) : null,
                'commentaire_reglement' => Texte::nettoyer($d['commentaire'] ?? null), 'regle_par' => $c->id(), 'regle_le' => now(),
                'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'REGLEMENT', 'retour', $id, apres: ['numero' => $r->numero, 'reglement' => $d['reglement'],
                'reference' => $d['reference'] ?? null, 'montant' => $d['montant'] ?? null]);
        });
    }

    /**
     * Le matériel revient (remplacé ou réparé) : bon d'entrée « réception fournisseur » qui cite le retour.
     * Chaque article revient au coût auquel il était parti : la valeur du stock ne bouge pas.
     * $d : reglement (REMPLACEMENT | REPARATION), numero_bl, commentaire, lignes (comme un bon d'entrée, sans prix).
     */
    public function recevoir(Connecte $c, string $id, array $d): string
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $r = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.retours.saisir', $r->site_id);
            if (! in_array($d['reglement'], ['REMPLACEMENT', 'REPARATION'], true)) {
                throw ErreurMetier::regle('REGLEMENT_INVALIDE', 'Réception d\'un remplacement ou d\'une réparation seulement.');
            }
            $sortie = DB::table('stock.pieces')->where('id', $r->piece_sortie_id)->first();
            if ($sortie->statut !== 'VALIDE') {
                throw ErreurMetier::regle('RETOUR_ANNULE', "Le bon de sortie {$sortie->numero} de ce retour a été annulé : "
                    .'le matériel n\'est jamais parti. Réglez le retour « sans suite ».');
            }
            $couts = DB::table('stock.mouvements')->where('piece_id', $sortie->id)->groupBy('article_id')
                ->selectRaw('article_id, sum(valeur) / nullif(sum(quantite), 0) as cout')->pluck('cout', 'article_id');
            $partis = $couts->keys()->all();
            $lignes = array_map(function ($l) use ($couts, $partis) {
                if (! in_array(strtolower($l['article_id']), $partis, true)) {
                    throw ErreurMetier::regle('ARTICLE_NON_RETOURNE', 'Seuls les articles renvoyés au fournisseur peuvent revenir par ce retour.',
                        ['article_id' => $l['article_id']]);
                }
                $cout = $couts[strtolower($l['article_id'])];

                return [...$l, 'prix_unitaire' => $cout === null ? null : abs((float) $cout)];
            }, $d['lignes']);
            $f = DB::table('achats.fournisseurs')->where('id', $r->fournisseur_id)->first();
            $be = $this->mouvements->saisirEntree($c, [
                'site_id' => $r->site_id, 'nature' => 'RECEPTION_FOURNISSEUR', 'date_piece' => $d['date_reception'] ?? null,
                'fournisseur' => $f->nom, 'numero_bl' => Texte::nettoyer($d['numero_bl'] ?? null), 'reference_externe' => $r->numero,
                'commentaire' => self::REGLEMENTS[$d['reglement']].' — retour '.$r->numero.($d['commentaire'] ?? null ? ' — '.$d['commentaire'] : ''),
                'confirmer_doublon' => true, 'lignes' => $lignes,
            ]);
            DB::table('achats.retours')->where('id', $id)->update(['statut' => 'REGLE', 'reglement' => $d['reglement'],
                'reference_reglement' => Texte::nettoyer($d['numero_bl'] ?? null), 'piece_entree_id' => $be->id,
                'commentaire_reglement' => Texte::nettoyer($d['commentaire'] ?? null), 'regle_par' => $c->id(), 'regle_le' => now(),
                'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'REGLEMENT', 'retour', $id,
                apres: ['numero' => $r->numero, 'reglement' => $d['reglement'], 'bon_entree' => $be->numero]);

            return $be->id;
        });
    }

    // ------------------------------------------------------------------ lecture

    private function verrouiller(Connecte $c, string $id): object
    {
        $r = DB::table('achats.retours')->where('id', $id)->lockForUpdate()->first();
        if ($r === null || ! $c->droits()->aSurSite('achats.consulter', $r->site_id)) {
            throw ErreurMetier::introuvable('Retour introuvable.');
        }
        if ($r->statut !== 'EN_ATTENTE') {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "Le retour {$r->numero} est déjà réglé.", ['statut' => $r->statut]);
        }

        return $r;
    }

    private static function requete(): Builder
    {
        return DB::table('achats.retours as r')
            ->join('socle.sites as si', 'si.id', '=', 'r.site_id')
            ->join('achats.fournisseurs as f', 'f.id', '=', 'r.fournisseur_id')
            ->join('stock.pieces as ps', 'ps.id', '=', 'r.piece_sortie_id')
            ->leftJoin('stock.pieces as pe', 'pe.id', '=', 'r.piece_entree_id')
            ->leftJoin('achats.commandes as c', 'c.id', '=', 'r.commande_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'r.saisi_par')
            ->select('r.*', 'si.code as site', 'f.nom as fournisseur', 'f.code as fournisseur_code', 'ps.numero as bon_sortie',
                'ps.statut as statut_bon_sortie', 'pe.numero as bon_entree', 'c.numero as commande', 'u.nom_complet as saisi_par_nom');
    }

    /** ?site_id=&fournisseur_id=&statut= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'achats.consulter', 'r.site_id');
        foreach (['site_id', 'fournisseur_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("r.{$champ}", $v);
            }
        }

        return $q->orderByRaw("case when r.statut = 'EN_ATTENTE' then 0 else 1 end")->orderByDesc('r.date_retour')->orderByDesc('r.numero');
    }

    public static function resume(object $r): array
    {
        return [
            'id' => $r->id, 'numero' => $r->numero, 'site_id' => $r->site_id, 'site' => $r->site,
            'fournisseur_id' => $r->fournisseur_id, 'fournisseur' => $r->fournisseur, 'fournisseur_code' => $r->fournisseur_code,
            'commande_id' => $r->commande_id, 'commande' => $r->commande, 'motif' => $r->motif, 'libelle_motif' => self::MOTIFS[$r->motif],
            'date_retour' => substr($r->date_retour, 0, 10), 'statut' => $r->statut,
            'jours_en_attente' => $r->statut === 'EN_ATTENTE' ? (int) Carbon::parse(substr($r->date_retour, 0, 10))->diffInDays(Dates::aujourdhui()) : null,
            'reglement' => $r->reglement, 'libelle_reglement' => $r->reglement ? self::REGLEMENTS[$r->reglement] : null,
            'reference_reglement' => $r->reference_reglement,
            'montant_avoir' => $r->montant_avoir === null ? null : round((float) $r->montant_avoir, 2),
            'piece_sortie_id' => $r->piece_sortie_id, 'bon_sortie' => $r->bon_sortie, 'bon_sortie_annule' => $r->statut_bon_sortie === 'ANNULE',
            'piece_entree_id' => $r->piece_entree_id, 'bon_entree' => $r->bon_entree, 'saisi_par' => $r->saisi_par_nom,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $r = self::requete()->where('r.id', $id)->first();
        if ($r === null || ! $c->droits()->aSurSite('achats.consulter', $r->site_id)) {
            throw ErreurMetier::introuvable('Retour introuvable.');
        }
        $bon = $this->consultation->bon($c, $r->piece_sortie_id, verifierDroits: false);

        return [...self::resume($r), 'description' => $r->description, 'commentaire_reglement' => $r->commentaire_reglement,
            'regle_le' => $r->regle_le ? Carbon::parse($r->regle_le)->toIso8601String() : null,
            'lignes' => array_map(fn ($l) => array_intersect_key($l, array_flip(['article_id', 'reference', 'designation', 'unite',
                'emplacement', 'quantite', 'lot', 'series', 'cout_unitaire', 'valeur'])), $bon['lignes']),
            'historique' => Consultation::historique('retour', $id)];
    }
}
