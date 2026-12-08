<?php

namespace App\Modules\Achats\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Quantites;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Notation des fournisseurs, sur une période glissante (12 mois par défaut).
 *
 * Mesures automatiques, tirées des bons de commande validés, des réceptions et des retours :
 *  - ponctualité : part des commandes livrées en entier à la date prévue (une commande en retard non livrée compte en retard) ;
 *  - conformité : part de la quantité reçue qui n'a pas été renvoyée au fournisseur ;
 *  - délai réel moyen entre la validation et la première livraison.
 * Appréciation : moyenne des évaluations (qualité, délai, prix, service, de 1 à 5) saisies par les utilisateurs.
 *
 * Note sur 5 = ponctualité 35 %, conformité 35 %, appréciation 30 % (parmi les éléments disponibles).
 * Classe : A (4 et plus), B (3 et plus), C (2 et plus), D (moins de 2).
 */
class Performances
{
    public const CRITERES = ['qualite', 'delai', 'prix', 'service'];

    /** @var array<string, array{note: ?float, classe: ?string}> */
    private array $memoire = [];

    public function __construct(private readonly Journal $journal) {}

    public function calculer(string $fournisseurId, int $mois = 12): array
    {
        $aujourdhui = Dates::aujourdhui();
        $depuis = $aujourdhui->copy()->subMonths($mois);
        $recu = "(select coalesce(sum(r.quantite), 0) from achats.receptions r join achats.lignes l on l.id = r.ligne_id
                   join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE' where l.commande_id = c.id)";
        $dates = "(select %s(p.date_piece) from achats.receptions r join achats.lignes l on l.id = r.ligne_id
                    join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE' where l.commande_id = c.id)";
        $commandes = DB::table('achats.commandes as c')
            ->where('c.fournisseur_id', $fournisseurId)->whereIn('c.statut', ['VALIDEE', 'CLOTUREE'])
            ->where('c.validee_le', '>=', $depuis->copy()->utc())
            ->get(['c.id', 'c.statut', 'c.devise', 'c.date_livraison_prevue', 'c.validee_le',
                DB::raw('(select coalesce(sum(l.quantite), 0) from achats.lignes l where l.commande_id = c.id) as commande'),
                DB::raw('(select coalesce(sum(l.quantite * l.prix_unitaire), 0) from achats.lignes l where l.commande_id = c.id) as montant'),
                DB::raw("{$recu} as recu"), DB::raw(sprintf($dates, 'min').' as premiere'), DB::raw(sprintf($dates, 'max').' as derniere')]);

        $aTemps = $evaluables = 0;
        $delais = [];
        $montants = [];
        foreach ($commandes as $c) {
            $montants[$c->devise] = ($montants[$c->devise] ?? 0) + (float) $c->montant;
            $complete = Quantites::milliemes($c->recu) >= Quantites::milliemes($c->commande);
            if ($c->premiere !== null) {
                $delais[] = Carbon::parse($c->validee_le)->setTimezone(Dates::FUSEAU)->startOfDay()
                    ->diffInDays(Carbon::parse(substr($c->premiere, 0, 10)), false);
            }
            if ($c->date_livraison_prevue === null) {
                continue;
            }
            $prevue = substr($c->date_livraison_prevue, 0, 10);
            if ($complete) {
                $evaluables++;
                $aTemps += substr($c->derniere, 0, 10) <= $prevue ? 1 : 0;
            } elseif ($prevue < $aujourdhui->toDateString()) {
                $evaluables++;                                   // en retard et pas encore livrée en entier
            }
        }

        $quantiteRecue = (float) DB::table('achats.receptions as r')->join('achats.lignes as l', 'l.id', '=', 'r.ligne_id')
            ->join('achats.commandes as c', 'c.id', '=', 'l.commande_id')
            ->join('stock.pieces as p', 'p.id', '=', 'r.piece_id')
            ->where('c.fournisseur_id', $fournisseurId)->where('p.statut', 'VALIDE')->where('p.date_piece', '>=', $depuis->toDateString())
            ->sum('r.quantite');
        $retours = DB::table('achats.retours as rf')->join('stock.pieces as p', 'p.id', '=', 'rf.piece_sortie_id')
            ->where('rf.fournisseur_id', $fournisseurId)->where('p.statut', 'VALIDE')->where('rf.date_retour', '>=', $depuis->toDateString());
        $nbRetours = (clone $retours)->count();
        $quantiteRetournee = (float) (clone $retours)->join('stock.mouvements as m', 'm.piece_id', '=', 'p.id')->sum('m.quantite');

        $evaluations = DB::table('achats.evaluations')->where('fournisseur_id', $fournisseurId)->where('cree_le', '>=', $depuis->copy()->utc())
            ->selectRaw('count(*) as n, avg(qualite) as qualite, avg(delai) as delai, avg(prix) as prix, avg(service) as service')->first();

        $ponctualite = $evaluables > 0 ? $aTemps / $evaluables : null;
        $conformite = $quantiteRecue > 0 ? max(0, 1 - $quantiteRetournee / $quantiteRecue) : null;
        $appreciation = (int) $evaluations->n > 0
            ? array_sum(array_map(fn ($k) => (float) $evaluations->{$k}, self::CRITERES)) / count(self::CRITERES) : null;
        $elements = array_filter([[$ponctualite === null ? null : $ponctualite * 5, 0.35], [$conformite === null ? null : $conformite * 5, 0.35],
            [$appreciation, 0.30]], fn ($e) => $e[0] !== null);
        $poids = array_sum(array_column($elements, 1));
        $note = $poids > 0 ? round(array_sum(array_map(fn ($e) => $e[0] * $e[1], $elements)) / $poids, 1) : null;

        return [
            'fournisseur_id' => $fournisseurId,
            'periode_mois' => $mois,
            'depuis' => $depuis->toDateString(),
            'nb_commandes' => $commandes->count(),
            'montants' => array_map(fn ($m) => round($m, 2), $montants),
            'ponctualite' => $ponctualite === null ? null : round($ponctualite * 100, 1),          // %
            'commandes_evaluees' => $evaluables,
            'commandes_a_temps' => $aTemps,
            'delai_moyen_jours' => $delais === [] ? null : round(array_sum($delais) / count($delais), 1),
            'conformite' => $conformite === null ? null : round($conformite * 100, 1),              // %
            'quantite_recue' => round($quantiteRecue, 3),
            'quantite_retournee' => round($quantiteRetournee, 3),
            'nb_retours' => $nbRetours,
            'nb_evaluations' => (int) $evaluations->n,
            'appreciation' => $appreciation === null ? null : round($appreciation, 1),
            'criteres' => (int) $evaluations->n > 0
                ? array_combine(self::CRITERES, array_map(fn ($k) => round((float) $evaluations->{$k}, 1), self::CRITERES)) : null,
            'note' => $note,
            'classe' => self::classe($note),
        ];
    }

