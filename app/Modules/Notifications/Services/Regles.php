<?php

namespace App\Modules\Notifications\Services;

use App\Commun\Pdf\Format;
use App\Modules\Socle\Models\JournalAudit;
use Illuminate\Support\Facades\DB;

/**
 * Notifications déclenchées par les actions de l'application. Chaque action sensible écrit dans le journal d'audit ;
 * le journal appelle ces règles juste après (config/modules.php, « apres_journal »), dans la même transaction :
 * si l'opération est annulée, ses notifications le sont aussi. On ne se prévient jamais soi-même.
 */
class Regles
{
    public function apresJournal(JournalAudit $j): void
    {
        $methode = match ("{$j->entite}.{$j->action}") {
            'demande.CREATION' => 'demandeSoumise',
            'demande.APPROBATION' => 'demandeApprouvee',
            'demande.REJET' => 'demandeRejetee',
            'commande.CREATION' => 'commandeSaisie',
            'commande.VALIDATION' => 'commandeValidee',
            'commande.ANNULATION' => 'commandeAnnulee',
            'transfert.EXPEDITION' => 'transfertExpedie',
            'transfert.RECEPTION' => 'transfertRecu',
            'transfert.ANNULATION' => 'transfertAnnule',
            'expedition.DEPART' => 'expeditionPartie',
            'expedition.ECHEC' => 'expeditionEchouee',
            'inventaire.OUVERTURE' => 'inventaireOuvert',
            'piece.ANNULATION' => 'bonAnnule',
            'sinistre.DECLARATION' => 'sinistreDeclare',
            'reservation.DEMANDE' => 'reservationDemandee',
            'reservation.CONFIRMATION' => 'reservationConfirmee',
            'reservation.REFUS' => 'reservationRefusee',
            'demande_achat.CREATION' => 'demandeAchatSoumise',
            'demande_achat.APPROBATION' => 'demandeAchatApprouvee',
            'demande_achat.REJET' => 'demandeAchatRejetee',
            'demande_achat.COMMANDE' => 'demandeAchatCommandee',
            default => null,
        };
        if ($methode !== null && $j->entite_id !== null) {
            $this->{$methode}($j->entite_id, $j->utilisateur_id, $j->apres ?? []);
        }
    }

    // ------------------------------------------------------------------ demandes

    private function demandeSoumise(string $id, ?string $auteur): void
    {
        $d = self::demande($id);
        Notifier::envoyer(Destinataires::avecPermission('demandes.approuver', $d->site_id), [
            'type' => 'DEMANDE_A_APPROUVER', 'niveau' => $d->priorite === 'URGENTE' ? 'URGENT' : 'INFO',
            'titre' => "Demande {$d->numero} à approuver".($d->priorite === 'URGENTE' ? ' (urgente)' : ''),
            'message' => "{$d->demandeur} — {$d->direction} : {$d->objet}",
            'entite' => 'demande', 'entite_id' => $id, 'site_id' => $d->site_id,
        ], $auteur);
    }

    private function demandeApprouvee(string $id, ?string $auteur): void
    {
        $d = self::demande($id);
        $commun = ['entite' => 'demande', 'entite_id' => $id, 'site_id' => $d->site_id];
        Notifier::envoyer([$d->saisie_par], [...$commun, 'type' => 'DEMANDE_APPROUVEE', 'titre' => "Demande {$d->numero} approuvée",
            'message' => $d->commentaire_traitement ?: $d->objet], $auteur);
        Notifier::envoyer(Destinataires::avecPermission('stock.sortie.saisir', $d->site_id), [...$commun,
            'type' => 'DEMANDE_A_SERVIR', 'niveau' => $d->priorite === 'URGENTE' ? 'URGENT' : 'INFO',
            'titre' => "Demande {$d->numero} à servir".($d->priorite === 'URGENTE' ? ' (urgente)' : ''),
            'message' => "{$d->demandeur} — {$d->direction} : {$d->objet}"], $auteur);
    }

    private function demandeRejetee(string $id, ?string $auteur): void
    {
        $d = self::demande($id);
        Notifier::envoyer([$d->saisie_par], ['type' => 'DEMANDE_REJETEE', 'niveau' => 'ALERTE', 'titre' => "Demande {$d->numero} rejetée",
            'message' => $d->commentaire_traitement, 'entite' => 'demande', 'entite_id' => $id, 'site_id' => $d->site_id], $auteur);
    }

    // ------------------------------------------------------------------ achats

