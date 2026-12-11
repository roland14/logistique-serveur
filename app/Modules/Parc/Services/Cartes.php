<?php

namespace App\Modules\Parc\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Cartes carburant. Une carte peut être affectée à un véhicule (elle ne paie alors que ses pleins) et avoir un plafond
 * mensuel (dépassement signalé comme anomalie du plein). Le relevé du pétrolier s'importe, puis se rapproche des
 * pleins saisis : une transaction sans plein, c'est du carburant payé que personne n'a déclaré.
 */
class Cartes
{
    public const STATUTS = ['ACTIVE' => 'Active', 'BLOQUEE' => 'Bloquée', 'RESILIEE' => 'Résiliée'];

    /** Écart toléré entre le relevé et le plein saisi : 1 jour, 1 % du montant (au moins 100 F). */
    private const TOLERANCE_JOURS = 1;

    public function __construct(private readonly Journal $journal) {}

    public function creer(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        Flotte::siteVisible($c, 'parc.cartes.gerer', $siteId);
        $vehicule = self::vehiculeDuSite($d['vehicule_id'] ?? null, $siteId);
        $numero = Texte::code($d['numero']);
        if (DB::table('parc.cartes_carburant')->where('numero', $numero)->exists()) {
            throw ErreurMetier::conflit("La carte {$numero} existe déjà.", 'CARTE_EXISTANTE');
        }

        // L'émetteur (TotalEnergies, SNPC…) est un fournisseur ; son nom est gardé aussi en texte pour l'affichage
        $emetteur = self::fournisseur($d['fournisseur_id'] ?? null);

        return DB::transaction(function () use ($c, $d, $siteId, $vehicule, $numero, $emetteur) {
            $id = (string) Str::uuid();
            DB::table('parc.cartes_carburant')->insert(['id' => $id, 'numero' => $numero,
                'emetteur' => $emetteur?->nom ?? Texte::nettoyer($d['emetteur']), 'fournisseur_id' => $emetteur?->id,
                'site_id' => $siteId, 'vehicule_id' => $vehicule?->id, 'plafond_mensuel' => $d['plafond_mensuel'] ?? null,
                'date_expiration' => $d['date_expiration'] ?? null, 'statut' => 'ACTIVE', 'commentaire' => Texte::nettoyer($d['commentaire'] ?? null)]);
            $this->journal->ecrire($c->id(), 'CREATION', 'carte_carburant', $id, apres: ['numero' => $numero, 'vehicule' => $vehicule?->immatriculation]);

            return $id;
        });
    }

    /** Fournisseur (émetteur d'une carte, vendeur d'un pneu) : il doit exister dans Achats → Fournisseurs. */
    public static function fournisseur(?string $id): ?object
    {
        if ($id === null || $id === '') {
            return null;
        }

        return DB::table('achats.fournisseurs')->where('id', $id)->first(['id', 'code', 'nom'])
            ?? throw ErreurMetier::introuvable('Fournisseur introuvable.');
    }

