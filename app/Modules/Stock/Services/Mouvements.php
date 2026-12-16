<?php

namespace App\Modules\Stock\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Socle\Models\Direction;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Emplacement;
use App\Modules\Stock\Models\Mouvement;
use App\Modules\Stock\Models\Piece;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Saisie des bons d'entrée et de sortie, annulation par contre-passation, et briques communes à toutes les
 * opérations (préparer une ligne, faire entrer, faire sortir, numéroter, tenir les soldes).
 *
 * Tout se fait dans une seule transaction : numéro du bon, mouvements, soldes, séries et lots sont enregistrés
 * ensemble ou pas du tout. Un bon refusé ne consomme donc pas de numéro : la numérotation reste sans trou.
 *
 * Une « ligne préparée » est un tableau :
 *   article (Article), unite (Unite), q (millièmes), emplacement (?Emplacement), lot (?string numéro),
 *   peremption (?string Y-m-d), series (string[] numéros).
 */
class Mouvements
{
    public function __construct(private readonly Journal $journal) {}

    // ================================================================== entrées
    public function saisirEntree(Connecte $c, array $d): Piece
    {
        $d['site_id'] = strtolower($d['site_id']);
        $c->droits()->exigerSite('stock.entree.saisir', $d['site_id']);
        $site = Emplacements::siteActif($d['site_id']);
        $jour = self::controlerDate($d['date_piece'] ?? null);
        self::controlerDirection($d['direction_id'] ?? null);

        $lignes = array_map(fn ($l) => self::preparer($l, $site, entree: true), $d['lignes']);
        if (! ($d['confirmer_doublon'] ?? false)) {
            self::controlerDoublon($site, 'BE', $jour, $lignes);
        }

        // Fournisseur choisi dans la liste : son nom est repris (le texte libre reste possible pour un don, une régularisation…)
        $fournisseur = ($d['fournisseur_id'] ?? null)
            ? (DB::table('achats.fournisseurs')->where('id', $d['fournisseur_id'])->first(['id', 'nom']) ?? throw ErreurMetier::introuvable('Fournisseur introuvable.'))
            : null;

        return DB::transaction(function () use ($c, $d, $site, $jour, $lignes, $fournisseur) {
            $p = self::nouvellePiece($c, 'BE', $site, $jour, [
                'nature' => $d['nature'] ?? 'RECEPTION_FOURNISSEUR',
                'fournisseur' => $fournisseur?->nom ?? Texte::nettoyer($d['fournisseur'] ?? null),
                'fournisseur_id' => $fournisseur?->id,
                'numero_bl' => Texte::nettoyer($d['numero_bl'] ?? null),
                'demandeur' => Texte::nettoyer($d['demandeur'] ?? null),
                'direction_id' => $d['direction_id'] ?? null,
                'projet' => Texte::nettoyer($d['projet'] ?? null),
                'emploi_id' => $d['emploi_id'] ?? null,
                'reference_externe' => Texte::nettoyer($d['reference_externe'] ?? null),
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
            ]);
            $n = 0;
            foreach ($lignes as $l) {
                self::entrer($p, $n, $l, $site);
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'piece', $p->id, apres: ['numero' => $p->numero, 'nb_lignes' => $n]);

            return $p;
        });
    }