    private function commandeSaisie(string $id, ?string $auteur): void
    {
        $c = self::commande($id);
        Notifier::envoyer(Destinataires::avecPermission('achats.commandes.valider', $c->site_id), [
            'type' => 'COMMANDE_A_VALIDER', 'titre' => "Bon de commande {$c->numero} à valider",
            'message' => "{$c->fournisseur} — {$c->objet} — ".Format::montant($c->montant, $c->devise)." {$c->devise}",
            'entite' => 'commande', 'entite_id' => $id, 'site_id' => $c->site_id,
        ], $auteur);
    }

    private function commandeValidee(string $id, ?string $auteur): void
    {
        $c = self::commande($id);
        $commun = ['entite' => 'commande', 'entite_id' => $id, 'site_id' => $c->site_id];
        Notifier::envoyer([$c->saisie_par], [...$commun, 'type' => 'COMMANDE_VALIDEE', 'titre' => "Bon de commande {$c->numero} validé",
            'message' => "{$c->fournisseur} — {$c->objet}"], $auteur);
        Notifier::envoyer(Destinataires::avecPermission('stock.entree.saisir', $c->site_id), [...$commun,
            'type' => 'LIVRAISON_ATTENDUE', 'titre' => "Livraison attendue : {$c->numero} ({$c->fournisseur})",
            'message' => $c->date_livraison_prevue ? 'Prévue le '.Format::date($c->date_livraison_prevue).'.' : 'Date de livraison non précisée.'],
            $auteur);
    }

    private function commandeAnnulee(string $id, ?string $auteur, array $apres): void
    {
        $c = self::commande($id);
        Notifier::envoyer([$c->saisie_par], ['type' => 'COMMANDE_ANNULEE', 'niveau' => 'ALERTE', 'titre' => "Bon de commande {$c->numero} annulé",
            'message' => $apres['motif'] ?? $c->motif_cloture, 'entite' => 'commande', 'entite_id' => $id, 'site_id' => $c->site_id], $auteur);
    }

    private function demandeAchatSoumise(string $id, ?string $auteur): void
    {
        $d = DB::table('achats.demandes_achat')->where('id', $id)->first();
        Notifier::envoyer(Destinataires::avecPermission('achats.da.approuver', $d->site_id), [
            'type' => 'DA_A_APPROUVER', 'niveau' => $d->priorite === 'URGENTE' ? 'URGENT' : 'INFO',
            'titre' => "Demande d'achat {$d->numero} à approuver".($d->priorite === 'URGENTE' ? ' (urgente)' : ''),
            'message' => $d->objet, 'entite' => 'demande_achat', 'entite_id' => $id, 'site_id' => $d->site_id,
        ], $auteur);
    }

    private function demandeAchatApprouvee(string $id, ?string $auteur): void
    {
        $d = DB::table('achats.demandes_achat')->where('id', $id)->first();
        $commun = ['entite' => 'demande_achat', 'entite_id' => $id, 'site_id' => $d->site_id];
        Notifier::envoyer([$d->saisie_par], [...$commun, 'type' => 'DA_APPROUVEE', 'titre' => "Demande d'achat {$d->numero} approuvée",
            'message' => $d->commentaire_traitement ?: $d->objet], $auteur);
        Notifier::envoyer(Destinataires::avecPermission('achats.commandes.saisir', $d->site_id), [...$commun, 'type' => 'DA_A_COMMANDER',
            'niveau' => $d->priorite === 'URGENTE' ? 'URGENT' : 'INFO', 'titre' => "Demande d'achat {$d->numero} à commander",
            'message' => $d->objet], $auteur);
    }

    private function demandeAchatRejetee(string $id, ?string $auteur): void
    {
        $d = DB::table('achats.demandes_achat')->where('id', $id)->first();
        Notifier::envoyer([$d->saisie_par], ['type' => 'DA_REJETEE', 'niveau' => 'ALERTE', 'titre' => "Demande d'achat {$d->numero} rejetée",
            'message' => $d->commentaire_traitement, 'entite' => 'demande_achat', 'entite_id' => $id, 'site_id' => $d->site_id], $auteur);
    }

    private function demandeAchatCommandee(string $id, ?string $auteur, array $apres): void
    {
        $d = DB::table('achats.demandes_achat')->where('id', $id)->first();
        Notifier::envoyer([$d->saisie_par], ['type' => 'DA_COMMANDEE',
            'titre' => "Demande d'achat {$d->numero} commandée : bon de commande ".($apres['commande'] ?? ''),
            'message' => $d->objet, 'entite' => 'commande', 'entite_id' => $d->commande_id, 'site_id' => $d->site_id], $auteur);
    }

    // ------------------------------------------------------------------ parc

