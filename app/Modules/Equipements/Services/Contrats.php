<?php

namespace App\Modules\Equipements\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Achats\Services\Numeros;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Contrats de maintenance, de location, de support ou d'assurance avec un prestataire.
 * Ce qui compte : l'échéance et la date limite de préavis (échéance - préavis). Passé cette date, un contrat à
 * reconduction tacite repart pour une période : l'alerte part donc 30 jours avant la limite de préavis.
 * Un contrat se renouvelle (nouvelle échéance, nouveau montant) ou se résilie ; il ne s'efface jamais.
 */
class Contrats
{
    public const TYPES = ['MAINTENANCE' => 'Maintenance', 'LOCATION' => 'Location', 'SUPPORT' => 'Support', 'ASSURANCE' => 'Assurance',
        'AUTRE' => 'Autre'];

    public const ALERTE_JOURS = 30;

    public function __construct(private readonly Journal $journal) {}

    public function creer(Connecte $c, array $d): string
    {
        $siteId = strtolower($d['site_id']);
        $c->droits()->exigerSite('equipements.contrats.gerer', $siteId);
        $site = Site::find($siteId) ?? throw ErreurMetier::introuvable('Site introuvable.');
        if (! DB::table('achats.fournisseurs')->where('id', $d['fournisseur_id'])->exists()) {
            throw ErreurMetier::introuvable('Prestataire introuvable (créez-le dans les fournisseurs).');
        }
        if ($d['date_fin'] < $d['date_debut']) {
            throw ErreurMetier::regle('DATES_INCOHERENTES', 'L\'échéance précède le début du contrat.');
        }
        $lieux = self::lieuxDuSite($d['lieu_ids'] ?? [], $siteId);

        return DB::transaction(function () use ($c, $d, $site, $lieux) {
            $id = (string) Str::uuid();
            $numero = Numeros::prochain('CT', $site);
            DB::table('equipements.contrats')->insert(['id' => $id, 'numero' => $numero, 'reference' => Texte::nettoyer($d['reference'] ?? null),
                'objet' => Texte::nettoyer($d['objet']), 'type_contrat' => $d['type_contrat'], 'fournisseur_id' => $d['fournisseur_id'],
                'site_id' => $site->id, 'date_debut' => $d['date_debut'], 'date_fin' => $d['date_fin'], 'preavis_jours' => $d['preavis_jours'] ?? 0,
                'reconduction_tacite' => (bool) ($d['reconduction_tacite'] ?? false), 'montant_annuel' => $d['montant_annuel'] ?? null,
                'devise' => $d['devise'] ?? 'XAF', 'responsable_id' => $d['responsable_id'] ?? $c->id(), 'statut' => 'ACTIF',
                'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'cree_par' => $c->id()]);
            foreach ($lieux as $lieu) {
                DB::table('equipements.contrats_lieux')->insert(['contrat_id' => $id, 'lieu_id' => $lieu]);
            }
            $this->journal->ecrire($c->id(), 'CREATION', 'contrat', $id, apres: ['numero' => $numero, 'echeance' => $d['date_fin']]);

            return $id;
        });
    }

    /** Objet, référence, préavis, reconduction, montant, responsable, commentaire, lieux couverts. */
    public function modifier(Connecte $c, string $id, array $d): void
    {
        DB::transaction(function () use ($c, $id, $d) {
            $k = $this->verrouiller($c, $id);
            $champs = array_intersect_key($d, array_flip(['objet', 'reference', 'preavis_jours', 'reconduction_tacite', 'montant_annuel',
                'responsable_id', 'commentaire', 'type_contrat']));
            foreach (['objet', 'reference', 'commentaire'] as $texte) {
                if (array_key_exists($texte, $champs)) {
                    $champs[$texte] = Texte::nettoyer($champs[$texte]);
                }
            }
            DB::table('equipements.contrats')->where('id', $id)->update([...$champs, 'modifie_le' => now()]);
            if (array_key_exists('lieu_ids', $d)) {
                $lieux = self::lieuxDuSite($d['lieu_ids'] ?? [], $k->site_id);
                DB::table('equipements.contrats_lieux')->where('contrat_id', $id)->delete();
                foreach ($lieux as $lieu) {
                    DB::table('equipements.contrats_lieux')->insert(['contrat_id' => $id, 'lieu_id' => $lieu]);
                }
            }
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'contrat', $id, avant: (array) $k, apres: $champs);
        });
    }

    /** Nouvelle échéance (après l'actuelle), nouveau montant éventuel. */
    public function renouveler(Connecte $c, string $id, string $nouvelleFin, mixed $montant): void
    {
        DB::transaction(function () use ($c, $id, $nouvelleFin, $montant) {
            $k = $this->verrouiller($c, $id);
            if ($nouvelleFin <= substr($k->date_fin, 0, 10)) {
                throw ErreurMetier::regle('ECHEANCE_INVALIDE', 'La nouvelle échéance doit être après l\'actuelle ('.Carbon::parse($k->date_fin)->format('d/m/Y').').');
            }
            DB::table('equipements.contrats')->where('id', $id)->update(['date_fin' => $nouvelleFin,
                'montant_annuel' => $montant ?? $k->montant_annuel, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'RENOUVELLEMENT', 'contrat', $id, avant: ['date_fin' => substr($k->date_fin, 0, 10),
                'montant_annuel' => $k->montant_annuel], apres: ['date_fin' => $nouvelleFin, 'montant_annuel' => $montant ?? $k->montant_annuel]);
        });
    }

    /** Résiliation avec date d'effet ; on signale si le préavis n'est pas respecté (le prestataire peut facturer la période suivante). */
    public function resilier(Connecte $c, string $id, string $dateEffet, string $motif): array
    {
        return DB::transaction(function () use ($c, $id, $dateEffet, $motif) {
            $k = $this->verrouiller($c, $id);
            $limite = Carbon::parse($k->date_fin)->subDays((int) $k->preavis_jours)->toDateString();
            $horsDelai = Dates::aujourdhui()->toDateString() > $limite && $dateEffet >= substr($k->date_fin, 0, 10);
            DB::table('equipements.contrats')->where('id', $id)->update(['statut' => 'RESILIE', 'date_resiliation' => $dateEffet,
                'motif_resiliation' => Texte::nettoyer($motif), 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'RESILIATION', 'contrat', $id, apres: ['date_effet' => $dateEffet, 'motif' => $motif,
                'preavis_respecte' => ! $horsDelai]);

            return ['preavis_respecte' => ! $horsDelai, 'date_limite_preavis' => $limite];
        });
    }

    private function verrouiller(Connecte $c, string $id): object
    {
        $k = DB::table('equipements.contrats')->where('id', $id)->lockForUpdate()->first() ?? throw ErreurMetier::introuvable('Contrat introuvable.');
        if (! $c->droits()->aSurSite('equipements.contrats.gerer', $k->site_id)) {
            $c->droits()->aSurSite('equipements.consulter', $k->site_id) ? $c->droits()->exigerSite('equipements.contrats.gerer', $k->site_id)
                : throw ErreurMetier::introuvable('Contrat introuvable.');
        }
        if ($k->statut === 'RESILIE') {
            throw ErreurMetier::regle('CONTRAT_RESILIE', "Le contrat {$k->numero} est résilié.");
        }

        return $k;
    }

    /** @return list<string> */
    private static function lieuxDuSite(array $ids, string $siteId): array
    {
        $ids = array_values(array_unique(array_map('strtolower', $ids)));
        if ($ids === []) {
            return [];
        }
        $trouves = DB::table('equipements.lieux')->whereIn('id', $ids)->where('site_id', $siteId)->pluck('id')->all();
        if (count($trouves) !== count($ids)) {
            throw ErreurMetier::regle('LIEU_INVALIDE', 'Un lieu couvert est introuvable ou dépend d\'un autre site.');
        }

        return $trouves;
    }

    // ------------------------------------------------------------------ consultation

    private static function requete()
    {
        return DB::table('equipements.contrats as k')->join('achats.fournisseurs as f', 'f.id', '=', 'k.fournisseur_id')
            ->join('socle.sites as si', 'si.id', '=', 'k.site_id')
            ->leftJoin('socle.utilisateurs as u', 'u.id', '=', 'k.responsable_id')
            ->select('k.*', 'f.nom as prestataire', 'si.code as site', 'u.nom_complet as responsable',
                DB::raw('(select count(*) from equipements.contrats_lieux cl where cl.contrat_id = k.id) as nb_lieux'));
    }

    /** ?site_id=&fournisseur_id=&type_contrat=&statut=ACTIF|RESILIE&a_traiter=1 (préavis ou échéance dans les 30 jours) */
    public function lister(Connecte $c, array $f): array
    {
        $q = self::requete();
        $c->droits()->filtrerSites($q, 'equipements.consulter', 'k.site_id');
        foreach (['site_id', 'fournisseur_id', 'type_contrat', 'statut'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("k.{$champ}", $v);
            }
        }
        if ($f['a_traiter'] ?? false) {
            $limite = Dates::aujourdhui()->addDays(self::ALERTE_JOURS)->toDateString();
            $q->where('k.statut', 'ACTIF')->whereRaw('(k.date_fin - k.preavis_jours) <= ?', [$limite]);
        }

        return $q->orderBy('k.date_fin')->limit(1000)->get()->map(fn ($k) => self::sortie($k))->all();
    }

    public function detail(Connecte $c, string $id): array
    {
        $k = self::requete()->where('k.id', $id)->first();
        if ($k === null || ! $c->droits()->aSurSite('equipements.consulter', $k->site_id)) {
            throw ErreurMetier::introuvable('Contrat introuvable.');
        }
        $lieux = DB::table('equipements.contrats_lieux as cl')->join('equipements.lieux as l', 'l.id', '=', 'cl.lieu_id')
            ->where('cl.contrat_id', $id)->orderBy('l.code')->get(['l.id', 'l.code', 'l.nom', 'l.type_lieu'])->map(fn ($l) => (array) $l)->all();

        return [...self::sortie($k), 'lieux' => $lieux, 'historique' => Consultation::historique('contrat', $id)];
    }

    public static function sortie(object $k): array
    {
        $aujourdhui = Dates::aujourdhui();
        $fin = Carbon::parse(substr($k->date_fin, 0, 10));
        $limite = $fin->copy()->subDays((int) $k->preavis_jours);
        $etat = match (true) {
            $k->statut === 'RESILIE' => 'RESILIE',
            $fin->lt($aujourdhui) => 'ECHU',
            $limite->lt($aujourdhui) => 'PREAVIS_DEPASSE',
            $limite->lte($aujourdhui->copy()->addDays(self::ALERTE_JOURS)) => 'A_DECIDER',
            default => 'EN_COURS',
        };

        return [
            'id' => $k->id, 'numero' => $k->numero, 'reference' => $k->reference, 'objet' => $k->objet, 'type_contrat' => $k->type_contrat,
            'libelle_type' => self::TYPES[$k->type_contrat], 'fournisseur_id' => $k->fournisseur_id, 'prestataire' => $k->prestataire,
            'site_id' => $k->site_id, 'site' => $k->site, 'date_debut' => substr($k->date_debut, 0, 10), 'date_fin' => $fin->toDateString(),
            'preavis_jours' => (int) $k->preavis_jours, 'date_limite_preavis' => $limite->toDateString(),
            'jours_avant_preavis' => (int) $aujourdhui->diffInDays($limite, false), 'reconduction_tacite' => (bool) $k->reconduction_tacite,
            'montant_annuel' => $k->montant_annuel === null ? null : (float) $k->montant_annuel, 'devise' => $k->devise,
            'responsable_id' => $k->responsable_id, 'responsable' => $k->responsable, 'statut' => $k->statut, 'etat' => $etat,
            'date_resiliation' => $k->date_resiliation ? substr($k->date_resiliation, 0, 10) : null, 'motif_resiliation' => $k->motif_resiliation,
            'nb_lieux' => (int) $k->nb_lieux, 'commentaire' => $k->commentaire,
        ];
    }
}
