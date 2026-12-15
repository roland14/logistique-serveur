<?php

namespace App\Modules\Administration\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Piece;
use App\Modules\Stock\Services\Mouvements;
use Illuminate\Support\Facades\DB;

/**
 * Suppressions définitives faites par un administrateur (droit « admin.donnees.supprimer ») : bons de test, stock initial
 * importé par erreur, articles en double. Tout le contenu supprimé est recopié au journal d'audit (qui, lui, ne s'efface pas).
 *
 *  - Un BON VALIDÉ est d'abord défait comme une annulation (mêmes contrôles : le stock entré doit encore être là, etc.),
 *    puis le bon et son bon d'annulation disparaissent, avec leurs mouvements : le stock revient à ce qu'il était sans ce bon.
 *  - Un ARTICLE ne se supprime que s'il n'a plus aucun mouvement de stock (supprimez d'abord ses bons). Ce qui ne vit que
 *    par lui (anciens codes, conditionnements, listes de rapports, liens fournisseurs, historique Excel, stock à zéro,
 *    seuils, résultats d'analyse) part avec lui ; s'il est encore utilisé ailleurs (demande, commande…), c'est refusé.
 *
 * Avant d'agir, apercu…() dit ce qui sera supprimé ou ce qui bloque, sans rien changer.
 */
class Suppressions
{
    public const PERMISSION = 'admin.donnees.supprimer';

    /** Tables qui ne vivent que par l'article : nettoyées avec lui. */
    private const DEPENDANCES_ARTICLE = [
        'catalogue.codes_articles', 'catalogue.conditionnements', 'catalogue.rapports_articles', 'achats.articles_fournisseurs',
        'stock.historique_excel', 'stock.stocks', 'stock.seuils', 'stock.lots',
    ];

    /** Schémas dont toutes les lignes de l'article partent avec lui (résultats recalculés chaque nuit). */
    private const SCHEMAS_RECALCULES = ['analyses'];

    private const NOMS = [
        'demandes.lignes' => 'lignes de demande', 'achats.commande_lignes' => 'lignes de bon de commande',
        'achats.lignes_commande' => 'lignes de bon de commande', 'achats.demande_achat_lignes' => "lignes de demande d'achat",
        'achats.da_lignes' => "lignes de demande d'achat", 'stock.inventaire_lignes' => "lignes d'inventaire",
        'stock.transfert_lignes' => 'lignes de transfert', 'stock.series' => 'numéros de série', 'demandes.livraisons' => 'livraisons de demande',
        'stock.transferts' => 'transferts', 'transport.expeditions' => 'expéditions', 'transport.expedition_bons' => 'expéditions',
        'achats.receptions' => 'réceptions de commande', 'equipements.poses' => 'poses d\'équipement',
    ];

    public function __construct(private readonly Mouvements $mouvements, private readonly Journal $journal) {}

    // ------------------------------------------------------------------ bons

    public function apercuBon(Connecte $c, string $pieceId): array
    {
        $c->droits()->exiger(self::PERMISSION);
        $p = Piece::whereKey($pieceId)->first() ?? throw ErreurMetier::introuvable('Bon introuvable.');

        return $this->analyseBon($p);
    }

    public function supprimerBon(Connecte $c, string $pieceId, string $motif): array
    {
        $c->droits()->exiger(self::PERMISSION);

        return DB::transaction(function () use ($c, $pieceId, $motif) {
            $p = Piece::whereKey($pieceId)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Bon introuvable.');
            $analyse = $this->analyseBon($p);
            if ($analyse['bloquants'] !== []) {
                throw ErreurMetier::conflit("Le bon {$p->numero} ne peut pas être supprimé : ".implode(' ; ', $analyse['bloquants']).'.',
                    'SUPPRESSION_IMPOSSIBLE');
            }
            $avant = ['bon' => $p->toArray(), 'lignes' => $analyse['lignes']];

            // 1. Défaire son effet sur le stock, comme une annulation (avec les mêmes contrôles)
            $annulation = $p->statut === 'VALIDE'
                ? $this->mouvements->contrePasser($c, $p, "Suppression par l'administrateur : {$motif}")
                : Piece::whereKey($p->annulee_par_piece_id)->first();
            $ids = array_values(array_filter([$p->id, $annulation?->id]));

            // 2. Effacer le bon, son annulation et leurs mouvements (autorisé pour cette seule transaction)
            DB::select("select set_config('logistique.suppression_admin', 'oui', true)");
            $mouvements = DB::table('stock.mouvements')->whereIn('piece_id', $ids)->pluck('id')->all();
            if ($mouvements !== [] && self::tableExiste('stock.mouvement_series')) {
                DB::table('stock.mouvement_series')->whereIn('mouvement_id', $mouvements)->delete();
            }
            DB::table('stock.mouvements')->whereIn('piece_id', $ids)->delete();
            DB::table('stock.pieces')->whereIn('id', $ids)->delete();           // une seule requête : les deux bons se citent
            DB::select("select set_config('logistique.suppression_admin', '', true)");

            $this->journal->ecrire($c->id(), 'SUPPRESSION_ADMIN', 'piece', $p->id, $avant,
                ['motif' => $motif, 'bon_annulation' => $annulation?->numero]);

            return ['numero' => $p->numero, 'lignes' => count($analyse['lignes']), 'stock_defait' => $p->statut === 'VALIDE'];
        });
    }

