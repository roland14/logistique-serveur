<?php

namespace App\Modules\Equipements\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Models\JournalAudit;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Suivi;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Garanties des appareils suivis par numéro de série.
 *
 * Une durée de garantie se règle par article (ex. 24 mois). Chaque fois qu'un bon d'entrée « réception fournisseur »
 * fait entrer des numéros de série de cet article, leur garantie s'ouvre toute seule : du jour de réception à la fin,
 * chez le fournisseur du bon de commande. On peut aussi saisir une garantie à la main (constructeur, extension).
 * Un appareil est « sous garantie » si l'une de ses garanties non annulées court encore.
 */
class Garanties
{
    public const TYPES = ['CONSTRUCTEUR' => 'Constructeur', 'FOURNISSEUR' => 'Fournisseur', 'EXTENSION' => 'Extension'];

    /** Fin de garantie proche : alerte et filtre « bientôt expirée ». */
    public const BIENTOT_JOURS = 30;

    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ durées par article

    public function definirDuree(Connecte $c, string $articleId, ?int $mois, ?string $conditions): void
    {
        $a = DB::table('catalogue.articles')->where('id', $articleId)->first(['id', 'reference', 'mode_suivi'])
            ?? throw ErreurMetier::introuvable('Article introuvable.');
        if ($mois !== null && $a->mode_suivi !== 'SERIE') {
            throw ErreurMetier::regle('ARTICLE_SANS_SERIE', "{$a->reference} n'est pas suivi par numéro de série : sa garantie ne peut pas "
                .'être suivie appareil par appareil.');
        }
        DB::transaction(function () use ($c, $a, $mois, $conditions) {
            if ($mois === null) {
                DB::table('equipements.durees_garantie')->where('article_id', $a->id)->delete();
            } else {
                DB::table('equipements.durees_garantie')->upsert([['article_id' => $a->id, 'mois' => $mois,
                    'conditions' => Texte::nettoyer($conditions), 'modifie_le' => now()]], ['article_id'], ['mois', 'conditions', 'modifie_le']);
            }
            $this->journal->ecrire($c->id(), 'DUREE_GARANTIE', 'article', $a->id, apres: ['mois' => $mois]);
        });
    }

    // ------------------------------------------------------------------ ouverture automatique à la réception

    /** Appelée après chaque écriture du journal (config/modules.php, « apres_journal »). */
    public function apresJournal(JournalAudit $j): void
    {
        if ($j->entite !== 'piece' || $j->action !== 'CREATION' || $j->entite_id === null) {
            return;
        }
        $p = DB::table('stock.pieces')->where('id', $j->entite_id)->first(['id', 'type_piece', 'nature', 'date_piece', 'fournisseur', 'reference_externe']);
        if ($p === null || $p->type_piece !== 'BE' || $p->nature !== 'RECEPTION_FOURNISSEUR') {
            return;
        }
        $appareils = DB::table('stock.mouvements as m')
            ->join('stock.mouvement_series as ms', 'ms.mouvement_id', '=', 'm.id')
            ->join('equipements.durees_garantie as d', 'd.article_id', '=', 'm.article_id')
            ->where('m.piece_id', $p->id)->get(['ms.serie_id', 'd.mois', 'd.conditions']);
        if ($appareils->isEmpty()) {
            return;
        }
        // Le fournisseur : celui du bon de commande cité par le bon d'entrée, sinon celui qui porte ce nom
        $fournisseur = DB::table('achats.commandes')->where('numero', $p->reference_externe)->value('fournisseur_id')
            ?? ($p->fournisseur ? DB::table('achats.fournisseurs')->whereRaw('lower(nom) = lower(?)', [$p->fournisseur])->value('id') : null);
        $debut = Carbon::parse(substr($p->date_piece, 0, 10));
        $lignes = $appareils->map(fn ($a) => ['id' => (string) Str::uuid(), 'serie_id' => $a->serie_id, 'type_garantie' => 'FOURNISSEUR',
            'fournisseur_id' => $fournisseur, 'date_debut' => $debut->toDateString(),
            'date_fin' => $debut->copy()->addMonthsNoOverflow((int) $a->mois)->subDay()->toDateString(), 'conditions' => $a->conditions,
            'origine' => 'RECEPTION', 'piece_id' => $p->id, 'cree_par' => $j->utilisateur_id])->all();
        DB::table('equipements.garanties')->insertOrIgnore($lignes);
    }

