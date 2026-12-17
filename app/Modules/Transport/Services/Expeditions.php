<?php

namespace App\Modules\Transport\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Emplacements;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Expéditions : préparation (bons du stock à transporter, destination), départ avec une mission du parc,
 * livraison (preuve de réception) ou échec (motif, puis replanification), annulation avant le départ.
 */
class Expeditions
{
    public const STATUTS = ['PREPAREE' => 'Préparée', 'EN_ROUTE' => 'En route', 'LIVREE' => 'Livrée', 'ECHEC' => 'Échec de livraison',
        'ANNULEE' => 'Annulée'];

    /** Bons du stock qui peuvent voyager : sorties, transferts (expédition) et ajustements ne voyagent pas tous. */
    private const TYPES_TRANSPORTABLES = ['BS', 'BT'];

    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ préparation
    public function creer(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('transport.gerer', $siteId);
        $site = Emplacements::siteActif($siteId);
        $type = $d['type_destination'];
        $destinationId = isset($d['site_destination_id']) ? strtolower($d['site_destination_id']) : null;
        if ($type === 'SITE' && $destinationId === null) {
            throw ErreurMetier::regle('SITE_DESTINATION_OBLIGATOIRE', 'Choisissez le site de destination.');
        }
        if ($destinationId !== null && $destinationId === $site->id) {
            throw ErreurMetier::regle('MEME_SITE', 'La destination doit être différente du site de départ.');
        }
        $destination = Texte::nettoyer($d['destination'] ?? null)
            ?? ($destinationId ? DB::table('socle.sites')->where('id', $destinationId)->value('nom') : null)
            ?? throw ErreurMetier::regle('DESTINATION_OBLIGATOIRE', 'Indiquez la destination.');
        if ($d['date_prevue'] < Dates::aujourdhui()->toDateString()) {
            throw ErreurMetier::regle('DATE_PASSEE', 'La date prévue ne peut pas être déjà passée.');
        }

        return DB::transaction(function () use ($c, $d, $site, $type, $destinationId, $destination) {
            $id = (string) Str::uuid();
            DB::table('transport.expeditions')->insert([
                'id' => $id, 'numero' => self::numero($site->id, $site->code), 'site_id' => $site->id,
                'type_destination' => $type, 'site_destination_id' => $destinationId, 'destination' => $destination,
                'adresse' => Texte::nettoyer($d['adresse'] ?? null), 'contact' => Texte::nettoyer($d['contact'] ?? null),
                'telephone' => Texte::nettoyer($d['telephone'] ?? null), 'date_prevue' => $d['date_prevue'],
                'nb_colis' => $d['nb_colis'] ?? null, 'poids_kg' => $d['poids_kg'] ?? null, 'statut' => 'PREPAREE',
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'cree_par' => $c->id(),
            ]);
            $this->rattacher($id, $site->id, $destinationId, $d['piece_ids'] ?? []);
            $this->journal->ecrire($c->id(), 'CREATION', 'expedition', $id, apres: ['destination' => $destination]);

            return $id;
        });
    }

    /** Ajoute des bons à une expédition encore au magasin. */
    public function ajouterBons(Connecte $c, string $id, array $pieceIds): void
    {
        DB::transaction(function () use ($c, $id, $pieceIds) {
            $e = $this->verrouiller($c, $id);
            self::exigerStatut($e, ['PREPAREE']);
            $this->rattacher($e->id, $e->site_id, $e->site_destination_id, $pieceIds);
            $this->journal->ecrire($c->id(), 'AJOUT_BONS', 'expedition', $e->id, apres: ['bons' => count($pieceIds)]);
        });
    }

    /**
     * Un bon voyage une seule fois : il doit être valide, du site de départ, et ne pas être déjà dans une autre
     * expédition non annulée. Un transfert doit aller vers le site de destination de l'expédition.
     */
    private function rattacher(string $expeditionId, string $siteId, ?string $destinationId, array $pieceIds): void
    {
        foreach (array_unique(array_map('strtolower', $pieceIds)) as $pieceId) {
            $p = DB::table('stock.pieces')->where('id', $pieceId)->lockForUpdate()->first(['id', 'numero', 'type_piece', 'site_id', 'statut']);
            if ($p === null || $p->site_id !== $siteId) {
                throw ErreurMetier::regle('BON_INCONNU', 'Ce bon n\'existe pas sur le site de départ.', ['piece_id' => $pieceId]);
            }
            if (! in_array($p->type_piece, self::TYPES_TRANSPORTABLES, true)) {
                throw ErreurMetier::regle('BON_NON_TRANSPORTABLE', "{$p->numero} n'est ni un bon de sortie ni un transfert.");
            }
            if ($p->statut !== 'VALIDE') {
                throw ErreurMetier::regle('BON_ANNULE', "{$p->numero} est annulé : il ne voyage pas.");
            }
            $deja = DB::table('transport.expedition_pieces as ep')->join('transport.expeditions as e', 'e.id', '=', 'ep.expedition_id')
                ->where('ep.piece_id', $p->id)->whereNotIn('e.statut', ['ANNULEE'])->where('e.id', '<>', $expeditionId)->value('e.numero');
            if ($deja) {
                throw ErreurMetier::conflit("{$p->numero} est déjà dans l'expédition {$deja}.", 'BON_DEJA_EXPEDIE', ['expedition' => $deja]);
            }
            if ($p->type_piece === 'BT') {
                $arrivee = DB::table('stock.transferts')->where('piece_expedition_id', $p->id)->value('site_arrivee_id');
                if ($destinationId !== $arrivee) {
                    throw ErreurMetier::regle('DESTINATION_DIFFERENTE', "Le transfert {$p->numero} va vers un autre site que cette expédition.");
                }
            }
            DB::table('transport.expedition_pieces')->insertOrIgnore(['expedition_id' => $expeditionId, 'piece_id' => $p->id]);
        }
    }

