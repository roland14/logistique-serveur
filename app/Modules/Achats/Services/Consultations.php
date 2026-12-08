<?php

namespace App\Modules\Achats\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Emplacements;
use App\Modules\Stock\Services\Quantites;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Consultations de fournisseurs (CF) : on demande des devis à plusieurs fournisseurs pour le même besoin,
 * on les compare (prix, lignes couvertes, délai, note du fournisseur), puis on attribue : le devis retenu
 * devient un bon de commande. Retenir une offre qui n'est pas la moins chère demande un motif écrit.
 */
class Consultations
{
    public const STATUTS = ['OUVERTE' => 'Ouverte', 'ATTRIBUEE' => 'Attribuée', 'ANNULEE' => 'Annulée'];

    public function __construct(
        private readonly Journal $journal,
        private readonly Commandes $commandes,
        private readonly DemandesAchat $demandes,
        private readonly Performances $performances,
    ) {}

    /** Depuis une demande d'achat approuvée (ses lignes sont reprises), ou avec ses propres lignes. */
    public function ouvrir(Connecte $c, array $d): string
    {
        return DB::transaction(function () use ($c, $d) {
            $da = null;
            if ($daId = $d['demande_achat_id'] ?? null) {
                $da = $this->demandes->verrouiller($c, $daId);
                if ($da->statut !== 'APPROUVEE') {
                    throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "La demande d'achat {$da->numero} doit être approuvée (et pas encore "
                        .'commandée) pour consulter des fournisseurs.');
                }
                if (DB::table('achats.consultations')->where('demande_achat_id', $da->id)->where('statut', 'OUVERTE')->exists()) {
                    throw ErreurMetier::conflit("Une consultation est déjà ouverte pour {$da->numero}.", 'CONSULTATION_DEJA_OUVERTE');
                }
                $siteId = $da->site_id;
                $lignes = DB::table('achats.demandes_achat_lignes')->where('demande_achat_id', $da->id)->orderBy('ligne')
                    ->get(['article_id', 'quantite'])->map(fn ($l) => ['article_id' => $l->article_id, 'quantite' => Quantites::nombre($l->quantite)])->all();
            } else {
                $siteId = strtolower($d['site_id'] ?? throw ErreurMetier::regle('SITE_OBLIGATOIRE', 'Indiquez le site ou la demande d\'achat.'));
                $lignes = $d['lignes'] ?? throw ErreurMetier::regle('LIGNES_OBLIGATOIRES', 'Indiquez les articles à chiffrer.');
            }
            $c->droits()->exigerSite('achats.consultations.gerer', $siteId);
            $site = Emplacements::siteActif($siteId);
            $controlees = DemandesAchat::controlerLignes($lignes);
            if (($d['date_limite'] ?? null) && $d['date_limite'] < Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_LIMITE_PASSEE', 'La date limite de remise des devis ne peut pas être déjà passée.');
            }

            $id = (string) Str::uuid();
            $numero = Numeros::prochain('CF', $site);
            DB::table('achats.consultations')->insert(['id' => $id, 'numero' => $numero, 'site_id' => $site->id,
                'demande_achat_id' => $da?->id, 'objet' => Texte::nettoyer($d['objet'] ?? null) ?? $da?->objet ?? 'Consultation',
                'date_consultation' => Dates::aujourdhui()->toDateString(), 'date_limite' => $d['date_limite'] ?? null,
                'statut' => 'OUVERTE', 'saisie_par' => $c->id()]);
            $n = 0;
            foreach ($controlees as $articleId => $l) {
                DB::table('achats.consultation_lignes')->insert(['id' => (string) Str::uuid(), 'consultation_id' => $id, 'ligne' => ++$n,
                    'article_id' => $articleId, 'quantite' => Quantites::versBase($l['q'])]);
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'consultation', $id, apres: ['numero' => $numero, 'demande_achat' => $da?->numero]);

            return $id;
        });
    }

    /**
     * Enregistre (ou remplace) le devis d'un fournisseur. Les lignes non chiffrées sont celles que le fournisseur
     * ne propose pas. $d : fournisseur_id, reference, date_devis, date_validite, delai_jours, devise, conditions,
     * lignes [[consultation_ligne_id, prix_unitaire]].
     */
    public function enregistrerDevis(Connecte $c, string $id, array $d): string
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $cf = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.consultations.gerer', $cf->site_id);
            self::exigerOuverte($cf);
            $f = DB::table('achats.fournisseurs')->where('id', $d['fournisseur_id'])->first()
                ?? throw ErreurMetier::introuvable('Fournisseur introuvable.');
            if (! $f->actif) {
                throw ErreurMetier::regle('FOURNISSEUR_INACTIF', "Le fournisseur {$f->nom} est désactivé.");
            }
            $lignesCf = DB::table('achats.consultation_lignes')->where('consultation_id', $id)->pluck('id')->all();
            $prix = [];
            foreach ($d['lignes'] as $l) {
                $ligneId = strtolower($l['consultation_ligne_id']);
                if (! in_array($ligneId, $lignesCf, true)) {
                    throw ErreurMetier::regle('LIGNE_INCONNUE', 'Une ligne ne fait pas partie de cette consultation.', ['consultation_ligne_id' => $ligneId]);
                }
                if (isset($prix[$ligneId])) {
                    throw ErreurMetier::regle('LIGNE_EN_DOUBLE', 'Une ligne est chiffrée deux fois.');
                }
                $prix[$ligneId] = number_format((float) $l['prix_unitaire'], 2, '.', '');
            }
            $champs = ['reference' => Texte::nettoyer($d['reference'] ?? null), 'date_devis' => $d['date_devis'] ?? Dates::aujourdhui()->toDateString(),
                'date_validite' => $d['date_validite'] ?? null, 'delai_jours' => $d['delai_jours'] ?? null, 'devise' => $d['devise'] ?? 'XAF',
                'conditions' => Texte::nettoyer($d['conditions'] ?? null), 'saisi_par' => $c->id()];
            $existant = DB::table('achats.devis')->where('consultation_id', $id)->where('fournisseur_id', $f->id)->value('id');
            if ($existant) {
                DB::table('achats.devis')->where('id', $existant)->update([...$champs, 'modifie_le' => now()]);
                DB::table('achats.devis_lignes')->where('devis_id', $existant)->delete();
                $devisId = $existant;
            } else {
                $devisId = (string) Str::uuid();
                DB::table('achats.devis')->insert(['id' => $devisId, 'consultation_id' => $id, 'fournisseur_id' => $f->id, ...$champs]);
            }
            foreach ($prix as $ligneId => $p) {
                DB::table('achats.devis_lignes')->insert(['id' => (string) Str::uuid(), 'devis_id' => $devisId,
                    'consultation_ligne_id' => $ligneId, 'prix_unitaire' => $p]);
            }
            $this->journal->ecrire($c->id(), $existant ? 'DEVIS_REMPLACE' : 'DEVIS', 'consultation', $id,
                apres: ['numero' => $cf->numero, 'fournisseur' => $f->code, 'reference' => $champs['reference'], 'nb_lignes' => count($prix)]);

            return $devisId;
        });
    }

    /**
     * Tableau comparatif : pour chaque ligne, le prix de chaque fournisseur (le meilleur signalé) ; pour chaque devis,
     * le total, les lignes couvertes, le délai et la note du fournisseur. L'offre conseillée est la moins chère parmi
     * celles qui couvrent toutes les lignes (à prix égal, la plus rapide), dans la même devise.
     */
    public function comparaison(Connecte $c, string $id): array
    {
        $cf = $this->lire($c, $id);
        $lignes = self::lignes($id);
        $devis = DB::table('achats.devis as d')->join('achats.fournisseurs as f', 'f.id', '=', 'd.fournisseur_id')
            ->where('d.consultation_id', $id)->orderBy('f.nom')
            ->get(['d.*', 'f.nom as fournisseur', 'f.code as fournisseur_code']);
        $prix = DB::table('achats.devis_lignes as l')->whereIn('l.devis_id', $devis->pluck('id'))
            ->get(['l.devis_id', 'l.consultation_ligne_id', 'l.prix_unitaire'])
            ->groupBy('consultation_ligne_id')->map(fn ($g) => $g->mapWithKeys(fn ($x) => [$x->devis_id => (float) $x->prix_unitaire])->all())
            ->all();

        $offres = [];
        foreach ($devis as $d) {
            $total = 0.0;
            $couvertes = 0;
            foreach ($lignes as $l) {
                if (isset($prix[$l['id']][$d->id])) {
                    $couvertes++;
                    $total += $prix[$l['id']][$d->id] * $l['quantite'];
                }
            }
            $perf = $this->performances->resume($d->fournisseur_id);
            $offres[] = [
                'devis_id' => $d->id, 'fournisseur_id' => $d->fournisseur_id, 'fournisseur' => $d->fournisseur, 'fournisseur_code' => $d->fournisseur_code,
                'reference' => $d->reference, 'date_devis' => substr($d->date_devis, 0, 10),
                'date_validite' => $d->date_validite ? substr($d->date_validite, 0, 10) : null,
                'expire' => $d->date_validite !== null && substr($d->date_validite, 0, 10) < Dates::aujourdhui()->toDateString(),
                'delai_jours' => $d->delai_jours === null ? null : (int) $d->delai_jours, 'devise' => $d->devise, 'conditions' => $d->conditions,
                'total' => round($total, 2), 'lignes_couvertes' => $couvertes, 'complet' => $couvertes === count($lignes),
                'note_fournisseur' => $perf['note'], 'classe_fournisseur' => $perf['classe'],
            ];
        }
        $candidates = array_filter($offres, fn ($o) => $o['complet'] && ! $o['expire']);
        usort($candidates, fn ($a, $b) => [$a['devise'] !== 'XAF', $a['total'], $a['delai_jours'] ?? PHP_INT_MAX]
            <=> [$b['devise'] !== 'XAF', $b['total'], $b['delai_jours'] ?? PHP_INT_MAX]);
        $conseillee = $candidates[0]['devis_id'] ?? null;

        $tableau = array_map(function ($l) use ($prix, $devis) {
            $offresLigne = $prix[$l['id']] ?? [];
            $meilleur = $offresLigne === [] ? null : min($offresLigne);

            return [...$l, 'prix' => $devis->map(fn ($d) => ['devis_id' => $d->id, 'prix_unitaire' => $offresLigne[$d->id] ?? null,
                'meilleur' => isset($offresLigne[$d->id]) && $offresLigne[$d->id] === $meilleur])->all()];
        }, $lignes);

        return ['consultation_id' => $cf->id, 'numero' => $cf->numero, 'statut' => $cf->statut, 'lignes' => $tableau,
            'offres' => $offres, 'devis_conseille_id' => $conseillee];
    }

    /** Le devis retenu devient un bon de commande (à valider) ; la demande d'achat liée passe « commandée ». */
    public function attribuer(Connecte $c, string $id, string $devisId, ?string $motifChoix): string
    {
        return DB::transaction(function () use ($c, $id, $devisId, $motifChoix) {
            $cf = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.consultations.gerer', $cf->site_id);
            self::exigerOuverte($cf);
            $devis = DB::table('achats.devis')->where('id', $devisId)->where('consultation_id', $id)->first()
                ?? throw ErreurMetier::regle('DEVIS_INCONNU', 'Ce devis ne fait pas partie de cette consultation.');
            $comparaison = $this->comparaison($c, $id);
            $offre = collect($comparaison['offres'])->firstWhere('devis_id', $devisId);
            if ($offre['lignes_couvertes'] === 0) {
                throw ErreurMetier::regle('DEVIS_VIDE', 'Ce devis ne chiffre aucune ligne.');
            }
            $motifChoix = Texte::nettoyer($motifChoix);
            if ($comparaison['devis_conseille_id'] !== null && $comparaison['devis_conseille_id'] !== $devisId && ($motifChoix === null || mb_strlen($motifChoix) < 10)) {
                throw ErreurMetier::regle('MOTIF_CHOIX_OBLIGATOIRE', 'Ce n\'est pas l\'offre complète la moins chère : expliquez le choix '
                    .'(qualité, délai, garantie…) en quelques mots.', ['devis_conseille_id' => $comparaison['devis_conseille_id']]);
            }
            $prix = DB::table('achats.devis_lignes')->where('devis_id', $devisId)->pluck('prix_unitaire', 'consultation_ligne_id');
            $lignes = [];
            foreach (self::lignes($id) as $l) {
                if (isset($prix[$l['id']])) {
                    $lignes[] = ['article_id' => $l['article_id'], 'quantite' => $l['quantite'], 'prix_unitaire' => (float) $prix[$l['id']]];
                }
            }
            $commande = $this->commandes->saisir($c, [
                'site_id' => $cf->site_id, 'fournisseur_id' => $devis->fournisseur_id, 'objet' => $cf->objet, 'devise' => $devis->devise,
                'date_livraison_prevue' => $devis->delai_jours ? Dates::aujourdhui()->addDays((int) $devis->delai_jours)->toDateString() : null,
                'reference_fournisseur' => $devis->reference,
                'commentaire' => "Consultation {$cf->numero}".($motifChoix ? " — choix : {$motifChoix}" : ''),
                'lignes' => $lignes,
            ]);
            DB::table('achats.consultations')->where('id', $id)->update(['statut' => 'ATTRIBUEE', 'devis_retenu_id' => $devisId,
                'motif_choix' => $motifChoix, 'commande_id' => $commande->id, 'attribuee_par' => $c->id(), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ATTRIBUTION', 'consultation', $id,
                apres: ['numero' => $cf->numero, 'commande' => $commande->numero, 'devis' => $devisId, 'motif_choix' => $motifChoix]);
            if ($cf->demande_achat_id) {
                $this->demandes->marquerCommandee($c, $this->demandes->verrouiller($c, $cf->demande_achat_id), $commande->id, $commande->numero);
            }

            return $commande->id;
        });
    }

    public function annuler(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $cf = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.consultations.gerer', $cf->site_id);
            self::exigerOuverte($cf);
            DB::table('achats.consultations')->where('id', $id)->update(['statut' => 'ANNULEE', 'motif_annulation' => Texte::nettoyer($motif),
                'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ANNULATION', 'consultation', $id, apres: ['numero' => $cf->numero, 'motif' => $motif]);
        });
    }

    // ------------------------------------------------------------------ lecture

    private function verrouiller(Connecte $c, string $id): object
    {
        $cf = DB::table('achats.consultations')->where('id', $id)->lockForUpdate()->first();
        if ($cf === null || ! $c->droits()->aSurSite('achats.consulter', $cf->site_id)) {
            throw ErreurMetier::introuvable('Consultation introuvable.');
        }

        return $cf;
    }

    private function lire(Connecte $c, string $id): object
    {
        $cf = DB::table('achats.consultations')->where('id', $id)->first();
        if ($cf === null || ! $c->droits()->aSurSite('achats.consulter', $cf->site_id)) {
            throw ErreurMetier::introuvable('Consultation introuvable.');
        }

        return $cf;
    }

    private static function exigerOuverte(object $cf): void
    {
        if ($cf->statut !== 'OUVERTE') {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "La consultation {$cf->numero} est « ".mb_strtolower(self::STATUTS[$cf->statut])
                .' » : cette action n\'est plus possible.', ['statut' => $cf->statut]);
        }
    }

    /** @return list<array{id: string, ligne: int, article_id: string, reference: string, designation: string, unite: string, quantite: float}> */
    private static function lignes(string $id): array
    {
        return DB::table('achats.consultation_lignes as l')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('l.consultation_id', $id)->orderBy('l.ligne')
            ->get(['l.id', 'l.ligne', 'l.article_id', 'a.reference', 'a.designation', 'u.code as unite', 'l.quantite'])
            ->map(fn ($l) => [...(array) $l, 'ligne' => (int) $l->ligne, 'quantite' => Quantites::nombre($l->quantite)])->all();
    }

    private static function requete(): Builder
    {
        return DB::table('achats.consultations as c')
            ->join('socle.sites as si', 'si.id', '=', 'c.site_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'c.saisie_par')
            ->leftJoin('achats.demandes_achat as da', 'da.id', '=', 'c.demande_achat_id')
            ->leftJoin('achats.commandes as bc', 'bc.id', '=', 'c.commande_id')
            ->select('c.*', 'si.code as site', 'u.nom_complet as saisie_par_nom', 'da.numero as demande_achat', 'bc.numero as commande',
                DB::raw('(select count(*) from achats.devis d where d.consultation_id = c.id) as nb_devis'),
                DB::raw('(select count(*) from achats.consultation_lignes l where l.consultation_id = c.id) as nb_lignes'));
    }

    /** ?site_id=&statut=&recherche= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'achats.consulter', 'c.site_id');
        foreach (['site_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("c.{$champ}", $v);
            }
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('c.numero', 'ilike', $motif)->orWhere('c.objet', 'ilike', $motif));
        }

        return $q->orderByDesc('c.date_consultation')->orderByDesc('c.numero');
    }

    public static function resume(object $c): array
    {
        return [
            'id' => $c->id, 'numero' => $c->numero, 'site_id' => $c->site_id, 'site' => $c->site, 'objet' => $c->objet,
            'demande_achat_id' => $c->demande_achat_id, 'demande_achat' => $c->demande_achat,
            'date_consultation' => substr($c->date_consultation, 0, 10), 'date_limite' => $c->date_limite ? substr($c->date_limite, 0, 10) : null,
            'statut' => $c->statut, 'libelle_statut' => self::STATUTS[$c->statut], 'nb_lignes' => (int) $c->nb_lignes, 'nb_devis' => (int) $c->nb_devis,
            'commande_id' => $c->commande_id, 'commande' => $c->commande, 'saisie_par' => $c->saisie_par_nom,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $cf = self::requete()->where('c.id', $id)->first();
        if ($cf === null || ! $c->droits()->aSurSite('achats.consulter', $cf->site_id)) {
            throw ErreurMetier::introuvable('Consultation introuvable.');
        }

        return [...self::resume($cf), 'devis_retenu_id' => $cf->devis_retenu_id, 'motif_choix' => $cf->motif_choix,
            'motif_annulation' => $cf->motif_annulation, 'lignes' => self::lignes($id),
            'comparaison' => $this->comparaison($c, $id), 'historique' => Consultation::historique('consultation', $id)];
    }
}
