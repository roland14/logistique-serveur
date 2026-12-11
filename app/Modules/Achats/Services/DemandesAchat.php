<?php

namespace App\Modules\Achats\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Emplacements;
use App\Modules\Stock\Services\Mouvements;
use App\Modules\Stock\Services\Quantites;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Demandes d'achat (DA) : le besoin d'achat d'un magasin ou d'une direction, avec sa justification.
 * Elle est approuvée (ou rejetée) par une autre personne que celle qui l'a saisie, puis devient un bon de commande,
 * directement ou après une consultation de fournisseurs.
 * SOUMISE → APPROUVEE → COMMANDEE ; SOUMISE → REJETEE ; SOUMISE ou APPROUVEE → ANNULEE.
 */
class DemandesAchat
{
    public const STATUTS = ['SOUMISE' => 'En attente d\'approbation', 'APPROUVEE' => 'Approuvée', 'REJETEE' => 'Rejetée',
        'COMMANDEE' => 'Commandée', 'ANNULEE' => 'Annulée'];

    public function __construct(private readonly Journal $journal, private readonly Commandes $commandes) {}

    public function saisir(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('achats.da.saisir', $siteId);
        $site = Emplacements::siteActif($siteId);
        if (($d['direction_id'] ?? null) && ! DB::table('socle.directions')->where('id', $d['direction_id'])->where('actif', true)->exists()) {
            throw ErreurMetier::regle('DIRECTION_INCONNUE', 'Direction introuvable ou désactivée.');
        }
        if (($d['date_besoin'] ?? null) && $d['date_besoin'] < Dates::aujourdhui()->toDateString()) {
            throw ErreurMetier::regle('DATE_BESOIN_PASSEE', 'La date de besoin ne peut pas être déjà passée.');
        }
        $lignes = self::controlerLignes($d['lignes']);

        return DB::transaction(function () use ($c, $d, $site, $lignes) {
            $id = (string) Str::uuid();
            $numero = Numeros::prochain('DA', $site);
            DB::table('achats.demandes_achat')->insert([
                'id' => $id, 'numero' => $numero, 'site_id' => $site->id, 'direction_id' => $d['direction_id'] ?? null,
                'objet' => Texte::nettoyer($d['objet']), 'justification' => Texte::nettoyer($d['justification'] ?? null),
                'priorite' => $d['priorite'] ?? 'NORMALE', 'date_demande' => Dates::aujourdhui()->toDateString(),
                'date_besoin' => $d['date_besoin'] ?? null, 'statut' => 'SOUMISE', 'saisie_par' => $c->id(),
            ]);
            $n = 0;
            foreach ($lignes as $articleId => $l) {
                DB::table('achats.demandes_achat_lignes')->insert(['id' => (string) Str::uuid(), 'demande_achat_id' => $id, 'ligne' => ++$n,
                    'article_id' => $articleId, 'quantite' => Quantites::versBase($l['q']), 'prix_estime' => $l['prix'],
                    'commentaire' => $l['commentaire']]);
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'demande_achat', $id, apres: ['numero' => $numero, 'nb_lignes' => $n]);

            return $id;
        });
    }