    private static function numero(string $siteId, string $code): string
    {
        $jour = Dates::aujourdhui();
        $n = DB::selectOne(
            'insert into transport.compteurs (site_id, annee, dernier_numero) values (?, ?, 1)
             on conflict (site_id, annee) do update set dernier_numero = transport.compteurs.dernier_numero + 1
             returning dernier_numero', [$siteId, $jour->year])->dernier_numero;

        return sprintf('EXP-%s-%02d-%05d', $code, $jour->year % 100, $n);
    }

    // ------------------------------------------------------------------ départ, livraison, échec
    /**
     * Départ. Avec nos véhicules : une mission ouverte du parc (véhicule et chauffeur ; plusieurs expéditions par mission =
     * une tournée). Avec un prestataire (agence de fret routier, compagnie aérienne…) : le transporteur, le n° de
     * bordereau ou de LTA, le lieu de retrait, l'arrivée prévue et les frais. Les transferts rattachés reprennent ces informations.
     */
    public function partir(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $e = $this->verrouiller($c, $id);
            self::exigerStatut($e, ['PREPAREE']);
            if (! DB::table('transport.expedition_pieces')->where('expedition_id', $e->id)->exists() && $e->nb_colis === null) {
                throw ErreurMetier::regle('EXPEDITION_VIDE', 'Rattachez au moins un bon, ou indiquez le nombre de colis.');
            }
            $t = Acheminement::controler($d, Dates::aujourdhui());
            $m = null;
            if (! Acheminement::externe($t['mode_transport'])) {
                $m = ($d['mission_id'] ?? null) ? DB::table('parc.missions as m')->leftJoin('parc.vehicules as v', 'v.id', '=', 'm.vehicule_id')
                    ->leftJoin('parc.chauffeurs as ch', 'ch.id', '=', 'm.chauffeur_id')->where('m.id', $d['mission_id'])
                    ->first(['m.id', 'm.numero', 'm.statut', 'v.immatriculation', 'ch.nom as chauffeur']) : null;
                if ($m === null || $m->statut !== 'OUVERTE') {
                    throw ErreurMetier::regle('MISSION_NON_OUVERTE', 'Choisissez une mission ouverte (véhicule parti avec son chauffeur).');
                }
            }
            DB::table('transport.expeditions')->where('id', $e->id)->update([
                'statut' => 'EN_ROUTE', 'mission_id' => $m?->id, 'parti_le' => now(), 'motif' => null, 'modifie_le' => now(),
                'mode_transport' => $t['mode_transport'],
                'transporteur' => $m ? null : $t['transporteur'],
                'vehicule_externe' => $m ? null : $t['vehicule'],
                'numero_suivi' => $t['numero_suivi'], 'frais_transport' => $t['frais_transport'],
                'telephone_transporteur' => $m ? null : $t['telephone_transporteur'],
                'lieu_retrait' => $t['lieu_retrait'], 'arrivee_prevue' => $t['arrivee_prevue'],
            ]);

            // Transferts (nivellements) rattachés et encore en transit : même transport
            $transferts = DB::table('stock.transferts as tr')->join('transport.expedition_pieces as ep', 'ep.piece_id', '=', 'tr.piece_expedition_id')
                ->where('ep.expedition_id', $e->id)->where('tr.statut', 'EN_TRANSIT')->pluck('tr.id');
            if ($transferts->isNotEmpty()) {
                DB::table('stock.transferts')->whereIn('id', $transferts)->update([
                    'mode_transport' => $t['mode_transport'],
                    'transporteur' => $m ? null : $t['transporteur'],
                    'vehicule' => $m ? $m->immatriculation : $t['vehicule'],
                    'chauffeur' => $m ? $m->chauffeur : $t['chauffeur'],
                    'numero_suivi' => $t['numero_suivi'], 'telephone_transporteur' => $m ? null : $t['telephone_transporteur'],
                    'lieu_retrait' => $t['lieu_retrait'], 'arrivee_prevue' => $t['arrivee_prevue'] ?? $e->date_prevue,
                    'modifie_le' => now(),
                ]);
            }
            $this->journal->ecrire($c->id(), 'DEPART', 'expedition', $e->id, apres: $m ? ['mission' => $m->numero]
                : ['transport' => Acheminement::MODES[$t['mode_transport']], 'transporteur' => $t['transporteur'],
                    'numero_suivi' => $t['numero_suivi'], 'frais' => $t['frais_transport']]);
        });
    }

    public function livrer(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $e = $this->verrouiller($c, $id);
            self::exigerStatut($e, ['EN_ROUTE']);
            DB::table('transport.expeditions')->where('id', $e->id)->update(['statut' => 'LIVREE', 'livre_le' => now(),
                'receptionnaire' => Texte::nettoyer($d['receptionnaire']),
                'observations_livraison' => Texte::nettoyer($d['observations'] ?? null), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'LIVRAISON', 'expedition', $e->id,
                apres: ['receptionnaire' => $d['receptionnaire'], 'observations' => $d['observations'] ?? null]);
        });
    }

    public function echec(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $e = $this->verrouiller($c, $id);
            self::exigerStatut($e, ['EN_ROUTE']);
            DB::table('transport.expeditions')->where('id', $e->id)->update(['statut' => 'ECHEC', 'motif' => $motif, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ECHEC', 'expedition', $e->id, apres: ['motif' => $motif]);
        });
    }

    /** Après un échec, l'expédition revient au magasin pour repartir (nouvelle date, nouvelle mission). */
    public function replanifier(Connecte $c, string $id, string $date): void
    {
        DB::transaction(function () use ($c, $id, $date) {
            $e = $this->verrouiller($c, $id);
            self::exigerStatut($e, ['ECHEC']);
            if ($date < Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_PASSEE', 'La nouvelle date ne peut pas être déjà passée.');
            }
            DB::table('transport.expeditions')->where('id', $e->id)->update(['statut' => 'PREPAREE', 'date_prevue' => $date,
                'mission_id' => null, 'parti_le' => null, 'modifie_le' => now(), 'mode_transport' => null, 'transporteur' => null,
                'vehicule_externe' => null, 'numero_suivi' => null, 'frais_transport' => null, 'telephone_transporteur' => null,
                'lieu_retrait' => null, 'arrivee_prevue' => null]);
            $this->journal->ecrire($c->id(), 'REPLANIFICATION', 'expedition', $e->id, apres: ['date_prevue' => $date, 'echec' => $e->motif]);
        });
    }

    public function annuler(Connecte $c, string $id, string $motif): void
    {
        DB::transaction(function () use ($c, $id, $motif) {
            $e = $this->verrouiller($c, $id);
            self::exigerStatut($e, ['PREPAREE', 'ECHEC']);
            DB::table('transport.expeditions')->where('id', $e->id)->update(['statut' => 'ANNULEE', 'motif' => $motif, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'ANNULATION', 'expedition', $e->id, apres: ['motif' => $motif]);
        });
    }

    private function verrouiller(Connecte $c, string $id): object
    {
        $e = DB::table('transport.expeditions')->where('id', $id)->lockForUpdate()->first();
        if ($e === null || ! $c->droits()->aSurSite('transport.consulter', $e->site_id)) {
            throw ErreurMetier::introuvable('Expédition introuvable.');
        }
        $c->droits()->exigerSite('transport.gerer', $e->site_id);

        return $e;
    }

    private static function exigerStatut(object $e, array $attendus): void
    {
        if (! in_array($e->statut, $attendus, true)) {
            throw ErreurMetier::regle('STATUT_INCOMPATIBLE', "L'expédition {$e->numero} est « ".mb_strtolower(self::STATUTS[$e->statut])
                .' » : cette action n\'est pas possible.', ['statut' => $e->statut]);
        }
    }

    // ------------------------------------------------------------------ consultation
    private static function requete(): Builder
    {
        return DB::table('transport.expeditions as e')
            ->join('socle.sites as si', 'si.id', '=', 'e.site_id')
            ->leftJoin('parc.missions as m', 'm.id', '=', 'e.mission_id')
            ->leftJoin('parc.vehicules as v', 'v.id', '=', 'm.vehicule_id')
            ->leftJoin('parc.chauffeurs as ch', 'ch.id', '=', 'm.chauffeur_id')
            ->select('e.*', 'si.code as site', 'm.numero as mission', 'v.immatriculation', 'ch.nom as chauffeur',
                DB::raw('(select count(*) from transport.expedition_pieces ep where ep.expedition_id = e.id) as nb_bons'));
    }

    /** ?site_id=&statut=&mission_id=&en_retard=1&recherche= ; le site de destination voit aussi ce qui lui arrive. */
    public function lister(Connecte $c, array $f): Builder
    {
        $q = self::requete();
        $sites = $c->droits()->sites('transport.consulter');
        if ($sites !== '*') {
            $q->where(fn ($w) => $w->whereIn('e.site_id', $sites)->orWhereIn('e.site_destination_id', $sites));
        }
        foreach (['site_id', 'statut', 'mission_id'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("e.{$champ}", $v);
            }
        }
        // Nivellement = entre magasins (destination : un site) ; livraison = chantier, client, autre
        match ($f['type'] ?? null) {
            'nivellement' => $q->where('e.type_destination', 'SITE'),
            'livraison' => $q->where('e.type_destination', '<>', 'SITE'),
            default => null,
        };
        if ($f['en_retard'] ?? false) {
            $q->whereIn('e.statut', ['PREPAREE', 'EN_ROUTE', 'ECHEC'])->where('e.date_prevue', '<', Dates::aujourdhui()->toDateString());
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('e.numero', 'ilike', $motif)->orWhere('e.destination', 'ilike', $motif)
                ->orWhere('e.contact', 'ilike', $motif)->orWhere('e.transporteur', 'ilike', $motif)->orWhere('e.numero_suivi', 'ilike', $motif));
        }

        return $q->orderBy('e.date_prevue')->orderBy('e.numero');
    }

    public static function resume(object $e): array
    {
        return [
            'id' => $e->id, 'numero' => $e->numero, 'site_id' => $e->site_id, 'site' => $e->site,
            'type_destination' => $e->type_destination, 'site_destination_id' => $e->site_destination_id, 'destination' => $e->destination,
            'adresse' => $e->adresse, 'contact' => $e->contact, 'telephone' => $e->telephone,
            'date_prevue' => substr($e->date_prevue, 0, 10), 'nb_colis' => $e->nb_colis === null ? null : (int) $e->nb_colis,
            'poids_kg' => $e->poids_kg === null ? null : (float) $e->poids_kg,
            'statut' => $e->statut, 'libelle_statut' => self::STATUTS[$e->statut],
            'en_retard' => in_array($e->statut, ['PREPAREE', 'EN_ROUTE', 'ECHEC'], true) && substr($e->date_prevue, 0, 10) < Dates::aujourdhui()->toDateString(),
            'mission' => $e->mission, 'immatriculation' => $e->immatriculation ?? $e->vehicule_externe, 'chauffeur' => $e->chauffeur,
            'transporteur' => $e->transporteur, ...Acheminement::sortie($e),
            'parti_le' => $e->parti_le ? Carbon::parse($e->parti_le)->toIso8601String() : null,
            'livre_le' => $e->livre_le ? Carbon::parse($e->livre_le)->toIso8601String() : null,
            'receptionnaire' => $e->receptionnaire, 'observations_livraison' => $e->observations_livraison, 'motif' => $e->motif,
            'nb_bons' => (int) $e->nb_bons,
        ];
    }

    public function detail(Connecte $c, string $id): array
    {
        $e = self::requete()->where('e.id', $id)->first();
        if ($e === null || ! ($c->droits()->aSurSite('transport.consulter', $e->site_id)
                || ($e->site_destination_id && $c->droits()->aSurSite('transport.consulter', $e->site_destination_id)))) {
            throw ErreurMetier::introuvable('Expédition introuvable.');
        }
        $bons = DB::table('transport.expedition_pieces as ep')->join('stock.pieces as p', 'p.id', '=', 'ep.piece_id')
            ->leftJoin('stock.transferts as t', 't.piece_expedition_id', '=', 'p.id')
            ->where('ep.expedition_id', $e->id)->orderBy('p.numero')
            ->get(['p.id', 'p.numero', 'p.type_piece', 'p.statut', 'p.beneficiaire', 't.id as transfert_id', 't.statut as statut_transfert',
                DB::raw('(select count(*) from stock.mouvements mv where mv.piece_id = p.id) as nb_lignes')])
            ->map(fn ($p) => ['piece_id' => $p->id, 'numero' => $p->numero, 'type_piece' => $p->type_piece, 'statut' => $p->statut,
                'beneficiaire' => $p->beneficiaire, 'nb_lignes' => (int) $p->nb_lignes,
                'transfert_id' => $p->transfert_id, 'statut_transfert' => $p->statut_transfert])->all();

        return [...self::resume($e), 'commentaire' => $e->commentaire, 'bons' => $bons,
            'historique' => Consultation::historique('expedition', $e->id)];
    }
}