    // ------------------------------------------------------------------ saisie à la main

    /** $d : article_id, numero_serie, type_garantie, date_debut, date_fin, fournisseur_id, reference, conditions */
    public function ajouter(Connecte $c, array $d): string
    {
        $serie = self::serie($d['article_id'], $d['numero_serie']) ?? throw ErreurMetier::introuvable('Numéro de série inconnu pour cet article.');
        if ($d['date_fin'] < $d['date_debut']) {
            throw ErreurMetier::regle('DATES_INCOHERENTES', 'La fin de garantie précède son début.');
        }
        if (DB::table('equipements.garanties')->where('serie_id', $serie->id)->where('type_garantie', $d['type_garantie'])
            ->where('date_debut', $d['date_debut'])->exists()) {
            throw ErreurMetier::conflit('Cette garantie est déjà enregistrée.', 'GARANTIE_EXISTANTE');
        }

        return DB::transaction(function () use ($c, $d, $serie) {
            $id = (string) Str::uuid();
            DB::table('equipements.garanties')->insert(['id' => $id, 'serie_id' => $serie->id, 'type_garantie' => $d['type_garantie'],
                'fournisseur_id' => $d['fournisseur_id'] ?? null, 'date_debut' => $d['date_debut'], 'date_fin' => $d['date_fin'],
                'reference' => Texte::nettoyer($d['reference'] ?? null), 'conditions' => Texte::nettoyer($d['conditions'] ?? null),
                'origine' => 'MANUELLE', 'cree_par' => $c->id()]);
            $this->journal->ecrire($c->id(), 'GARANTIE', 'serie', $serie->id, apres: ['numero' => $serie->numero, 'type' => $d['type_garantie'],
                'fin' => $d['date_fin']]);

            return $id;
        });
    }

