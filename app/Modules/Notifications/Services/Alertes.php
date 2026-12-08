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
 *  - transferts toujours en route (une fois par semaine) ;
 *  - demandes approuvées toujours pas servies ;
 *  - retours fournisseur sans règlement depuis plus de 30 jours (une fois par semaine) ;
 *  - documents de véhicule et permis qui expirent (une fois par document).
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
