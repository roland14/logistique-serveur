<?php

namespace App\Modules\Notifications\Services;

use App\Commun\Dates;
use App\Commun\Pdf\Format;
use App\Modules\Stock\Services\Seuils;
use Illuminate\Support\Facades\DB;

/**
 * Alertes du matin (commande notifications:alertes) : ce qui demande une action et que personne n'a déclenché.
 * Chaque alerte porte une clé : relancer la commande le même jour ne prévient personne deux fois.
 *
 *  - stock sous le minimum (une alerte par site et par jour) ;
 *  - lots qui périment bientôt ou déjà périmés et encore en stock ;
 *  - bons de commande en retard de livraison (une fois par semaine) ;
 *  - demandes d'achat approuvées restées sans bon de commande (une fois par semaine) ;
 *  - transferts toujours en route (une fois par semaine) ;
 *  - demandes approuvées toujours pas servies ;
 *  - retours fournisseur sans règlement depuis plus de 30 jours (une fois par semaine) ;
 *  - documents de véhicule et permis qui expirent (une fois par document) ;
 *  - matériel prêté aux agents pas rendu à la date prévue.
 */
class Alertes
{
    /** @return array<string, int> nombre de notifications créées par type d'alerte */
    public function executer(): array
    {
        $jour = Dates::aujourdhui();
        $date = $jour->toDateString();
        $semaine = $jour->format('o-\SW');
        $bilan = [];
        $compter = function (string $type, int $n) use (&$bilan) {
            $bilan[$type] = ($bilan[$type] ?? 0) + $n;
        };
        $sites = DB::table('socle.sites')->where('actif', true)->orderBy('code')->get(['id', 'code']);

        foreach ($sites as $site) {
            // Stock sous le minimum
            if (DB::table('stock.seuils')->where('site_id', $site->id)->exists()) {
                $aCommander = array_values(array_filter(Seuils::etat($site->id), fn ($l) => $l['a_commander']));
                if ($aCommander !== []) {
                    $ruptures = count(array_filter($aCommander, fn ($l) => $l['rupture']));
                    $exemples = implode(', ', array_map(fn ($l) => $l['reference'], array_slice($aCommander, 0, 5)));
                    $n = ['type' => 'STOCK_SOUS_MINIMUM', 'niveau' => $ruptures > 0 ? 'ALERTE' : 'INFO',
                        'titre' => count($aCommander)." article(s) à réapprovisionner à {$site->code}".($ruptures > 0 ? " dont {$ruptures} en rupture" : ''),
                        'message' => $exemples.(count($aCommander) > 5 ? '…' : '').' — voir les suggestions de commande.',
                        'site_id' => $site->id, 'cle' => "seuils:{$site->id}:{$date}"];
                    $compter('STOCK_SOUS_MINIMUM', Notifier::envoyer([
                        ...Destinataires::avecPermission('achats.commandes.saisir', $site->id),
                        ...Destinataires::avecPermission('stock.seuils.gerer', $site->id)], $n));
                }
            }

            // Lots qui périment (encore en stock)
            $limite = $jour->copy()->addDays((int) config('notifications.peremption_jours', 30))->toDateString();
            $lots = DB::table('stock.stocks as s')->join('stock.lots as l', 'l.id', '=', 's.lot_id')
                ->join('catalogue.articles as a', 'a.id', '=', 's.article_id')
                ->where('s.site_id', $site->id)->where('s.quantite', '>', 0)
                ->whereNotNull('l.date_peremption')->where('l.date_peremption', '<=', $limite)
                ->groupBy('l.id', 'l.numero', 'l.date_peremption', 'a.reference')
                ->orderBy('l.date_peremption')
                ->get(['l.numero', 'l.date_peremption', 'a.reference']);
            if ($lots->isNotEmpty()) {
                $perimes = $lots->filter(fn ($l) => substr($l->date_peremption, 0, 10) < $date)->count();
                $n = ['type' => 'PEREMPTION', 'niveau' => $perimes > 0 ? 'ALERTE' : 'INFO',
                    'titre' => $lots->count()." lot(s) à surveiller à {$site->code}".($perimes > 0 ? " dont {$perimes} périmé(s)" : ''),
                    'message' => $lots->take(5)->map(fn ($l) => "{$l->reference} lot {$l->numero} ({$this->date($l->date_peremption)})")->implode(', ')
                        .($lots->count() > 5 ? '…' : ''),
                    'site_id' => $site->id, 'cle' => "peremption:{$site->id}:{$date}"];
                $compter('PEREMPTION', Notifier::envoyer(Destinataires::avecPermission('stock.ajustement.saisir', $site->id), $n));
            }

            // Demandes approuvées pas servies
            $avant = $jour->copy()->subDays((int) config('notifications.service_jours', 3));
            $enAttente = DB::table('demandes.demandes as d')->where('d.site_id', $site->id)->where('d.statut', 'APPROUVEE')
                ->where('d.traitee_le', '<', $avant->copy()->startOfDay()->utc())
                ->whereRaw("(select coalesce(sum(v.quantite), 0) from demandes.livraisons v join demandes.lignes l on l.id = v.ligne_id
                              join stock.pieces p on p.id = v.piece_id and p.statut = 'VALIDE' where l.demande_id = d.id) = 0")
                ->orderBy('d.traitee_le')->pluck('d.numero');
            if ($enAttente->isNotEmpty()) {
                $compter('DEMANDES_EN_ATTENTE', Notifier::envoyer(Destinataires::avecPermission('stock.sortie.saisir', $site->id), [
                    'type' => 'DEMANDES_EN_ATTENTE', 'niveau' => 'ALERTE',
                    'titre' => $enAttente->count()." demande(s) approuvée(s) pas encore servie(s) à {$site->code}",
                    'message' => $enAttente->take(8)->implode(', ').($enAttente->count() > 8 ? '…' : ''),
                    'site_id' => $site->id, 'cle' => "demandes:{$site->id}:{$date}"]));
            }
        }

        // Matériel prêté pas rendu à la date prévue (une alerte par site et par jour, aux gestionnaires des prêts)
        $prets = DB::table('prets.prets as p')->join('socle.sites as s', 's.id', '=', 'p.site_id')
            ->where('p.statut', 'EN_COURS')->whereNotNull('p.retour_prevu')->where('p.retour_prevu', '<', $date)
            ->orderBy('p.retour_prevu')->get(['p.numero', 'p.agent', 'p.retour_prevu', 'p.site_id', 's.code as site_code'])->groupBy('site_id');
        foreach ($prets as $siteId => $liste) {
            $compter('PRET_EN_RETARD', Notifier::envoyer(Destinataires::avecPermission('prets.gerer', $siteId), [
                'type' => 'PRET_EN_RETARD', 'niveau' => 'ALERTE',
                'titre' => $liste->count()." prêt(s) de matériel pas rendu(s) à temps à {$liste->first()->site_code}",
                'message' => $liste->take(6)->map(fn ($p) => "{$p->numero} ({$p->agent}, prévu le {$this->date($p->retour_prevu)})")->implode(', ')
                    .($liste->count() > 6 ? '…' : ''),
                'site_id' => $siteId, 'cle' => "prets-retard:{$siteId}:{$date}"]));
        }

        // Bons de commande en retard de livraison
        $retards = DB::table('achats.commandes as c')->join('achats.fournisseurs as f', 'f.id', '=', 'c.fournisseur_id')
            ->where('c.statut', 'VALIDEE')->whereNotNull('c.date_livraison_prevue')->where('c.date_livraison_prevue', '<', $date)
            ->whereRaw("(select coalesce(sum(r.quantite), 0) from achats.receptions r join achats.lignes l on l.id = r.ligne_id
                          join stock.pieces p on p.id = r.piece_id and p.statut = 'VALIDE' where l.commande_id = c.id)
                        < (select coalesce(sum(l.quantite), 0) from achats.lignes l where l.commande_id = c.id)")
            ->get(['c.id', 'c.numero', 'c.site_id', 'c.saisie_par', 'c.date_livraison_prevue', 'f.nom as fournisseur']);
        foreach ($retards as $c) {
            $compter('COMMANDE_EN_RETARD', Notifier::envoyer([$c->saisie_par, ...Destinataires::avecPermission('achats.commandes.gerer', $c->site_id)], [
                'type' => 'COMMANDE_EN_RETARD', 'niveau' => 'ALERTE', 'titre' => "Bon de commande {$c->numero} en retard ({$c->fournisseur})",
                'message' => 'Livraison prévue le '.$this->date($c->date_livraison_prevue).' : relancer le fournisseur.',
                'entite' => 'commande', 'entite_id' => $c->id, 'site_id' => $c->site_id, 'cle' => "commande-retard:{$c->id}:{$semaine}"]));
        }

        // Sinistres pas encore déclarés à l'assurance (le code CIMA laisse 5 jours ouvrés)
        $sinistres = DB::table('parc.sinistres as s')->join('parc.vehicules as v', 'v.id', '=', 's.vehicule_id')
            ->where('s.statut', '<>', 'CLOS')->whereNull('s.declare_assurance_le')->where('s.survenu_le', '<', now()->subDays(2))
            ->get(['s.id', 's.numero', 's.site_id', 's.survenu_le', 'v.immatriculation']);
        foreach ($sinistres as $s) {
            $compter('SINISTRE_NON_DECLARE', Notifier::envoyer(Destinataires::avecPermission('parc.sinistres.gerer', $s->site_id), [
                'type' => 'SINISTRE_NON_DECLARE', 'niveau' => 'URGENT', 'titre' => "Sinistre {$s->numero} ({$s->immatriculation}) pas déclaré à l'assurance",
                'message' => 'Survenu le '.$this->date(substr($s->survenu_le, 0, 10)).' : le délai de déclaration est de 5 jours ouvrés.',
                'entite' => 'sinistre', 'entite_id' => $s->id, 'site_id' => $s->site_id, 'cle' => "sinistre-assurance:{$s->id}:{$date}"]));
        }

        // Cartes carburant qui expirent dans les 30 jours
        $cartes = DB::table('parc.cartes_carburant')->where('statut', 'ACTIVE')->whereNotNull('date_expiration')
            ->where('date_expiration', '<=', $jour->copy()->addDays(30)->toDateString())->get(['id', 'numero', 'site_id', 'date_expiration']);
        foreach ($cartes as $k) {
            $compter('CARTE_CARBURANT', Notifier::envoyer(Destinataires::avecPermission('parc.cartes.gerer', $k->site_id), [
                'type' => 'CARTE_CARBURANT', 'niveau' => 'ALERTE', 'titre' => "Carte carburant {$k->numero} : expire le ".$this->date($k->date_expiration),
                'message' => 'Demander son renouvellement au pétrolier.', 'site_id' => $k->site_id,
                'cle' => "carte:{$k->id}:{$k->date_expiration}"]));
        }

        // Contrats : décision à prendre avant la date limite de préavis, puis échéance
        $contrats = DB::table('equipements.contrats as k')->join('achats.fournisseurs as f', 'f.id', '=', 'k.fournisseur_id')
            ->where('k.statut', 'ACTIF')->whereRaw('(k.date_fin - k.preavis_jours) <= ?', [$jour->copy()->addDays(30)->toDateString()])
            ->where('k.date_fin', '>=', $date)
            ->get(['k.id', 'k.numero', 'k.objet', 'k.site_id', 'k.responsable_id', 'k.date_fin', 'k.preavis_jours', 'k.reconduction_tacite', 'f.nom as prestataire']);
        foreach ($contrats as $k) {
            $limite = \Illuminate\Support\Carbon::parse(substr($k->date_fin, 0, 10))->subDays((int) $k->preavis_jours);
            $depasse = $limite->lt($jour);
            $compter('CONTRAT_ECHEANCE', Notifier::envoyer([$k->responsable_id, ...Destinataires::avecPermission('equipements.contrats.gerer', $k->site_id)], [
                'type' => 'CONTRAT_ECHEANCE', 'niveau' => $depasse ? 'INFO' : 'ALERTE',
                'titre' => "Contrat {$k->numero} ({$k->prestataire}) : ".($depasse ? 'échéance le '.$this->date($k->date_fin)
                    : 'décider avant le '.$limite->format('d/m/Y')),
                'message' => $k->objet.'. '.($k->reconduction_tacite ? ($depasse ? 'Préavis dépassé : il sera reconduit.' : 'Sans résiliation, il sera reconduit.')
                    : 'Il s\'arrêtera à l\'échéance sans renouvellement.'),
                'entite' => 'contrat', 'entite_id' => $k->id, 'site_id' => $k->site_id, 'cle' => "contrat:{$k->id}:{$k->date_fin}:".($depasse ? 'echeance' : 'preavis')]));
        }

        // Appareils posés dont la garantie se termine dans les 30 jours (une fois par semaine et par site)
        $finGarantie = DB::table('equipements.garanties as g')->join('equipements.poses as po', fn ($j) => $j->on('po.serie_id', '=', 'g.serie_id')
            ->where('po.statut', 'EN_SERVICE'))->join('equipements.lieux as l', 'l.id', '=', 'po.lieu_id')
            ->where('g.annulee', false)->whereBetween('g.date_fin', [$date, $jour->copy()->addDays(30)->toDateString()])
            ->groupBy('l.site_id')->selectRaw('l.site_id, count(distinct g.serie_id) as n')->get();
        foreach ($finGarantie as $g) {
            $compter('FIN_GARANTIE', Notifier::envoyer(Destinataires::avecPermission('equipements.garanties.gerer', $g->site_id), [
                'type' => 'FIN_GARANTIE', 'titre' => "{$g->n} appareil(s) installé(s) sortent de garantie dans les 30 jours",
                'message' => 'Liste : équipements, garanties « bientôt expirées », en service.', 'site_id' => $g->site_id,
                'cle' => "fin-garantie:{$g->site_id}:{$semaine}"]));
        }

        // Demandes d'achat approuvées sans bon de commande enregistré : relancer le service achats
        $delai = max(1, (int) config('socle.relance_da_jours', 5));
        $attente = DB::table('achats.demandes_achat as d')->where('d.statut', 'APPROUVEE')->whereNull('d.commande_id')
            ->where('d.traitee_le', '<', $jour->copy()->subDays($delai)->startOfDay())
            ->get(['d.id', 'd.numero', 'd.site_id', 'd.saisie_par', 'd.objet', 'd.traitee_le']);
        foreach ($attente as $d) {
            $compter('DA_SANS_COMMANDE', Notifier::envoyer([$d->saisie_par, ...Destinataires::avecPermission('achats.commandes.saisir', $d->site_id)], [
                'type' => 'DA_SANS_COMMANDE', 'niveau' => 'ALERTE',
                'titre' => "Demande d'achat {$d->numero} approuvée il y a plus de {$delai} jours, sans bon de commande",
                'message' => "{$d->objet} — relancer le service achats, puis enregistrer leur bon de commande.",
                'entite' => 'demande_achat', 'entite_id' => $d->id, 'site_id' => $d->site_id, 'cle' => "da-sans-commande:{$d->id}:{$semaine}"]));
        }

        // Retours fournisseur sans règlement (avoir, remplacement…) depuis plus de 30 jours
        $retours = DB::table('achats.retours as r')->join('achats.fournisseurs as f', 'f.id', '=', 'r.fournisseur_id')
            ->where('r.statut', 'EN_ATTENTE')->where('r.date_retour', '<=', $jour->copy()->subDays(30)->toDateString())
            ->get(['r.id', 'r.numero', 'r.site_id', 'r.saisi_par', 'r.date_retour', 'f.nom as fournisseur']);
        foreach ($retours as $r) {
            $compter('RETOUR_EN_ATTENTE', Notifier::envoyer([$r->saisi_par, ...Destinataires::avecPermission('achats.retours.saisir', $r->site_id)], [
                'type' => 'RETOUR_EN_ATTENTE', 'niveau' => 'ALERTE', 'titre' => "Retour {$r->numero} ({$r->fournisseur}) sans règlement",
                'message' => 'Renvoyé le '.$this->date($r->date_retour).' : relancer le fournisseur (avoir, remplacement ou réparation).',
                'entite' => 'retour', 'entite_id' => $r->id, 'site_id' => $r->site_id, 'cle' => "retour-attente:{$r->id}:{$semaine}"]));
        }

        // Transferts toujours en route
        $transit = $jour->copy()->subDays((int) config('notifications.transit_jours', 7))->toDateString();
        $enRoute = DB::table('stock.transferts as t')->join('socle.sites as d', 'd.id', '=', 't.site_depart_id')
            ->where('t.statut', 'EN_TRANSIT')->where('t.date_expedition', '<=', $transit)
            ->get(['t.id', 't.numero', 't.site_depart_id', 't.site_arrivee_id', 't.expedie_par', 't.date_expedition', 'd.code as depart']);
        foreach ($enRoute as $t) {
            $compter('TRANSFERT_EN_RETARD', Notifier::envoyer([$t->expedie_par, ...Destinataires::avecPermission('stock.transfert.recevoir', $t->site_arrivee_id)], [
                'type' => 'TRANSFERT_EN_RETARD', 'niveau' => 'ALERTE',
                'titre' => "Transfert {$t->numero} toujours en route (parti de {$t->depart} le {$this->date($t->date_expedition)})",
                'message' => 'Réceptionnez-le s\'il est arrivé, sinon renseignez-vous auprès du transporteur.',
                'entite' => 'transfert', 'entite_id' => $t->id, 'site_id' => $t->site_arrivee_id, 'cle' => "transfert-retard:{$t->id}:{$semaine}"]));
        }

        // Documents de véhicule (dernier document de chaque type) et permis qui expirent
        $limiteParc = $jour->copy()->addDays((int) config('notifications.parc_jours', 15))->toDateString();
        $documents = DB::select("select distinct on (d.vehicule_id, d.type_document) d.vehicule_id, d.type_document, d.date_expiration,
                                        v.immatriculation, v.site_id
                                   from parc.documents d join parc.vehicules v on v.id = d.vehicule_id
                                  where v.statut <> 'REFORME' and d.date_expiration is not null
                                  order by d.vehicule_id, d.type_document, d.date_expiration desc");
        foreach ($documents as $d) {
            $expiration = substr($d->date_expiration, 0, 10);
            if ($expiration > $limiteParc) {
                continue;
            }
            $libelle = mb_strtolower(str_replace('_', ' ', $d->type_document));
            $compter('DOCUMENT_VEHICULE', Notifier::envoyer(Destinataires::avecPermission('parc.vehicules.gerer', $d->site_id), [
                'type' => 'DOCUMENT_VEHICULE', 'niveau' => $expiration < $date ? 'URGENT' : 'ALERTE',
                'titre' => "{$d->immatriculation} : {$libelle} ".($expiration < $date ? 'expirée' : 'expire').' le '.$this->date($expiration),
                'message' => $expiration < $date ? 'Le véhicule ne doit plus circuler avant renouvellement.' : 'Prévoir le renouvellement.',
                'entite' => 'vehicule', 'entite_id' => $d->vehicule_id, 'site_id' => $d->site_id,
                'cle' => "document:{$d->vehicule_id}:{$d->type_document}:{$expiration}:".($expiration < $date ? 'expire' : 'bientot')]));
        }
        $permis = DB::table('parc.chauffeurs')->where('actif', true)->whereNotNull('date_expiration_permis')
            ->where('date_expiration_permis', '<=', $limiteParc)->get(['id', 'nom', 'site_id', 'date_expiration_permis']);
        foreach ($permis as $ch) {
            $expiration = substr($ch->date_expiration_permis, 0, 10);
            $compter('PERMIS', Notifier::envoyer(Destinataires::avecPermission('parc.vehicules.gerer', $ch->site_id), [
                'type' => 'PERMIS', 'niveau' => $expiration < $date ? 'URGENT' : 'ALERTE',
                'titre' => "Permis de {$ch->nom} : ".($expiration < $date ? 'expiré' : 'expire').' le '.$this->date($expiration),
                'site_id' => $ch->site_id, 'cle' => "permis:{$ch->id}:{$expiration}:".($expiration < $date ? 'expire' : 'bientot')]));
        }

        ksort($bilan);

        return $bilan;
    }

    private function date(string $date): string
    {
        return Format::date(substr($date, 0, 10));
    }
}
