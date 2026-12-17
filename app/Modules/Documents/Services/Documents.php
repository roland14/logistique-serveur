<?php

namespace App\Modules\Documents\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Pdf\Feuille;
use App\Commun\Pdf\Format;
use App\Commun\Pdf\Lettres;
use App\Modules\Achats\Services\Commandes;
use App\Modules\Achats\Services\Consultations;
use App\Modules\Achats\Services\Retours;
use App\Modules\Demandes\Services\Demandes;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Piece;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Inventaires;
use App\Modules\Transport\Services\Acheminement;
use App\Modules\Transport\Services\Expeditions;
use Illuminate\Support\Facades\DB;

/**
 * Documents imprimables (PDF) : bons du stock, bons de commande, bordereaux de livraison, feuilles d'inventaire, demandes.
 *
 * Chaque document reprend le détail de l'API (mêmes droits : qui ne voit pas l'objet ne peut pas l'imprimer).
 * Les documents officiels (bons, bons de commande, bordereaux) sont tracés dans le journal : la première impression
 * est l'original, les suivantes portent « DUPLICATA ». Un objet annulé porte « ANNULÉ ».
 *
 * @phpstan-type Pdf array{nom: string, contenu: string}
 */
class Documents
{
    public function __construct(
        private readonly Journal $journal,
        private readonly Consultation $consultation,
        private readonly Commandes $commandes,
        private readonly Expeditions $expeditions,
        private readonly Inventaires $inventaires,
        private readonly Demandes $demandes,
        private readonly Retours $retours,
        private readonly Consultations $consultations,
        private readonly ReglagesDocuments $reglages,
    ) {}

    // ------------------------------------------------------------------ bons du stock

    /** @return array{nom: string, contenu: string} */
    public function bon(Connecte $c, string $pieceId, ?bool $valeurs = null): array
    {
        $b = $this->consultation->bon($c, $pieceId);
        $type = $b['type_piece'];
        $valeurs ??= in_array($type, ['BE', 'AJ'], true);
        $annule = $b['statut'] === 'ANNULE';
        $filigrane = $annule ? 'ANNULÉ' : ($this->tracer($c, 'piece', $b['id'], $b['numero'], true) > 0 ? 'DUPLICATA' : null);
        $modele = match ($type) {
            'BE' => 'bon_entree',
            'BS' => 'bon_sortie',
            'BT', 'BR' => 'transfert',
            default => 'bon_stock',
        };
        $f = $this->feuille($c, $modele, Piece::TYPES[$type] ?? 'Bon', $b['numero'], $filigrane, "/stock/bons/{$pieceId}");

        $transfert = in_array($type, ['BT', 'BR'], true) ? self::transfert($b['id']) : null;
        $f->infos([
            'Site' => self::site($b['site_id']),
            'Date' => Format::date($b['date_piece']),
            'Nature' => $b['libelle_nature'],
            'Statut' => $annule ? 'Annulé' : 'Validé',
            'Fournisseur' => $b['fournisseur'],
            'N° de bon de livraison' => $b['numero_bl'],
            'Demandeur' => $b['demandeur'],
            'Bénéficiaire' => $b['beneficiaire'],
            'Direction' => $b['direction'],
            'Projet' => $b['projet'],
            'Référence' => $b['reference_externe'],
            'Motif' => $b['motif'],
            'Destination' => $transfert && $type === 'BT' ? $transfert->arrivee : null,
            'Provenance' => $transfert && $type === 'BR' ? $transfert->depart : null,
            'Transfert' => $transfert?->numero !== $b['numero'] ? $transfert?->numero : null,
            'Transport' => $transfert ? Acheminement::MODES[$transfert->mode_transport ?? 'INTERNE'] : null,
            'Transporteur' => $transfert?->transporteur,
            ...self::infosAcheminement($transfert?->mode_transport, $transfert?->vehicule, $transfert?->numero_suivi),
            'Chauffeur' => $transfert?->chauffeur,
            'Tél. du transporteur' => $transfert?->telephone_transporteur,
            'Lieu de retrait' => $transfert?->lieu_retrait,
            'Arrivée prévue' => $transfert?->arrivee_prevue ? Format::date($transfert->arrivee_prevue) : null,
            'Frais de transport' => $transfert?->frais_transport !== null && $transfert !== null ? Format::montant((float) $transfert->frais_transport).' XAF' : null,
            'Annule le bon' => $b['piece_origine'],
            'Annulé par le bon' => $b['annulee_par'],
            'Motif d\'annulation' => $b['motif_annulation'],
            'Saisi par' => $b['cree_par'],
        ]);

        if ($type === 'BE' && ($suivi = $b['suivi_commande'] ?? null) !== null) {
            $this->tableauReceptionCommande($f, $b, $suivi, $valeurs);
        } else {
            $this->tableauBon($f, $b, $type, $valeurs);
        }
        $f->paragraphe('Commentaire', $b['commentaire']);
        $this->texteBas($f, $modele);

        $f->signatures($this->reglages->signatures($modele, match ($type) {
            'BE' => [['Magasinier', $b['cree_par']], ['Livreur', null], ['Visa du chef magasin', null]],
            'BS' => [['Magasinier', $b['cree_par']], ['Bénéficiaire', $b['beneficiaire'] ?: $b['demandeur']], ['Visa du responsable', null]],
            'BT' => [['Expéditeur', $b['cree_par']], ['Transporteur', $transfert?->chauffeur ?: $transfert?->transporteur], ['Réceptionnaire', null]],
            'BR' => [['Réceptionnaire', $b['cree_par']], ['Transporteur', $transfert?->chauffeur ?: $transfert?->transporteur]],
            'DP' => [['Magasinier', $b['cree_par']], ['Visa du chef magasin', null]],
            default => [['Établi par', $b['cree_par']], ['Approuvé par', null]],
        }));

        return ['nom' => "{$b['numero']}.pdf", 'contenu' => $f->rendu()];
    }

