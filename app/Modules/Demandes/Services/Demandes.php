<?php

namespace App\Modules\Demandes\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Demandes\Models\Demande;
use App\Modules\Demandes\Models\LigneDemande;
use App\Modules\Socle\Models\Direction;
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

/**
 * Demandes de matériel : saisie, approbation ligne par ligne (ou rejet), service par bons de sortie (en une ou
 * plusieurs fois), clôture du reliquat, annulation.
 *
 * Les quantités servies ne sont pas recopiées : elles se lisent dans les bons de sortie encore valides.
 * Annuler un bon de sortie rend donc automatiquement les quantités à servir.
 */
class Demandes
{
    public function __construct(private readonly Journal $journal, private readonly Mouvements $mouvements) {}

    // ------------------------------------------------------------------ saisie
    public function saisir(Connecte $c, array $d): Demande
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('demandes.saisir', $siteId);
        $site = Emplacements::siteActif($siteId);
        $direction = Direction::find($d['direction_id']) ?? throw ErreurMetier::introuvable('Direction introuvable.');
        if (! $direction->actif) {
            throw ErreurMetier::regle('DIRECTION_INACTIVE', "La direction {$direction->code} est désactivée.");
        }
        $aujourdhui = Dates::aujourdhui()->toDateString();
        if (($d['date_souhaitee'] ?? null) !== null && $d['date_souhaitee'] < $aujourdhui) {
            throw ErreurMetier::regle('DATE_SOUHAITEE_PASSEE', 'La date souhaitée ne peut pas être déjà passée.');
        }
        $lignes = [];
        foreach ($d['lignes'] as $l) {
            [$article, $unite] = Mouvements::controlerArticle($l['article_id']);
            if (isset($lignes[$article->id])) {
                throw ErreurMetier::regle('ARTICLE_EN_DOUBLE', "{$article->reference} figure deux fois : regroupez les quantités sur une ligne.");
            }
            $lignes[$article->id] = [
                'q' => Quantites::controler($l['quantite'], $unite->decimales, $article->reference, $unite->code),
                'commentaire' => Texte::nettoyer($l['commentaire'] ?? null),
            ];
        }

