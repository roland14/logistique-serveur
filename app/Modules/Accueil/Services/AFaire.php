<?php

namespace App\Modules\Accueil\Services;

use App\Commun\Dates;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Seuils;
use Illuminate\Support\Facades\DB;

/**
 * Écran « Ma journée » : une carte par tâche que la personne a le droit de faire, avec le nombre d'éléments en attente.
 * Une carte apparaît même à zéro (la personne voit que tout est fait). Le lien est l'adresse de l'écran web correspondant.
 */
final class AFaire
{
    /**
     * @return array{date: string, site_id: ?string, a_faire: array<int, array>, alertes: array<int, array>}
     */
    public static function pour(Connecte $c, ?string $siteId): array
    {
        $droits = $c->droits();
        $moi = $c->id();
        $aujourdhui = Dates::aujourdhui()->toDateString();
        $cartes = [];

        // Les comptages ne sont pas lancés un par un (un aller-retour réseau chacun) : ils sont rassemblés
        // dans une seule requête SQL « select (select count(*) ...) as n0, (select count(*) ...) as u0, ... ».
        $comptages = DB::query();
        $ajouter = function (string $code, string $permission, string $libelle, string $lien, callable $compter, ?callable $urgent = null)
            use (&$cartes, $droits, $comptages): void {
            if (! $droits->a($permission)) {
                return;
            }
            $i = count($cartes);
            $comptages->selectSub($compter()->selectRaw('count(*)'), "n{$i}");
            if ($urgent !== null) {
                $comptages->selectSub($urgent()->selectRaw('count(*)'), "u{$i}");
            }
            $cartes[] = ['code' => $code, 'libelle' => $libelle, 'nombre' => 0, 'dont_urgents' => 0, 'niveau' => 'rien', 'lien' => $lien];
        };
        $limiter = fn ($q, string $perm, string $col) => Perimetre::limiter($q, $droits, $perm, $col, $siteId);

        // ---------------------------------------------------------------- Demandes de matériel
        $ajouter('DEMANDES_A_APPROUVER', 'demandes.approuver', 'Demandes à approuver', '/demandes?statut=SOUMISE',
            fn () => $limiter(DB::table('demandes.demandes')->where('statut', 'SOUMISE'), 'demandes.approuver', 'site_id'),
            fn () => $limiter(DB::table('demandes.demandes')->where('statut', 'SOUMISE')->where('priorite', 'URGENTE'), 'demandes.approuver', 'site_id'));

        $ajouter('DEMANDES_A_SERVIR', 'stock.sortie.saisir', 'Demandes à servir', '/demandes?statut=APPROUVEE',
            fn () => $limiter(DB::table('demandes.demandes')->where('statut', 'APPROUVEE'), 'stock.sortie.saisir', 'site_id'),
            fn () => $limiter(DB::table('demandes.demandes')->where('statut', 'APPROUVEE')->where('priorite', 'URGENTE'), 'stock.sortie.saisir', 'site_id'));

        // ---------------------------------------------------------------- Stock
        $ajouter('TRANSFERTS_A_RECEVOIR', 'stock.transfert.recevoir', 'Transferts à réceptionner', '/stock/transferts?statut=EN_TRANSIT',
            fn () => $limiter(DB::table('stock.transferts')->where('statut', 'EN_TRANSIT'), 'stock.transfert.recevoir', 'site_arrivee_id'),
            fn () => $limiter(DB::table('stock.transferts')->where('statut', 'EN_TRANSIT')
                ->where('date_expedition', '<=', Dates::aujourdhui()->subDays((int) config('notifications.transit_jours', 7))->toDateString()),
                'stock.transfert.recevoir', 'site_arrivee_id'));

        $ajouter('INVENTAIRES_EN_COURS', 'stock.inventaire.compter', 'Inventaires à compter', '/inventaires?statut=EN_COURS',
            fn () => $limiter(DB::table('stock.inventaires')->where('statut', 'EN_COURS'), 'stock.inventaire.compter', 'site_id'));

        $ajouter('COMMANDES_ATTENDUES', 'stock.entree.saisir', 'Livraisons fournisseur attendues', '/achats/commandes?statut=VALIDEE',
            fn () => $limiter(DB::table('achats.commandes')->where('statut', 'VALIDEE'), 'stock.entree.saisir', 'site_id'),
            fn () => $limiter(DB::table('achats.commandes')->where('statut', 'VALIDEE')->whereNotNull('date_livraison_prevue')
                ->where('date_livraison_prevue', '<', $aujourdhui), 'stock.entree.saisir', 'site_id'));

        // ---------------------------------------------------------------- Achats
        $ajouter('DA_A_APPROUVER', 'achats.da.approuver', "Demandes d'achat à approuver", '/achats/demandes?statut=SOUMISE',
            fn () => $limiter(DB::table('achats.demandes_achat')->where('statut', 'SOUMISE'), 'achats.da.approuver', 'site_id'),
            fn () => $limiter(DB::table('achats.demandes_achat')->where('statut', 'SOUMISE')->where('priorite', 'URGENTE'), 'achats.da.approuver', 'site_id'));

        $ajouter('COMMANDES_A_VALIDER', 'achats.commandes.valider', 'Bons de commande à valider', '/achats/commandes?statut=SAISIE',
            fn () => $limiter(DB::table('achats.commandes')->where('statut', 'SAISIE'), 'achats.commandes.valider', 'site_id'));

        $ajouter('RETOURS_EN_ATTENTE', 'achats.retours.saisir', 'Retours fournisseur sans règlement', '/achats/retours?statut=EN_ATTENTE',
            fn () => $limiter(DB::table('achats.retours')->where('statut', 'EN_ATTENTE'), 'achats.retours.saisir', 'site_id'));

        // ---------------------------------------------------------------- Parc
        $ajouter('RESERVATIONS_A_TRAITER', 'parc.reservations.gerer', 'Réservations de véhicule à traiter', '/parc/reservations?statut=DEMANDEE',
            fn () => $limiter(DB::table('parc.reservations')->where('statut', 'DEMANDEE'), 'parc.reservations.gerer', 'site_id'));

        $ajouter('SINISTRES_OUVERTS', 'parc.sinistres.gerer', 'Sinistres en cours', '/parc/sinistres?ouverts=1',
            fn () => $limiter(DB::table('parc.sinistres')->where('statut', '<>', 'CLOS'), 'parc.sinistres.gerer', 'site_id'),
            fn () => $limiter(DB::table('parc.sinistres')->where('statut', '<>', 'CLOS')->whereNull('declare_assurance_le'), 'parc.sinistres.gerer', 'site_id'));

        // ---------------------------------------------------------------- Ce que j'ai moi-même demandé (tous sites)
        $ajouter('MES_DEMANDES', 'demandes.saisir', 'Mes demandes en cours', '/demandes?miennes=1',
            fn () => DB::table('demandes.demandes')->where('saisie_par', $moi)->whereIn('statut', ['SOUMISE', 'APPROUVEE']));

        $ajouter('MES_RESERVATIONS', 'parc.reservations.demander', 'Mes réservations de véhicule', '/parc/reservations?miennes=1',
            fn () => DB::table('parc.reservations')->where('demandeur_id', $moi)->whereIn('statut', ['DEMANDEE', 'CONFIRMEE'])
                ->where('fin', '>=', now()));

        if ($cartes !== []) {
            $resultat = (array) $comptages->first();
            foreach ($cartes as $i => &$carte) {
                $n = (int) ($resultat["n{$i}"] ?? 0);
                $u = $n > 0 ? (int) ($resultat["u{$i}"] ?? 0) : 0;
                $carte = [...$carte, 'nombre' => $n, 'dont_urgents' => $u, 'niveau' => $u > 0 ? 'urgent' : ($n > 0 ? 'a_faire' : 'rien')];
            }
            unset($carte);
        }

        return [
            'date' => $aujourdhui,
            'site_id' => $siteId,
            'a_faire' => $cartes,
            'alertes' => $siteId !== null ? self::alertes($c, $siteId) : [],
        ];
    }