    // ------------------------------------------------------------------ bons de commande

    /** @return array{nom: string, contenu: string} */
    public function commande(Connecte $c, string $commandeId): array
    {
        $cmd = $this->commandes->detail($c, $commandeId);
        $officiel = in_array($cmd['statut'], ['VALIDEE', 'CLOTUREE'], true);
        $filigrane = match (true) {
            $cmd['statut'] === 'ANNULEE' => 'ANNULÉ',
            $cmd['statut'] === 'SAISIE' => 'PROJET',
            default => null,
        };
        $deja = $this->tracer($c, 'commande', $cmd['id'], $cmd['numero'], $officiel);
        if ($filigrane === null && $deja > 0) {
            $filigrane = 'DUPLICATA';
        }
        $f = $this->feuille($c, 'bon_commande', 'Bon de commande', $cmd['numero'], $filigrane, "/achats/commandes/{$commandeId}");

        $four = DB::table('achats.fournisseurs')->where('id', $cmd['fournisseur_id'])->first();
        $site = DB::table('socle.sites')->where('id', $cmd['site_id'])->first();
        $f->cadres([
            ['Fournisseur', [$four->nom, "Code fournisseur : {$four->code}", $four->nif ? "NIF : {$four->nif}" : null, $four->adresse,
                $four->telephone ? "Tél. {$four->telephone}" : null, $four->email, $four->contact ? "Contact : {$four->contact}" : null]],
            ['Livrer à', ["{$site->code} — {$site->nom}", $site->adresse, $site->localite, $site->telephone ? "Tél. {$site->telephone}" : null,
                $cmd['date_livraison_prevue'] ? 'Livraison attendue le '.Format::date($cmd['date_livraison_prevue']) : null]],
        ]);
        $f->infos([
            'Date de commande' => Format::date($cmd['date_commande']),
            'Objet' => $cmd['objet'],
            'Votre référence' => $cmd['reference_fournisseur'],
            'Devise' => $cmd['devise'],
            'Statut' => $cmd['libelle_statut'],
            'Motif de clôture' => $cmd['motif_cloture'],
        ]);

        $devise = $cmd['devise'];
        $lignes = array_map(fn ($l) => [(string) $l['ligne'], $l['reference'],
            [$l['designation'], trim(implode("\n", array_filter([
                ($l['nombre_conditionnements'] ?? null) ? 'Soit '.Format::quantite($l['nombre_conditionnements']).' '.$l['conditionnement']
                    .' de '.Format::quantite($l['quantite_par_conditionnement']).' '.$l['unite'] : null,
                $l['commentaire']])))],
            $l['unite'], Format::quantite($l['quantite']), Format::montant($l['prix_unitaire'], $devise), Format::montant($l['montant'], $devise)],
            $cmd['lignes']);
        $f->tableau([
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 28],
            ['titre' => 'Désignation'],
            ['titre' => 'Unité', 'largeur' => 13, 'align' => 'C'],
            ['titre' => 'Quantité', 'largeur' => 18, 'align' => 'D'],
            ['titre' => "Prix unitaire ({$devise})", 'largeur' => 24, 'align' => 'D'],
            ['titre' => "Montant ({$devise})", 'largeur' => 28, 'align' => 'D'],
        ], $lignes, ['Montant total', [6 => Format::montant($cmd['montant'], $devise)]]);
        $f->paragraphe('Arrêté le présent bon de commande à la somme de',
            ucfirst(Lettres::montant($cmd['montant'], $devise)).' ('.Format::montant($cmd['montant'], $devise)." {$devise}).", 9);
        $f->paragraphe('Observations', $cmd['commentaire']);
        $f->paragraphe('Conditions', $this->reglages->texteBas('bon_commande')
            ?? 'Le numéro de ce bon de commande doit figurer sur le bon de livraison et sur la facture. '
            .'Toute livraison non conforme à la commande pourra être refusée.', 7.5);
        $f->signatures($this->reglages->signatures('bon_commande', [
            ['Établi par', $cmd['saisie_par']],
            ['Validé par', $cmd['validee_par'] ? $cmd['validee_par'].' — le '.Format::date($cmd['validee_le']) : null],
            ['Accusé de réception du fournisseur', null],
        ]));