    public function annuler(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $g = DB::table('equipements.garanties')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Garantie introuvable.');
            if ($g->annulee) {
                throw ErreurMetier::regle('DEJA_ANNULEE', 'Cette garantie est déjà annulée.');
            }
            DB::table('equipements.garanties')->where('id', $id)->update(['annulee' => true, 'motif_annulation' => Texte::nettoyer($motif)]);
            $this->journal->ecrire($c->id(), 'ANNULATION_GARANTIE', 'serie', $g->serie_id, apres: ['garantie' => $id, 'motif' => $motif]);
        });
    }

    // ------------------------------------------------------------------ consultation

    /** État de garantie d'un appareil : sous garantie ou non, jusqu'à quand, chez qui. */
    public static function etat(string $articleId, string $numero): array
    {
        $serie = self::serie($articleId, $numero);
        if ($serie === null) {
            return ['sous_garantie' => false, 'fin' => null, 'jours_restants' => null, 'garanties' => []];
        }

        return self::etatSerie($serie->id);
    }

    public static function etatSerie(string $serieId): array
    {
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $garanties = DB::table('equipements.garanties as g')->leftJoin('achats.fournisseurs as f', 'f.id', '=', 'g.fournisseur_id')
            ->leftJoin('stock.pieces as p', 'p.id', '=', 'g.piece_id')
            ->where('g.serie_id', $serieId)->orderByDesc('g.date_fin')
            ->get(['g.*', 'f.nom as fournisseur', 'p.numero as bon_entree'])
            ->map(fn ($g) => self::sortie($g, $aujourdhui))->all();
        $valides = array_filter($garanties, fn ($g) => ! $g['annulee']);
        $fin = $valides === [] ? null : max(array_column($valides, 'date_fin'));
        $sous = $fin !== null && $fin >= $aujourdhui
            && array_filter($valides, fn ($g) => $g['date_debut'] <= $aujourdhui && $g['date_fin'] >= $aujourdhui) !== [];

        return ['sous_garantie' => $sous, 'fin' => $fin,
            'jours_restants' => $sous ? (int) Dates::aujourdhui()->diffInDays(Carbon::parse($fin)) : null, 'garanties' => $garanties];
    }

    /** ?statut=EN_COURS|BIENTOT|EXPIREE&article_id=&fournisseur_id=&en_service=1 (appareils posés chez un client ou sur un site) */
    public function lister(Connecte $c, array $f): array
    {
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $bientot = Dates::aujourdhui()->addDays(self::BIENTOT_JOURS)->toDateString();
        $q = DB::table('equipements.garanties as g')->join('stock.series as x', 'x.id', '=', 'g.serie_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'x.article_id')
            ->leftJoin('achats.fournisseurs as f', 'f.id', '=', 'g.fournisseur_id')
            ->leftJoin('stock.pieces as p', 'p.id', '=', 'g.piece_id')
            ->leftJoin('equipements.poses as po', fn ($j) => $j->on('po.serie_id', '=', 'x.id')->where('po.statut', 'EN_SERVICE'))
            ->leftJoin('equipements.lieux as l', 'l.id', '=', 'po.lieu_id')
            ->where('g.annulee', false)
            ->select('g.*', 'x.numero', 'x.statut as statut_appareil', 'a.id as article_id', 'a.reference', 'a.designation', 'f.nom as fournisseur',
                'p.numero as bon_entree', 'l.code as lieu', 'l.nom as nom_lieu');
        match ($f['statut'] ?? null) {
            'EN_COURS' => $q->where('g.date_debut', '<=', $aujourdhui)->where('g.date_fin', '>=', $aujourdhui),
            'BIENTOT' => $q->where('g.date_fin', '>=', $aujourdhui)->where('g.date_fin', '<=', $bientot),
            'EXPIREE' => $q->where('g.date_fin', '<', $aujourdhui),
            default => null,
        };
        foreach (['article_id' => 'x.article_id', 'fournisseur_id' => 'g.fournisseur_id'] as $champ => $colonne) {
            if ($v = $f[$champ] ?? null) {
                $q->where($colonne, $v);
            }
        }
        if ($f['en_service'] ?? false) {
            $q->whereNotNull('po.id');
        }

        return $q->orderBy('g.date_fin')->orderBy('x.numero')->limit(2000)->get()->map(fn ($g) => [
            ...self::sortie($g, $aujourdhui), 'numero_serie' => $g->numero, 'article_id' => $g->article_id, 'reference' => $g->reference,
            'designation' => $g->designation, 'statut_appareil' => $g->statut_appareil, 'lieu' => $g->lieu, 'nom_lieu' => $g->nom_lieu,
        ])->all();
    }

    private static function sortie(object $g, string $aujourdhui): array
    {
        $fin = substr($g->date_fin, 0, 10);

        return [
            'id' => $g->id, 'type_garantie' => $g->type_garantie, 'libelle_type' => self::TYPES[$g->type_garantie],
            'fournisseur_id' => $g->fournisseur_id, 'fournisseur' => $g->fournisseur ?? null,
            'date_debut' => substr($g->date_debut, 0, 10), 'date_fin' => $fin, 'reference' => $g->reference, 'conditions' => $g->conditions,
            'origine' => $g->origine, 'bon_entree' => $g->bon_entree ?? null,
            'etat' => $g->annulee ? 'ANNULEE' : ($fin < $aujourdhui ? 'EXPIREE' : (substr($g->date_debut, 0, 10) > $aujourdhui ? 'A_VENIR' : 'EN_COURS')),
            'annulee' => (bool) $g->annulee, 'motif_annulation' => $g->motif_annulation,
        ];
    }

    private static function serie(string $articleId, string $numero): ?object
    {
        return DB::table('stock.series')->where('article_id', $articleId)->where('numero', Suivi::numero($numero))->first(['id', 'numero']);
    }
}