    // ================================================================== sorties
    public function saisirSortie(Connecte $c, array $d): Piece
    {
        $d['site_id'] = strtolower($d['site_id']);
        $c->droits()->exigerSite('stock.sortie.saisir', $d['site_id']);
        $site = Emplacements::siteActif($d['site_id']);
        $jour = self::controlerDate($d['date_piece'] ?? null);
        self::controlerDirection($d['direction_id'] ?? null);
        $nature = $d['nature'] ?? 'SORTIE_DEMANDE';

        $lignes = [];
        foreach ($d['lignes'] as $l) {
            $ligne = self::preparer($l, $site, entree: false);
            if ($ligne['emplacement']) {
                self::controlerQuarantaine($ligne['article'], $ligne['emplacement'], $nature);
            }
            $lignes[] = $ligne;
        }
        Reservations::controlerLignes($c, $site, $lignes, $d['reservation_demande_id'] ?? null, (bool) ($d['ignorer_reservations'] ?? false));
        if (! ($d['confirmer_doublon'] ?? false)) {
            self::controlerDoublon($site, 'BS', $jour, $lignes);
        }

        return DB::transaction(function () use ($c, $d, $site, $jour, $lignes, $nature) {
            $p = self::nouvellePiece($c, 'BS', $site, $jour, [
                'nature' => $nature,
                'direction_id' => $d['direction_id'] ?? null,
                'demandeur' => Texte::nettoyer($d['demandeur'] ?? null),
                'beneficiaire' => Texte::nettoyer($d['beneficiaire'] ?? null),
                'projet' => Texte::nettoyer($d['projet'] ?? null),
                'emploi_id' => $d['emploi_id'] ?? null,
                'fournisseur' => Texte::nettoyer($d['fournisseur'] ?? null),
                'reference_externe' => Texte::nettoyer($d['reference_externe'] ?? null),
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
            ]);
            $n = 0;
            $depuisQuarantaine = in_array($nature, Piece::NATURES_DEPUIS_QUARANTAINE, true);
            foreach ($lignes as $l) {
                self::sortir($p, $n, $l, $site, $nature, $depuisQuarantaine);
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'piece', $p->id, apres: ['numero' => $p->numero, 'nb_lignes' => $n]);

            return $p;
        });
    }

    // ================================================================== briques communes
    /** Contrôle une ligne saisie (article, quantité, emplacement, lot, séries) et la renvoie « préparée ». */
    public static function preparer(array $l, Site $site, bool $entree, string $champEmplacement = 'emplacement_id',
                                    ?string $quantite = null): array
    {
        [$article, $unite] = self::controlerArticle($l['article_id']);
        $q = Quantites::controler($quantite ?? $l['quantite'], $unite->decimales, $article->reference, $unite->code);
        $lot = isset($l['lot']) && trim((string) $l['lot']) !== '' ? Suivi::numero($l['lot']) : null;
        $series = Suivi::numeros($l['series'] ?? null);
        Suivi::controler($article, $q, $lot, $series, $entree);

        return [
            'article' => $article,
            'unite' => $unite,
            'q' => $q,
            'emplacement' => ! empty($l[$champEmplacement]) ? Emplacements::duSite($l[$champEmplacement], $site->id) : null,
            'lot' => $lot,
            'peremption' => $l['date_peremption'] ?? null,
            'series' => $series,
            'prix' => isset($l['prix_unitaire']) && $l['prix_unitaire'] !== null ? round((float) $l['prix_unitaire'], 4) : null,
        ];
    }

    /** Entrée d'une ligne préparée : lot et séries créés ou repris, mouvement +1, solde augmenté. */
    public static function entrer(Piece $p, int &$n, array $l, Site $site): void
    {
        $e = $l['emplacement'] ?? Emplacements::general($site->id);
        $lotId = $l['lot'] !== null ? Suivi::lotPourEntree($l['article'], $l['lot'], $l['peremption']) : null;
        $series = $l['series'] !== [] ? Suivi::seriesPourEntree($l['article'], $l['series'], $site->id, $e->id) : [];
        self::passerEntree($p, $n, $l['article']->id, $e->id, $l['q'], $lotId, $series, $l['prix'] ?? null);
    }

    /** Écrit le mouvement d'entrée et met à jour solde et séries (lot et séries déjà connus). */
    public static function passerEntree(Piece $p, int &$n, string $articleId, string $emplacementId, int $q, ?string $lotId,
                                        array $series = [], ?float $cout = null): void
    {
        $m = self::ecrireMouvement($p, ++$n, $articleId, $emplacementId, 1, $q, null, $lotId, $cout);
        Suivi::lier($m, $series);
        Suivi::changerEtat($series, 'EN_STOCK', $p->site_id, $emplacementId);
        self::ajouterStock($p->site_id, $emplacementId, $articleId, $q, $lotId);
    }