    /** Affectation, plafond, expiration, statut (une carte résiliée ne revient pas). */
    public function modifier(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $k = DB::table('parc.cartes_carburant')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Carte introuvable.');
            Flotte::siteVisible($c, 'parc.cartes.gerer', $k->site_id);
            if ($k->statut === 'RESILIEE') {
                throw ErreurMetier::regle('CARTE_RESILIEE', "La carte {$k->numero} est résiliée.");
            }
            $champs = ['modifie_le' => now()];
            if (array_key_exists('vehicule_id', $d)) {
                $champs['vehicule_id'] = self::vehiculeDuSite($d['vehicule_id'], $k->site_id)?->id;
            }
            foreach (['plafond_mensuel', 'date_expiration', 'statut'] as $champ) {
                if (array_key_exists($champ, $d)) {
                    $champs[$champ] = $d[$champ];
                }
            }
            if (array_key_exists('commentaire', $d)) {
                $champs['commentaire'] = Texte::nettoyer($d['commentaire']);
            }
            if ($emetteur = self::fournisseur($d['fournisseur_id'] ?? null)) {
                $champs['fournisseur_id'] = $emetteur->id;
                $champs['emetteur'] = $emetteur->nom;
            }
            DB::table('parc.cartes_carburant')->where('id', $id)->update($champs);
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'carte_carburant', $id, avant: (array) $k, apres: array_diff_key($champs, ['modifie_le' => 1]));
        });
    }

    /** Contrôles d'un plein payé par carte ; renvoie la carte (ou null sans carte). */
    public static function controlerPourPlein(?string $carteId, Vehicule $v, string $jour): ?object
    {
        if ($carteId === null) {
            return null;
        }
        $k = DB::table('parc.cartes_carburant')->where('id', $carteId)->first() ?? throw ErreurMetier::introuvable('Carte carburant introuvable.');
        if ($k->statut !== 'ACTIVE') {
            throw ErreurMetier::regle('CARTE_INACTIVE', "La carte {$k->numero} est ".mb_strtolower(self::STATUTS[$k->statut]).'.');
        }
        if ($k->date_expiration !== null && substr($k->date_expiration, 0, 10) < $jour) {
            throw ErreurMetier::regle('CARTE_EXPIREE', "La carte {$k->numero} a expiré.");
        }
        if ($k->vehicule_id !== null && $k->vehicule_id !== $v->id) {
            throw ErreurMetier::regle('CARTE_AUTRE_VEHICULE', "La carte {$k->numero} est affectée à un autre véhicule.");
        }

        return $k;
    }

    public static function depassementPlafond(object $k, string $jour, float $montant): ?string
    {
        if ($k->plafond_mensuel === null) {
            return null;
        }
        $mois = substr($jour, 0, 7);
        $deja = (float) DB::table('parc.pleins')->where('carte_id', $k->id)->where('annule', false)
            ->whereRaw("to_char(date_plein, 'YYYY-MM') = ?", [$mois])->sum('montant');
        $total = $deja + $montant;

        return $total > (float) $k->plafond_mensuel
            ? 'Plafond mensuel de la carte '.$k->numero.' dépassé : '.number_format($total, 0, ',', ' ').' pour '
                .number_format((float) $k->plafond_mensuel, 0, ',', ' ').'.'
            : null;
    }

    /**
     * Relevé du pétrolier : [[date, montant, litres, station, reference]]. Une transaction déjà importée
     * (même référence) est ignorée : on peut réimporter le relevé du mois sans doublon.
     */
    public function importerReleve(Connecte $c, string $id, array $transactions): array
    {
        return DB::transaction(function () use ($c, $id, $transactions) {
            $k = DB::table('parc.cartes_carburant')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Carte introuvable.');
            Flotte::siteVisible($c, 'parc.cartes.gerer', $k->site_id);
            $nouvelles = 0;
            foreach ($transactions as $t) {
                $nouvelles += DB::table('parc.transactions_carte')->insertOrIgnore(['id' => (string) Str::uuid(), 'carte_id' => $k->id,
                    'date_transaction' => $t['date'], 'montant' => round((float) $t['montant'], 2),
                    'litres' => isset($t['litres']) ? round((float) $t['litres'], 2) : null, 'station' => Texte::nettoyer($t['station'] ?? null),
                    'reference' => Texte::code($t['reference']), 'importe_par' => $c->id()]);
            }
            $this->journal->ecrire($c->id(), 'RELEVE', 'carte_carburant', $k->id, apres: ['lues' => count($transactions), 'nouvelles' => $nouvelles]);

            return ['lues' => count($transactions), 'nouvelles' => $nouvelles, 'deja_importees' => count($transactions) - $nouvelles];
        });
    }

    /**
     * Rapprochement relevé / pleins saisis sur une période. Chaque transaction est associée au plein le plus proche
     * (même carte, à un jour près, montant à 1 % près) ; ce qui reste de part et d'autre est à expliquer.
     */
    public function rapprochement(Connecte $c, string $id, string $du, string $au): array
    {
        $k = DB::table('parc.cartes_carburant')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Carte introuvable.');
        Flotte::siteVisible($c, 'parc.consulter', $k->site_id);
        $transactions = DB::table('parc.transactions_carte')->where('carte_id', $id)->whereBetween('date_transaction', [$du, $au])
            ->orderBy('date_transaction')->orderBy('reference')->get();
        $debut = Dates::jour($du)->subDays(self::TOLERANCE_JOURS)->toDateString();
        $fin = Dates::jour($au)->addDays(self::TOLERANCE_JOURS)->toDateString();
        $pleins = Carburant::requete()->where('p.carte_id', $id)->where('p.annule', false)->whereBetween('p.date_plein', [$debut, $fin])
            ->orderBy('p.date_plein')->get()->keyBy('id');

        $rapprochees = $orphelines = [];
        foreach ($transactions as $t) {
            $choix = null;
            $meilleur = PHP_FLOAT_MAX;
            foreach ($pleins as $p) {
                $jours = abs(Dates::jour(substr($p->date_plein, 0, 10))->diffInDays(Dates::jour(substr($t->date_transaction, 0, 10))));
                $ecart = abs((float) $p->montant - (float) $t->montant);
                if ($jours <= self::TOLERANCE_JOURS && $ecart <= max(100, (float) $t->montant * 0.01) && $ecart + $jours < $meilleur) {
                    [$choix, $meilleur] = [$p, $ecart + $jours];
                }
            }
            $ligne = ['reference' => $t->reference, 'date' => substr($t->date_transaction, 0, 10), 'montant' => (float) $t->montant,
                'litres' => $t->litres === null ? null : (float) $t->litres, 'station' => $t->station];
            if ($choix !== null) {
                $pleins->forget($choix->id);
                $rapprochees[] = [...$ligne, 'plein' => Carburant::sortie($choix)];
            } else {
                $orphelines[] = $ligne;
            }
        }
        $sansTransaction = $pleins->filter(fn ($p) => substr($p->date_plein, 0, 10) >= $du && substr($p->date_plein, 0, 10) <= $au)
            ->map(fn ($p) => Carburant::sortie($p))->values()->all();

        return [
            'carte_id' => $k->id, 'numero' => $k->numero, 'du' => $du, 'au' => $au,
            'total_releve' => round($transactions->sum(fn ($t) => (float) $t->montant), 2),
            'total_rapproche' => round(array_sum(array_column($rapprochees, 'montant')), 2),
            'rapprochees' => $rapprochees,
            'transactions_sans_plein' => $orphelines,           // carburant payé, jamais déclaré : à justifier
            'pleins_sans_transaction' => $sansTransaction,      // plein saisi avec la carte, absent du relevé : erreur de carte ?
            'conforme' => $orphelines === [] && $sansTransaction === [],
        ];
    }

    public function lister(Connecte $c, array $f): array
    {
        $q = DB::table('parc.cartes_carburant as k')->join('socle.sites as si', 'si.id', '=', 'k.site_id')
            ->leftJoin('parc.vehicules as v', 'v.id', '=', 'k.vehicule_id')
            ->leftJoin('achats.fournisseurs as fo', 'fo.id', '=', 'k.fournisseur_id')
            ->select('k.*', 'si.code as site', 'v.immatriculation', 'fo.code as fournisseur_code',
                DB::raw("(select coalesce(sum(p.montant), 0) from parc.pleins p where p.carte_id = k.id and not p.annule
                          and to_char(p.date_plein, 'YYYY-MM') = to_char(current_date, 'YYYY-MM')) as consomme_mois"));
        $c->droits()->filtrerSites($q, 'parc.consulter', 'k.site_id');
        foreach (['site_id', 'vehicule_id', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("k.{$champ}", $v);
            }
        }

        return $q->orderBy('k.numero')->get()->map(fn ($k) => [
            'id' => $k->id, 'numero' => $k->numero, 'emetteur' => $k->emetteur, 'fournisseur_id' => $k->fournisseur_id ?? null,
            'fournisseur_code' => $k->fournisseur_code ?? null, 'site_id' => $k->site_id, 'site' => $k->site,
            'vehicule_id' => $k->vehicule_id, 'immatriculation' => $k->immatriculation,
            'plafond_mensuel' => $k->plafond_mensuel === null ? null : (float) $k->plafond_mensuel, 'consomme_mois' => (float) $k->consomme_mois,
            'date_expiration' => $k->date_expiration ? substr($k->date_expiration, 0, 10) : null,
            'statut' => $k->statut, 'libelle_statut' => self::STATUTS[$k->statut], 'commentaire' => $k->commentaire,
        ])->all();
    }

    private static function vehiculeDuSite(?string $vehiculeId, string $siteId): ?Vehicule
    {
        if ($vehiculeId === null) {
            return null;
        }
        $v = Vehicule::find($vehiculeId) ?? throw ErreurMetier::introuvable('Véhicule introuvable.');
        if ($v->site_id !== $siteId) {
            throw ErreurMetier::regle('VEHICULE_AUTRE_SITE', "Le véhicule {$v->immatriculation} est affecté à un autre site.");
        }

        return $v;
    }
}