        return DB::transaction(function () use ($c, $d, $site, $direction, $aujourdhui, $lignes) {
            $demande = Demande::create([
                'numero' => self::prochainNumero($site),
                'site_id' => $site->id,
                'direction_id' => $direction->id,
                'demandeur' => Texte::nettoyer($d['demandeur']),
                'service' => Texte::nettoyer($d['service'] ?? null),
                'objet' => Texte::nettoyer($d['objet']),
                'priorite' => $d['priorite'] ?? 'NORMALE',
                'date_demande' => $aujourdhui,
                'date_souhaitee' => $d['date_souhaitee'] ?? null,
                'canal' => $d['canal'] ?? 'MAGASIN',
                'statut' => 'SOUMISE',
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'saisie_par' => $c->id(),
            ])->refresh();
            $n = 0;
            foreach ($lignes as $articleId => $l) {
                LigneDemande::create(['demande_id' => $demande->id, 'ligne' => ++$n, 'article_id' => $articleId,
                    'quantite_demandee' => Quantites::versBase($l['q']), 'commentaire' => $l['commentaire']]);
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'demande', $demande->id,
                apres: ['numero' => $demande->numero, 'direction' => $direction->code, 'nb_lignes' => $n]);

            return $demande;
        });
    }

    /** DEM-PN-26-00012 : site, année, numéro sur 5 chiffres, sans trou. */
    private static function prochainNumero(Site $site): string
    {
        $jour = Dates::aujourdhui();
        $n = DB::selectOne(
            'insert into demandes.compteurs (site_id, annee, dernier_numero) values (?, ?, 1)
             on conflict (site_id, annee) do update set dernier_numero = demandes.compteurs.dernier_numero + 1
             returning dernier_numero', [$site->id, $jour->year])->dernier_numero;

        return sprintf('DEM-%s-%02d-%05d', $site->code, $jour->year % 100, $n);
    }

    // ------------------------------------------------------------------ approbation
    /** $d['lignes'] (facultatif) : [['ligne_id', 'quantite_approuvee'], …] ; une ligne non citée est approuvée en totalité. */
    public function approuver(Connecte $c, string $id, array $d): Demande
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $demande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('demandes.approuver', $demande->site_id);
            self::exigerStatut($demande, 'SOUMISE');
            if ($demande->saisie_par === $c->id()) {
                throw ErreurMetier::interdit('Une demande est approuvée par une autre personne que celle qui l\'a saisie.',
                    'APPROBATION_PAR_LE_DEMANDEUR');
            }
            $lignes = LigneDemande::where('demande_id', $demande->id)->get()->keyBy('id');
            $saisies = collect($d['lignes'] ?? [])->keyBy(fn ($l) => strtolower($l['ligne_id']));
            $inconnues = $saisies->keys()->diff($lignes->keys());
            if ($inconnues->isNotEmpty()) {
                throw ErreurMetier::regle('LIGNE_INCONNUE', 'Certaines lignes ne font pas partie de cette demande.', $inconnues->values()->all());
            }
            $total = 0;
            foreach ($lignes as $l) {
                $demandee = Quantites::milliemes($l->quantite_demandee);
                $approuvee = $demandee;
                if ($saisie = $saisies->get($l->id)) {
                    [$article, $unite] = Mouvements::controlerArticle($l->article_id);
                    $approuvee = (float) $saisie['quantite_approuvee'] == 0.0 ? 0
                        : Quantites::controler($saisie['quantite_approuvee'], $unite->decimales, $article->reference, $unite->code);
                    if ($approuvee > $demandee) {
                        throw ErreurMetier::regle('APPROUVE_SUPERIEUR', "{$article->reference} : on ne peut pas approuver plus que la "
                            .'quantité demandée ('.Quantites::texte($demandee).').');
                    }
                }
                $l->forceFill(['quantite_approuvee' => Quantites::versBase($approuvee)])->save();
                $total += $approuvee;
            }
            if ($total === 0) {
                throw ErreurMetier::regle('RIEN_APPROUVE', 'Aucune quantité approuvée : rejetez plutôt la demande, avec un motif.');
            }
            $demande->forceFill(['statut' => 'APPROUVEE', 'traitee_par' => $c->id(), 'traitee_le' => now(),
                'commentaire_traitement' => Texte::nettoyer($d['commentaire'] ?? null)])->save();
            $this->journal->ecrire($c->id(), 'APPROBATION', 'demande', $demande->id, apres: ['numero' => $demande->numero]);

            return $demande;
        });
    }

    public function rejeter(Connecte $c, string $id, string $motif): Demande
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            $demande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('demandes.approuver', $demande->site_id);
            self::exigerStatut($demande, 'SOUMISE');
            $demande->forceFill(['statut' => 'REJETEE', 'traitee_par' => $c->id(), 'traitee_le' => now(),
                'commentaire_traitement' => $motif])->save();
            $this->journal->ecrire($c->id(), 'REJET', 'demande', $demande->id, apres: ['numero' => $demande->numero, 'motif' => $motif]);

            return $demande;
        });
    }

    // ------------------------------------------------------------------ service
    /**
     * Sert tout ou partie de la demande par un bon de sortie (nature « sortie sur demande »).
     * $d['lignes'] : [['ligne_id', 'quantite', 'emplacement_id', 'lot', 'series'], …]
     */
    public function servir(Connecte $c, string $id, array $d): array
    {
        return DB::transaction(function () use ($c, $id, $d) {
            $demande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('stock.sortie.saisir', $demande->site_id);
            self::exigerStatut($demande, 'APPROUVEE');
            $lignes = LigneDemande::where('demande_id', $demande->id)->get()->keyBy('id');
            $servies = self::quantitesServies($demande->id);
            $aServir = [];
            $sortie = [];
            foreach ($d['lignes'] as $s) {
                $l = $lignes->get(strtolower($s['ligne_id']))
                    ?? throw ErreurMetier::regle('LIGNE_INCONNUE', 'Une ligne ne fait pas partie de cette demande.', ['ligne_id' => $s['ligne_id']]);
                if (isset($aServir[$l->id])) {
                    throw ErreurMetier::regle('LIGNE_EN_DOUBLE', 'Une ligne est citée deux fois.');
                }
                [$article, $unite] = Mouvements::controlerArticle($l->article_id);
                $q = Quantites::controler($s['quantite'], $unite->decimales, $article->reference, $unite->code);
                $reste = Quantites::milliemes($l->quantite_approuvee) - ($servies[$l->id] ?? 0);
                if ($q > $reste) {
                    throw ErreurMetier::regle('DEPASSE_RESTE', "{$article->reference} : il reste ".Quantites::texte($reste)
                        .' à servir sur cette demande ('.Quantites::texte($q).' demandé).', ['reste' => $reste / 1000]);
                }
                $aServir[$l->id] = $q;
                $sortie[] = ['article_id' => $l->article_id, 'quantite' => Quantites::versBase($q),
                    'emplacement_id' => $s['emplacement_id'] ?? null, 'lot' => $s['lot'] ?? null, 'series' => $s['series'] ?? []];
            }
            $direction = Direction::findOrFail($demande->direction_id);
            $piece = $this->mouvements->saisirSortie($c, [
                'site_id' => $demande->site_id,
                'nature' => 'SORTIE_DEMANDE',
                'direction_id' => $demande->direction_id,
                'demandeur' => $demande->demandeur,
                'beneficiaire' => trim(($demande->service ? "{$demande->service}, " : '').$direction->nom),
                'projet' => $demande->objet,
                'reference_externe' => $demande->numero,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null),
                'confirmer_doublon' => true,
                'reservation_demande_id' => $demande->id,       // la demande se sert sur sa propre réservation
                'lignes' => $sortie,
            ]);
            foreach ($aServir as $ligneId => $q) {
                DB::table('demandes.livraisons')->insert(['id' => (string) \Illuminate\Support\Str::uuid(), 'ligne_id' => $ligneId,
                    'piece_id' => $piece->id, 'quantite' => Quantites::versBase($q)]);
            }
            $this->journal->ecrire($c->id(), 'SERVICE', 'demande', $demande->id,
                apres: ['numero' => $demande->numero, 'bon_sortie' => $piece->numero]);

            return ['demande_id' => $demande->id, 'piece_id' => $piece->id, 'bon_sortie' => $piece->numero];
        });
    }

    /** @return array<string, int> [ligne_id => millièmes servis par des bons encore valides] */
    private static function quantitesServies(string $demandeId): array
    {
        return DB::table('demandes.livraisons as v')
            ->join('demandes.lignes as l', 'l.id', '=', 'v.ligne_id')
            ->join('stock.pieces as p', 'p.id', '=', 'v.piece_id')
            ->where('l.demande_id', $demandeId)->where('p.statut', 'VALIDE')
            ->groupBy('v.ligne_id')->select('v.ligne_id', DB::raw('sum(v.quantite) as q'))
            ->pluck('q', 'ligne_id')->map(fn ($q) => Quantites::milliemes($q))->all();
    }

    // ------------------------------------------------------------------ clôture et annulation
    /** Le reliquat ne sera pas servi (article abandonné, remplacé, demande devenue sans objet…). */
    public function cloturer(Connecte $c, string $id, string $motif): Demande
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            $demande = $this->verrouiller($c, $id);
            $c->droits()->exigerSite('demandes.gerer', $demande->site_id);
            self::exigerStatut($demande, 'APPROUVEE');
            $demande->forceFill(['statut' => 'CLOTUREE', 'cloturee_par' => $c->id(), 'motif_cloture' => $motif])->save();
            $this->journal->ecrire($c->id(), 'CLOTURE', 'demande', $demande->id, apres: ['numero' => $demande->numero, 'motif' => $motif]);

            return $demande;
        });
    }

    /** Annulation : tant que rien n'est servi. L'auteur peut annuler sa propre demande tant qu'elle attend son approbation. */
    public function annuler(Connecte $c, string $id, string $motif): Demande
    {
        return DB::transaction(function () use ($c, $id, $motif) {
            $demande = $this->verrouiller($c, $id);
            $auteur = $demande->saisie_par === $c->id() && $demande->statut === 'SOUMISE';
            if (! $auteur) {
                $c->droits()->exigerSite('demandes.gerer', $demande->site_id);
            }
            if (! in_array($demande->statut, ['SOUMISE', 'APPROUVEE'], true)) {
                self::exigerStatut($demande, 'SOUMISE');
            }
            if (array_sum(self::quantitesServies($demande->id)) > 0) {
                throw ErreurMetier::regle('DEJA_SERVIE', "La demande {$demande->numero} est déjà servie en partie : clôturez le reliquat "
                    .'au lieu de l\'annuler.');
            }
            $demande->forceFill(['statut' => 'ANNULEE', 'cloturee_par' => $c->id(), 'motif_cloture' => $motif])->save();
            $this->journal->ecrire($c->id(), 'ANNULATION', 'demande', $demande->id, apres: ['numero' => $demande->numero, 'motif' => $motif]);

            return $demande;
        });
    }

    private function verrouiller(Connecte $c, string $id): Demande
    {
        $demande = Demande::whereKey($id)->lockForUpdate()->first();
        if ($demande === null || ! $c->droits()->aSurSite('demandes.consulter', $demande->site_id)) {
            throw ErreurMetier::introuvable('Demande introuvable.');
        }

        return $demande;
    }

    private static function exigerStatut(Demande $demande, string $attendu): void
    {
        if ($demande->statut !== $attendu) {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "La demande {$demande->numero} est « "
                .mb_strtolower(Demande::STATUTS[$demande->statut]).' » : cette action n\'est plus possible.',
                ['statut' => $demande->statut]);
        }
    }

    // ------------------------------------------------------------------ consultation
    private static function requete(): Builder
    {
        $approuve = '(select coalesce(sum(l.quantite_approuvee), 0) from demandes.lignes l where l.demande_id = d.id)';
        $servi = "(select coalesce(sum(v.quantite), 0) from demandes.livraisons v
                     join demandes.lignes l on l.id = v.ligne_id
                     join stock.pieces p on p.id = v.piece_id and p.statut = 'VALIDE'
                    where l.demande_id = d.id)";

        return DB::table('demandes.demandes as d')
            ->join('socle.sites as si', 'si.id', '=', 'd.site_id')
            ->join('socle.directions as di', 'di.id', '=', 'd.direction_id')
            ->join('socle.utilisateurs as u', 'u.id', '=', 'd.saisie_par')
            ->leftJoin('socle.localites as lo', 'lo.id', '=', 'd.localite_id')
            ->select('d.*', 'si.code as site', 'di.code as direction_code', 'di.nom as direction', 'u.nom_complet as saisie_par_nom',
                'lo.nom as localite',
                DB::raw('(select count(*) from demandes.lignes l where l.demande_id = d.id) as nb_lignes'),
                DB::raw("{$approuve} as total_approuve"), DB::raw("{$servi} as total_servi"));
    }

    /** ?site_id=&direction_id=&statut=&priorite=&a_servir=1&recherche= */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $droits = $c->droits();
        if (! $droits->a('demandes.consulter') && ! $droits->a('demandes.saisir')) {
            throw ErreurMetier::interdit('Vous n\'avez pas accès aux demandes de matériel.', 'PERMISSION_REFUSEE');
        }
        // Ses propres demandes toujours ; celles des autres seulement sur les sites où l'on peut consulter.
        $q->where(fn ($w) => $w->where('d.saisie_par', $c->id())
            ->orWhere(fn ($x) => $droits->filtrerSites($x->whereRaw('true'), 'demandes.consulter', 'd.site_id')));
        if ($f['miennes'] ?? false) {
            $q->where('d.saisie_par', $c->id());
        }
        foreach (['site_id', 'direction_id', 'statut', 'priorite'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("d.{$champ}", $v);
            }
        }
        if ($f['a_servir'] ?? false) {
            $q->where('d.statut', 'APPROUVEE')->whereRaw("(select coalesce(sum(v.quantite), 0) from demandes.livraisons v
                     join demandes.lignes l on l.id = v.ligne_id
                     join stock.pieces p on p.id = v.piece_id and p.statut = 'VALIDE'
                    where l.demande_id = d.id) < (select coalesce(sum(l.quantite_approuvee), 0) from demandes.lignes l where l.demande_id = d.id)");
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('d.numero', 'ilike', $motif)->orWhere('d.demandeur', 'ilike', $motif)
                ->orWhere('d.objet', 'ilike', $motif)->orWhere('d.service', 'ilike', $motif));
        }

        // Les urgentes d'abord, puis les plus anciennes : c'est l'ordre dans lequel le magasin doit servir.
        return $q->orderByRaw("case when d.priorite = 'URGENTE' then 0 else 1 end")->orderBy('d.date_demande')->orderBy('d.numero');
    }

    public static function resume(object $d): array
    {
        $approuve = Quantites::milliemes($d->total_approuve);
        $servi = Quantites::milliemes($d->total_servi);
        $avancement = in_array($d->statut, ['APPROUVEE', 'CLOTUREE'], true)
            ? ($servi === 0 ? 'NON_SERVIE' : ($servi < $approuve ? 'PARTIELLE' : 'SERVIE')) : null;

        return [
            'id' => $d->id, 'numero' => $d->numero, 'site_id' => $d->site_id, 'site' => $d->site,
            'direction_id' => $d->direction_id, 'direction' => $d->direction, 'direction_code' => $d->direction_code,
            'demandeur' => $d->demandeur, 'service' => $d->service,
            'demandeur_id' => $d->demandeur_id ?? null, 'departement_id' => $d->departement_id ?? null, 'localite' => $d->localite ?? null, 'objet' => $d->objet, 'priorite' => $d->priorite,
            'date_demande' => substr($d->date_demande, 0, 10),
            'date_souhaitee' => $d->date_souhaitee ? substr($d->date_souhaitee, 0, 10) : null,
            'canal' => $d->canal, 'statut' => $d->statut, 'libelle_statut' => Demande::STATUTS[$d->statut],
            'avancement' => $avancement, 'libelle_avancement' => $avancement ? Demande::AVANCEMENTS[$avancement] : null,
            'nb_lignes' => (int) $d->nb_lignes, 'saisie_par' => $d->saisie_par_nom, 'saisie_par_id' => $d->saisie_par,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $d = self::requete()->where('d.id', $id)->first();
        if ($d === null || ($d->saisie_par !== $c->id() && ! $c->droits()->aSurSite('demandes.consulter', $d->site_id))) {
            throw ErreurMetier::introuvable('Demande introuvable.');
        }
        $servies = self::quantitesServies($d->id);
        // Disponible au magasin (hors quarantaine), pour aider l'approbateur et le magasinier.
        $disponibles = DB::table('stock.stocks as s')->join('stock.emplacements as e', 'e.id', '=', 's.emplacement_id')
            ->join('demandes.lignes as l', 'l.article_id', '=', 's.article_id')
            ->where('l.demande_id', $d->id)->where('s.site_id', $d->site_id)->where('e.type_emplacement', '<>', 'QUARANTAINE')
            ->groupBy('s.article_id')->select('s.article_id', DB::raw('sum(s.quantite) as q'))->pluck('q', 'article_id');
        $lignes = DB::table('demandes.lignes as l')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->where('l.demande_id', $d->id)->orderBy('l.ligne')
            ->get(['l.id', 'l.ligne', 'l.article_id', 'a.reference', 'a.designation', 'a.mode_suivi', 'u.code as unite',
                   'l.quantite_demandee', 'l.quantite_approuvee', 'l.commentaire'])
            ->map(function ($l) use ($servies, $disponibles) {
                $servie = $servies[$l->id] ?? 0;
                $approuvee = $l->quantite_approuvee === null ? null : Quantites::milliemes($l->quantite_approuvee);

                return [
                    ...(array) $l,
                    'quantite_demandee' => Quantites::nombre($l->quantite_demandee),
                    'quantite_approuvee' => $approuvee === null ? null : $approuvee / 1000,
                    'quantite_servie' => $servie / 1000,
                    'reste_a_servir' => $approuvee === null ? null : max(0, $approuvee - $servie) / 1000,
                    'disponible_magasin' => Quantites::nombre($disponibles[$l->article_id] ?? 0),
                ];
            })->all();
        $livraisons = DB::table('demandes.livraisons as v')
            ->join('demandes.lignes as l', 'l.id', '=', 'v.ligne_id')
            ->join('stock.pieces as p', 'p.id', '=', 'v.piece_id')
            ->where('l.demande_id', $d->id)
            ->groupBy('p.id', 'p.numero', 'p.date_piece', 'p.statut')
            ->orderBy('p.date_piece')->orderBy('p.numero')
            ->get(['p.id', 'p.numero', 'p.date_piece', 'p.statut'])
            ->map(fn ($p) => ['piece_id' => $p->id, 'numero' => $p->numero, 'date' => substr($p->date_piece, 0, 10), 'statut' => $p->statut])
            ->all();
        $nom = fn (?string $uid) => $uid ? DB::table('socle.utilisateurs')->where('id', $uid)->value('nom_complet') : null;

        return [
            ...self::resume($d),
            'commentaire' => $d->commentaire,
            'traitee_par' => $nom($d->traitee_par),
            'traitee_le' => $d->traitee_le ? Carbon::parse($d->traitee_le)->toIso8601String() : null,
            'commentaire_traitement' => $d->commentaire_traitement,
            'cloturee_par' => $nom($d->cloturee_par),
            'motif_cloture' => $d->motif_cloture,
            'lignes' => $lignes,
            'bons_de_sortie' => $livraisons,
            'historique' => Consultation::historique('demande', $d->id),
        ];
    }
}