    /**
     * Sortie d'une ligne préparée. Avec numéros de série : exactement ces appareils. Sinon : emplacement imposé ou
     * prélèvement automatique (lot qui périme en premier, puis ordre de prélèvement, jamais la quarantaine).
     *
     * @return array<int, array{0: string, 1: int, 2: ?string, 3: array<int, string>}> [emplacement_id, millièmes, lot_id, séries]
     */
    public static function sortir(Piece $p, int &$n, array $l, Site $site, string $nature, bool $quarantaineAutorisee,
                                  ?string $transfertId = null): array
    {
        $a = $l['article'];
        if ($l['series'] !== []) {
            $prises = [];
            foreach (Suivi::seriesPourSortie($a, $l['series'], $site->id, $l['emplacement']?->id) as $emplacementId => $ids) {
                if (! $quarantaineAutorisee && $l['emplacement'] === null) {
                    self::controlerQuarantaine($a, Emplacement::findOrFail($emplacementId), $nature);
                }
                $q = count($ids) * 1000;
                self::retirerStock($site->id, $emplacementId, $a->id, $q)
                    || throw ErreurMetier::regle('STOCK_INCOHERENT', "{$a->reference} : le solde ne correspond pas aux numéros "
                        .'de série en stock. Lancez le contrôle du stock.');
                $prises[] = [$emplacementId, $q, null, $ids];
            }
        } else {
            $lotId = $l['lot'] !== null ? Suivi::lotExistant($a, $l['lot']) : null;
            $prises = array_map(fn ($x) => [...$x, []], self::prelever($site, $a, $l['q'], $l['emplacement'], $lotId, $l['lot']));
        }
        $statut = Suivi::statutSortie($nature);
        foreach ($prises as [$emplacementId, $q, $lotId, $ids]) {
            $m = self::ecrireMouvement($p, ++$n, $a->id, $emplacementId, -1, $q, null, $lotId);
            Suivi::lier($m, $ids);
            Suivi::changerEtat($ids, $statut, null, null, $transfertId);
        }

        return $prises;
    }