    /**
     * Tant qu'elle attend l'approbation, une demande se corrige : son auteur, ou un approbateur du site
     * (ajout, retrait ou changement de lignes, quantités, objet…). Ses lignes sont remplacées si elles sont fournies.
     */
    public function modifier(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $da = $this->verrouiller($c, $id);
            self::exigerStatut($da, ['SOUMISE']);
            $auteur = $da->saisie_par === $c->id() && $c->droits()->aSurSite('achats.da.saisir', $da->site_id);
            if (! $auteur && ! $c->droits()->aSurSite('achats.da.approuver', $da->site_id)) {
                throw ErreurMetier::interdit("Seul l'auteur de la demande ou un approbateur du site peut la modifier.");
            }
            if (($d['direction_id'] ?? null) && ! DB::table('socle.directions')->where('id', $d['direction_id'])->where('actif', true)->exists()) {
                throw ErreurMetier::regle('DIRECTION_INCONNUE', 'Direction introuvable ou désactivée.');
            }
            if (($d['date_besoin'] ?? null) && $d['date_besoin'] < Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_BESOIN_PASSEE', 'La date de besoin ne peut pas être déjà passée.');
            }
            $champs = [];
            foreach (['direction_id', 'priorite', 'date_besoin'] as $champ) {
                if (array_key_exists($champ, $d)) {
                    $champs[$champ] = $d[$champ];
                }
            }
            foreach (['objet', 'justification'] as $champ) {
                if (array_key_exists($champ, $d)) {
                    $champs[$champ] = Texte::nettoyer($d[$champ]);
                }
            }
            $avant = DB::table('achats.demandes_achat_lignes')->where('demande_achat_id', $id)->count();
            if (isset($d['lignes'])) {
                $lignes = self::controlerLignes($d['lignes']);
                DB::table('achats.demandes_achat_lignes')->where('demande_achat_id', $id)->delete();
                $n = 0;
                foreach ($lignes as $articleId => $l) {
                    DB::table('achats.demandes_achat_lignes')->insert(['id' => (string) Str::uuid(), 'demande_achat_id' => $id, 'ligne' => ++$n,
                        'article_id' => $articleId, 'quantite' => Quantites::versBase($l['q']), 'prix_estime' => $l['prix'],
                        'commentaire' => $l['commentaire']]);
                }
            }
            DB::table('achats.demandes_achat')->where('id', $id)->update([...$champs, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'demande_achat', $id, avant: ['nb_lignes' => $avant],
                apres: ['numero' => $da->numero, 'nb_lignes' => DB::table('achats.demandes_achat_lignes')->where('demande_achat_id', $id)->count()]);
        });
    }

    public function approuver(Connecte $c, string $id, ?string $commentaire): void
    {
        DB::transaction(function () use ($c, $id, $commentaire) {
            $da = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.da.approuver', $da->site_id);
            self::exigerStatut($da, ['SOUMISE']);
            if ($da->saisie_par === $c->id()) {
                throw ErreurMetier::interdit('Une demande d\'achat est approuvée par une autre personne que celle qui l\'a saisie.',
                    'APPROBATION_PAR_LE_DEMANDEUR');
            }
            DB::table('achats.demandes_achat')->where('id', $id)->update(['statut' => 'APPROUVEE', 'traitee_par' => $c->id(),
                'traitee_le' => now(), 'commentaire_traitement' => Texte::nettoyer($commentaire), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'APPROBATION', 'demande_achat', $id, apres: ['numero' => $da->numero]);
        });
    }

    public function rejeter(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $da = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.da.approuver', $da->site_id);
            self::exigerStatut($da, ['SOUMISE']);
            DB::table('achats.demandes_achat')->where('id', $id)->update(['statut' => 'REJETEE', 'traitee_par' => $c->id(),
                'traitee_le' => now(), 'commentaire_traitement' => Texte::nettoyer($motif), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'REJET', 'demande_achat', $id, apres: ['numero' => $da->numero, 'motif' => $motif]);
        });
    }

    /** Par son auteur, ou par un approbateur. Une consultation ouverte pour cette demande est annulée avec elle. */
    public function annuler(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $da = $this->verrouiller($c, $id);
            if ($da->saisie_par !== $c->id()) {
                $c->droits()->exigerSite('achats.da.approuver', $da->site_id);
            }
            self::exigerStatut($da, ['SOUMISE', 'APPROUVEE']);
            DB::table('achats.consultations')->where('demande_achat_id', $id)->where('statut', 'OUVERTE')
                ->update(['statut' => 'ANNULEE', 'motif_annulation' => "Demande d'achat {$da->numero} annulée", 'modifie_le' => now()]);
            DB::table('achats.demandes_achat')->where('id', $id)->update(['statut' => 'ANNULEE',
                'motif_annulation' => Texte::nettoyer($motif), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ANNULATION', 'demande_achat', $id, apres: ['numero' => $da->numero, 'motif' => $motif]);
        });
    }

    /**
     * Transforme une demande approuvée en bon de commande (à valider ensuite comme tout bon de commande).
     * $d : fournisseur_id, devise, date_livraison_prevue, reference_fournisseur, prix [da_ligne_id => prix_unitaire]
     * (à défaut, le prix estimé de la demande).
     */
    public function commander(Connecte $c, string $id, array $d): string
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $da = $this->verrouiller($c, $id);
            self::exigerStatut($da, ['APPROUVEE']);
            if (DB::table('achats.consultations')->where('demande_achat_id', $id)->where('statut', 'OUVERTE')->exists()) {
                throw ErreurMetier::regle('CONSULTATION_EN_COURS', "Une consultation de fournisseurs est en cours pour {$da->numero} : "
                    .'attribuez-la (ou annulez-la) pour passer la commande.');
            }
            $prix = collect($d['prix'] ?? [])->mapWithKeys(fn ($p) => [strtolower($p['da_ligne_id']) => $p['prix_unitaire']]);
            $lignes = DB::table('achats.demandes_achat_lignes')->where('demande_achat_id', $id)->orderBy('ligne')->get()
                ->map(fn ($l) => ['article_id' => $l->article_id, 'quantite' => Quantites::nombre($l->quantite),
                    'prix_unitaire' => $prix[$l->id] ?? ($l->prix_estime === null ? 0 : (float) $l->prix_estime),
                    'commentaire' => $l->commentaire])->all();
            $commande = $this->commandes->saisir($c, [
                'site_id' => $da->site_id, 'fournisseur_id' => $d['fournisseur_id'], 'objet' => $da->objet,
                'devise' => $d['devise'] ?? 'XAF', 'date_livraison_prevue' => $d['date_livraison_prevue'] ?? null,
                'reference_fournisseur' => $d['reference_fournisseur'] ?? null,
                'externe' => $d['externe'] ?? false, 'numero_achats' => $d['numero_achats'] ?? null,
                'date_commande' => $d['date_commande'] ?? null,
                'commentaire' => "Demande d'achat {$da->numero}".($da->justification ? " — {$da->justification}" : ''),
                'lignes' => $lignes,
            ]);
            $this->marquerCommandee($c, $da, $commande->id, $commande->numero);

            return $commande->id;
        });
    }

    /** Appelée aussi par l'attribution d'une consultation. */
    public function marquerCommandee(Connecte $c, object $da, string $commandeId, string $numeroCommande): void
    {
        DB::table('achats.demandes_achat')->where('id', $da->id)->update(['statut' => 'COMMANDEE', 'commande_id' => $commandeId,
            'modifie_le' => now()]);
        $this->journal->ecrire($c->id(), 'COMMANDE', 'demande_achat', $da->id, apres: ['numero' => $da->numero, 'commande' => $numeroCommande]);
    }

    // ------------------------------------------------------------------ outils

    /** @return array<string, array{q: int, prix: ?string, commentaire: ?string}> par article */
    public static function controlerLignes(array $saisies): array
    {
        $lignes = [];
        foreach ($saisies as $l) {
            [$article, $unite] = Mouvements::controlerArticle($l['article_id']);
            if (isset($lignes[$article->id])) {
                throw ErreurMetier::regle('ARTICLE_EN_DOUBLE', "{$article->reference} figure deux fois : regroupez les quantités sur une ligne.");
            }
            $lignes[$article->id] = [
                'q' => Quantites::controler($l['quantite'], $unite->decimales, $article->reference, $unite->code),
                'prix' => isset($l['prix_estime']) && $l['prix_estime'] !== null ? number_format((float) $l['prix_estime'], 2, '.', '') : null,
                'commentaire' => Texte::nettoyer($l['commentaire'] ?? null),
            ];
        }

        return $lignes;
    }

    /** Verrouille la demande ; introuvable pour qui ne voit pas les achats de ce site. */
    public function verrouiller(Connecte $c, string $id): object
    {
        $da = DB::table('achats.demandes_achat')->where('id', $id)->lockForUpdate()->first();
        if ($da === null || ! ($c->droits()->aSurSite('achats.consulter', $da->site_id) || $da->saisie_par === $c->id())) {
            throw ErreurMetier::introuvable('Demande d\'achat introuvable.');
        }

        return $da;
    }

    private static function exigerStatut(object $da, array $attendus): void
    {
        if (! in_array($da->statut, $attendus, true)) {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "La demande d'achat {$da->numero} est « "
                .mb_strtolower(self::STATUTS[$da->statut]).' » : cette action n\'est plus possible.', ['statut' => $da->statut]);
        }
    }

    // ------------------------------------------------------------------ consultation

    private static function requete(): Builder
    {
        return DB::table('achats.demandes_achat as d')
            ->join('socle.sites as si', 'si.id', '=', 'd.site_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'd.saisie_par')
            ->leftJoin('socle.directions as di', 'di.id', '=', 'd.direction_id')
            ->leftJoin('achats.commandes as c', 'c.id', '=', 'd.commande_id')
            ->select('d.*', 'si.code as site', 'u.nom_complet as saisie_par_nom', 'di.nom as direction', 'c.numero as commande',
                DB::raw('(select count(*) from achats.demandes_achat_lignes l where l.demande_achat_id = d.id) as nb_lignes'),
                DB::raw('(select sum(l.quantite * l.prix_estime) from achats.demandes_achat_lignes l where l.demande_achat_id = d.id) as montant_estime'));
    }

    /** ?site_id=&statut=&recherche= ; on voit les demandes des sites dont on voit les achats, et les siennes. */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $sites = $c->droits()->sites('achats.consulter');
        if ($sites !== '*') {
            $q->where(fn ($w) => $w->whereIn('d.site_id', $sites)->orWhere('d.saisie_par', $c->id()));
        }
        foreach (['site_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("d.{$champ}", $v);
            }
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('d.numero', 'ilike', $motif)->orWhere('d.objet', 'ilike', $motif));
        }

        return $q->orderByRaw("case d.statut when 'SOUMISE' then 0 when 'APPROUVEE' then 1 else 2 end")
            ->orderByRaw("case when d.priorite = 'URGENTE' then 0 else 1 end")->orderByDesc('d.date_demande')->orderByDesc('d.numero');
    }

    public static function resume(object $d): array
    {
        return [
            'id' => $d->id, 'numero' => $d->numero, 'site_id' => $d->site_id, 'site' => $d->site,
            'direction_id' => $d->direction_id, 'direction' => $d->direction, 'objet' => $d->objet, 'priorite' => $d->priorite,
            'date_demande' => substr($d->date_demande, 0, 10), 'date_besoin' => $d->date_besoin ? substr($d->date_besoin, 0, 10) : null,
            'statut' => $d->statut, 'libelle_statut' => self::STATUTS[$d->statut],
            'montant_estime' => $d->montant_estime === null ? null : round((float) $d->montant_estime, 2),
            'nb_lignes' => (int) $d->nb_lignes, 'saisie_par' => $d->saisie_par_nom, 'saisie_par_id' => $d->saisie_par, 'commande_id' => $d->commande_id, 'commande' => $d->commande,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $d = self::requete()->where('d.id', $id)->first();
        if ($d === null || ! ($c->droits()->aSurSite('achats.consulter', $d->site_id) || $d->saisie_par === $c->id())) {
            throw ErreurMetier::introuvable('Demande d\'achat introuvable.');
        }
        $lignes = DB::table('achats.demandes_achat_lignes as l')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('l.demande_achat_id', $id)->orderBy('l.ligne')
            ->get(['l.id', 'l.ligne', 'l.article_id', 'a.reference', 'a.designation', 'u.code as unite', 'l.quantite', 'l.prix_estime', 'l.commentaire'])
            ->map(fn ($l) => [...(array) $l, 'quantite' => Quantites::nombre($l->quantite),
                'prix_estime' => $l->prix_estime === null ? null : round((float) $l->prix_estime, 2)])->all();
        $nom = fn (?string $uid) => $uid ? DB::table('socle.utilisateurs')->where('id', $uid)->value('nom_complet') : null;
        $consultations = DB::table('achats.consultations')->where('demande_achat_id', $id)->orderBy('numero')
            ->get(['id', 'numero', 'statut'])->map(fn ($x) => (array) $x)->all();

        return [
            ...self::resume($d),
            'justification' => $d->justification,
            'traitee_par' => $nom($d->traitee_par),
            'traitee_le' => $d->traitee_le ? Carbon::parse($d->traitee_le)->toIso8601String() : null,
            'commentaire_traitement' => $d->commentaire_traitement,
            'motif_annulation' => $d->motif_annulation,
            'lignes' => $lignes,
            'consultations' => $consultations,
            'historique' => Consultation::historique('demande_achat', $id),
        ];
    }
}