    private function sinistreDeclare(string $id, ?string $auteur): void
    {
        $s = DB::table('parc.sinistres as s')->join('parc.vehicules as v', 'v.id', '=', 's.vehicule_id')->where('s.id', $id)
            ->first(['s.*', 'v.immatriculation']);
        $n = ['type' => 'SINISTRE', 'niveau' => $s->blesses ? 'URGENT' : 'ALERTE',
            'titre' => "Sinistre {$s->numero} : {$s->immatriculation}".($s->blesses ? ' (blessés)' : ''),
            'message' => "{$s->lieu} — {$s->description}. À déclarer à l'assurance sous 5 jours ouvrés.",
            'entite' => 'sinistre', 'entite_id' => $id, 'site_id' => $s->site_id];
        Notifier::envoyer([...Destinataires::avecPermission('parc.sinistres.gerer', $s->site_id),
            ...Destinataires::avecPermission('parc.vehicules.gerer', $s->site_id)], $n, $auteur);
    }

    private function reservationDemandee(string $id, ?string $auteur): void
    {
        $r = DB::table('parc.reservations as r')->join('socle.utilisateurs as u', 'u.id', '=', 'r.demandeur_id')->where('r.id', $id)
            ->first(['r.*', 'u.nom_complet as demandeur']);
        Notifier::envoyer(Destinataires::avecPermission('parc.reservations.gerer', $r->site_id), [
            'type' => 'RESERVATION_A_TRAITER', 'titre' => "Véhicule demandé par {$r->demandeur} : {$r->destination}",
            'message' => 'Du '.self::heure($r->debut).' au '.self::heure($r->fin).". {$r->motif}",
            'entite' => 'reservation', 'entite_id' => $id, 'site_id' => $r->site_id], $auteur);
    }

    private function reservationConfirmee(string $id, ?string $auteur): void
    {
        $r = DB::table('parc.reservations as r')->join('parc.vehicules as v', 'v.id', '=', 'r.vehicule_id')
            ->leftJoin('parc.chauffeurs as ch', 'ch.id', '=', 'r.chauffeur_id')->where('r.id', $id)
            ->first(['r.*', 'v.immatriculation', 'v.marque', 'ch.nom as chauffeur']);
        Notifier::envoyer([$r->demandeur_id], ['type' => 'RESERVATION_CONFIRMEE',
            'titre' => "Véhicule confirmé : {$r->marque} {$r->immatriculation} le ".self::heure($r->debut),
            'message' => $r->chauffeur ? "Chauffeur : {$r->chauffeur}." : null,
            'entite' => 'reservation', 'entite_id' => $id, 'site_id' => $r->site_id], $auteur);
    }

    private function reservationRefusee(string $id, ?string $auteur): void
    {
        $r = DB::table('parc.reservations')->where('id', $id)->first();
        Notifier::envoyer([$r->demandeur_id], ['type' => 'RESERVATION_REFUSEE', 'niveau' => 'ALERTE',
            'titre' => "Demande de véhicule refusée ({$r->destination}, ".self::heure($r->debut).')', 'message' => $r->motif_refus,
            'entite' => 'reservation', 'entite_id' => $id, 'site_id' => $r->site_id], $auteur);
    }

    private static function heure(string $horodatage): string
    {
        return \Illuminate\Support\Carbon::parse($horodatage)->setTimezone('Africa/Brazzaville')->format('d/m/Y H:i');
    }

    // ------------------------------------------------------------------ transferts entre sites

    private function transfertExpedie(string $id, ?string $auteur): void
    {
        $t = self::transfert($id);
        Notifier::envoyer(Destinataires::avecPermission('stock.transfert.recevoir', $t->site_arrivee_id), [
            'type' => 'TRANSFERT_EN_ROUTE', 'titre' => "Transfert {$t->numero} en route depuis {$t->depart}",
            'message' => trim("{$t->nb_lignes} ligne(s). ".($t->vehicule ? "Véhicule {$t->vehicule}. " : '').($t->chauffeur ? "Chauffeur : {$t->chauffeur}." : '')),
            'entite' => 'transfert', 'entite_id' => $id, 'site_id' => $t->site_arrivee_id,
        ], $auteur);
    }

    private function transfertRecu(string $id, ?string $auteur): void
    {
        $t = self::transfert($id);
        $ecart = $t->statut === 'RECU_AVEC_ECART';
        $n = ['type' => $ecart ? 'TRANSFERT_ECART' : 'TRANSFERT_RECU', 'niveau' => $ecart ? 'ALERTE' : 'INFO',
            'titre' => "Transfert {$t->numero} reçu à {$t->arrivee}".($ecart ? ' avec écart' : ''),
            'message' => $t->commentaire_reception, 'entite' => 'transfert', 'entite_id' => $id, 'site_id' => $t->site_depart_id];
        Notifier::envoyer([$t->expedie_par], $n, $auteur);
        if ($ecart) {
            Notifier::envoyer(Destinataires::avecPermission('stock.audit', $t->site_depart_id), $n, $auteur);
        }
    }