    /**
     * Retire la quantité du stock et renvoie les prélèvements [[emplacement_id, millièmes, lot_id], …].
     * Ordre : le lot qui périme en premier (FEFO), puis l'ordre de prélèvement des emplacements. Emplacement imposé :
     * on ne prend que là ; sinon ni la quarantaine ni une zone en cours d'inventaire ne sont touchées.
     * Les soldes sont verrouillés pendant le calcul.
     *
     * @return array<int, array{0: string, 1: int, 2: ?string}>
     */
    public static function prelever(Site $site, Article $article, int $q, ?Emplacement $impose, ?string $lotId = null,
                                    ?string $numeroLot = null): array
    {
        $conditions = ['s.site_id = ?', 's.article_id = ?', 's.quantite > 0'];
        $liaisons = [$site->id, $article->id];
        if ($impose) {
            $conditions[] = 's.emplacement_id = ?';
            $liaisons[] = $impose->id;
        } else {
            $conditions[] = "e.type_emplacement <> 'QUARANTAINE'";
            $conditions[] = 'not '.Verrous::sqlZoneGelee('s');          // zones en cours d'inventaire : on passe à côté
        }
        if ($lotId) {
            $conditions[] = 's.lot_id = ?';
            $liaisons[] = $lotId;
        }
        $candidats = DB::select(
            'select s.emplacement_id, s.lot_id, s.quantite
               from stock.stocks s
               join stock.emplacements e on e.id = s.emplacement_id
               left join stock.lots l on l.id = s.lot_id
              where '.implode(' and ', $conditions).'
              order by l.date_peremption nulls last, l.cree_le, e.ordre_prelevement, e.code
              for update of s', $liaisons);

        $disponible = array_sum(array_map(fn ($s) => Quantites::milliemes($s->quantite), $candidats));
        if ($disponible < $q) {
            $ou = $impose ? "dans l'emplacement {$impose->code}" : "à {$site->code}";
            $ou .= $numeroLot ? " (lot {$numeroLot})" : '';
            throw ErreurMetier::regle('STOCK_INSUFFISANT', "{$article->reference} : stock insuffisant {$ou} ("
                .Quantites::texte($disponible).' disponible, '.Quantites::texte($q).' demandé).',
                ['article' => $article->reference, 'disponible' => $disponible / 1000, 'demande' => $q / 1000]);
        }

        $prises = [];
        $reste = $q;
        foreach ($candidats as $s) {
            $pris = min($reste, Quantites::milliemes($s->quantite));
            self::retirerStock($site->id, $s->emplacement_id, $article->id, $pris, $s->lot_id)
                || throw new \LogicException('Solde verrouillé modifié pendant la sortie.');
            $prises[] = [$s->emplacement_id, $pris, $s->lot_id === Suivi::SANS_LOT ? null : $s->lot_id];
            $reste -= $pris;
            if ($reste === 0) {
                break;
            }
        }

        return $prises;
    }

    // ================================================================== annulation
    /**
     * Contre-passation : un bon AN reprend chaque ligne en sens inverse ; le bon d'origine passe « ANNULE ».
     * S'annulent ainsi : entrées (BE), sorties (BS), ajustements (AJ) et déplacements (DP).
     * Un transfert s'annule par /transferts/{id}/annuler ; une réception de transfert (BR) et un AN ne s'annulent pas.
     */
    public function annuler(Connecte $c, string $pieceId, string $motif): Piece
    {
        return DB::transaction(function () use ($c, $pieceId, $motif) {
            $p = Piece::whereKey($pieceId)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Bon introuvable.');
            $droits = $c->droits();
            if (! $droits->aSurSite('stock.annuler', $p->site_id)) {
                // Hors périmètre : même réponse qu'un bon inexistant ; visible mais sans le droit d'annuler : refus.
                $droits->aSurSite('stock.consulter', $p->site_id) || throw ErreurMetier::introuvable('Bon introuvable.');
                $droits->exigerSite('stock.annuler', $p->site_id);
            }
            match ($p->type_piece) {
                'AN' => throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "Un bon d'annulation ne s'annule pas : saisissez un nouveau bon."),
                'BT' => throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "{$p->numero} est un transfert : annulez le transfert "
                    .'(possible tant qu\'il n\'est pas réceptionné).'),
                'BR' => throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "{$p->numero} est la réception d'un transfert : elle ne "
                    .'s\'annule pas. Corrigez par un ajustement ou un transfert retour.'),
                default => null,
            };
            // Bons d'un prêt : ils se corrigent depuis le prêt (annulation tant que rien n'est revenu), sinon le prêt se désaccorde.
            if (in_array($p->nature, ['PRET', 'RETOUR_PRET'], true)) {
                throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "{$p->numero} appartient au prêt {$p->reference_externe} : "
                    .($p->nature === 'PRET' ? 'annulez le prêt depuis sa fiche (possible tant que rien n\'est revenu).'
                        : 'un retour de prêt ne s\'annule pas ; corrigez le stock par un ajustement si besoin.'));
            }
            // Sortie dont une partie est déjà revenue : annuler d'abord les retours, sinon le matériel rentrerait deux fois.
            if ($p->type_piece === 'BS') {
                $retours = DB::table('stock.retours_sortie as r')->join('stock.pieces as x', 'x.id', '=', 'r.piece_retour_id')
                    ->where('r.piece_sortie_id', $p->id)->where('x.statut', 'VALIDE')->pluck('x.numero');
                if ($retours->isNotEmpty()) {
                    throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "Du matériel de {$p->numero} est déjà revenu ("
                        .$retours->implode(', ').') : annulez d\'abord ce(s) retour(s).');
                }
            }
            if ($p->type_piece === 'AJ' && $p->nature === 'INVENTAIRE') {
                throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "{$p->numero} constate le résultat d'un inventaire : il ne "
                    .'s\'annule pas. Un nouvel inventaire corrigera, si besoin.');
            }
            // Annuler une mise en quarantaine revient à libérer le matériel : il faut le droit de libérer.
            if ($p->type_piece === 'DP' && $p->nature === 'MISE_EN_QUARANTAINE') {
                $droits->exigerSite('stock.quarantaine.liberer', $p->site_id);
            }

            return $this->contrePasser($c, $p, $motif);
        });
    }

    /**
     * À appeler dans une transaction, le bon verrouillé ($p lu avec lockForUpdate).
     * Les lignes sont reprises de la dernière à la première : pour un déplacement, l'arrivée est défaite avant le départ.
     */
    public function contrePasser(Connecte $c, Piece $p, string $motif): Piece
    {
        if ($p->statut !== 'VALIDE') {
            throw ErreurMetier::regle('DEJA_ANNULE', "Le bon {$p->numero} est déjà annulé.");
        }
        $site = Emplacements::siteActif($p->site_id);
        $an = self::nouvellePiece($c, 'AN', $site, Dates::aujourdhui(), [
            'nature' => 'ANNULATION',
            'piece_origine_id' => $p->id,
            'motif' => $motif,
            'commentaire' => "Annulation du bon {$p->numero} : {$motif}",
        ]);

        $n = 0;
        foreach (Mouvement::where('piece_id', $p->id)->orderByDesc('ligne')->get() as $m) {
            $q = Quantites::milliemes($m->quantite);
            $series = Suivi::duMouvement($m->id);
            $ids = $series->pluck('id')->all();
            $ref = fn () => Article::whereKey($m->article_id)->value('reference');
            if ($m->sens === 1) {                    // défaire une entrée : le stock entré doit encore être là
                $deplacees = $series->filter(fn ($x) => $x->statut !== 'EN_STOCK' || $x->emplacement_id !== $m->emplacement_id);
                if ($deplacees->isNotEmpty() || ! self::retirerStock($m->site_id, $m->emplacement_id, $m->article_id, $q, $m->lot_id)) {
                    throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "Impossible d'annuler {$p->numero} : le stock de {$ref()} "
                        .'entré par ce bon a déjà été en partie sorti ou déplacé'
                        .($deplacees->isNotEmpty() ? ' (numéros '.$deplacees->pluck('numero')->implode(', ').')' : '').'.');
                }
                Suivi::changerEtat($ids, 'HORS_STOCK');
            } else {                                 // défaire une sortie : le matériel revient à son emplacement
                $revenues = $series->filter(fn ($x) => $x->statut === 'EN_STOCK');
                if ($revenues->isNotEmpty()) {
                    throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "Impossible d'annuler {$p->numero} : les numéros "
                        .$revenues->pluck('numero')->implode(', ')." de {$ref()} sont déjà revenus en stock.");
                }
                self::ajouterStock($m->site_id, $m->emplacement_id, $m->article_id, $q, $m->lot_id);
                Suivi::changerEtat($ids, 'EN_STOCK', $m->site_id, $m->emplacement_id);
            }
            $inverse = self::ecrireMouvement($an, ++$n, $m->article_id, $m->emplacement_id, -$m->sens, $q, $m->id, $m->lot_id);
            Suivi::lier($inverse, $ids);
        }
        $p->forceFill(['statut' => 'ANNULE', 'annulee_par_piece_id' => $an->id, 'motif_annulation' => $motif])->save();
        $this->journal->ecrire($c->id(), 'ANNULATION', 'piece', $p->id,
            apres: ['numero' => $p->numero, 'bon_annulation' => $an->numero, 'motif' => $motif]);

        return $p;
    }

    // ================================================================== numérotation et soldes
    /** BS-PN-26-00045 : type, site, année sur 2 chiffres, numéro sur 5 chiffres ; repart à 1 chaque année. */
    public static function prochainNumero(string $type, Site $site, Carbon $jour): string
    {
        $n = DB::selectOne(
            'insert into stock.compteurs_pieces (type_piece, site_id, annee, dernier_numero) values (?, ?, ?, 1)
             on conflict (type_piece, site_id, annee)
             do update set dernier_numero = stock.compteurs_pieces.dernier_numero + 1
             returning dernier_numero',
            [$type, $site->id, $jour->year])->dernier_numero;

        return sprintf('%s-%s-%02d-%05d', $type, $site->code, $jour->year % 100, $n);
    }

    public static function nouvellePiece(Connecte $c, string $type, Site $site, Carbon $jour, array $champs): Piece
    {
        return Piece::create([
            'numero' => self::prochainNumero($type, $site, $jour),
            'type_piece' => $type,
            'site_id' => $site->id,
            'date_piece' => $jour->toDateString(),
            'statut' => 'VALIDE',
            'cree_par' => $c->id(),
            ...$champs,
        ])->refresh();
    }

    /**
     * Écrit un mouvement et le valorise au CUMP (voir Valorisation). $cout : coût d'entrée connu (prix d'achat,
     * coût du transfert) ; sans lui, l'entrée se fait au CUMP. Une annulation reprend le coût du mouvement d'origine.
     *
     * @return string identifiant du mouvement
     */
    public static function ecrireMouvement(Piece $p, int $ligne, string $articleId, string $emplacementId, int $sens, int $q,
                                           ?string $origine = null, ?string $lotId = null, ?float $cout = null): string
    {
        // Zone en cours d'inventaire : gelée (sauf pour le bon d'ajustement de l'inventaire lui-même).
        if ($p->nature !== 'INVENTAIRE') {
            Verrous::verifierInventaire($p->site_id, $articleId, $emplacementId);
        }

        if ($origine !== null && $sens > 0) {
            $coutOrigine = DB::table('stock.mouvements')->where('id', $origine)->value('cout_unitaire');
            $cout = $coutOrigine === null ? null : (float) $coutOrigine;
        }
        [$coutUnitaire, $valeur] = Valorisation::appliquer($p->site_id, $articleId, $sens, $q, $sens > 0 ? $cout : null);

        return Mouvement::create([
            'cout_unitaire' => number_format($coutUnitaire, 4, '.', ''),
            'valeur' => number_format($valeur, 4, '.', ''),
            'piece_id' => $p->id,
            'ligne' => $ligne,
            'article_id' => $articleId,
            'site_id' => $p->site_id,
            'emplacement_id' => $emplacementId,
            'lot_id' => $lotId,
            'sens' => $sens,
            'quantite' => Quantites::versBase($q),
            'date_mouvement' => $p->date_piece->toDateString(),
            'mouvement_origine_id' => $origine,
        ])->id;
    }

    public static function ajouterStock(string $siteId, string $emplacementId, string $articleId, int $q, ?string $lotId = null): void
    {
        DB::statement(
            'insert into stock.stocks (site_id, emplacement_id, article_id, lot_id, quantite) values (?, ?, ?, ?, ?)
             on conflict (site_id, emplacement_id, article_id, lot_id)
             do update set quantite = stock.stocks.quantite + excluded.quantite, modifie_le = now()',
            [$siteId, $emplacementId, $articleId, $lotId ?? Suivi::SANS_LOT, Quantites::versBase($q)]);
    }

    /** Retire seulement si le solde suffit : contrôle et mise à jour en une seule instruction (sûr même en simultané). */
    public static function retirerStock(string $siteId, string $emplacementId, string $articleId, int $q, ?string $lotId = null): bool
    {
        return DB::update(
            'update stock.stocks set quantite = quantite - ?, modifie_le = now()
              where site_id = ? and emplacement_id = ? and article_id = ? and lot_id = ? and quantite >= ?',
            [Quantites::versBase($q), $siteId, $emplacementId, $articleId, $lotId ?? Suivi::SANS_LOT, Quantites::versBase($q)]) === 1;
    }

    // ================================================================== contrôles
    public static function controlerDate(?string $date): Carbon
    {
        $jour = $date ? Dates::jour($date) : Dates::aujourdhui();
        if ($jour->gt(Dates::aujourdhui())) {
            throw ErreurMetier::regle('DATE_FUTURE', 'La date du bon ne peut pas être dans le futur.');
        }
        Verrous::verifierPeriode($jour->toDateString());

        return $jour;
    }

    private static function controlerDirection(?string $directionId): void
    {
        if ($directionId !== null && ! Direction::whereKey($directionId)->exists()) {
            throw ErreurMetier::introuvable('Direction introuvable.');
        }
    }

    /** @return array{0: Article, 1: Unite} */
    public static function controlerArticle(string $articleId): array
    {
        $a = Article::find($articleId) ?? throw ErreurMetier::regle('ARTICLE_INCONNU', 'Article introuvable.', ['article_id' => $articleId]);
        if (! $a->actif) {
            throw ErreurMetier::regle('ARTICLE_INACTIF', "L'article {$a->reference} est désactivé.");
        }

        return [$a, Unite::findOrFail($a->unite_id)];
    }

    public static function controlerQuarantaine(Article $a, Emplacement $e, string $nature): void
    {
        if ($e->type_emplacement === 'QUARANTAINE' && ! in_array($nature, Piece::NATURES_DEPUIS_QUARANTAINE, true)) {
            throw ErreurMetier::regle('STOCK_BLOQUE', "{$a->reference} : l'emplacement {$e->code} est en quarantaine. Seuls une "
                .'mise au rebut ou un retour fournisseur peuvent en sortir du matériel.');
        }
    }

    /**
     * Doublon probable : un bon du même type, même site, même jour, avec les mêmes articles et les mêmes quantités
     * (les sorties réparties sur plusieurs emplacements sont regroupées par article). Pas de contrôle quand des
     * numéros de série ou des lots sont saisis : ils désignent des unités précises.
     */
    private static function controlerDoublon(Site $site, string $type, Carbon $jour, array $lignes): void
    {
        foreach ($lignes as $l) {
            if ($l['lot'] !== null || $l['series'] !== []) {
                return;
            }
        }
        $voulu = self::parArticle(array_map(fn ($l) => [$l['article']->id, $l['q']], $lignes));
        $existants = DB::table('stock.mouvements as m')
            ->join('stock.pieces as p', 'p.id', '=', 'm.piece_id')
            ->where('p.site_id', $site->id)->where('p.type_piece', $type)
            ->where('p.date_piece', $jour->toDateString())->where('p.statut', 'VALIDE')
            ->groupBy('p.numero', 'm.article_id')
            ->select('p.numero', 'm.article_id', DB::raw('sum(m.quantite) as quantite'))
            ->get()->groupBy('numero');
        foreach ($existants as $numero => $lignesBon) {
            $bon = self::parArticle($lignesBon->map(fn ($l) => [$l->article_id, Quantites::milliemes($l->quantite)])->all());
            if ($bon == $voulu) {
                throw ErreurMetier::conflit("Doublon probable : le bon {$numero} du même jour contient les mêmes articles et "
                    .'quantités. Confirmez si ce n\'est pas un doublon.', 'DOUBLON_PROBABLE', ['bon' => $numero]);
            }
        }
    }

    /** @return array<string, int> */
    private static function parArticle(array $lignes): array
    {
        $total = [];
        foreach ($lignes as [$article, $q]) {
            $total[$article] = ($total[$article] ?? 0) + $q;
        }
        ksort($total);

        return $total;
    }
}
