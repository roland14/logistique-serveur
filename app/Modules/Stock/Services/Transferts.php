<?php

namespace App\Modules\Stock\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Transport\Services\Acheminement;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\LigneTransfert;
use App\Modules\Stock\Models\Piece;
use App\Modules\Stock\Models\Transfert;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Transferts entre sites.
 *  1. Expédition : le site de départ émet un bon BT ; le stock quitte ses emplacements et passe « en transit ».
 *  2. Réception : le site d'arrivée émet un bon BR avec les quantités réellement reçues. Tout écart doit être motivé
 *     (casse, perte, erreur d'expédition…) ; la quantité manquante est perdue, elle ne revient pas au départ.
 *  3. Annulation : possible tant que rien n'est réceptionné ; le stock revient au site de départ.
 */
class Transferts
{
    private const PERM_VOIR = 'stock.consulter';

    public function __construct(private readonly Journal $journal, private readonly Mouvements $mouvements) {}

    // ------------------------------------------------------------------ expédition
    public function expedier(Connecte $c, array $d): Transfert
    {
        $departId = strtolower($d['site_depart_id']);
        $arriveeId = strtolower($d['site_arrivee_id']);
        $c->droits()->exigerSite('stock.transfert.expedier', $departId);
        if ($departId === $arriveeId) {
            throw ErreurMetier::regle('MEME_SITE', "Le site d'arrivée doit être différent du site de départ.");
        }
        $depart = Emplacements::siteActif($departId);
        $arrivee = Emplacements::siteActif($arriveeId);
        $jour = Mouvements::controlerDate($d['date_expedition'] ?? null);
        $transport = Acheminement::controler($d, $jour);

        $lignes = [];
        foreach ($d['lignes'] as $l) {
            $ligne = Mouvements::preparer($l, $depart, entree: false);
            if ($ligne['emplacement']) {
                Mouvements::controlerQuarantaine($ligne['article'], $ligne['emplacement'], 'TRANSFERT_SORTIE');
            }
            $lignes[] = $ligne;
        }
        Reservations::controlerLignes($c, $depart, $lignes, null, (bool) ($d['ignorer_reservations'] ?? false));

        return DB::transaction(function () use ($c, $d, $depart, $arrivee, $jour, $lignes, $transport) {
            $p = Mouvements::nouvellePiece($c, 'BT', $depart, $jour, [
                'nature' => 'TRANSFERT_SORTIE',
                'beneficiaire' => "Transfert vers {$arrivee->code}",
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
            ]);
            $n = 0;
            $parArticleEtLot = [];                     // une ligne de transfert par article et par lot
            $series = [];
            foreach ($lignes as $ligne) {
                foreach (Mouvements::sortir($p, $n, $ligne, $depart, 'TRANSFERT_SORTIE', quarantaineAutorisee: false) as [, $q, $lotId, $ids]) {
                    $cle = $ligne['article']->id.'|'.($lotId ?? '');
                    $parArticleEtLot[$cle] = ($parArticleEtLot[$cle] ?? 0) + $q;
                    array_push($series, ...$ids);
                }
            }
            $t = Transfert::create([
                'numero' => $p->numero,
                'site_depart_id' => $depart->id,
                'site_arrivee_id' => $arrivee->id,
                'statut' => 'EN_TRANSIT',
                'date_expedition' => $jour->toDateString(),
                ...$transport,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'piece_expedition_id' => $p->id,
                'expedie_par' => $c->id(),
            ])->refresh();
            Suivi::changerEtat($series, 'EN_TRANSIT', transfertId: $t->id);
            $i = 0;
            foreach ($parArticleEtLot as $cle => $q) {
                [$articleId, $lotId] = explode('|', $cle);
                LigneTransfert::create(['transfert_id' => $t->id, 'ligne' => ++$i, 'article_id' => $articleId,
                    'lot_id' => $lotId !== '' ? $lotId : null, 'quantite_expediee' => Quantites::versBase($q)]);
            }
            $this->journal->ecrire($c->id(), 'EXPEDITION', 'transfert', $t->id,
                apres: ['numero' => $t->numero, 'depart' => $depart->code, 'arrivee' => $arrivee->code, 'nb_lignes' => $i,
                    'transport' => Acheminement::MODES[$transport['mode_transport']], 'transporteur' => $transport['transporteur'],
                    'numero_suivi' => $transport['numero_suivi']]);

            return $t;
        });
    }

    // ------------------------------------------------------------------ réception
    /**
     * $d['lignes'] (facultatif) : [['ligne_id', 'quantite_recue', 'motif_ecart', 'emplacement_id'], …].
     * Une ligne non citée est considérée comme reçue en totalité, à l'emplacement GENERAL.
     */
    public function receptionner(Connecte $c, string $transfertId, array $d): Transfert
    {
        return DB::transaction(function () use ($c, $transfertId, $d) {
            $t = $this->verrouiller($c, $transfertId);
            $c->droits()->exigerSite('stock.transfert.recevoir', $t->site_arrivee_id);
            self::exigerEnTransit($t);
            $arrivee = Emplacements::siteActif($t->site_arrivee_id);
            $jour = Mouvements::controlerDate($d['date_reception'] ?? null);
            if ($jour->toDateString() < $t->date_expedition->toDateString()) {
                throw ErreurMetier::regle('DATE_RECEPTION', "La date de réception est antérieure à la date d'expédition.");
            }
            $lignes = LigneTransfert::where('transfert_id', $t->id)->orderBy('ligne')->get();
            $saisies = collect($d['lignes'] ?? [])->keyBy(fn ($l) => strtolower($l['ligne_id']));
            $inconnues = $saisies->keys()->diff($lignes->pluck('id'));
            if ($inconnues->isNotEmpty()) {
                throw ErreurMetier::regle('LIGNE_INCONNUE', 'Certaines lignes ne font pas partie de ce transfert.', $inconnues->values()->all());
            }

            $depart = DB::table('socle.sites')->where('id', $t->site_depart_id)->value('code');
            $p = Mouvements::nouvellePiece($c, 'BR', $arrivee, $jour, [
                'nature' => 'TRANSFERT_ENTREE',
                'fournisseur' => "Transfert de {$depart}",
                'reference_externe' => $t->numero,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
            ]);
            $avecEcart = false;
            $n = 0;
            foreach ($lignes as $l) {
                $article = Article::findOrFail($l->article_id);
                $saisie = $saisies->get($l->id);
                $expedie = Quantites::milliemes($l->quantite_expediee);
                $recu = $expedie;
                if ($saisie !== null) {
                    $unite = Unite::findOrFail($article->unite_id);
                    $recu = (float) $saisie['quantite_recue'] == 0.0 ? 0
                        : Quantites::controler($saisie['quantite_recue'], $unite->decimales, $article->reference, $unite->code);
                }
                if ($recu > $expedie) {
                    throw ErreurMetier::regle('RECU_SUPERIEUR', "{$article->reference} : la quantité reçue dépasse la quantité expédiée ("
                        .Quantites::texte($expedie).'). Un surplus se saisit en bon d\'entrée.');
                }

                // Appareils numérotés : ceux qui manquent sont désignés ; les autres arrivent.
                $enRoute = $article->mode_suivi === 'SERIE' ? $this->seriesExpediees($t, $l) : collect();
                $manquants = Suivi::numeros($saisie['series_manquantes'] ?? []);
                $inconnus = array_values(array_diff($manquants, $enRoute->pluck('numero')->all()));
                if ($inconnus !== []) {
                    throw ErreurMetier::regle('SERIE_INCONNUE', "{$article->reference} : numéro(s) qui ne font pas partie de ce transfert : "
                        .implode(', ', $inconnus).'.', $inconnus);
                }
                $arrives = $enRoute->reject(fn ($x) => in_array($x->numero, $manquants, true));
                if ($article->mode_suivi === 'SERIE' && $recu !== $arrives->count() * 1000) {
                    throw ErreurMetier::regle('SERIES_NOMBRE', "{$article->reference} : ".Quantites::texte($recu).' reçu(s) annoncé(s), mais '
                        .$arrives->count().' numéro(s) arrivé(s). Indiquez les numéros manquants.');
                }

                $motif = Texte::nettoyer($saisie['motif_ecart'] ?? null);
                if ($recu < $expedie) {
                    if ($motif === null) {
                        throw ErreurMetier::regle('MOTIF_ECART', "{$article->reference} : ".Quantites::texte($expedie - $recu)
                            .' manquant(s). Indiquez le motif de l\'écart (casse, perte, erreur d\'expédition…).');
                    }
                    $avecEcart = true;
                }
                $e = null;
                if ($recu > 0) {
                    $e = ! empty($saisie['emplacement_id']) ? Emplacements::duSite($saisie['emplacement_id'], $arrivee->id)
                        : Emplacements::general($arrivee->id);
                    // Le matériel arrive à la valeur à laquelle il est parti (coût du bon d'expédition).
                    Mouvements::passerEntree($p, $n, $article->id, $e->id, $recu, $l->lot_id, $arrives->pluck('id')->all(),
                        Valorisation::coutDuBon($t->piece_expedition_id, $article->id, $l->lot_id));
                }
                Suivi::changerEtat($enRoute->filter(fn ($x) => in_array($x->numero, $manquants, true))->pluck('id')->all(),
                    'PERDU', transfertId: $t->id);
                $l->forceFill([
                    'quantite_recue' => Quantites::versBase($recu),
                    'motif_ecart' => $recu < $expedie ? $motif : null,
                    'emplacement_reception_id' => $e?->id,
                ])->save();
            }
            $t->forceFill([
                'statut' => $avecEcart ? 'RECU_AVEC_ECART' : 'RECU',
                'date_reception' => $jour->toDateString(),
                'piece_reception_id' => $p->id,
                'recu_par' => $c->id(),
                'commentaire_reception' => Texte::nettoyer($d['commentaire'] ?? null),
            ])->save();
            $this->journal->ecrire($c->id(), 'RECEPTION', 'transfert', $t->id,
                apres: ['numero' => $t->numero, 'bon_reception' => $p->numero, 'statut' => $t->statut]);

            return $t;
        });
    }

    // ------------------------------------------------------------------ annulation
    public function annuler(Connecte $c, string $transfertId, string $motif): Transfert
    {
        return DB::transaction(function () use ($c, $transfertId, $motif) {
            $t = $this->verrouiller($c, $transfertId);
            $c->droits()->exigerSite('stock.annuler', $t->site_depart_id);
            self::exigerEnTransit($t);
            $this->mouvements->contrePasser($c, Piece::whereKey($t->piece_expedition_id)->lockForUpdate()->firstOrFail(), $motif);
            $t->forceFill(['statut' => 'ANNULE', 'motif_annulation' => $motif])->save();
            $this->journal->ecrire($c->id(), 'ANNULATION', 'transfert', $t->id, apres: ['numero' => $t->numero, 'motif' => $motif]);

            return $t;
        });
    }

    /** Appareils partis avec cette ligne (lus dans les mouvements du bon d'expédition), verrouillés. */
    private function seriesExpediees(Transfert $t, LigneTransfert $l): Collection
    {
        return DB::table('stock.series as x')
            ->join('stock.mouvement_series as ms', 'ms.serie_id', '=', 'x.id')
            ->join('stock.mouvements as m', 'm.id', '=', 'ms.mouvement_id')
            ->where('m.piece_id', $t->piece_expedition_id)->where('m.article_id', $l->article_id)
            ->orderBy('x.numero')->lockForUpdate()->get(['x.id', 'x.numero']);
    }

    private function verrouiller(Connecte $c, string $transfertId): Transfert
    {
        $t = Transfert::whereKey($transfertId)->lockForUpdate()->first();
        if ($t === null || ! self::visible($c, $t->site_depart_id, $t->site_arrivee_id)) {
            throw ErreurMetier::introuvable('Transfert introuvable.');
        }

        return $t;
    }

    private static function exigerEnTransit(Transfert $t): void
    {
        if ($t->statut !== 'EN_TRANSIT') {
            throw ErreurMetier::regle('TRANSFERT_CLOS', "Le transfert {$t->numero} n'est plus en route ("
                .mb_strtolower(Transfert::STATUTS[$t->statut]).').');
        }
    }

    private static function visible(Connecte $c, string $depart, string $arrivee): bool
    {
        return $c->droits()->aSurSite(self::PERM_VOIR, $depart) || $c->droits()->aSurSite(self::PERM_VOIR, $arrivee);
    }

    // ------------------------------------------------------------------ consultation
    private static function requete(): Builder
    {
        return DB::table('stock.transferts as t')
            ->join('socle.sites as sd', 'sd.id', '=', 't.site_depart_id')
            ->join('socle.sites as sa', 'sa.id', '=', 't.site_arrivee_id')
            ->select('t.*', 'sd.code as depart', 'sa.code as arrivee',
                DB::raw('(select count(*) from stock.transfert_lignes l where l.transfert_id = t.id) as nb_lignes'));
    }

    /** ?statut=&site_id=&sens=entrant|sortant&mode_transport=&recherche= (numéro, transporteur, n° de bordereau / LTA) */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $sites = $c->droits()->sites(self::PERM_VOIR);
        if ($sites !== '*') {
            $q->where(fn ($w) => $w->whereIn('t.site_depart_id', $sites)->orWhereIn('t.site_arrivee_id', $sites));
        }
        if ($statut = $f['statut'] ?? null) {
            $q->where('t.statut', $statut);
        }
        if ($mode = $f['mode_transport'] ?? null) {
            $mode === 'EXTERNE' ? $q->where('t.mode_transport', '<>', 'INTERNE') : $q->where('t.mode_transport', $mode);
        }
        if (($r = trim((string) ($f['recherche'] ?? ''))) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('t.numero', 'ilike', $motif)->orWhere('t.transporteur', 'ilike', $motif)
                ->orWhere('t.numero_suivi', 'ilike', $motif));
        }
        if ($site = $f['site_id'] ?? null) {
            $colonnes = match ($f['sens'] ?? null) {
                'entrant' => ['t.site_arrivee_id'],
                'sortant' => ['t.site_depart_id'],
                default => ['t.site_depart_id', 't.site_arrivee_id'],
            };
            $q->where(function ($w) use ($colonnes, $site) {
                foreach ($colonnes as $colonne) {
                    $w->orWhere($colonne, $site);
                }
            });
        }

        return $q->orderByDesc('t.date_expedition')->orderByDesc('t.numero');
    }

    public static function resume(object $t): array
    {
        return [
            'id' => $t->id,
            'numero' => $t->numero,
            'statut' => $t->statut,
            'libelle_statut' => Transfert::STATUTS[$t->statut],
            'site_depart_id' => $t->site_depart_id,
            'depart' => $t->depart,
            'site_arrivee_id' => $t->site_arrivee_id,
            'arrivee' => $t->arrivee,
            'date_expedition' => substr($t->date_expedition, 0, 10),
            'date_reception' => $t->date_reception ? substr($t->date_reception, 0, 10) : null,
            'transporteur' => $t->transporteur,
            'vehicule' => $t->vehicule,
            'chauffeur' => $t->chauffeur,
            ...Acheminement::sortie($t),
            // En transit au-delà de l'arrivée prévue : à relancer auprès du transporteur
            'en_retard' => $t->statut === 'EN_TRANSIT' && $t->arrivee_prevue !== null
                && substr((string) $t->arrivee_prevue, 0, 10) < Dates::aujourdhui()->toDateString(),
            'nb_lignes' => (int) $t->nb_lignes,
        ];
    }

    /** $verifierDroits = false : transfert que l'utilisateur vient d'expédier, de recevoir ou d'annuler. */
    public function detail(Connecte $c, string $transfertId, bool $verifierDroits = true): array
    {
        $t = self::requete()->where('t.id', $transfertId)->first();
        if ($t === null || ($verifierDroits && ! self::visible($c, $t->site_depart_id, $t->site_arrivee_id))) {
            throw ErreurMetier::introuvable('Transfert introuvable.');
        }
        $numero = fn (?string $id) => $id ? DB::table('stock.pieces')->where('id', $id)->value('numero') : null;
        $lignes = DB::table('stock.transfert_lignes as l')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->leftJoin('stock.emplacements as e', 'e.id', '=', 'l.emplacement_reception_id')
            ->where('l.transfert_id', $t->id)->orderBy('l.ligne')
            ->get(['l.id', 'l.ligne', 'l.article_id', 'a.reference', 'a.designation', 'u.code as unite', 'l.quantite_expediee',
                   'l.quantite_recue', 'l.motif_ecart', 'e.code as emplacement_reception'])
            ->map(fn ($l) => [
                ...(array) $l,
                'quantite_expediee' => Quantites::nombre($l->quantite_expediee),
                'quantite_recue' => $l->quantite_recue === null ? null : Quantites::nombre($l->quantite_recue),
                'ecart' => $l->quantite_recue === null ? null
                    : round(Quantites::nombre($l->quantite_expediee) - Quantites::nombre($l->quantite_recue), 3),
            ])->all();

        return [
            ...self::resume($t),
            'commentaire' => $t->commentaire,
            'commentaire_reception' => $t->commentaire_reception,
            'motif_annulation' => $t->motif_annulation,
            'bon_expedition' => $numero($t->piece_expedition_id),
            'bon_reception' => $numero($t->piece_reception_id),
            // Identifiants des bons, pour ouvrir leur fiche ou leur PDF depuis l'application web
            'bon_expedition_id' => $t->piece_expedition_id,
            'bon_reception_id' => $t->piece_reception_id,
            'lignes' => $lignes,
            'historique' => Consultation::historique('transfert', $t->id),
        ];
    }
}
