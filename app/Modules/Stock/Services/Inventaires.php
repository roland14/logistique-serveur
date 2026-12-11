<?php

namespace App\Modules\Stock\Services;

use App\Modules\Socle\Securite\Droits;
use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Famille;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Inventaire;
use App\Modules\Stock\Models\LigneInventaire;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Inventaires.
 *  1. Ouverture : photo du stock de la zone (site entier, emplacements, famille ou liste d'articles). La zone est gelée.
 *  2. Comptage à l'aveugle : les compteurs saisissent ce qu'ils trouvent sans voir la quantité attendue ;
 *     un article trouvé hors feuille s'ajoute ; un appareil numéroté se compte par son numéro.
 *  3. Validation par une personne qui n'a pas compté : un bon d'ajustement (AJ « INVENTAIRE ») passe les écarts.
 *  Ou annulation : rien ne change, la zone est libérée.
 */
class Inventaires
{
    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ ouverture
    public function ouvrir(Connecte $c, array $d): Inventaire
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('stock.inventaire.gerer', $siteId);
        $site = Emplacements::siteActif($siteId);
        $type = $d['type_inventaire'];
        $emplacements = array_values(array_unique(array_map('strtolower', $d['emplacement_ids'] ?? [])));
        $articles = array_values(array_unique(array_map('strtolower', $d['article_ids'] ?? [])));
        $familleId = $d['famille_id'] ?? null;
        match (true) {
            $type === 'TOURNANT' && $articles === [] => throw ErreurMetier::regle('ARTICLES_OBLIGATOIRES',
                "Un comptage tournant porte sur une liste d'articles : choisissez-les."),
            $type === 'PARTIEL' && $emplacements === [] && $articles === [] && $familleId === null => throw ErreurMetier::regle(
                'PERIMETRE_OBLIGATOIRE', 'Un inventaire partiel porte sur des emplacements, une famille ou des articles.'),
            $type === 'COMPLET' && ($emplacements !== [] || $articles !== [] || $familleId !== null) => throw ErreurMetier::regle(
                'PERIMETRE_COMPLET', 'Un inventaire complet porte sur tout le site : ne choisissez ni emplacement, ni famille, '
                .'ni article (ou choisissez « partiel »).'),
            default => null,
        };
        foreach ($emplacements as $e) {
            Emplacements::duSite($e, $site->id);
        }
        if ($familleId !== null && ! Famille::whereKey($familleId)->exists()) {
            throw ErreurMetier::introuvable('Famille introuvable.');
        }
        foreach ($articles as $a) {
            Article::whereKey($a)->exists() || throw ErreurMetier::regle('ARTICLE_INCONNU', 'Un des articles est introuvable.', ['article_id' => $a]);
        }
        $jour = Mouvements::controlerDate(null);

        return DB::transaction(function () use ($c, $d, $site, $type, $emplacements, $articles, $familleId, $jour) {
            // Deux inventaires en cours ne se chevauchent pas : un complet exclut tout autre inventaire sur le site.
            $ouvert = Inventaire::where('site_id', $site->id)->where('statut', 'EN_COURS')
                ->when($type !== 'COMPLET', fn ($q) => $q->where('type_inventaire', 'COMPLET'))->lockForUpdate()->value('numero');
            if ($ouvert) {
                throw ErreurMetier::conflit("L'inventaire {$ouvert} est déjà en cours sur ce site : validez-le ou annulez-le d'abord.",
                    'INVENTAIRE_DEJA_OUVERT');
            }
            $inv = Inventaire::create([
                'numero' => Mouvements::prochainNumero('INV', $site, $jour),
                'site_id' => $site->id,
                'type_inventaire' => $type,
                'libelle' => Texte::nettoyer($d['libelle'] ?? null),
                'statut' => 'EN_COURS',
                'date_inventaire' => $jour->toDateString(),
                'emplacement_ids' => $emplacements ?: null,
                'article_ids' => $articles ?: null,
                'famille_id' => $familleId,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'cree_par' => $c->id(),
            ])->refresh();

            // Photo du stock : chaque solde positif de la zone devient une ligne à compter.
            $soldes = DB::table('stock.stocks as s')
                ->join('catalogue.articles as a', 'a.id', '=', 's.article_id')
                ->where('s.site_id', $site->id)->where('s.quantite', '>', 0)
                ->when($emplacements !== [], fn ($q) => $q->whereIn('s.emplacement_id', $emplacements))
                ->when($articles !== [], fn ($q) => $q->whereIn('s.article_id', $articles))
                ->when($familleId !== null, fn ($q) => $q->where(fn ($w) => $w->where('a.famille_id', $familleId)
                    ->orWhereIn('a.famille_id', DB::table('catalogue.familles')->where('parent_id', $familleId)->select('id'))))
                ->lock('for update of s')
                ->get(['s.emplacement_id', 's.article_id', 's.lot_id', 's.quantite']);
            $lignes = [];
            foreach ($soldes as $s) {
                $lignes[] = ['emplacement_id' => $s->emplacement_id, 'article_id' => $s->article_id,
                    'lot_id' => $s->lot_id === Suivi::SANS_LOT ? null : $s->lot_id, 'quantite_theorique' => $s->quantite];
            }
            // Comptage tournant : un article choisi mais sans stock est quand même à compter (à l'emplacement GENERAL).
            $avecStock = $soldes->pluck('article_id')->unique()->all();
            foreach (array_diff($articles, $avecStock) as $articleId) {
                if (Article::whereKey($articleId)->value('mode_suivi') !== 'LOT') {     // un lot trouvé s'ajoute avec son numéro
                    $lignes[] = ['emplacement_id' => Emplacements::general($site->id)->id, 'article_id' => $articleId,
                        'lot_id' => null, 'quantite_theorique' => '0'];
                }
            }
            if ($lignes === []) {
                throw ErreurMetier::regle('RIEN_A_COMPTER', 'Aucun stock dans cette zone : rien à compter.');
            }
            foreach ($lignes as $l) {
                LigneInventaire::create(['inventaire_id' => $inv->id, ...$l]);
            }
            $this->journal->ecrire($c->id(), 'OUVERTURE', 'inventaire', $inv->id,
                apres: ['numero' => $inv->numero, 'type' => $type, 'nb_lignes' => count($lignes)]);

            return $inv;
        });
    }

    // ------------------------------------------------------------------ comptage
    /** $d['lignes'] : [['ligne_id', 'quantite_comptee', 'series' => [...], 'commentaire'], …] */
    public function compter(Connecte $c, string $inventaireId, array $d): Inventaire
    {
        return DB::transaction(function () use ($c, $inventaireId, $d) {
            $inv = $this->verrouiller($c, $inventaireId);
            $c->droits()->exigerSite('stock.inventaire.compter', $inv->site_id);
            self::exigerEnCours($inv);
            $lignes = LigneInventaire::where('inventaire_id', $inv->id)->get()->keyBy('id');
            foreach ($d['lignes'] as $saisie) {
                $l = $lignes->get(strtolower($saisie['ligne_id']))
                    ?? throw ErreurMetier::regle('LIGNE_INCONNUE', 'Une ligne ne fait pas partie de cet inventaire.', ['ligne_id' => $saisie['ligne_id']]);
                $a = Article::findOrFail($l->article_id);
                [$q, $series] = self::controlerComptage($a, $saisie['quantite_comptee'], $saisie['series'] ?? []);
                if ($a->mode_suivi === 'LOT' && $l->lot_id === null && $q > 0) {
                    throw ErreurMetier::regle('LOT_OBLIGATOIRE', "{$a->reference} est suivi par lot : ajoutez une ligne avec le lot trouvé.");
                }
                $l->forceFill([
                    'quantite_comptee' => Quantites::versBase($q),
                    'series_comptees' => $series ?: null,
                    'commentaire' => Texte::nettoyer($saisie['commentaire'] ?? null),
                    'compte_par' => $c->id(),
                    'compte_le' => now(),
                ])->save();
            }

            return $inv;
        });
    }

    /** Article trouvé sur place mais absent de la feuille (stock théorique zéro à cet endroit). */
    public function ajouterLigne(Connecte $c, string $inventaireId, array $d): Inventaire
    {
        return DB::transaction(function () use ($c, $inventaireId, $d) {
            $inv = $this->verrouiller($c, $inventaireId);
            $c->droits()->exigerSite('stock.inventaire.compter', $inv->site_id);
            self::exigerEnCours($inv);
            [$a] = Mouvements::controlerArticle($d['article_id']);
            $e = Emplacements::duSite($d['emplacement_id'], $inv->site_id);
            if (($inv->emplacement_ids && ! in_array($e->id, $inv->emplacement_ids, true))
                || ($inv->article_ids && ! in_array($a->id, $inv->article_ids, true))
                || ($inv->famille_id && ! in_array($inv->famille_id, self::familles($a), true))) {
                throw ErreurMetier::regle('HORS_PERIMETRE', 'Cet article ou cet emplacement ne fait pas partie de cet inventaire.');
            }
            $lot = isset($d['lot']) && trim($d['lot']) !== '' ? Suivi::numero($d['lot']) : null;
            if ($a->mode_suivi === 'LOT' && $lot === null) {
                throw ErreurMetier::regle('LOT_OBLIGATOIRE', "{$a->reference} est suivi par lot : indiquez le lot trouvé.");
            }
            if ($a->mode_suivi !== 'LOT' && $lot !== null) {
                throw ErreurMetier::regle('SUIVI_INCOHERENT', "{$a->reference} n'est pas suivi par lot.");
            }
            $lotId = $lot !== null ? Suivi::lotPourEntree($a, $lot, $d['date_peremption'] ?? null) : null;
            $existe = LigneInventaire::where('inventaire_id', $inv->id)->where('emplacement_id', $e->id)->where('article_id', $a->id)
                ->when($lotId, fn ($q) => $q->where('lot_id', $lotId), fn ($q) => $q->whereNull('lot_id'))->exists();
            if ($existe) {
                throw ErreurMetier::conflit('Cette ligne est déjà sur la feuille de comptage : modifiez sa quantité.', 'LIGNE_EXISTANTE');
            }
            [$q, $series] = self::controlerComptage($a, $d['quantite_comptee'], $d['series'] ?? []);
            LigneInventaire::create([
                'inventaire_id' => $inv->id, 'emplacement_id' => $e->id, 'article_id' => $a->id, 'lot_id' => $lotId,
                'quantite_theorique' => '0', 'quantite_comptee' => Quantites::versBase($q), 'series_comptees' => $series ?: null,
                'ajoutee_au_comptage' => true, 'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'compte_par' => $c->id(), 'compte_le' => now(),
            ]);

            return $inv;
        });
    }

    /** Famille de l'article et sa famille parente. */
    private static function familles(Article $a): array
    {
        if ($a->famille_id === null) {
            return [];
        }

        return array_filter([$a->famille_id, Famille::whereKey($a->famille_id)->value('parent_id')]);
    }

    /** @return array{0: int, 1: array<int, string>} [millièmes, numéros de série] */
    private static function controlerComptage(Article $a, string|int|float $quantite, array $series): array
    {
        $unite = Unite::findOrFail($a->unite_id);
        $series = Suivi::numeros($series);
        $q = Quantites::decimales($quantite) > $unite->decimales
            ? throw ErreurMetier::regle('TROP_DE_DECIMALES', "{$a->reference} : {$unite->decimales} décimale(s) au plus pour l'unité {$unite->code}.")
            : Quantites::milliemes($quantite);
        if ($a->mode_suivi === 'SERIE') {
            if ($q % 1000 !== 0 || count($series) !== intdiv($q, 1000)) {
                throw ErreurMetier::regle('SERIES_NOMBRE', "{$a->reference} : ".Quantites::texte($q).' compté(s) mais '.count($series)
                    .' numéro(s) saisi(s). Saisissez le numéro de chaque appareil trouvé.');
            }
            if (count(array_unique($series)) !== count($series)) {
                throw ErreurMetier::regle('SERIES_EN_DOUBLE', "{$a->reference} : un numéro est saisi deux fois.");
            }
        } elseif ($series !== []) {
            throw ErreurMetier::regle('SUIVI_INCOHERENT', "{$a->reference} n'est pas suivi par numéro de série.");
        }

        return [$q, $series];
    }

    // ------------------------------------------------------------------ annulation et validation
    public function annuler(Connecte $c, string $inventaireId, string $motif): Inventaire
    {
        return DB::transaction(function () use ($c, $inventaireId, $motif) {
            $inv = $this->verrouiller($c, $inventaireId);
            $c->droits()->exigerSite('stock.inventaire.gerer', $inv->site_id);
            self::exigerEnCours($inv);
            $inv->forceFill(['statut' => 'ANNULE', 'motif_annulation' => $motif])->save();
            $this->journal->ecrire($c->id(), 'ANNULATION', 'inventaire', $inv->id, apres: ['numero' => $inv->numero, 'motif' => $motif]);

            return $inv;
        });
    }

    public function valider(Connecte $c, string $inventaireId): Inventaire
    {
        return DB::transaction(function () use ($c, $inventaireId) {
            $inv = $this->verrouiller($c, $inventaireId);
            $c->droits()->exigerSite('stock.inventaire.valider', $inv->site_id);
            self::exigerEnCours($inv);
            $lignes = LigneInventaire::where('inventaire_id', $inv->id)->get();
            $nonComptees = $lignes->whereNull('quantite_comptee')->count();
            if ($nonComptees > 0) {
                throw ErreurMetier::regle('LIGNES_NON_COMPTEES', "{$nonComptees} ligne(s) n'ont pas encore été comptées.", ['nb' => $nonComptees]);
            }
            if ($lignes->pluck('compte_par')->contains($c->id())) {
                throw ErreurMetier::interdit('La validation doit être faite par une autre personne que celles qui ont compté.',
                    'VALIDATION_PAR_LE_COMPTEUR');
            }
            $site = Emplacements::siteActif($inv->site_id);
            $jour = Mouvements::controlerDate(null);

            // Écarts, puis deux passes : les retraits d'abord, les ajouts ensuite (un appareil trouvé ailleurs que prévu
            // est ainsi retiré de son ancien emplacement avant d'être compté dans le nouveau).
            $retraits = [];
            $ajouts = [];
            foreach ($lignes as $l) {
                $a = Article::findOrFail($l->article_id);
                if ($a->mode_suivi === 'SERIE') {
                    $theoriques = self::seriesTheoriques($inv->site_id, $l)->pluck('numero')->all();
                    $comptees = $l->series_comptees ?? [];
                    if ($manquantes = array_values(array_diff($theoriques, $comptees))) {
                        $retraits[] = [$l, $a, count($manquantes) * 1000, $manquantes];
                    }
                    if ($enTrop = array_values(array_diff($comptees, $theoriques))) {
                        $ajouts[] = [$l, $a, count($enTrop) * 1000, $enTrop];
                    }
                } else {
                    $ecart = Quantites::milliemes($l->quantite_comptee) - Quantites::milliemes($l->quantite_theorique);
                    if ($ecart < 0) {
                        $retraits[] = [$l, $a, -$ecart, []];
                    } elseif ($ecart > 0) {
                        $ajouts[] = [$l, $a, $ecart, []];
                    }
                }
            }
            $p = null;
            $n = 0;
            if ($retraits !== [] || $ajouts !== []) {
                $p = Mouvements::nouvellePiece($c, 'AJ', $site, $jour, [
                    'nature' => 'INVENTAIRE',
                    'motif' => "Écarts constatés à l'inventaire {$inv->numero}",
                    'reference_externe' => $inv->numero,
                ]);
            }
            foreach ($retraits as [$l, $a, $q, $numeros]) {
                if (! Mouvements::retirerStock($site->id, $l->emplacement_id, $a->id, $q, $l->lot_id)) {
                    throw ErreurMetier::regle('INCOHERENCE', "{$a->reference} : le stock a changé pendant l'inventaire.");
                }
                $ids = $numeros ? DB::table('stock.series')->where('article_id', $a->id)->whereIn('numero', $numeros)->pluck('id')->all() : [];
                $m = Mouvements::ecrireMouvement($p, ++$n, $a->id, $l->emplacement_id, -1, $q, null, $l->lot_id);
                Suivi::lier($m, $ids);
                Suivi::changerEtat($ids, 'PERDU');
            }
            foreach ($ajouts as [$l, $a, $q, $numeros]) {
                $ids = $numeros ? Suivi::seriesPourEntree($a, $numeros, $site->id, $l->emplacement_id) : [];
                Mouvements::passerEntree($p, $n, $a->id, $l->emplacement_id, $q, $l->lot_id, $ids);
            }
            $inv->forceFill(['statut' => 'VALIDE', 'valide_par' => $c->id(), 'valide_le' => now(), 'piece_ajustement_id' => $p?->id])->save();
            $this->journal->ecrire($c->id(), 'VALIDATION', 'inventaire', $inv->id,
                apres: ['numero' => $inv->numero, 'bon_ajustement' => $p?->numero, 'lignes_ajustees' => $n]);

            return $inv;
        });
    }

    private static function seriesTheoriques(string $siteId, LigneInventaire $l): Collection
    {
        return DB::table('stock.series')->where('article_id', $l->article_id)->where('site_id', $siteId)
            ->where('emplacement_id', $l->emplacement_id)->where('statut', 'EN_STOCK')->orderBy('numero')->get(['id', 'numero']);
    }

    private function verrouiller(Connecte $c, string $inventaireId): Inventaire
    {
        $inv = Inventaire::whereKey($inventaireId)->lockForUpdate()->first();
        if ($inv === null || ! ($c->droits()->aSurSite('stock.consulter', $inv->site_id)
                || $c->droits()->aSurSite('stock.inventaire.compter', $inv->site_id))) {
            throw ErreurMetier::introuvable('Inventaire introuvable.');
        }

        return $inv;
    }

    private static function exigerEnCours(Inventaire $inv): void
    {
        if ($inv->statut !== 'EN_COURS') {
            throw ErreurMetier::regle('INVENTAIRE_CLOS', "L'inventaire {$inv->numero} est ".mb_strtolower(Inventaire::STATUTS[$inv->statut]).'.');
        }
    }

    // ------------------------------------------------------------------ consultation
    private static function requete(): Builder
    {
        return DB::table('stock.inventaires as i')
            ->join('socle.sites as si', 'si.id', '=', 'i.site_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'i.cree_par')
            ->select('i.*', 'si.code as site', 'u.nom_complet as auteur',
                DB::raw('(select count(*) from stock.inventaire_lignes l where l.inventaire_id = i.id) as nb_lignes'),
                DB::raw('(select count(*) from stock.inventaire_lignes l where l.inventaire_id = i.id and l.quantite_comptee is not null) as nb_comptees'));
    }

    /** ?site_id=&statut= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        // Ceux qui consultent le stock, et les compteurs (qui n'ont parfois que ce droit) : leurs sites réunis
        $consulter = $c->droits()->sites('stock.consulter');
        $compter = $c->droits()->sites('stock.inventaire.compter');
        if ($consulter !== Droits::TOUS && $compter !== Droits::TOUS) {
            $q->whereIn('i.site_id', array_values(array_unique([...(array) $consulter, ...(array) $compter])));
        }
        if ($v = $f['site_id'] ?? null) {
            $q->where('i.site_id', $v);
        }
        if ($v = $f['statut'] ?? null) {
            $q->where('i.statut', $v);
        }

        return $q->orderByDesc('i.date_inventaire')->orderByDesc('i.numero');
    }

    public static function resume(object $i): array
    {
        return [
            'id' => $i->id, 'numero' => $i->numero, 'site_id' => $i->site_id, 'site' => $i->site,
            'type_inventaire' => $i->type_inventaire, 'libelle_type' => Inventaire::TYPES[$i->type_inventaire],
            'libelle' => $i->libelle, 'statut' => $i->statut, 'libelle_statut' => Inventaire::STATUTS[$i->statut],
            'date_inventaire' => substr($i->date_inventaire, 0, 10), 'cree_par' => $i->auteur,
            'nb_lignes' => (int) $i->nb_lignes, 'nb_comptees' => (int) $i->nb_comptees,
        ];
    }

    /**
     * Feuille de comptage. Comptage à l'aveugle : le compteur ne voit ni la quantité attendue ni les écarts ;
     * ceux qui peuvent valider (ou tout le monde, une fois l'inventaire clos) voient les écarts complets.
     */
    public function detail(Connecte $c, string $inventaireId): array
    {
        $i = self::requete()->where('i.id', $inventaireId)->first();
        if ($i === null || ! ($c->droits()->aSurSite('stock.consulter', $i->site_id)
                || $c->droits()->aSurSite('stock.inventaire.compter', $i->site_id))) {
            throw ErreurMetier::introuvable('Inventaire introuvable.');
        }
        $voitEcarts = $i->statut !== 'EN_COURS' || $c->droits()->aSurSite('stock.inventaire.valider', $i->site_id);
        $lignes = DB::table('stock.inventaire_lignes as l')
            ->join('stock.emplacements as e', 'e.id', '=', 'l.emplacement_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as un', 'un.id', '=', 'a.unite_id')
            ->leftJoin('stock.lots as lo', 'lo.id', '=', 'l.lot_id')
            ->leftJoin('socle.utilisateurs as u', 'u.id', '=', 'l.compte_par')
            ->where('l.inventaire_id', $i->id)
            ->orderBy('e.ordre_prelevement')->orderBy('e.code')->orderBy('a.reference')->orderBy('lo.numero')
            ->get(['l.*', 'e.code as emplacement', 'a.reference', 'a.designation', 'a.mode_suivi', 'un.code as unite',
                   'lo.numero as lot', 'u.nom_complet as compteur']);
        $nbEcarts = 0;
        $sorties = [];
        foreach ($lignes as $l) {
            $comptees = $l->series_comptees ? json_decode($l->series_comptees, true) : [];
            $base = [
                'id' => $l->id, 'emplacement_id' => $l->emplacement_id, 'emplacement' => $l->emplacement, 'article_id' => $l->article_id, 'reference' => $l->reference,
                'designation' => $l->designation, 'unite' => $l->unite, 'mode_suivi' => $l->mode_suivi, 'lot' => $l->lot,
                'quantite_comptee' => $l->quantite_comptee === null ? null : Quantites::nombre($l->quantite_comptee),
                'series_comptees' => $comptees, 'compte_par' => $l->compteur, 'ajoutee_au_comptage' => (bool) $l->ajoutee_au_comptage,
                'commentaire' => $l->commentaire,
            ];
            if (! $voitEcarts) {
                $sorties[] = $base;
                continue;
            }
            $manquantes = $enTrop = [];
            if ($l->mode_suivi === 'SERIE' && $l->quantite_comptee !== null && $i->statut === 'EN_COURS') {
                $theoriques = DB::table('stock.series')->where('article_id', $l->article_id)->where('site_id', $i->site_id)
                    ->where('emplacement_id', $l->emplacement_id)->where('statut', 'EN_STOCK')->pluck('numero')->all();
                $manquantes = array_values(array_diff($theoriques, $comptees));
                $enTrop = array_values(array_diff($comptees, $theoriques));
            }
            $ecart = $l->quantite_comptee === null ? null
                : round(Quantites::nombre($l->quantite_comptee) - Quantites::nombre($l->quantite_theorique), 3);
            if (($ecart !== null && $ecart != 0) || $manquantes || $enTrop) {
                $nbEcarts++;
            }
            $sorties[] = [...$base, 'quantite_theorique' => Quantites::nombre($l->quantite_theorique), 'ecart' => $ecart,
                'series_manquantes' => $manquantes, 'series_en_trop' => $enTrop];
        }
        $numeroAjustement = $i->piece_ajustement_id ? DB::table('stock.pieces')->where('id', $i->piece_ajustement_id)->value('numero') : null;
        $valideur = $i->valide_par ? DB::table('socle.utilisateurs')->where('id', $i->valide_par)->value('nom_complet') : null;

        return [
            ...self::resume($i),
            'commentaire' => $i->commentaire,
            'valide_par' => $valideur,
            'bon_ajustement' => $numeroAjustement,
            'motif_annulation' => $i->motif_annulation,
            'voit_ecarts' => $voitEcarts,
            'nb_ecarts' => $voitEcarts ? $nbEcarts : null,
            'lignes' => $sorties,
            // Emplacements où l'on peut compter (pour une ligne trouvée en plus), dans le périmètre de l'inventaire
            'emplacements' => DB::table('stock.emplacements')->where('site_id', $i->site_id)->where('actif', true)
                ->when($i->emplacement_ids, fn ($q) => $q->whereIn('id', json_decode($i->emplacement_ids, true) ?: []))
                ->orderBy('ordre_prelevement')->orderBy('code')->get(['id', 'code', 'libelle'])->map(fn ($e) => (array) $e)->all(),
            'site_code' => DB::table('socle.sites')->where('id', $i->site_id)->value('code'),
            'historique' => Consultation::historique('inventaire', $i->id),
        ];
    }
}