    /** Note et classe seulement (comparaison des devis), une fois par requête et par fournisseur. */
    public function resume(string $fournisseurId): array
    {
        if (! isset($this->memoire[$fournisseurId])) {
            $p = $this->calculer($fournisseurId);
            $this->memoire[$fournisseurId] = ['note' => $p['note'], 'classe' => $p['classe']];
        }

        return $this->memoire[$fournisseurId];
    }

    /** Fournisseurs actifs qui ont travaillé sur la période (commande validée ou évaluation), les mieux notés d'abord. */
    public function classement(int $mois = 12): array
    {
        $depuis = Dates::aujourdhui()->subMonths($mois);
        $ids = DB::table('achats.fournisseurs as f')->where('f.actif', true)
            ->where(fn ($w) => $w->whereExists(fn ($e) => $e->selectRaw('1')->from('achats.commandes as c')->whereColumn('c.fournisseur_id', 'f.id')
                ->whereIn('c.statut', ['VALIDEE', 'CLOTUREE'])->where('c.validee_le', '>=', $depuis->copy()->utc()))
                ->orWhereExists(fn ($e) => $e->selectRaw('1')->from('achats.evaluations as v')->whereColumn('v.fournisseur_id', 'f.id')
                    ->where('v.cree_le', '>=', $depuis->copy()->utc())))
            ->get(['f.id', 'f.code', 'f.nom']);
        $liste = $ids->map(fn ($f) => ['code' => $f->code, 'nom' => $f->nom, ...$this->calculer($f->id, $mois)])->all();
        usort($liste, fn ($a, $b) => [$b['note'] ?? -1, $b['nb_commandes']] <=> [$a['note'] ?? -1, $a['nb_commandes']]);

        return $liste;
    }

    /** Évaluation d'un fournisseur (après une livraison, de préférence en citant le bon de commande). */
    public function evaluer(Connecte $c, string $fournisseurId, array $d): string
    {
        $f = DB::table('achats.fournisseurs')->where('id', $fournisseurId)->first() ?? throw ErreurMetier::introuvable('Fournisseur introuvable.');
        if ($commandeId = $d['commande_id'] ?? null) {
            $cmd = DB::table('achats.commandes')->where('id', $commandeId)->first();
            if ($cmd === null || $cmd->fournisseur_id !== $f->id || ! in_array($cmd->statut, ['VALIDEE', 'CLOTUREE'], true)) {
                throw ErreurMetier::regle('COMMANDE_INVALIDE', 'Citez un bon de commande validé de ce fournisseur.');
            }
            if (DB::table('achats.evaluations')->where('commande_id', $commandeId)->where('evalue_par', $c->id())->exists()) {
                throw ErreurMetier::conflit("Vous avez déjà évalué le bon de commande {$cmd->numero}.", 'DEJA_EVALUE');
            }
        }
        $id = (string) Str::uuid();
        DB::transaction(function () use ($c, $f, $d, $id, $commandeId) {
            DB::table('achats.evaluations')->insert(['id' => $id, 'fournisseur_id' => $f->id, 'commande_id' => $commandeId,
                ...array_combine(self::CRITERES, array_map(fn ($k) => (int) $d[$k], self::CRITERES)),
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'evalue_par' => $c->id()]);
            $this->journal->ecrire($c->id(), 'EVALUATION', 'fournisseur', $f->id,
                apres: ['commande_id' => $commandeId, ...array_intersect_key($d, array_flip(self::CRITERES))]);
        });

        return $id;
    }

    public static function classe(?float $note): ?string
    {
        return match (true) {
            $note === null => null,
            $note >= 4 => 'A',
            $note >= 3 => 'B',
            $note >= 2 => 'C',
            default => 'D',
        };
    }
}
