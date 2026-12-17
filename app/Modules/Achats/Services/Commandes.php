<?php

namespace App\Modules\Achats\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Achats\Models\Commande;
use App\Modules\Achats\Models\Fournisseur;
use App\Modules\Achats\Models\LigneCommande;
use App\Modules\Socle\Models\Site;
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
 * Bons de commande : saisie (modifiable tant qu'il n'est pas validé), validation par une autre personne,
 * réceptions en une ou plusieurs fois (chacune crée un bon d'entrée), clôture du reliquat, annulation.
 *
 * Les quantités reçues ne sont pas recopiées : elles se lisent dans les bons d'entrée encore valides.
 * Annuler un bon d'entrée en stock remet donc automatiquement la quantité en reliquat.
 */
class Commandes
{
    public function __construct(private readonly Journal $journal, private readonly Mouvements $mouvements) {}

    // ------------------------------------------------------------------ saisie et modification
    public function saisir(Connecte $c, array $d): Commande
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('achats.commandes.saisir', $siteId);
        // Bon déjà passé et validé par le service achats (hors application) : on l'enregistre directement validé.
        $externe = (bool) ($d['externe'] ?? false);
        if ($externe) {
            $c->droits()->exigerSite('achats.commandes.valider', $siteId);
            if (trim((string) ($d['numero_achats'] ?? '')) === '') {
                throw ErreurMetier::regle('NUMERO_ACHATS_REQUIS', 'Indiquez le numéro du bon de commande du service achats.');
            }
            if (($d['date_commande'] ?? null) && $d['date_commande'] > Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_COMMANDE_FUTURE', 'La date du bon de commande ne peut pas être dans le futur.');
            }
        } else {
            self::controlerDateLivraison($d['date_livraison_prevue'] ?? null);
        }
        $site = Emplacements::siteActif($siteId);
        $fournisseur = self::fournisseurActif($d['fournisseur_id']);
        $lignes = self::controlerLignes($d['lignes']);
        if ($externe && ($n = Texte::nettoyer($d['numero_achats'])) !== null
            && DB::table('achats.commandes')->where('fournisseur_id', $fournisseur->id)->where('numero_achats', $n)->where('statut', '<>', 'ANNULEE')->exists()) {
            throw ErreurMetier::conflit("Le bon {$n} du service achats est déjà enregistré pour {$fournisseur->nom}.", 'BON_ACHATS_DEJA_ENREGISTRE');
        }

        return DB::transaction(function () use ($c, $d, $site, $fournisseur, $lignes, $externe) {
            $commande = Commande::create([
                'numero' => self::prochainNumero($site),
                'site_id' => $site->id,
                'fournisseur_id' => $fournisseur->id,
                'objet' => Texte::nettoyer($d['objet']),
                'date_commande' => ($externe ? ($d['date_commande'] ?? null) : null) ?? Dates::aujourdhui()->toDateString(),
                'date_livraison_prevue' => $d['date_livraison_prevue']
                    ?? ($fournisseur->delai_jours ? Dates::aujourdhui()->addDays($fournisseur->delai_jours)->toDateString() : null),
                'devise' => $d['devise'] ?? 'XAF',
                'reference_fournisseur' => Texte::nettoyer($d['reference_fournisseur'] ?? null),
                // Toujours créé « saisi » : la base refuse d'ajouter des lignes à un bon validé (trigger achats.lignes_immuables)
                'statut' => 'SAISIE',
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'saisie_par' => $c->id(),
                'externe' => $externe,
                'numero_achats' => $externe ? Texte::nettoyer($d['numero_achats']) : null,
            ])->refresh();
            self::ecrireLignes($commande, $lignes);
            if ($externe) {
                // Bon déjà validé par le service achats : validé une fois ses lignes écrites
                $commande->forceFill(['statut' => 'VALIDEE', 'validee_par' => $c->id(), 'validee_le' => now()])->save();
            }
            if ($externe) {
                // Pas de « à valider » : le bon l'est déjà. La validation prévient les magasiniers du site (livraison attendue).
                $this->journal->ecrire($c->id(), 'ENREGISTREMENT_ACHATS', 'commande', $commande->id,
                    apres: ['numero' => $commande->numero, 'numero_achats' => $commande->numero_achats, 'fournisseur' => $fournisseur->code,
                        'nb_lignes' => count($lignes)]);
                $this->journal->ecrire($c->id(), 'VALIDATION', 'commande', $commande->id,
                    apres: ['numero' => $commande->numero, 'montant' => self::montant($commande->id), 'externe' => true]);
            } else {
                $this->journal->ecrire($c->id(), 'CREATION', 'commande', $commande->id,
                    apres: ['numero' => $commande->numero, 'fournisseur' => $fournisseur->code, 'nb_lignes' => count($lignes)]);
            }

            return $commande;
        });
    }

    /** Tant qu'il n'est pas validé, un bon se corrige librement ; ses lignes sont remplacées si elles sont fournies. */
    public function modifier(Connecte $c, string $id, array $d): Commande
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $commande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.commandes.saisir', $commande->site_id);
            self::exigerStatut($commande, 'SAISIE');
            $champs = [];
            if (isset($d['fournisseur_id'])) {
                $champs['fournisseur_id'] = self::fournisseurActif($d['fournisseur_id'])->id;
            }
            foreach (['objet', 'reference_fournisseur', 'commentaire'] as $champ) {
                if (array_key_exists($champ, $d)) {
                    $champs[$champ] = Texte::nettoyer($d[$champ]);
                }
            }
            if (array_key_exists('date_livraison_prevue', $d)) {
                self::controlerDateLivraison($d['date_livraison_prevue']);
                $champs['date_livraison_prevue'] = $d['date_livraison_prevue'];
            }
            if (isset($d['devise'])) {
                $champs['devise'] = $d['devise'];
            }
            $commande->fill($champs)->save();
            if (isset($d['lignes'])) {
                $lignes = self::controlerLignes($d['lignes']);
                LigneCommande::where('commande_id', $commande->id)->delete();
                self::ecrireLignes($commande, $lignes);
            }
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'commande', $commande->id, apres: ['numero' => $commande->numero]);

            return $commande;
        });
    }

    private static function fournisseurActif(string $id): Fournisseur
    {
        $f = Fournisseur::find($id) ?? throw ErreurMetier::introuvable('Fournisseur introuvable.');
        if (! $f->actif) {
            throw ErreurMetier::regle('FOURNISSEUR_INACTIF', "Le fournisseur {$f->nom} est désactivé.");
        }

        return $f;
    }

    private static function controlerDateLivraison(?string $date): void
    {
        if ($date !== null && $date < Dates::aujourdhui()->toDateString()) {
            throw ErreurMetier::regle('DATE_LIVRAISON_PASSEE', 'La date de livraison prévue ne peut pas être déjà passée.');
        }
    }

    /** @return array<string, array{q: int, prix: string, commentaire: ?string}> par article */
    private static function controlerLignes(array $saisies): array
    {
        $lignes = [];
        foreach ($saisies as $l) {
            [$article, $unite] = Mouvements::controlerArticle($l['article_id']);
            if (isset($lignes[$article->id])) {
                throw ErreurMetier::regle('ARTICLE_EN_DOUBLE', "{$article->reference} figure deux fois : regroupez les quantités sur une ligne.");
            }
            $lignes[$article->id] = [
                'q' => Quantites::controler($l['quantite'], $unite->decimales, $article->reference, $unite->code),
                'prix' => number_format((float) ($l['prix_unitaire'] ?? 0), 2, '.', ''),
                'commentaire' => Texte::nettoyer($l['commentaire'] ?? null),
                // Saisie par conditionnement (« 10 CARTON de 12 ») : gardée pour l'impression du bon de commande
                'conditionnement_id' => ($l['conditionnement_id'] ?? null) ?: null,
                'nombre' => ($l['conditionnement_id'] ?? null) ? ($l['nombre'] ?? null) : null,
                'par_conditionnement' => ($l['conditionnement_id'] ?? null) ? ($l['quantite_par_conditionnement'] ?? null) : null,
            ];
        }

        return $lignes;
    }

    private static function ecrireLignes(Commande $commande, array $lignes): void
    {
        $n = 0;
        foreach ($lignes as $articleId => $l) {
            LigneCommande::create(['commande_id' => $commande->id, 'ligne' => ++$n, 'article_id' => $articleId,
                'quantite' => Quantites::versBase($l['q']), 'prix_unitaire' => $l['prix'], 'commentaire' => $l['commentaire'],
                'conditionnement_id' => $l['conditionnement_id'] ?? null, 'nombre_conditionnements' => $l['nombre'] ?? null,
                'quantite_par_conditionnement' => $l['par_conditionnement'] ?? null]);
        }
    }

    /** BC-PN-26-00007 : site, année, numéro sur 5 chiffres, sans trou. */
    private static function prochainNumero(Site $site): string
    {
        $jour = Dates::aujourdhui();
        $n = DB::selectOne(
            'insert into achats.compteurs (site_id, annee, dernier_numero) values (?, ?, 1)
             on conflict (site_id, annee) do update set dernier_numero = achats.compteurs.dernier_numero + 1
             returning dernier_numero', [$site->id, $jour->year])->dernier_numero;

        return sprintf('BC-%s-%02d-%05d', $site->code, $jour->year % 100, $n);
    }

    // ------------------------------------------------------------------ validation
    public function valider(Connecte $c, string $id): Commande
    {
        return DB::transaction(function () use ($c, $id) {
            $commande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.commandes.valider', $commande->site_id);
            self::exigerStatut($commande, 'SAISIE');
            if ($commande->saisie_par === $c->id()) {
                throw ErreurMetier::interdit('Un bon de commande est validé par une autre personne que celle qui l\'a saisi.',
                    'VALIDATION_PAR_LE_REDACTEUR');
            }
            self::fournisseurActif($commande->fournisseur_id);
            $commande->forceFill(['statut' => 'VALIDEE', 'validee_par' => $c->id(), 'validee_le' => now()])->save();
            $this->journal->ecrire($c->id(), 'VALIDATION', 'commande', $commande->id,
                apres: ['numero' => $commande->numero, 'montant' => self::montant($commande->id)]);

            return $commande;
        });
    }

    // ------------------------------------------------------------------ réception
    /**
     * Réception d'une livraison du fournisseur : crée un bon d'entrée (réception fournisseur) qui porte le numéro
     * du bon de commande et celui du bon de livraison.
     * $d['lignes'] : [['ligne_id', 'quantite', 'emplacement_id', 'lot', 'date_peremption', 'series'], …]
     */
    public function receptionner(Connecte $c, string $id, array $d): array
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $commande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('stock.entree.saisir', $commande->site_id);
            self::exigerStatut($commande, 'VALIDEE');
            $lignes = LigneCommande::where('commande_id', $commande->id)->get()->keyBy('id');
            $recues = self::quantitesRecues($commande->id);
            $aRecevoir = [];
            $prixRecus = [];
            $entree = [];
            foreach ($d['lignes'] as $s) {
                $l = $lignes->get(strtolower($s['ligne_id']))
                    ?? throw ErreurMetier::regle('LIGNE_INCONNUE', 'Une ligne ne fait pas partie de ce bon de commande.', ['ligne_id' => $s['ligne_id']]);
                if (isset($aRecevoir[$l->id])) {
                    throw ErreurMetier::regle('LIGNE_EN_DOUBLE', 'Une ligne est citée deux fois.');
                }
                [$article, $unite] = Mouvements::controlerArticle($l->article_id);
                $q = Quantites::controler($s['quantite'], $unite->decimales, $article->reference, $unite->code);
                $reste = Quantites::milliemes($l->quantite) - ($recues[$l->id] ?? 0);
                if ($q > $reste) {
                    throw ErreurMetier::regle('DEPASSE_RESTE', "{$article->reference} : il reste ".Quantites::texte($reste)
                        .' à recevoir sur ce bon de commande ('.Quantites::texte($q).' livré). Un surplus se règle avec le '
                        .'fournisseur, ou se saisit en bon d\'entrée séparé.', ['reste' => $reste / 1000]);
                }
                $aRecevoir[$l->id] = $q;
                $prixRecus[$l->article_id] = (float) $l->prix_unitaire;
                // Le prix du bon de commande fixe le coût d'entrée (CUMP), s'il est en francs CFA.
                $entree[] = ['article_id' => $l->article_id, 'quantite' => Quantites::versBase($q),
                    'prix_unitaire' => $commande->devise === 'XAF' && (float) $l->prix_unitaire > 0 ? (float) $l->prix_unitaire : null,
                    'emplacement_id' => $s['emplacement_id'] ?? null, 'lot' => $s['lot'] ?? null,
                    'date_peremption' => $s['date_peremption'] ?? null, 'series' => $s['series'] ?? []];
            }
            $fournisseur = Fournisseur::findOrFail($commande->fournisseur_id);
            $piece = $this->mouvements->saisirEntree($c, [
                'site_id' => $commande->site_id,
                'nature' => 'RECEPTION_FOURNISSEUR',
                'date_piece' => $d['date_reception'] ?? null,
                'fournisseur' => $fournisseur->nom,
                'fournisseur_id' => $fournisseur->id,
                'numero_bl' => Texte::nettoyer($d['numero_bl']),
                'reference_externe' => $commande->numero,
                'projet' => $commande->objet,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'confirmer_doublon' => true,
                'lignes' => $entree,
            ]);
            foreach ($aRecevoir as $ligneId => $q) {
                DB::table('achats.receptions')->insert(['id' => (string) Str::uuid(), 'ligne_id' => $ligneId,
                    'piece_id' => $piece->id, 'quantite' => Quantites::versBase($q)]);
            }
            // Liens article ↔ fournisseur : dernier prix payé et dernière livraison (le lien est créé s'il manquait)
            foreach ($prixRecus as $articleId => $prix) {
                ArticlesFournisseurs::lier($articleId, $fournisseur->id, $prix > 0 ? $prix : null, $commande->devise, \Illuminate\Support\Carbon::parse($piece->date_piece)->toDateString());
            }
            $this->journal->ecrire($c->id(), 'RECEPTION', 'commande', $commande->id,
                apres: ['numero' => $commande->numero, 'bon_entree' => $piece->numero, 'numero_bl' => $piece->numero_bl]);

            return ['commande_id' => $commande->id, 'piece_id' => $piece->id, 'bon_entree' => $piece->numero];
        });
    }

    /** @return array<string, int> [ligne_id => millièmes reçus par des bons d'entrée encore valides] */
    private static function quantitesRecues(string $commandeId): array
    {
        return DB::table('achats.receptions as r')
            ->join('achats.lignes as l', 'l.id', '=', 'r.ligne_id')
            ->join('stock.pieces as p', 'p.id', '=', 'r.piece_id')
            ->where('l.commande_id', $commandeId)->where('p.statut', 'VALIDE')
            ->groupBy('r.ligne_id')->select('r.ligne_id', DB::raw('sum(r.quantite) as q'))
            ->pluck('q', 'ligne_id')->map(fn ($q) => Quantites::milliemes($q))->all();
    }

    private static function montant(string $commandeId): float
    {
        return round((float) DB::table('achats.lignes')->where('commande_id', $commandeId)->sum(DB::raw('quantite * prix_unitaire')), 2);
    }

    // ------------------------------------------------------------------ clôture et annulation
    /** Le reliquat ne sera pas livré (rupture chez le fournisseur, commande partiellement abandonnée…). */
    public function cloturer(Connecte $c, string $id, string $motif): Commande
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            $commande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('achats.commandes.gerer', $commande->site_id);
            self::exigerStatut($commande, 'VALIDEE');
            $commande->forceFill(['statut' => 'CLOTUREE', 'cloturee_par' => $c->id(), 'motif_cloture' => $motif])->save();
            $this->journal->ecrire($c->id(), 'CLOTURE', 'commande', $commande->id, apres: ['numero' => $commande->numero, 'motif' => $motif]);

            return $commande;
        });
    }

    /** Annulation : tant que rien n'est reçu. Le rédacteur peut annuler son bon tant qu'il n'est pas validé. */
    public function annuler(Connecte $c, string $id, string $motif): Commande
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            $commande = $this->verrouiller($c, $id);
            if (! ($commande->saisie_par === $c->id() && $commande->statut === 'SAISIE')) {
                $c->droits()->exigerSite('achats.commandes.gerer', $commande->site_id);
            }
            if (! in_array($commande->statut, ['SAISIE', 'VALIDEE'], true)) {
                self::exigerStatut($commande, 'SAISIE');
            }
            if (array_sum(self::quantitesRecues($commande->id)) > 0) {
                throw ErreurMetier::regle('DEJA_RECUE', "Le bon de commande {$commande->numero} est déjà reçu en partie : clôturez le "
                    .'reliquat au lieu de l\'annuler.');
            }
            $commande->forceFill(['statut' => 'ANNULEE', 'cloturee_par' => $c->id(), 'motif_cloture' => $motif])->save();
            $this->journal->ecrire($c->id(), 'ANNULATION', 'commande', $commande->id, apres: ['numero' => $commande->numero, 'motif' => $motif]);

            return $commande;
        });
    }

    private function verrouiller(Connecte $c, string $id): Commande
    {
        $commande = Commande::whereKey($id)->lockForUpdate()->first();
        if ($commande === null || ! $c->droits()->aSurSite('achats.consulter', $commande->site_id)) {
            throw ErreurMetier::introuvable('Bon de commande introuvable.');
        }

        return $commande;
    }

    private static function exigerStatut(Commande $commande, string $attendu): void
    {
        if ($commande->statut !== $attendu) {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "Le bon de commande {$commande->numero} est « "
                .mb_strtolower(Commande::STATUTS[$commande->statut]).' » : cette action n\'est plus possible.', ['statut' => $commande->statut]);
        }
    }

    // ------------------------------------------------------------------ consultation
    private const SQL_COMMANDE = '(select coalesce(sum(l.quantite), 0) from achats.lignes l where l.commande_id = c.id)';

    private const SQL_RECU = "(select coalesce(sum(r.quantite), 0) from achats.receptions r
                                 join achats.lignes l on l.id = r.ligne_id
                                 join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE'
                                where l.commande_id = c.id)";

    private static function requete(): Builder
    {
        return DB::table('achats.commandes as c')
            ->join('socle.sites as si', 'si.id', '=', 'c.site_id')
            ->join('achats.fournisseurs as f', 'f.id', '=', 'c.fournisseur_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'c.saisie_par')
            ->select('c.*', 'si.code as site', 'f.code as fournisseur_code', 'f.nom as fournisseur', 'u.nom_complet as saisie_par_nom',
                DB::raw('(select count(*) from achats.lignes l where l.commande_id = c.id) as nb_lignes'),
                DB::raw('(select coalesce(sum(l.quantite * l.prix_unitaire), 0) from achats.lignes l where l.commande_id = c.id) as montant'),
                DB::raw(self::SQL_COMMANDE.' as total_commande'), DB::raw(self::SQL_RECU.' as total_recu'));
    }

    /** ?site_id=&fournisseur_id=&statut=&a_recevoir=1&en_retard=1&recherche= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'achats.consulter', 'c.site_id');
        foreach (['site_id', 'fournisseur_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("c.{$champ}", $v);
            }
        }
        if (($f['a_recevoir'] ?? false) || ($f['en_retard'] ?? false)) {
            $q->where('c.statut', 'VALIDEE')->whereRaw(self::SQL_RECU.' < '.self::SQL_COMMANDE);
        }
        if ($f['en_retard'] ?? false) {
            $q->whereNotNull('c.date_livraison_prevue')->where('c.date_livraison_prevue', '<', Dates::aujourdhui()->toDateString());
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('c.numero', 'ilike', $motif)->orWhere('c.objet', 'ilike', $motif)
                ->orWhere('c.reference_fournisseur', 'ilike', $motif)->orWhere('c.numero_achats', 'ilike', $motif)->orWhere('f.nom', 'ilike', $motif));
        }

        return $q->orderByDesc('c.date_commande')->orderByDesc('c.numero');
    }

    public static function resume(object $c): array
    {
        $commande = Quantites::milliemes($c->total_commande);
        $recu = Quantites::milliemes($c->total_recu);
        $avancement = in_array($c->statut, ['VALIDEE', 'CLOTUREE'], true)
            ? ($recu === 0 ? 'NON_RECUE' : ($recu < $commande ? 'PARTIELLE' : 'RECUE')) : null;
        $prevue = $c->date_livraison_prevue ? substr($c->date_livraison_prevue, 0, 10) : null;

        return [
            'id' => $c->id, 'numero' => $c->numero, 'site_id' => $c->site_id, 'site' => $c->site,
            'fournisseur_id' => $c->fournisseur_id, 'fournisseur' => $c->fournisseur, 'fournisseur_code' => $c->fournisseur_code,
            'objet' => $c->objet, 'date_commande' => substr($c->date_commande, 0, 10), 'date_livraison_prevue' => $prevue,
            'devise' => $c->devise, 'montant' => round((float) $c->montant, 2), 'reference_fournisseur' => $c->reference_fournisseur,
            'externe' => (bool) ($c->externe ?? false), 'numero_achats' => $c->numero_achats ?? null,
            'statut' => $c->statut, 'libelle_statut' => Commande::STATUTS[$c->statut],
            'avancement' => $avancement, 'libelle_avancement' => $avancement ? Commande::AVANCEMENTS[$avancement] : null,
            'en_retard' => $c->statut === 'VALIDEE' && $avancement !== 'RECUE' && $prevue !== null
                && $prevue < Dates::aujourdhui()->toDateString(),
            'nb_lignes' => (int) $c->nb_lignes, 'saisie_par' => $c->saisie_par_nom, 'saisie_par_id' => $c->saisie_par,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $cmd = self::requete()->where('c.id', $id)->first();
        if ($cmd === null || ! $c->droits()->aSurSite('achats.consulter', $cmd->site_id)) {
            throw ErreurMetier::introuvable('Bon de commande introuvable.');
        }
        $recues = self::quantitesRecues($cmd->id);
        $lignes = DB::table('achats.lignes as l')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->leftJoin('catalogue.conditionnements as k', 'k.id', '=', 'l.conditionnement_id')
            ->where('l.commande_id', $cmd->id)->orderBy('l.ligne')
            ->get(['l.id', 'l.ligne', 'l.article_id', 'a.reference', 'a.designation', 'a.mode_suivi', 'a.perissable', 'u.code as unite',
                   'l.quantite', 'l.prix_unitaire', 'l.commentaire', 'l.conditionnement_id', 'k.code as conditionnement',
                   'l.nombre_conditionnements', 'l.quantite_par_conditionnement'])
            ->map(function ($l) use ($recues) {
                $commandee = Quantites::milliemes($l->quantite);
                $recue = $recues[$l->id] ?? 0;

                return [
                    ...(array) $l,
                    'perissable' => (bool) $l->perissable,
                    'quantite' => $commandee / 1000,
                    'prix_unitaire' => round((float) $l->prix_unitaire, 2),
                    'montant' => round($commandee / 1000 * (float) $l->prix_unitaire, 2),
                    'quantite_recue' => $recue / 1000,
                    'reste_a_recevoir' => max(0, $commandee - $recue) / 1000,
                    'nombre_conditionnements' => $l->nombre_conditionnements === null ? null : Quantites::nombre($l->nombre_conditionnements),
                    'quantite_par_conditionnement' => $l->quantite_par_conditionnement === null ? null
                        : Quantites::nombre($l->quantite_par_conditionnement),
                ];
            })->all();
        $receptions = DB::table('achats.receptions as r')
            ->join('achats.lignes as l', 'l.id', '=', 'r.ligne_id')
            ->join('stock.pieces as p', 'p.id', '=', 'r.piece_id')
            ->where('l.commande_id', $cmd->id)
            ->groupBy('p.id', 'p.numero', 'p.numero_bl', 'p.date_piece', 'p.statut')
            ->orderBy('p.date_piece')->orderBy('p.numero')
            ->get(['p.id', 'p.numero', 'p.numero_bl', 'p.date_piece', 'p.statut'])
            ->map(fn ($p) => ['piece_id' => $p->id, 'numero' => $p->numero, 'numero_bl' => $p->numero_bl,
                              'date' => substr($p->date_piece, 0, 10), 'statut' => $p->statut])->all();
        $nom = fn (?string $uid) => $uid ? DB::table('socle.utilisateurs')->where('id', $uid)->value('nom_complet') : null;

        return [
            ...self::resume($cmd),
            'commentaire' => $cmd->commentaire,
            'validee_par' => $nom($cmd->validee_par),
            'validee_le' => $cmd->validee_le ? Carbon::parse($cmd->validee_le)->toIso8601String() : null,
            'cloturee_par' => $nom($cmd->cloturee_par),
            'motif_cloture' => $cmd->motif_cloture,
            'lignes' => $lignes,
            'bons_d_entree' => $receptions,
            'historique' => Consultation::historique('commande', $cmd->id),
        ];
    }
}