    private function analyseBon(Piece $p): array
    {
        $bloquants = [];
        if ($p->type_piece === 'AN') {
            $bloquants[] = "c'est un bon d'annulation : supprimez le bon qu'il annule (il partira avec)";
        } elseif (in_array($p->type_piece, ['BT', 'BR'], true)) {
            $bloquants[] = 'un transfert entre sites se défait par son annulation (tant qu\'il n\'est pas réceptionné)';
        } elseif ($p->type_piece === 'AJ' && $p->nature === 'INVENTAIRE') {
            $bloquants[] = "il constate le résultat d'un inventaire";
        }
        $ids = array_values(array_filter([$p->id, $p->annulee_par_piece_id]));
        $mouvements = DB::table('stock.mouvements')->whereIn('piece_id', $ids)->pluck('id')->all();
        foreach ($this->references('stock.pieces', $ids, ['stock.pieces', 'stock.mouvements']) as $r) {
            $bloquants[] = "il est lié à {$r}";
        }
        foreach ($this->references('stock.mouvements', $mouvements, ['stock.mouvement_series']) as $r) {
            $bloquants[] = "ses lignes sont liées à {$r}";
        }
        $lignes = DB::table('stock.mouvements as m')->join('catalogue.articles as a', 'a.id', '=', 'm.article_id')
            ->leftJoin('stock.emplacements as e', 'e.id', '=', 'm.emplacement_id')
            ->where('m.piece_id', $p->id)->orderBy('m.ligne')
            ->get(['m.ligne', 'a.reference', 'a.designation', 'm.sens', 'm.quantite', 'e.code as emplacement'])
            ->map(fn ($l) => ['ligne' => (int) $l->ligne, 'reference' => $l->reference, 'designation' => $l->designation,
                'quantite' => (float) $l->quantite * (int) $l->sens, 'emplacement' => $l->emplacement])->all();

        return [
            'numero' => $p->numero, 'type_piece' => $p->type_piece, 'nature' => $p->nature, 'statut' => $p->statut,
            'lignes' => $lignes, 'bloquants' => $bloquants,
            'effet' => $p->statut === 'VALIDE'
                ? ($p->type_piece === 'BE' ? 'Les quantités entrées par ce bon seront retirées du stock.'
                    : ($p->type_piece === 'BS' ? 'Les quantités sorties par ce bon reviendront en stock.' : 'Son effet sur le stock sera défait.'))
                : 'Bon déjà annulé : le stock ne change pas ; le bon et son annulation disparaissent.',
        ];
    }

    // ------------------------------------------------------------------ articles

    public function apercuArticle(Connecte $c, string $articleId): array
    {
        $c->droits()->exiger(self::PERMISSION);

        return $this->analyseArticle(self::article($articleId));
    }

    public function supprimerArticle(Connecte $c, string $articleId, string $motif): array
    {
        $c->droits()->exiger(self::PERMISSION);

        return DB::transaction(function () use ($c, $articleId, $motif) {
            $a = DB::table('catalogue.articles')->where('id', $articleId)->lockForUpdate()->first()
                ?? throw ErreurMetier::introuvable('Article introuvable.');
            $analyse = $this->analyseArticle($a);
            if ($analyse['bloquants'] !== []) {
                throw ErreurMetier::conflit("L'article {$a->reference} ne peut pas être supprimé : ".implode(' ; ', $analyse['bloquants']).'.',
                    'SUPPRESSION_IMPOSSIBLE');
            }
            foreach ($analyse['nettoyage'] as $n) {
                DB::table($n['table'])->where($n['colonne'], $articleId)->delete();
            }
            DB::table('catalogue.articles')->where('id', $articleId)->delete();
            $this->journal->ecrire($c->id(), 'SUPPRESSION_ADMIN', 'article', $articleId, (array) $a,
                ['motif' => $motif, 'supprime_avec' => array_map(fn ($n) => "{$n['libelle']} : {$n['lignes']}", $analyse['nettoyage'])]);

            return ['reference' => $a->reference, 'nettoye' => $analyse['nettoyage']];
        });
    }