    /** Alertes de stock du site choisi (il faut voir le stock de ce site). */
    private static function alertes(Connecte $c, string $siteId): array
    {
        if (! $c->droits()->aSurSite('stock.consulter', $siteId)) {
            return [];
        }
        $alertes = [];
        $jour = Dates::aujourdhui();

        $aCommander = array_values(array_filter(Seuils::etat($siteId), fn ($l) => $l['a_commander']));
        if ($aCommander !== []) {
            $ruptures = count(array_filter($aCommander, fn ($l) => $l['rupture']));
            $alertes[] = ['code' => 'SOUS_MINIMUM', 'niveau' => $ruptures > 0 ? 'urgent' : 'attention',
                'titre' => count($aCommander).' article(s) à réapprovisionner'.($ruptures > 0 ? " dont {$ruptures} en rupture" : ''),
                'detail' => implode(', ', array_map(fn ($l) => $l['reference'], array_slice($aCommander, 0, 5))).(count($aCommander) > 5 ? '…' : ''),
                'lien' => '/stock/seuils?a_commander=1'];
        }

        $limite = $jour->copy()->addDays((int) config('notifications.peremption_jours', 30))->toDateString();
        $lots = DB::table('stock.stocks as s')->join('stock.lots as l', 'l.id', '=', 's.lot_id')
            ->where('s.site_id', $siteId)->where('s.quantite', '>', 0)
            ->whereNotNull('l.date_peremption')->where('l.date_peremption', '<=', $limite)
            ->selectRaw('count(distinct l.id) as n, count(distinct l.id) filter (where l.date_peremption < ?) as perimes', [$jour->toDateString()])
            ->first();
        if ((int) $lots->n > 0) {
            $alertes[] = ['code' => 'PEREMPTION', 'niveau' => (int) $lots->perimes > 0 ? 'urgent' : 'attention',
                'titre' => "{$lots->n} lot(s) périmé(s) ou bientôt périmé(s)".((int) $lots->perimes > 0 ? " dont {$lots->perimes} déjà périmé(s)" : ''),
                'detail' => 'À sortir du stock ou à utiliser en priorité.', 'lien' => '/stock/lots?peremption=1'];
        }

        // Articles dormants d'après la dernière analyse (si le module d'analyse a tourné)
        if ($c->droits()->aSurSite('analyses.consulter', $siteId)) {
            $dormants = DB::table('analyses.couverture')->where('site_id', $siteId)->where('dormant', true)->count();
            if ($dormants > 0) {
                $alertes[] = ['code' => 'DORMANTS', 'niveau' => 'info', 'titre' => "{$dormants} article(s) dormant(s)",
                    'detail' => 'En stock mais sans sortie depuis plus de 6 mois.', 'lien' => '/analyses/couverture?dormants=1'];
            }
        }

        return $alertes;
    }
}