        return ['nom' => "{$cmd['numero']}.pdf", 'contenu' => $f->rendu()];
    }

    // ------------------------------------------------------------------ bordereaux de livraison

    /** @return array{nom: string, contenu: string} */
    public function expedition(Connecte $c, string $expeditionId): array
    {
        $e = $this->expeditions->detail($c, $expeditionId);
        $annulee = $e['statut'] === 'ANNULEE';
        $filigrane = $annulee ? 'ANNULÉ' : ($this->tracer($c, 'expedition', $e['id'], $e['numero'], true) > 0 ? 'DUPLICATA' : null);
        $f = $this->feuille($c, 'bordereau', 'Bordereau de livraison', $e['numero'], $filigrane, "/transport/{$expeditionId}");

        $site = DB::table('socle.sites')->where('id', $e['site_id'])->first();
        $f->cadres([
            ['Expéditeur', ["{$site->code} — {$site->nom}", $site->adresse, $site->localite, $site->telephone ? "Tél. {$site->telephone}" : null]],
            ['Destinataire', [$e['destination'], $e['adresse'], $e['contact'] ? "À l'attention de : {$e['contact']}" : null,
                $e['telephone'] ? "Tél. {$e['telephone']}" : null]],
        ]);
        $f->infos([
            'Date prévue' => Format::date($e['date_prevue']),
            'Statut' => $e['libelle_statut'],
            'Transport' => $e['libelle_mode_transport'],
            'Transporteur' => $e['transporteur'],
            'Mission' => $e['mission'],
            ...self::infosAcheminement($e['mode_transport'], $e['immatriculation'], $e['numero_suivi']),
            'Chauffeur' => $e['chauffeur'],
            'Tél. du transporteur' => $e['telephone_transporteur'],
            'Lieu de retrait' => $e['lieu_retrait'],
            'Arrivée prévue' => $e['arrivee_prevue'] ? Format::date($e['arrivee_prevue']) : null,
            'Nombre de colis' => $e['nb_colis'] === null ? null : (string) $e['nb_colis'],
            'Poids' => $e['poids_kg'] === null ? null : Format::quantite($e['poids_kg']).' kg',
            'Parti le' => $e['parti_le'] ? Format::dateHeure($e['parti_le']) : null,
            'Livré le' => $e['livre_le'] ? Format::dateHeure($e['livre_le']) : null,
            'Reçu par' => $e['receptionnaire'],
            'Motif' => $e['motif'],
        ]);

        $lignes = [];
        $n = 0;
        foreach ($e['bons'] as $bon) {
            // Le bordereau est le document du transport : il montre le contenu des bons, même sans « stock.consulter »
            $detail = $this->consultation->bon($c, $bon['piece_id'], verifierDroits: false);
            foreach ($detail['lignes'] as $l) {
                $lignes[] = [(string) ++$n, $bon['numero'].($bon['statut'] === 'ANNULE' ? ' (annulé)' : ''), $l['reference'],
                    [$l['designation'], self::detailSuivi($l)], $l['unite'], Format::quantite($l['quantite'])];
            }
        }
        $f->tableau([
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Bon', 'largeur' => 34],
            ['titre' => 'Référence', 'largeur' => 28],
            ['titre' => 'Désignation'],
            ['titre' => 'Unité', 'largeur' => 13, 'align' => 'C'],
            ['titre' => 'Quantité', 'largeur' => 18, 'align' => 'D'],
        ], $lignes, null, 'Aucun bon rattaché à cette expédition.');
        $f->paragraphe('Commentaire', $e['commentaire']);
        $f->paragraphe('Observations à la livraison', $e['observations_livraison']);
        if ($e['statut'] !== 'LIVREE') {
            $f->zoneLibre('Réserves du destinataire (colis manquants, abîmés…)');
        }
        $this->texteBas($f, 'bordereau');
        $f->signatures($this->reglages->signatures('bordereau',
            [['Expéditeur (magasin)', null], [$e['externe'] ? 'Transporteur' : 'Chauffeur', $e['externe'] ? $e['transporteur'] : $e['chauffeur']],
                ['Destinataire', $e['receptionnaire']]]));

        return ['nom' => "{$e['numero']}.pdf", 'contenu' => $f->rendu()];
    }

    // ------------------------------------------------------------------ inventaires

    /**
     * Feuille de comptage, à l'aveugle (ni quantité attendue ni écart). $ecarts = true : état des écarts,
     * réservé à ceux qui les voient dans l'application (valideurs, ou tout le monde une fois l'inventaire clos).
     *
     * @return array{nom: string, contenu: string}
     */
    public function inventaire(Connecte $c, string $inventaireId, bool $ecarts = false): array
    {
        $inv = $this->inventaires->detail($c, $inventaireId);
        if ($ecarts && ! $inv['voit_ecarts']) {
            throw ErreurMetier::interdit('Les écarts d\'un inventaire en cours ne sont visibles que par ceux qui le valident : '
                .'le comptage se fait à l\'aveugle.', 'ECARTS_NON_VISIBLES');
        }
        $filigrane = match ($inv['statut']) {
            'ANNULE' => 'ANNULÉ',
            default => null,
        };
        $f = $this->feuille($c, 'inventaire', $ecarts ? 'État des écarts d\'inventaire' : 'Feuille d\'inventaire', $inv['numero'], $filigrane,
            "/inventaires/{$inventaireId}");
        $f->infos([
            'Site' => self::site($inv['site_id']),
            'Date' => Format::date($inv['date_inventaire']),
            'Type' => $inv['libelle_type'],
            'Libellé' => $inv['libelle'],
            'Statut' => $inv['libelle_statut'],
            'Lignes' => $ecarts ? "{$inv['nb_lignes']} ({$inv['nb_ecarts']} avec écart)" : (string) $inv['nb_lignes'],
            'Bon d\'ajustement' => $inv['bon_ajustement'],
            'Validé par' => $inv['valide_par'],
        ]);

        if ($ecarts) {
            $lignes = array_map(fn ($l, $i) => [(string) ($i + 1), $l['emplacement'], $l['reference'],
                [$l['designation'], self::detailInventaire($l, true)], $l['unite'], Format::quantite($l['quantite_theorique']),
                Format::quantite($l['quantite_comptee']), $l['ecart'] === null ? 'non compté' : Format::quantite($l['ecart'], true)],
                $inv['lignes'], array_keys($inv['lignes']));
            $f->tableau([
                ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
                ['titre' => 'Emplacement', 'largeur' => 22],
                ['titre' => 'Référence', 'largeur' => 26],
                ['titre' => 'Désignation'],
                ['titre' => 'Unité', 'largeur' => 12, 'align' => 'C'],
                ['titre' => 'Attendu', 'largeur' => 16, 'align' => 'D'],
                ['titre' => 'Compté', 'largeur' => 16, 'align' => 'D'],
                ['titre' => 'Écart', 'largeur' => 18, 'align' => 'D'],
            ], $lignes);
            $this->texteBas($f, 'inventaire');
            $f->signatures([['Chef magasin', null], ['Responsable logistique', $inv['valide_par']]]);
        } else {
            $lignes = array_map(fn ($l, $i) => [(string) ($i + 1), $l['emplacement'], $l['reference'],
                [$l['designation'], self::detailInventaire($l, false)], $l['unite'], '', ''], $inv['lignes'], array_keys($inv['lignes']));
            $f->tableau([
                ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
                ['titre' => 'Emplacement', 'largeur' => 22],
                ['titre' => 'Référence', 'largeur' => 26],
                ['titre' => 'Désignation'],
                ['titre' => 'Unité', 'largeur' => 12, 'align' => 'C'],
                ['titre' => 'Quantité comptée', 'largeur' => 22, 'align' => 'D'],
                ['titre' => 'Observations', 'largeur' => 34],
            ], $lignes);
            $f->paragraphe('Consignes', 'Comptez tout ce qui se trouve physiquement à l\'emplacement, y compris les articles qui ne figurent '
                .'pas sur cette feuille : ajoutez-les en bas avec leur référence. Pour les articles suivis par numéro de série, relevez '
                .'chaque numéro. N\'écrivez rien d\'autre que ce que vous voyez.', 7.5);
            $f->zoneLibre('Articles trouvés hors feuille (emplacement, référence, quantité, numéros de série)', 30);
            $this->texteBas($f, 'inventaire');
            $f->signatures($this->reglages->signatures('inventaire', [['Compteur', null], ['Contrôleur', null]]));
        }

        return ['nom' => $inv['numero'].($ecarts ? '-ecarts' : '').'.pdf', 'contenu' => $f->rendu()];
    }

    // ------------------------------------------------------------------ demandes

    /** @return array{nom: string, contenu: string} */
    public function demande(Connecte $c, string $demandeId): array
    {
        $d = $this->demandes->detail($c, $demandeId);
        $filigrane = match ($d['statut']) {
            'REJETEE' => 'REJETÉE',
            'ANNULEE' => 'ANNULÉE',
            default => null,
        };
        $f = $this->feuille($c, 'demande', 'Demande de matériel', $d['numero'], $filigrane, "/demandes/{$demandeId}");
        $f->infos([
            'Site' => self::site($d['site_id']),
            'Date' => Format::date($d['date_demande']),
            'Direction' => $d['direction'],
            'Service' => $d['service'],
            'Demandeur' => $d['demandeur'],
            'Priorité' => $d['priorite'] === 'URGENTE' ? 'Urgente' : 'Normale',
            'Objet' => $d['objet'],
            'Souhaitée pour le' => Format::date($d['date_souhaitee']),
            'Statut' => $d['libelle_statut'].($d['libelle_avancement'] ? ' — '.mb_strtolower($d['libelle_avancement']) : ''),
            'Traitée par' => $d['traitee_par'] ? $d['traitee_par'].' le '.Format::date($d['traitee_le']) : null,
        ]);
        $lignes = array_map(fn ($l) => [(string) $l['ligne'], $l['reference'], [$l['designation'], $l['commentaire']], $l['unite'],
            Format::quantite($l['quantite_demandee']), Format::quantite($l['quantite_approuvee']), Format::quantite($l['quantite_servie'])],
            $d['lignes']);
        $f->tableau([
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 28],
            ['titre' => 'Désignation'],
            ['titre' => 'Unité', 'largeur' => 13, 'align' => 'C'],
            ['titre' => 'Demandée', 'largeur' => 18, 'align' => 'D'],
            ['titre' => 'Approuvée', 'largeur' => 18, 'align' => 'D'],
            ['titre' => 'Servie', 'largeur' => 18, 'align' => 'D'],
        ], $lignes);
        if ($d['bons_de_sortie'] !== []) {
            $f->paragraphe('Bons de sortie', implode(', ', array_map(fn ($b) => $b['numero'].' du '.Format::date($b['date'])
                .($b['statut'] === 'ANNULE' ? ' (annulé)' : ''), $d['bons_de_sortie'])));
        }
        $f->paragraphe('Commentaire', $d['commentaire']);
        $f->paragraphe('Décision', $d['commentaire_traitement']);
        $this->texteBas($f, 'demande');
        $f->signatures($this->reglages->signatures('demande', [['Demandeur', $d['demandeur']], ['Chef de service', null], ['Logistique', $d['traitee_par']]]));

        return ['nom' => "{$d['numero']}.pdf", 'contenu' => $f->rendu()];
    }

    // ------------------------------------------------------------------ achats : retours et consultations

    /** Bon de retour fournisseur : accompagne le matériel renvoyé. */
    public function retour(Connecte $c, string $retourId): array
    {
        $r = $this->retours->detail($c, $retourId);
        $filigrane = $r['bon_sortie_annule'] ? 'ANNULÉ'
            : ($this->tracer($c, 'retour', $r['id'], $r['numero'], true) > 0 ? 'DUPLICATA' : null);
        $f = $this->feuille($c, 'retour', 'Bon de retour fournisseur', $r['numero'], $filigrane, "/achats/retours/{$retourId}");
        $four = DB::table('achats.fournisseurs')->where('id', $r['fournisseur_id'])->first();
        $site = DB::table('socle.sites')->where('id', $r['site_id'])->first();
        $f->cadres([
            ['Fournisseur', [$four->nom, $four->nif ? "NIF : {$four->nif}" : null, $four->adresse, $four->telephone ? "Tél. {$four->telephone}" : null,
                $four->contact ? "Contact : {$four->contact}" : null]],
            ['Expéditeur', ["{$site->code} — {$site->nom}", $site->adresse, $site->localite, $site->telephone ? "Tél. {$site->telephone}" : null]],
        ]);
        $f->infos([
            'Date du retour' => Format::date($r['date_retour']),
            'Motif' => $r['libelle_motif'],
            'Bon de commande' => $r['commande'],
            'Bon de sortie' => $r['bon_sortie'],
            'Statut' => $r['statut'] === 'REGLE' ? 'Réglé — '.mb_strtolower($r['libelle_reglement']) : 'En attente de règlement',
            'Référence du règlement' => $r['reference_reglement'],
        ]);
        $lignes = array_map(fn ($l, $i) => [(string) ($i + 1), $l['reference'], [$l['designation'], self::detailSuivi($l)], $l['unite'],
            Format::quantite($l['quantite'])], $r['lignes'], array_keys($r['lignes']));
        $f->tableau([
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 30],
            ['titre' => 'Désignation'],
            ['titre' => 'Unité', 'largeur' => 13, 'align' => 'C'],
            ['titre' => 'Quantité', 'largeur' => 20, 'align' => 'D'],
        ], $lignes);
        $f->paragraphe('Description du problème', $r['description']);
        $f->paragraphe('Suite attendue', 'Merci de nous adresser un avoir, ou de remplacer ou réparer le matériel, en citant le numéro '
            ."{$r['numero']}.", 8);
        $this->texteBas($f, 'retour');
        $f->signatures($this->reglages->signatures('retour', [['Magasinier', $r['saisi_par']], ['Transporteur', null], ['Réception par le fournisseur', null]]));

        return ['nom' => "{$r['numero']}.pdf", 'contenu' => $f->rendu()];
    }

    /** Tableau comparatif des offres d'une consultation (pièce du dossier d'achat). */
    public function consultation(Connecte $c, string $consultationId): array
    {
        $cf = $this->consultations->detail($c, $consultationId);
        $cmp = $cf['comparaison'];
        $f = new Feuille($this->reglages->entete('consultation', "/achats/consultations/{$consultationId}"),
            $this->reglages->titre('consultation', 'Comparaison des offres'), $cf['numero'], 'L',
            $cf['statut'] === 'ANNULEE' ? 'ANNULÉ' : null, Format::dateHeure(), self::nom($c->id()));
        $f->infos([
            'Site' => self::site($cf['site_id']),
            'Objet' => $cf['objet'],
            'Demande d\'achat' => $cf['demande_achat'],
            'Date' => Format::date($cf['date_consultation']),
            'Date limite des devis' => Format::date($cf['date_limite']),
            'Statut' => $cf['libelle_statut'],
            'Bon de commande' => $cf['commande'],
        ], 3);
        $offres = array_slice($cmp['offres'], 0, 6);                    // au-delà, la page est illisible : voir l'application
        $largeurOffre = 34;
        $colonnes = [['titre' => 'N°', 'largeur' => 8, 'align' => 'D'], ['titre' => 'Article'], ['titre' => 'Quantité', 'largeur' => 18, 'align' => 'D']];
        foreach ($offres as $o) {
            $colonnes[] = ['titre' => $o['fournisseur']." ({$o['devise']})", 'largeur' => $largeurOffre, 'align' => 'D'];
        }
        $lignes = [];
        foreach ($cmp['lignes'] as $l) {
            $ligne = [(string) $l['ligne'], [$l['reference'], $l['designation']], Format::quantite($l['quantite']).' '.$l['unite']];
            $parDevis = array_column($l['prix'], null, 'devis_id');
            foreach ($offres as $o) {
                $p = $parDevis[$o['devis_id']];
                $ligne[] = $p['prix_unitaire'] === null ? '—' : Format::montant($p['prix_unitaire'], $o['devise']).($p['meilleur'] ? ' *' : '');
            }
            $lignes[] = $ligne;
        }
        $totaux = [];
        foreach ($offres as $i => $o) {
            $totaux[3 + $i] = Format::montant($o['total'], $o['devise']);
        }
        $f->tableau($colonnes, $lignes, ['Total des lignes chiffrées', $totaux]);
        $f->intertitre('Offres');
        $f->tableau([
            ['titre' => 'Fournisseur'], ['titre' => 'Devis', 'largeur' => 34], ['titre' => 'Lignes chiffrées', 'largeur' => 24, 'align' => 'C'],
            ['titre' => 'Délai', 'largeur' => 20, 'align' => 'D'], ['titre' => 'Validité', 'largeur' => 24, 'align' => 'C'],
            ['titre' => 'Note fournisseur', 'largeur' => 26, 'align' => 'C'], ['titre' => 'Total', 'largeur' => 34, 'align' => 'D'],
            ['titre' => 'Avis', 'largeur' => 30, 'align' => 'C'],
        ], array_map(fn ($o) => [[$o['fournisseur'], $o['conditions']], trim(($o['reference'] ?? '').' du '.Format::date($o['date_devis'])),
            $o['lignes_couvertes'].' / '.count($cmp['lignes']), $o['delai_jours'] === null ? '' : $o['delai_jours'].' j',
            Format::date($o['date_validite']).($o['expire'] ? ' (expiré)' : ''),
            $o['note_fournisseur'] === null ? 'non noté' : Format::quantite($o['note_fournisseur']).' / 5 ('.$o['classe_fournisseur'].')',
            Format::montant($o['total'], $o['devise']).' '.$o['devise'],
            $o['devis_id'] === $cf['devis_retenu_id'] ? 'RETENU' : ($o['devis_id'] === $cmp['devis_conseille_id'] ? 'moins cher complet' : '')],
            $cmp['offres']), null, 'Aucun devis reçu.');
        $f->paragraphe('Motif du choix', $cf['motif_choix']);
        $f->paragraphe('Lecture', '* : meilleur prix de la ligne. L\'offre « moins cher complet » chiffre toutes les lignes, est encore valable '
            .'et a le total le plus bas (en francs CFA d\'abord). Retenir une autre offre demande un motif écrit.', 7.5);
        $this->texteBas($f, 'consultation');
        $f->signatures($this->reglages->signatures('consultation', [['Acheteur', $cf['saisie_par']], ['Responsable logistique', null], ['Direction', null]]));

        return ['nom' => "{$cf['numero']}-comparaison.pdf", 'contenu' => $f->rendu()];
    }

    // ------------------------------------------------------------------ outils

    /** Feuille d'un document, avec les réglages de Paramétrage → Documents ; $chemin : sa page dans l'application (code QR). */
    private function feuille(Connecte $c, string $modele, string $titre, string $numero, ?string $filigrane, ?string $chemin = null): Feuille
    {
        return new Feuille($this->reglages->entete($modele, $chemin), $this->reglages->titre($modele, $titre), $numero, 'P', $filigrane,
            Format::dateHeure(), self::nom($c->id()));
    }

    /** Texte libre réglé pour ce modèle (mentions, conditions…), juste avant les signatures. */
    private function texteBas(Feuille $f, string $modele): void
    {
        $f->paragraphe('Mentions', $this->reglages->texteBas($modele), 7.5);
    }

    /**
     * Trace l'impression dans le journal et renvoie le nombre d'impressions officielles antérieures
     * (0 : c'est l'original). Un document non officiel (bon de commande pas encore validé) ne compte pas.
     */
    private function tracer(Connecte $c, string $entite, string $id, string $numero, bool $officiel): int
    {
        $deja = $officiel ? DB::table('socle.journal_audit')->where('entite', $entite)->where('entite_id', $id)
            ->where('action', 'IMPRESSION')->whereRaw("(apres->>'officiel')::boolean")->count() : 0;
        $this->journal->ecrire($c->id(), 'IMPRESSION', $entite, $id,
            apres: ['numero' => $numero, 'officiel' => $officiel, 'exemplaire' => $officiel ? ($deja === 0 ? 'ORIGINAL' : 'DUPLICATA') : 'PROJET']);

        return $deja;
    }

    private static function nom(string $utilisateurId): string
    {
        return (string) DB::table('socle.utilisateurs')->where('id', $utilisateurId)->value('nom_complet');
    }

    private static function site(string $siteId): string
    {
        $s = DB::table('socle.sites')->where('id', $siteId)->first(['code', 'nom']);

        return $s ? "{$s->code} — {$s->nom}" : '';
    }

    /** Lignes d'un bon : référence, désignation, emplacement, unité, quantité (et valeurs). */
    private function tableauBon(Feuille $f, array $b, string $type, bool $valeurs): void
    {
        $signe = in_array($type, ['AJ', 'DP', 'AN'], true);
        $colonnes = [
            ['titre' => 'N°', 'largeur' => 8, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 28],
            ['titre' => 'Désignation'],
            ['titre' => 'Emplacement', 'largeur' => 24],
            ['titre' => 'Unité', 'largeur' => 12, 'align' => 'C'],
            ['titre' => $signe ? 'Quantité (+ entrée, - sortie)' : 'Quantité', 'largeur' => $signe ? 24 : 18, 'align' => 'D'],
        ];
        if ($valeurs) {
            $colonnes[] = ['titre' => 'Coût unitaire', 'largeur' => 20, 'align' => 'D'];
            $colonnes[] = ['titre' => 'Valeur (XAF)', 'largeur' => 24, 'align' => 'D'];
        }
        $lignes = [];
        $total = 0.0;
        foreach ($b['lignes'] as $l) {
            $q = $l['quantite'] * ($signe ? $l['sens'] : 1);
            $ligne = [(string) $l['ligne'], $l['reference'], [$l['designation'], self::detailSuivi($l)], $l['emplacement'], $l['unite'],
                Format::quantite($q, $signe)];
            if ($valeurs) {
                $ligne[] = Format::montant($l['cout_unitaire']);
                $ligne[] = Format::montant($l['valeur'] === null ? null : $l['valeur'] * ($signe ? $l['sens'] : 1));
                $total += (float) $l['valeur'] * ($signe ? $l['sens'] : 1);
            }
            $lignes[] = $ligne;
        }
        $f->tableau($colonnes, $lignes, $valeurs ? ['Valeur totale', [count($colonnes) - 1 => Format::montant($total)]] : null);
    }

    /**
     * Bon d'entrée issu d'une commande : une ligne par article avec la quantité commandée, déjà reçue (bons précédents),
     * reçue par ce bon et restant à recevoir. L'emplacement, les lots et les numéros de série passent sous la désignation.
     */
    private function tableauReceptionCommande(Feuille $f, array $b, array $suivi, bool $valeurs): void
    {
        $parArticle = [];
        foreach ($b['lignes'] as $l) {
            $a = $parArticle[$l['article_id']] ?? ['reference' => $l['reference'], 'designation' => $l['designation'], 'unite' => $l['unite'],
                'quantite' => 0.0, 'valeur' => null, 'emplacements' => [], 'details' => []];
            $a['quantite'] += $l['quantite'];
            $a['valeur'] = $l['valeur'] === null ? $a['valeur'] : (float) $a['valeur'] + $l['valeur'];
            $a['emplacements'][$l['emplacement']] = true;
            if (($d = self::detailSuivi($l)) !== null) {
                $a['details'][] = $d;
            }
            $parArticle[$l['article_id']] = $a;
        }
        $commande = [];
        foreach ($suivi['lignes'] as $s) {
            $commande[$s['article_id']] = $s;
        }

        $colonnes = [
            ['titre' => 'N°', 'largeur' => 7, 'align' => 'D'],
            ['titre' => 'Référence', 'largeur' => 26],
            ['titre' => 'Désignation'],
            ['titre' => 'Unité', 'largeur' => 10, 'align' => 'C'],
            ['titre' => 'Commandé', 'largeur' => 19, 'align' => 'D'],
            ['titre' => 'Déjà reçu', 'largeur' => 17, 'align' => 'D'],
            ['titre' => 'Reçu', 'largeur' => 15, 'align' => 'D'],
            ['titre' => 'Reste à recevoir', 'largeur' => 18, 'align' => 'D'],
        ];
        if ($valeurs) {
            $colonnes[] = ['titre' => 'Valeur (XAF)', 'largeur' => 22, 'align' => 'D'];
        }
        $lignes = [];
        $total = 0.0;
        $n = 0;
        foreach ($parArticle as $articleId => $a) {
            $s = $commande[$articleId] ?? null;
            $detail = implode("\n", ['Emplacement '.implode(', ', array_keys($a['emplacements'])), ...$a['details']]);
            $ligne = [(string) ++$n, $a['reference'], [$a['designation'], $detail], $a['unite'],
                $s ? Format::quantite($s['commande']) : '', $s ? Format::quantite($s['deja_recu']) : '',
                Format::quantite($a['quantite']), $s ? Format::quantite($s['reste']) : ''];
            if ($valeurs) {
                $ligne[] = Format::montant($a['valeur']);
                $total += (float) $a['valeur'];
            }
            $lignes[] = $ligne;
        }
        $f->tableau($colonnes, $lignes, $valeurs ? ['Valeur totale', [count($colonnes) - 1 => Format::montant($total)]] : null);
        $f->paragraphe('Bon de commande '.$suivi['commande'], $suivi['solde']
            ? 'Commande soldée : toutes les quantités commandées sont reçues.'
            : 'Livraison partielle : le reste à recevoir est attendu lors d\'une prochaine livraison.');
    }

    /** « Véhicule » et « n° de suivi » nommés selon le mode : n° de vol et LTA pour l'aérien, car et bordereau pour la route. */
    private static function infosAcheminement(?string $mode, ?string $vehicule, ?string $suivi): array
    {
        $l = Acheminement::LIBELLES[$mode ?? 'INTERNE'];

        return [$l['vehicule'] => $vehicule, $l['suivi'] => $suivi];
    }

    /** Transfert d'un bon d'expédition (BT) ou de réception (BR). */
    private static function transfert(string $pieceId): ?object
    {
        return DB::table('stock.transferts as t')
            ->join('socle.sites as d', 'd.id', '=', 't.site_depart_id')
            ->join('socle.sites as a', 'a.id', '=', 't.site_arrivee_id')
            ->where(fn ($w) => $w->where('t.piece_expedition_id', $pieceId)->orWhere('t.piece_reception_id', $pieceId))
            ->first(['t.numero', 't.transporteur', 't.vehicule', 't.chauffeur', 't.mode_transport', 't.numero_suivi', 't.frais_transport',
                't.telephone_transporteur', 't.lieu_retrait', 't.arrivee_prevue', DB::raw("d.code || ' — ' || d.nom as depart"),
                DB::raw("a.code || ' — ' || a.nom as arrivee")]);
    }

    /** Lot, péremption et numéros de série d'une ligne de bon, en petit sous la désignation. */
    private static function detailSuivi(array $l): ?string
    {
        $morceaux = [];
        if ($l['lot'] ?? null) {
            $morceaux[] = 'Lot '.$l['lot'].(($l['date_peremption'] ?? null) ? ' — péremption '.Format::date($l['date_peremption']) : '');
        }
        if (($l['series'] ?? []) !== []) {
            $morceaux[] = 'N° de série : '.implode(', ', $l['series']);
        }

        return $morceaux === [] ? null : implode("\n", $morceaux);
    }

    private static function detailInventaire(array $l, bool $ecarts): ?string
    {
        $morceaux = [];
        if ($l['lot']) {
            $morceaux[] = 'Lot '.$l['lot'];
        }
        if ($l['mode_suivi'] === 'SERIE' && ! $ecarts) {
            $morceaux[] = 'Suivi par numéro de série : relevez chaque numéro';
        }
        if ($ecarts && ($l['series_manquantes'] ?? []) !== []) {
            $morceaux[] = 'N° de série manquants : '.implode(', ', $l['series_manquantes']);
        }
        if ($ecarts && ($l['series_en_trop'] ?? []) !== []) {
            $morceaux[] = 'N° de série en trop : '.implode(', ', $l['series_en_trop']);
        }
        if ($l['ajoutee_au_comptage']) {
            $morceaux[] = 'Ajouté pendant le comptage';
        }
        $morceaux = array_filter($morceaux, fn ($m) => trim($m) !== '');

        return $morceaux === [] ? null : implode("\n", $morceaux);
    }
}