    private function transfertAnnule(string $id, ?string $auteur, array $apres): void
    {
        $t = self::transfert($id);
        Notifier::envoyer(Destinataires::avecPermission('stock.transfert.recevoir', $t->site_arrivee_id), [
            'type' => 'TRANSFERT_ANNULE', 'niveau' => 'ALERTE', 'titre' => "Transfert {$t->numero} annulé : il n'arrivera pas",
            'message' => $apres['motif'] ?? $t->motif_annulation, 'entite' => 'transfert', 'entite_id' => $id, 'site_id' => $t->site_arrivee_id,
        ], $auteur);
    }

    // ------------------------------------------------------------------ transport

    private function expeditionPartie(string $id, ?string $auteur): void
    {
        $e = DB::table('transport.expeditions')->where('id', $id)->first();
        if ($e?->site_destination_id === null) {
            return;
        }
        Notifier::envoyer(Destinataires::avecPermission('transport.consulter', $e->site_destination_id), [
            'type' => 'EXPEDITION_EN_ROUTE', 'titre' => "Expédition {$e->numero} en route vers vous",
            'message' => $e->nb_colis ? "{$e->nb_colis} colis." : null,
            'entite' => 'expedition', 'entite_id' => $id, 'site_id' => $e->site_destination_id,
        ], $auteur);
    }

    private function expeditionEchouee(string $id, ?string $auteur, array $apres): void
    {
        $e = DB::table('transport.expeditions')->where('id', $id)->first();
        Notifier::envoyer(Destinataires::avecPermission('transport.gerer', $e->site_id), [
            'type' => 'LIVRAISON_ECHOUEE', 'niveau' => 'ALERTE', 'titre' => "Échec de livraison : {$e->numero} ({$e->destination})",
            'message' => $apres['motif'] ?? $e->motif, 'entite' => 'expedition', 'entite_id' => $id, 'site_id' => $e->site_id,
        ], $auteur);
    }

    // ------------------------------------------------------------------ stock

    private function inventaireOuvert(string $id, ?string $auteur): void
    {
        $i = DB::table('stock.inventaires')->where('id', $id)->first();
        Notifier::envoyer(Destinataires::avecPermission('stock.inventaire.compter', $i->site_id), [
            'type' => 'INVENTAIRE_A_COMPTER', 'titre' => "Inventaire {$i->numero} ouvert : comptage à faire",
            'message' => $i->libelle, 'entite' => 'inventaire', 'entite_id' => $id, 'site_id' => $i->site_id,
        ], $auteur);
    }

    private function bonAnnule(string $id, ?string $auteur, array $apres): void
    {
        $p = DB::table('stock.pieces')->where('id', $id)->first();
        Notifier::envoyer([$p->cree_par], [
            'type' => 'BON_ANNULE', 'niveau' => 'ALERTE', 'titre' => "Votre bon {$p->numero} a été annulé",
            'message' => $apres['motif'] ?? $p->motif_annulation, 'entite' => 'piece', 'entite_id' => $id, 'site_id' => $p->site_id,
        ], $auteur);
    }

    // ------------------------------------------------------------------ lectures

    private static function demande(string $id): object
    {
        return DB::table('demandes.demandes as d')->join('socle.directions as di', 'di.id', '=', 'd.direction_id')
            ->where('d.id', $id)->first(['d.*', 'di.nom as direction']);
    }

    private static function commande(string $id): object
    {
        return DB::table('achats.commandes as c')->join('achats.fournisseurs as f', 'f.id', '=', 'c.fournisseur_id')
            ->where('c.id', $id)
            ->first(['c.*', 'f.nom as fournisseur',
                DB::raw('(select coalesce(sum(l.quantite * l.prix_unitaire), 0) from achats.lignes l where l.commande_id = c.id) as montant')]);
    }

    private static function transfert(string $id): object
    {
        return DB::table('stock.transferts as t')
            ->join('socle.sites as d', 'd.id', '=', 't.site_depart_id')
            ->join('socle.sites as a', 'a.id', '=', 't.site_arrivee_id')
            ->where('t.id', $id)
            ->first(['t.*', 'd.code as depart', 'a.code as arrivee',
                DB::raw('(select count(*) from stock.transfert_lignes l where l.transfert_id = t.id) as nb_lignes')]);
    }
}