    private function analyseArticle(object $a): array
    {
        $bloquants = [];
        $nbMouvements = DB::table('stock.mouvements')->where('article_id', $a->id)->count();
        if ($nbMouvements > 0) {
            $bloquants[] = "il a {$nbMouvements} mouvement(s) de stock : supprimez d'abord les bons qui le contiennent (fiche article, onglet Mouvements)";
        }
        $stock = (float) DB::table('stock.stocks')->where('article_id', $a->id)->sum('quantite');
        if ($stock != 0.0) {
            $bloquants[] = "il reste {$stock} en stock";
        }
        $nettoyage = [];
        foreach ($this->clesVers('catalogue.articles') as [$table, $colonne]) {
            $n = DB::table($table)->where($colonne, $a->id)->count();
            if ($n === 0 || $table === 'stock.mouvements') {
                continue;
            }
            $schema = explode('.', $table)[0];
            if (in_array($table, self::DEPENDANCES_ARTICLE, true) || in_array($schema, self::SCHEMAS_RECALCULES, true)) {
                $nettoyage[] = ['table' => $table, 'colonne' => $colonne, 'lignes' => $n, 'libelle' => self::NOMS[$table] ?? $table];
            } else {
                $bloquants[] = "il est utilisé par {$n} ".(self::NOMS[$table] ?? $table);
            }
        }
        // Les tables nettoyées peuvent elles-mêmes être citées ailleurs (un lot utilisé par un mouvement…) : on vérifie
        foreach ($nettoyage as $n) {
            $ids = self::aUnId($n['table']) ? DB::table($n['table'])->where($n['colonne'], $a->id)->pluck('id')->all() : [];
            foreach ($this->references($n['table'], $ids, array_column($nettoyage, 'table')) as $r) {
                $bloquants[] = "ses {$n['libelle']} sont liés à {$r}";
            }
        }

        return ['reference' => $a->reference, 'designation' => $a->designation, 'mouvements' => $nbMouvements,
            'nettoyage' => $nettoyage, 'bloquants' => array_values(array_unique($bloquants))];
    }

    private static function article(string $id): object
    {
        return DB::table('catalogue.articles')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Article introuvable.');
    }

    // ------------------------------------------------------------------ outils

    /**
     * Ce qui cite ces lignes de $table, hors $permises : « 3 lignes de demande (demandes.lignes) ».
     *
     * @return list<string>
     */
    private function references(string $table, array $ids, array $permises): array
    {
        if ($ids === []) {
            return [];
        }
        $resultat = [];
        foreach ($this->clesVers($table) as [$source, $colonne]) {
            if (in_array($source, $permises, true)) {
                continue;
            }
            $n = DB::table($source)->whereIn($colonne, $ids)->count();
            if ($n > 0) {
                $resultat[] = "{$n} ".(self::NOMS[$source] ?? $source);
            }
        }

        return $resultat;
    }

    /**
     * Les clés étrangères (une colonne) qui pointent vers $table : [[table source, colonne], …], lues dans le catalogue de
     * PostgreSQL (aucune liste à tenir à jour quand un module ajoute une table).
     *
     * @return list<array{0: string, 1: string}>
     */
    private function clesVers(string $table): array
    {
        return array_map(fn ($r) => [$r->source, $r->colonne], DB::select(
            "select n.nspname || '.' || t.relname as source, a.attname as colonne
               from pg_constraint c
               join pg_class t on t.oid = c.conrelid
               join pg_namespace n on n.oid = t.relnamespace
               join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
              where c.contype = 'f' and c.confrelid = ?::regclass and array_length(c.conkey, 1) = 1
              order by 1, 2", [$table]));
    }

    /** La table a-t-elle une colonne « id » ? (les tables de liaison n'en ont pas) */
    private static function aUnId(string $table): bool
    {
        [$schema, $nom] = explode('.', $table);

        return DB::table('information_schema.columns')->where('table_schema', $schema)->where('table_name', $nom)
            ->where('column_name', 'id')->exists();
    }

    private static function tableExiste(string $table): bool
    {
        return DB::selectOne('select to_regclass(?) is not null as e', [$table])->e;
    }
}
