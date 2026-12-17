<?php

namespace App\Modules\Prets\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Organisation\Services\Organisation;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Piece;
use App\Modules\Stock\Services\Emplacements;
use App\Modules\Stock\Services\Mouvements;
use App\Modules\Stock\Services\Quantites;
use App\Modules\Stock\Services\Suivi;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Prêts de matériel aux agents (la soudeuse emportée pour une intervention, rendue à la fin) et affectations durables
 * (ordinateur, téléphone…, sans date de retour).
 *
 * Le prêt fait sortir le matériel du stock par un bon de sortie de nature PRET (pas compté comme consommation) ; chaque
 * retour le fait rentrer par un bon d'entrée RETOUR_PRET, avec l'état constaté : bon (remis en stock), à réviser ou en
 * panne (zone de quarantaine du site s'il y en a une), perdu (ne rentre pas ; numéro de série « perdu »). Un prêt peut
 * revenir en plusieurs fois ; il est « rendu » quand toutes ses lignes sont soldées.
 */
class Prets
{
    public const PERMISSION_VOIR = 'prets.consulter';

    public const PERMISSION_GERER = 'prets.gerer';

    public const TYPES = ['PRET' => 'Prêt', 'AFFECTATION' => 'Affectation durable'];

    public const ETATS = ['BON' => 'Bon état', 'A_REVISER' => 'À réviser', 'EN_PANNE' => 'En panne', 'PERDU' => 'Perdu'];

    public const STATUTS = ['EN_COURS' => 'En cours', 'RENDU' => 'Rendu', 'ANNULE' => 'Annulé'];

    /** Ce qui se prête : un prêt ne porte que sur de l'outillage ; une affectation durable aussi sur de l'équipement. */
    public const TYPES_ARTICLES = ['PRET' => ['OUTILLAGE'], 'AFFECTATION' => ['OUTILLAGE', 'EQUIPEMENT']];

    /** Refuse un article qui n'est pas de l'outillage (ou de l'équipement pour une affectation). */
    public static function controlerOutil(object $article, string $type): void
    {
        if (! in_array($article->type_article, self::TYPES_ARTICLES[$type], true)) {
            throw ErreurMetier::regle('ARTICLE_PAS_OUTIL', "{$article->reference} n'est pas classé « Outillage »"
                .($type === 'AFFECTATION' ? ' ni « Équipement »' : '').' : il ne se prête pas. S\'il est utilisé sur le chantier, faites '
                .'un bon de sortie ; si c\'est bien un outil, changez son type sur la fiche de l\'article.', ['article_id' => $article->id]);
        }
    }

    public function __construct(private readonly Mouvements $mouvements, private readonly Journal $journal) {}

    // ================================================================== prêter
    /**
     * $d : site_id, type_pret (PRET | AFFECTATION), demandeur_id, motif, lieu, projet, date_pret, retour_prevu,
     * commentaire, lignes [{article_id, quantite, series[], lot, emplacement_id, compteur}].
     *
     * @return array{id: string, numero: string, piece_id: string, bon_sortie: string}
     */
    public function preter(Connecte $c, array $d): array
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite(self::PERMISSION_GERER, $siteId);
        $site = Emplacements::siteActif($siteId);
        $type = $d['type_pret'] ?? 'PRET';
        isset(self::TYPES[$type]) || throw ErreurMetier::regle('TYPE_INCONNU', 'Type de prêt inconnu.');
        $agent = DB::table('socle.demandeurs')->where('id', $d['demandeur_id'])->first()
            ?? throw ErreurMetier::regle('AGENT_INCONNU', 'Agent introuvable : choisissez-le dans la liste.');
        $agent->actif || throw ErreurMetier::regle('AGENT_INACTIF', "{$agent->nom} est désactivé : réactivez-le dans Paramétrage › Demandeurs.");
        $jour = Mouvements::controlerDate($d['date_pret'] ?? null);
        $retourPrevu = null;
        if ($type === 'PRET') {
            $retourPrevu = Dates::jour($d['retour_prevu'] ?? throw ErreurMetier::regle('RETOUR_PREVU', 'Indiquez la date de retour prévue.'));
            if ($retourPrevu->lt($jour)) {
                throw ErreurMetier::regle('RETOUR_PREVU', 'La date de retour prévue ne peut pas être avant la date du prêt.');
            }
        }
        $motif = Texte::nettoyer($d['motif'] ?? null) ?? throw ErreurMetier::regle('MOTIF', "Indiquez le motif (l'intervention, le chantier…).");
        $libelleAgent = mb_substr($agent->nom.($agent->matricule ? " ({$agent->matricule})" : ''), 0, 150);
        foreach ($d['lignes'] as $l) {
            self::controlerOutil(Mouvements::controlerArticle($l['article_id'])[0], $type);
        }
        // Réservations d'autres agents sur ce matériel et cette période : on prévient avant de prêter
        if (! ($d['ignorer_reservations'] ?? false)) {
            $aControler = array_map(function ($l) {
                [$article, $unite] = Mouvements::controlerArticle($l['article_id']);
                $series = Suivi::numeros($l['series'] ?? null);

                return ['article_id' => $article->id, 'reference' => $article->reference, 'series' => $series,
                    'q' => $series !== [] ? count($series) * 1000 : Quantites::controler($l['quantite'] ?? 0, $unite->decimales, $article->reference, $unite->code)];
            }, $d['lignes']);
            $conflits = ReservationsOutils::conflitsPourPret($site->id, $agent->id, $aControler, $jour->toDateString(), $retourPrevu?->toDateString());
            if ($conflits !== []) {
                throw ErreurMetier::conflit(implode(' ', $conflits), 'MATERIEL_RESERVE', ['conflits' => $conflits]);
            }
        }
        $compteurs = [];
        foreach ($d['lignes'] as $l) {
            if (isset($l['compteur']) && $l['compteur'] !== '' && $l['compteur'] !== null) {
                $compteurs[strtolower($l['article_id'])] = round((float) $l['compteur'], 2);
            }
        }

        return DB::transaction(function () use ($c, $d, $site, $type, $agent, $jour, $retourPrevu, $motif, $libelleAgent, $compteurs) {
            $numero = self::prochainNumero($site->id, $site->code, (int) $jour->year);
            $piece = $this->mouvements->saisirSortie($c, [
                'site_id' => $site->id,
                'nature' => 'PRET',
                'date_piece' => $jour->toDateString(),
                'direction_id' => $agent->direction_id,
                'demandeur' => $libelleAgent,
                'beneficiaire' => $libelleAgent,
                'projet' => Texte::nettoyer($d['projet'] ?? null),
                'reference_externe' => $numero,
                'commentaire' => mb_substr(self::TYPES[$type]." {$numero} : {$motif}", 0, 1000),
                'confirmer_doublon' => true,
                'lignes' => array_map(fn ($l) => ['article_id' => $l['article_id'], 'quantite' => $l['quantite'] ?? null,
                    'series' => $l['series'] ?? [], 'lot' => $l['lot'] ?? null, 'emplacement_id' => $l['emplacement_id'] ?? null], $d['lignes']),
            ]);

            $id = (string) Str::uuid();
            DB::table('prets.prets')->insert([
                'id' => $id, 'numero' => $numero, 'type_pret' => $type, 'site_id' => $site->id, 'demandeur_id' => $agent->id,
                'agent' => $libelleAgent, 'motif' => $motif, 'lieu' => Texte::nettoyer($d['lieu'] ?? null),
                'projet' => Texte::nettoyer($d['projet'] ?? null), 'date_pret' => $jour->toDateString(),
                'retour_prevu' => $retourPrevu?->toDateString(), 'piece_sortie_id' => $piece->id,
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'cree_par' => $c->id(),
            ]);

            // Une ligne par appareil numéroté (il revient seul) ; sinon une ligne par article et lot.
            $n = 0;
            $regroupees = [];
            foreach (DB::table('stock.mouvements')->where('piece_id', $piece->id)->orderBy('ligne')->get() as $m) {
                $series = Suivi::duMouvement($m->id);
                if ($series->isNotEmpty()) {
                    foreach ($series as $s) {
                        DB::table('prets.lignes')->insert(['id' => (string) Str::uuid(), 'pret_id' => $id, 'ligne' => ++$n,
                            'article_id' => $m->article_id, 'serie_id' => $s->id, 'quantite' => 1,
                            'compteur_depart' => $compteurs[$m->article_id] ?? null]);
                    }
                } else {
                    $cle = $m->article_id.'|'.($m->lot_id ?? '');
                    $regroupees[$cle] ??= ['article_id' => $m->article_id, 'lot_id' => $m->lot_id, 'q' => 0];
                    $regroupees[$cle]['q'] += Quantites::milliemes($m->quantite);
                }
            }
            foreach ($regroupees as $g) {
                DB::table('prets.lignes')->insert(['id' => (string) Str::uuid(), 'pret_id' => $id, 'ligne' => ++$n,
                    'article_id' => $g['article_id'], 'lot_id' => $g['lot_id'], 'quantite' => Quantites::versBase($g['q']),
                    'compteur_depart' => $compteurs[$g['article_id']] ?? null]);
            }
            ReservationsOutils::honorer($id, $site->id, $agent->id, array_values(array_unique(array_map(fn ($l) => strtolower($l['article_id']), $d['lignes']))),
                $jour->toDateString(), $retourPrevu?->toDateString());
            $this->journal->ecrire($c->id(), 'CREATION', 'pret', $id,
                apres: ['numero' => $numero, 'type' => $type, 'agent' => $libelleAgent, 'bon_sortie' => $piece->numero]);

            return ['id' => $id, 'numero' => $numero, 'piece_id' => $piece->id, 'bon_sortie' => $piece->numero];
        });
    }

    // ================================================================== retour
    /**
     * $d : date_retour, commentaire, emplacement_id (pour le matériel en bon état ; sinon emplacement général),
     * lignes [{ligne_id, quantite, etat, compteur, remarque}].
     *
     * @return array{retour_id: string, piece_id: ?string, bon_entree: ?string, statut: string}
     */
    public function rendre(Connecte $c, string $pretId, array $d): array
    {
        return DB::transaction(function () use ($c, $pretId, $d) {
            $p = DB::table('prets.prets')->where('id', $pretId)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Prêt introuvable.');
            $this->exigerSurPret($c, self::PERMISSION_GERER, $p->site_id);
            if ($p->statut !== 'EN_COURS') {
                throw ErreurMetier::regle('PRET_CLOS', "Le prêt {$p->numero} est ".mb_strtolower(self::STATUTS[$p->statut]).' : plus rien à rendre.');
            }
            $jour = Mouvements::controlerDate($d['date_retour'] ?? null);
            if ($jour->toDateString() < substr($p->date_pret, 0, 10)) {
                throw ErreurMetier::regle('DATE_INCOHERENTE', 'Le retour ne peut pas être daté avant le prêt.');
            }
            $site = Emplacements::siteActif($p->site_id);
            [$renduParId, $renduPar] = $this->renduPar($c, $p, $d);
            $lignes = DB::table('prets.lignes as l')->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
                ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
                ->leftJoin('stock.series as s', 's.id', '=', 'l.serie_id')->leftJoin('stock.lots as t', 't.id', '=', 'l.lot_id')
                ->where('l.pret_id', $p->id)->lock('for update of l')          // pas de FOR UPDATE sur une jointure externe
                ->get(['l.*', 'a.reference', 'u.decimales', 'u.code as unite', 's.numero as serie', 't.numero as lot', 't.date_peremption'])
                ->keyBy('id');
            $bon = ! empty($d['emplacement_id']) ? Emplacements::duSite($d['emplacement_id'], $site->id) : null;
            $quarantaine = DB::table('stock.emplacements')->where('site_id', $site->id)->where('type_emplacement', 'QUARANTAINE')
                ->where('actif', true)->orderBy('code')->value('id');

            $entrees = [];
            $perdues = [];
            $saisies = [];
            foreach ($d['lignes'] as $r) {
                $l = $lignes->get(strtolower($r['ligne_id'])) ?? throw ErreurMetier::regle('LIGNE_INCONNUE', 'Une ligne ne fait pas partie de ce prêt.');
                isset($saisies[$l->id]) && throw ErreurMetier::regle('LIGNE_EN_DOUBLE', "{$l->reference} : ligne citée deux fois.");
                $etat = $r['etat'] ?? 'BON';
                isset(self::ETATS[$etat]) || throw ErreurMetier::regle('ETAT_INCONNU', 'État de retour inconnu.');
                $q = Quantites::controler($r['quantite'] ?? ($l->serie_id ? 1 : 0), (int) $l->decimales, $l->reference, $l->unite);
                $reste = Quantites::milliemes($l->quantite) - Quantites::milliemes($l->quantite_rendue) - Quantites::milliemes($l->quantite_perdue);
                if ($q > $reste) {
                    throw ErreurMetier::regle('DEPASSE_RESTE', "{$l->reference}".($l->serie ? " n° {$l->serie}" : '').' : il reste '
                        .Quantites::texte($reste)." {$l->unite} à rendre (".Quantites::texte($q).' saisi).', ['reste' => $reste / 1000]);
                }
                $saisies[$l->id] = ['ligne' => $l, 'q' => $q, 'etat' => $etat,
                    'compteur' => isset($r['compteur']) && $r['compteur'] !== '' && $r['compteur'] !== null ? round((float) $r['compteur'], 2) : null,
                    'remarque' => mb_substr((string) Texte::nettoyer($r['remarque'] ?? null), 0, 250) ?: null];
                if ($etat === 'PERDU') {
                    $perdues[] = $l;
                } else {
                    $entrees[] = ['article_id' => $l->article_id, 'quantite' => Quantites::versBase($q),
                        'series' => $l->serie ? [$l->serie] : [], 'lot' => $l->lot, 'date_peremption' => $l->date_peremption,
                        'emplacement_id' => $etat === 'BON' ? $bon?->id : ($quarantaine ?? $bon?->id)];
                }
            }
            $saisies !== [] || throw ErreurMetier::regle('RIEN_A_RENDRE', 'Indiquez au moins une ligne rendue.');

            $piece = null;
            if ($entrees !== []) {
                $etats = array_unique(array_map(fn ($s) => self::ETATS[$s['etat']], array_filter($saisies, fn ($s) => $s['etat'] !== 'PERDU')));
                $piece = $this->mouvements->saisirEntree($c, [
                    'site_id' => $site->id, 'nature' => 'RETOUR_PRET', 'date_piece' => $jour->toDateString(),
                    'demandeur' => $p->agent, 'projet' => $p->projet, 'reference_externe' => $p->numero,
                    'commentaire' => mb_substr("Retour du prêt {$p->numero} ({$p->agent})"
                        .($renduParId !== $p->demandeur_id ? ", rapporté par {$renduPar}" : '').' — '.mb_strtolower(implode(', ', $etats))
                        .(($x = Texte::nettoyer($d['commentaire'] ?? null)) ? " : {$x}" : ''), 0, 1000),
                    'confirmer_doublon' => true,
                    'lignes' => $entrees,
                ]);
            }
            // Outil perdu : il ne rentre pas ; son numéro de série est marqué perdu.
            $seriesPerdues = array_values(array_filter(array_map(fn ($l) => $l->serie_id, $perdues)));
            if ($seriesPerdues !== []) {
                Suivi::changerEtat($seriesPerdues, 'PERDU');
            }

            $retourId = (string) Str::uuid();
            DB::table('prets.retours')->insert(['id' => $retourId, 'pret_id' => $p->id, 'date_retour' => $jour->toDateString(),
                'piece_entree_id' => $piece?->id, 'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'recu_par' => $c->id(),
                'rendu_par_demandeur_id' => $renduParId, 'rendu_par' => $renduPar]);
            foreach ($saisies as $s) {
                $l = $s['ligne'];
                DB::table('prets.retour_lignes')->insert(['id' => (string) Str::uuid(), 'retour_id' => $retourId, 'ligne_id' => $l->id,
                    'quantite' => Quantites::versBase($s['q']), 'etat' => $s['etat'], 'compteur' => $s['compteur'], 'remarque' => $s['remarque']]);
                $colonne = $s['etat'] === 'PERDU' ? 'quantite_perdue' : 'quantite_rendue';
                DB::table('prets.lignes')->where('id', $l->id)->update([
                    $colonne => Quantites::versBase(Quantites::milliemes($l->{$colonne}) + $s['q']),
                    'dernier_etat' => $s['etat'], 'compteur_retour' => $s['compteur'] ?? $l->compteur_retour,
                ]);
            }
            $solde = ! DB::table('prets.lignes')->where('pret_id', $p->id)->whereRaw('quantite_rendue + quantite_perdue < quantite')->exists();
            DB::table('prets.prets')->where('id', $p->id)->update(['statut' => $solde ? 'RENDU' : 'EN_COURS',
                'clos_le' => $solde ? now() : null, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'RETOUR', 'pret', $p->id, apres: ['numero' => $p->numero, 'bon_entree' => $piece?->numero,
                'rapporte_par' => $renduPar,
                'lignes' => array_values(array_map(fn ($s) => ($s['ligne']->serie ?? $s['ligne']->reference).' : '.self::ETATS[$s['etat']], $saisies))]);

            return ['retour_id' => $retourId, 'piece_id' => $piece?->id, 'bon_entree' => $piece?->numero, 'statut' => $solde ? 'RENDU' : 'EN_COURS'];
        });
    }

    /**
     * Qui rapporte le matériel : l'emprunteur par défaut ; sinon un demandeur de la base (rendu_par_demandeur_id), ou une
     * nouvelle personne (nouvelle_personne : nom, direction et service obligatoires) que l'on ajoute à la base des demandeurs
     * pour la retrouver la prochaine fois.
     *
     * @return array{0: ?string, 1: string}
     */
    private function renduPar(Connecte $c, object $p, array $d): array
    {
        if ($n = $d['nouvelle_personne'] ?? null) {
            Texte::nettoyer($n['nom'] ?? null) !== null && mb_strlen(trim($n['nom'])) >= 3
                || throw ErreurMetier::regle('RENDU_PAR', 'Indiquez le nom complet de la personne qui rapporte le matériel.');
            ($n['direction_id'] ?? null) || throw ErreurMetier::regle('RENDU_PAR_DIRECTION', 'Indiquez la direction de la personne qui rapporte le matériel.');
            ($n['departement_id'] ?? null) || throw ErreurMetier::regle('RENDU_PAR_SERVICE', 'Indiquez le service de la personne qui rapporte le matériel.');
            $x = app(Organisation::class)->creerDemandeur($c, array_intersect_key($n,
                array_flip(['nom', 'matricule', 'fonction', 'telephone', 'direction_id', 'departement_id'])));

            return [$x['id'], mb_substr($x['nom'].($x['matricule'] ? " ({$x['matricule']})" : ''), 0, 200)];
        }
        if ($id = $d['rendu_par_demandeur_id'] ?? null) {
            $x = DB::table('socle.demandeurs')->where('id', $id)->first()
                ?? throw ErreurMetier::regle('AGENT_INCONNU', 'La personne qui rapporte le matériel est introuvable : choisissez-la dans la liste.');

            return [$x->id, mb_substr($x->nom.($x->matricule ? " ({$x->matricule})" : ''), 0, 200)];
        }

        return [$p->demandeur_id, $p->agent];
    }

    /** Prêt saisi par erreur : tant que rien n'est revenu, le bon de sortie est contre-passé et le matériel revient en stock. */
    public function annuler(Connecte $c, string $pretId, string $motif): void
    {
        DB::transaction(function () use ($c, $pretId, $motif) {
            $p = DB::table('prets.prets')->where('id', $pretId)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Prêt introuvable.');
            $this->exigerSurPret($c, self::PERMISSION_GERER, $p->site_id);
            $c->droits()->exigerSite('stock.annuler', $p->site_id);
            if ($p->statut !== 'EN_COURS' || DB::table('prets.retours')->where('pret_id', $p->id)->exists()) {
                throw ErreurMetier::regle('ANNULATION_IMPOSSIBLE', "Le prêt {$p->numero} a déjà un retour enregistré : il ne s'annule plus. "
                    .'Enregistrez le retour du reste.');
            }
            $piece = Piece::whereKey($p->piece_sortie_id)->lockForUpdate()->firstOrFail();
            $this->mouvements->contrePasser($c, $piece, "Annulation du prêt {$p->numero} : {$motif}");
            DB::table('prets.prets')->where('id', $p->id)->update(['statut' => 'ANNULE', 'motif_annulation' => $motif,
                'clos_le' => now(), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ANNULATION', 'pret', $p->id, apres: ['numero' => $p->numero, 'motif' => $motif]);
        });
    }

    /** Nouvelle date de retour prévue (l'intervention dure plus longtemps). */
    public function prolonger(Connecte $c, string $pretId, string $date, ?string $commentaire): void
    {
        $p = DB::table('prets.prets')->where('id', $pretId)->first() ?? throw ErreurMetier::introuvable('Prêt introuvable.');
        $this->exigerSurPret($c, self::PERMISSION_GERER, $p->site_id);
        $p->statut === 'EN_COURS' || throw ErreurMetier::regle('PRET_CLOS', "Le prêt {$p->numero} n'est plus en cours.");
        $jour = Dates::jour($date);
        if ($jour->toDateString() < substr($p->date_pret, 0, 10)) {
            throw ErreurMetier::regle('RETOUR_PREVU', 'La date de retour prévue ne peut pas être avant la date du prêt.');
        }
        DB::table('prets.prets')->where('id', $p->id)->update(['retour_prevu' => $jour->toDateString(), 'type_pret' => 'PRET', 'modifie_le' => now()]);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'pret', $p->id, ['retour_prevu' => $p->retour_prevu],
            ['retour_prevu' => $jour->toDateString(), 'commentaire' => Texte::nettoyer($commentaire)]);
    }

    // ================================================================== consultation
    /** ?site_id=&statut=EN_COURS|EN_RETARD|RENDU|ANNULE&type_pret=&demandeur_id=&article_id=&recherche= */
    public function liste(Connecte $c, array $f): Builder
    {
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $q = DB::table('prets.prets as p')->join('socle.sites as s', 's.id', '=', 'p.site_id')
            ->select('p.id', 'p.numero', 'p.type_pret', 'p.site_id', 's.code as site_code', 'p.demandeur_id', 'p.agent', 'p.motif',
                'p.lieu', 'p.projet', 'p.date_pret', 'p.retour_prevu', 'p.statut', 'p.clos_le')
            ->selectRaw("(select string_agg(a.reference || coalesce(' n° ' || x.numero, ''), ', ' order by l.ligne)
                            from prets.lignes l join catalogue.articles a on a.id = l.article_id
                            left join stock.series x on x.id = l.serie_id where l.pret_id = p.id) as materiel")
            ->selectRaw('(select count(*) from prets.lignes l where l.pret_id = p.id and l.quantite_rendue + l.quantite_perdue < l.quantite) as lignes_a_rendre')
            ->selectRaw("case when p.statut = 'EN_COURS' and p.retour_prevu < ?::date then (?::date - p.retour_prevu) else 0 end as jours_retard",
                [$aujourdhui, $aujourdhui]);
        $c->droits()->filtrerSites($q, self::PERMISSION_VOIR, 'p.site_id');
        foreach (['site_id' => 'p.site_id', 'type_pret' => 'p.type_pret', 'demandeur_id' => 'p.demandeur_id'] as $champ => $colonne) {
            if ($v = $f[$champ] ?? null) {
                $q->where($colonne, $v);
            }
        }
        match ($f['statut'] ?? null) {
            'EN_RETARD' => $q->where('p.statut', 'EN_COURS')->where('p.retour_prevu', '<', $aujourdhui),
            'EN_COURS', 'RENDU', 'ANNULE' => $q->where('p.statut', $f['statut']),
            default => null,
        };
        if ($a = $f['article_id'] ?? null) {
            $q->whereExists(fn ($x) => $x->from('prets.lignes as l')->whereColumn('l.pret_id', 'p.id')->where('l.article_id', $a));
        }
        if ($t = Texte::nettoyer($f['recherche'] ?? null)) {
            $motif = '%'.mb_strtolower($t).'%';
            $q->where(fn ($o) => $o->whereRaw('lower(p.numero) like ?', [$motif])->orWhereRaw('lower(p.agent) like ?', [$motif])
                ->orWhereRaw('lower(p.motif) like ?', [$motif])->orWhereRaw("lower(coalesce(p.lieu, '')) like ?", [$motif])
                ->orWhereExists(fn ($x) => $x->from('prets.lignes as l')->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
                    ->leftJoin('stock.series as z', 'z.id', '=', 'l.serie_id')->whereColumn('l.pret_id', 'p.id')
                    ->where(fn ($w) => $w->whereRaw('lower(a.reference) like ?', [$motif])->orWhereRaw('lower(a.designation) like ?', [$motif])
                        ->orWhereRaw("lower(coalesce(z.numero, '')) like ?", [$motif]))));
        }

        return $q->orderByRaw("case when p.statut = 'EN_COURS' then 0 else 1 end")->orderBy('p.retour_prevu')->orderByDesc('p.date_pret')
            ->orderByDesc('p.numero');
    }

    public static function versListe(object $p): array
    {
        return [
            'id' => $p->id, 'numero' => $p->numero, 'type_pret' => $p->type_pret, 'libelle_type' => self::TYPES[$p->type_pret],
            'site_id' => $p->site_id, 'site_code' => $p->site_code, 'demandeur_id' => $p->demandeur_id, 'agent' => $p->agent,
            'motif' => $p->motif, 'lieu' => $p->lieu, 'projet' => $p->projet, 'date_pret' => substr($p->date_pret, 0, 10),
            'retour_prevu' => $p->retour_prevu ? substr($p->retour_prevu, 0, 10) : null, 'statut' => $p->statut,
            'libelle_statut' => self::STATUTS[$p->statut], 'materiel' => $p->materiel, 'lignes_a_rendre' => (int) $p->lignes_a_rendre,
            'jours_retard' => (int) $p->jours_retard, 'en_retard' => (int) $p->jours_retard > 0,
        ];
    }

    public function detail(Connecte $c, string $pretId): array
    {
        $p = DB::table('prets.prets as p')->join('socle.sites as s', 's.id', '=', 'p.site_id')
            ->join('stock.pieces as bs', 'bs.id', '=', 'p.piece_sortie_id')
            ->leftJoin('socle.demandeurs as d', 'd.id', '=', 'p.demandeur_id')
            ->leftJoin('socle.utilisateurs as u', 'u.id', '=', 'p.cree_par')
            ->where('p.id', $pretId)
            ->first(['p.*', 's.code as site_code', 's.nom as site_nom', 'bs.numero as bon_sortie', 'bs.statut as statut_bon',
                'd.nom as agent_nom', 'd.matricule', 'd.fonction', 'd.telephone', 'u.nom_complet as cree_par_nom'])
            ?? throw ErreurMetier::introuvable('Prêt introuvable.');
        $this->exigerSurPret($c, self::PERMISSION_VOIR, $p->site_id, true);
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $retard = $p->statut === 'EN_COURS' && $p->retour_prevu && substr($p->retour_prevu, 0, 10) < $aujourdhui
            ? (int) Dates::jour(substr($p->retour_prevu, 0, 10))->diffInDays(Dates::aujourdhui()) : 0;

        $lignes = DB::table('prets.lignes as l')->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->leftJoin('stock.series as x', 'x.id', '=', 'l.serie_id')->leftJoin('stock.lots as t', 't.id', '=', 'l.lot_id')
            ->where('l.pret_id', $p->id)->orderBy('l.ligne')
            ->get(['l.*', 'a.reference', 'a.designation', 'a.mode_suivi', 'u.code as unite', 'u.decimales', 'x.numero as serie', 't.numero as lot'])
            ->map(fn ($l) => [
                'id' => $l->id, 'ligne' => (int) $l->ligne, 'article_id' => $l->article_id, 'reference' => $l->reference,
                'designation' => $l->designation, 'unite' => $l->unite, 'decimales' => (int) $l->decimales, 'mode_suivi' => $l->mode_suivi,
                'serie_id' => $l->serie_id, 'serie' => $l->serie, 'lot' => $l->lot,
                'quantite' => (float) $l->quantite, 'quantite_rendue' => (float) $l->quantite_rendue, 'quantite_perdue' => (float) $l->quantite_perdue,
                'reste' => round((float) $l->quantite - (float) $l->quantite_rendue - (float) $l->quantite_perdue, 3),
                'compteur_depart' => $l->compteur_depart !== null ? (float) $l->compteur_depart : null,
                'compteur_retour' => $l->compteur_retour !== null ? (float) $l->compteur_retour : null,
                'dernier_etat' => $l->dernier_etat, 'libelle_etat' => $l->dernier_etat ? self::ETATS[$l->dernier_etat] : null,
            ])->all();

        $retours = DB::table('prets.retours as r')->leftJoin('stock.pieces as be', 'be.id', '=', 'r.piece_entree_id')
            ->leftJoin('socle.utilisateurs as u', 'u.id', '=', 'r.recu_par')
            ->leftJoin('socle.demandeurs as rp', 'rp.id', '=', 'r.rendu_par_demandeur_id')
            ->leftJoin('socle.directions as rdi', 'rdi.id', '=', 'rp.direction_id')
            ->leftJoin('socle.departements as rdp', 'rdp.id', '=', 'rp.departement_id')
            ->where('r.pret_id', $p->id)->orderBy('r.date_retour')->orderBy('r.cree_le')
            ->get(['r.*', 'be.numero as bon_entree', 'u.nom_complet as recu_par_nom', 'rdi.code as rendu_par_direction',
                'rdp.nom as rendu_par_service', 'rp.telephone as rendu_par_telephone']);
        $detailRetours = DB::table('prets.retour_lignes as rl')->join('prets.lignes as l', 'l.id', '=', 'rl.ligne_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')->leftJoin('stock.series as x', 'x.id', '=', 'l.serie_id')
            ->whereIn('rl.retour_id', $retours->pluck('id'))->orderBy('l.ligne')
            ->get(['rl.*', 'a.reference', 'x.numero as serie'])->groupBy('retour_id');

        return [
            'id' => $p->id, 'numero' => $p->numero, 'type_pret' => $p->type_pret, 'libelle_type' => self::TYPES[$p->type_pret],
            'site_id' => $p->site_id, 'site_code' => $p->site_code, 'site_nom' => $p->site_nom,
            'demandeur_id' => $p->demandeur_id, 'agent' => $p->agent, 'agent_nom' => $p->agent_nom, 'matricule' => $p->matricule,
            'fonction' => $p->fonction, 'telephone' => $p->telephone,
            'motif' => $p->motif, 'lieu' => $p->lieu, 'projet' => $p->projet, 'commentaire' => $p->commentaire,
            'date_pret' => substr($p->date_pret, 0, 10), 'retour_prevu' => $p->retour_prevu ? substr($p->retour_prevu, 0, 10) : null,
            'statut' => $p->statut, 'libelle_statut' => self::STATUTS[$p->statut], 'jours_retard' => $retard, 'en_retard' => $retard > 0,
            'clos_le' => $p->clos_le, 'motif_annulation' => $p->motif_annulation,
            'piece_sortie_id' => $p->piece_sortie_id, 'bon_sortie' => $p->bon_sortie, 'cree_par' => $p->cree_par_nom, 'cree_le' => $p->cree_le,
            'lignes' => $lignes,
            'retours' => $retours->map(fn ($r) => [
                'id' => $r->id, 'date_retour' => substr($r->date_retour, 0, 10), 'piece_entree_id' => $r->piece_entree_id,
                'bon_entree' => $r->bon_entree, 'commentaire' => $r->commentaire, 'recu_par' => $r->recu_par_nom, 'cree_le' => $r->cree_le,
                'rendu_par' => $r->rendu_par ?? $p->agent, 'rendu_par_demandeur_id' => $r->rendu_par_demandeur_id,
                'rendu_par_direction' => $r->rendu_par_direction, 'rendu_par_service' => $r->rendu_par_service,
                'rendu_par_telephone' => $r->rendu_par_telephone,
                'par_emprunteur' => $r->rendu_par === null || ($r->rendu_par_demandeur_id !== null && $r->rendu_par_demandeur_id === $p->demandeur_id),
                'lignes' => ($detailRetours->get($r->id) ?? collect())->map(fn ($x) => ['ligne_id' => $x->ligne_id, 'reference' => $x->reference,
                    'serie' => $x->serie, 'quantite' => (float) $x->quantite, 'etat' => $x->etat, 'libelle_etat' => self::ETATS[$x->etat],
                    'compteur' => $x->compteur !== null ? (float) $x->compteur : null, 'remarque' => $x->remarque])->values()->all(),
            ])->all(),
            'peut_annuler' => $p->statut === 'EN_COURS' && $retours->isEmpty(),
        ];
    }

    /** Ce qu'un agent a en main (prêts en cours, sur les sites que l'on voit) et ses derniers prêts. */
    public function agent(Connecte $c, string $demandeurId): array
    {
        $agent = DB::table('socle.demandeurs as d')->leftJoin('socle.directions as r', 'r.id', '=', 'd.direction_id')
            ->leftJoin('socle.departements as dp', 'dp.id', '=', 'd.departement_id')
            ->where('d.id', $demandeurId)
            ->first(['d.id', 'd.nom', 'd.matricule', 'd.fonction', 'd.telephone', 'd.email', 'd.actif', 'r.nom as direction', 'dp.nom as departement'])
            ?? throw ErreurMetier::introuvable('Agent introuvable.');
        $c->droits()->a(self::PERMISSION_VOIR) || throw ErreurMetier::interdit('Vous ne pouvez pas consulter les prêts.');
        $aujourdhui = Dates::aujourdhui()->toDateString();

        $enMain = DB::table('prets.lignes as l')->join('prets.prets as p', 'p.id', '=', 'l.pret_id')
            ->join('socle.sites as s', 's.id', '=', 'p.site_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'l.article_id')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->leftJoin('stock.series as x', 'x.id', '=', 'l.serie_id')
            ->where('p.demandeur_id', $agent->id)->where('p.statut', 'EN_COURS')->whereRaw('l.quantite_rendue + l.quantite_perdue < l.quantite')
            ->tap(fn ($q) => $c->droits()->filtrerSites($q, self::PERMISSION_VOIR, 'p.site_id'))
            ->orderBy('p.retour_prevu')->orderBy('p.numero')->orderBy('l.ligne')
            ->get(['p.id as pret_id', 'p.numero', 'p.type_pret', 'p.date_pret', 'p.retour_prevu', 's.code as site_code', 'l.article_id',
                'a.reference', 'a.designation', 'u.code as unite', 'x.numero as serie',
                DB::raw('l.quantite - l.quantite_rendue - l.quantite_perdue as reste')])
            ->map(fn ($l) => ['pret_id' => $l->pret_id, 'numero' => $l->numero, 'type_pret' => $l->type_pret,
                'date_pret' => substr($l->date_pret, 0, 10), 'retour_prevu' => $l->retour_prevu ? substr($l->retour_prevu, 0, 10) : null,
                'en_retard' => $l->retour_prevu !== null && substr($l->retour_prevu, 0, 10) < $aujourdhui, 'site_code' => $l->site_code,
                'article_id' => $l->article_id, 'reference' => $l->reference, 'designation' => $l->designation, 'unite' => $l->unite,
                'serie' => $l->serie, 'reste' => (float) $l->reste])->all();

        $q = $this->liste($c, ['demandeur_id' => $agent->id]);
        $historique = $q->limit(50)->get()->map(fn ($p) => self::versListe($p))->all();
        $retours = DB::table('prets.retour_lignes as rl')->join('prets.retours as r', 'r.id', '=', 'rl.retour_id')
            ->join('prets.prets as p', 'p.id', '=', 'r.pret_id')->where('p.demandeur_id', $agent->id)
            ->tap(fn ($q) => $c->droits()->filtrerSites($q, self::PERMISSION_VOIR, 'p.site_id'))
            ->selectRaw("count(*) as total, count(*) filter (where rl.etat in ('A_REVISER', 'EN_PANNE')) as abimes,
                         count(*) filter (where rl.etat = 'PERDU') as perdus")->first();

        return ['agent' => (array) $agent, 'en_main' => $enMain, 'historique' => $historique,
            'bilan' => ['retours' => (int) $retours->total, 'abimes' => (int) $retours->abimes, 'perdus' => (int) $retours->perdus,
                'en_retard' => count(array_filter($enMain, fn ($l) => $l['en_retard']))]];
    }

    // ================================================================== outils
    /** PR-BZV-26-00012 : préfixe, site, année sur 2 chiffres, numéro sans trou par site et par année. */
    private static function prochainNumero(string $siteId, string $siteCode, int $annee): string
    {
        $n = DB::selectOne(
            'insert into prets.compteurs (site_id, annee, dernier_numero) values (?, ?, 1)
             on conflict (site_id, annee) do update set dernier_numero = prets.compteurs.dernier_numero + 1
             returning dernier_numero', [$siteId, $annee])->dernier_numero;

        return sprintf('PR-%s-%02d-%05d', $siteCode, $annee % 100, $n);
    }

    /** Hors périmètre : même réponse qu'un prêt inexistant ; visible mais sans le droit demandé : refus. */
    private function exigerSurPret(Connecte $c, string $permission, string $siteId, bool $lecture = false): void
    {
        $droits = $c->droits();
        if ($droits->aSurSite($permission, $siteId)) {
            return;
        }
        if ($lecture || ! $droits->aSurSite(self::PERMISSION_VOIR, $siteId)) {
            throw ErreurMetier::introuvable('Prêt introuvable.');
        }
        $droits->exigerSite($permission, $siteId);
    }
}
