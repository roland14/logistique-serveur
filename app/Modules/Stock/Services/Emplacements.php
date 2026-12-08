<?php

namespace App\Modules\Stock\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Models\Emplacement;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Emplacements d'un site (rayons, casiers, zone de quarantaine…). */
class Emplacements
{
    private const CHAMPS = ['code', 'libelle', 'type_emplacement', 'ordre_prelevement', 'actif'];

    public function __construct(private readonly Journal $journal) {}

    /** Site existant et actif : aucun mouvement n'est possible sur un site désactivé. */
    public static function siteActif(string $siteId): Site
    {
        $site = Site::find($siteId) ?? throw ErreurMetier::introuvable('Site introuvable.');
        if (! $site->actif) {
            throw ErreurMetier::regle('SITE_INACTIF', "Le site {$site->code} est désactivé : aucun mouvement n'y est possible.");
        }

        return $site;
    }

    /** Emplacement par défaut du site, créé automatiquement au premier besoin. */
    public static function general(string $siteId): Emplacement
    {
        DB::table('stock.emplacements')->insertOrIgnore([
            'id' => (string) Str::uuid(),
            'site_id' => $siteId,
            'code' => Emplacement::GENERAL,
            'libelle' => 'Emplacement général',
            'type_emplacement' => 'STOCKAGE',
            'ordre_prelevement' => 9000,
        ]);

        return Emplacement::where('site_id', $siteId)->where('code', Emplacement::GENERAL)->firstOrFail();
    }

    /** Emplacement choisi pour une ligne : il doit appartenir au site et être actif. */
    public static function duSite(string $emplacementId, string $siteId): Emplacement
    {
        $e = Emplacement::find($emplacementId);
        if ($e === null || $e->site_id !== $siteId) {
            throw ErreurMetier::regle('EMPLACEMENT_INCONNU', "Cet emplacement n'existe pas sur ce site.");
        }
        if (! $e->actif) {
            throw ErreurMetier::regle('EMPLACEMENT_INACTIF', "L'emplacement {$e->code} est désactivé.");
        }

        return $e;
    }

    public function lister(Connecte $c, Site $site, bool $actifsSeulement): Collection
    {
        $c->droits()->aSurSite('stock.consulter', $site->id) || throw ErreurMetier::introuvable('Site introuvable.');
        self::general($site->id);

        return Emplacement::where('site_id', $site->id)
            ->when($actifsSeulement, fn ($q) => $q->where('actif', true))
            ->orderBy('ordre_prelevement')->orderBy('code')->get();
    }

    public function creer(Connecte $c, Site $site, array $d): Emplacement
    {
        $c->droits()->exigerSite('stock.emplacements.gerer', $site->id);
        self::siteActif($site->id);
        self::general($site->id);
        $code = Texte::code($d['code']);
        if (Emplacement::where('site_id', $site->id)->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("L'emplacement {$code} existe déjà sur ce site.", 'EMPLACEMENT_EXISTANT');
        }

        return DB::transaction(function () use ($c, $site, $d, $code) {
            $e = Emplacement::create([
                'site_id' => $site->id,
                'code' => $code,
                'libelle' => Texte::nettoyer($d['libelle'] ?? null),
                'type_emplacement' => $d['type_emplacement'] ?? 'STOCKAGE',
                'ordre_prelevement' => $d['ordre_prelevement'] ?? 100,
                'actif' => true,
            ])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'emplacement', $e->id, apres: $e->only(self::CHAMPS));

            return $e;
        });
    }

    public function modifier(Connecte $c, Emplacement $e, array $d): Emplacement
    {
        $c->droits()->exigerSite('stock.emplacements.gerer', $e->site_id);
        $avant = $e->only(self::CHAMPS);
        if (array_key_exists('libelle', $d)) {
            $d['libelle'] = Texte::nettoyer($d['libelle']);
        }
        $desactive = ($d['actif'] ?? true) === false;
        if ($desactive && $e->code === Emplacement::GENERAL) {
            throw ErreurMetier::regle('EMPLACEMENT_GENERAL', "L'emplacement GENERAL ne peut pas être désactivé.");
        }
        $changeType = isset($d['type_emplacement']) && $d['type_emplacement'] !== $e->type_emplacement;
        if (($desactive || $changeType) && DB::table('stock.stocks')->where('emplacement_id', $e->id)->where('quantite', '>', 0)->exists()) {
            throw ErreurMetier::regle('EMPLACEMENT_NON_VIDE', "L'emplacement {$e->code} contient encore du stock : videz-le avant "
                .'de le désactiver ou de changer son type.');
        }

        return DB::transaction(function () use ($c, $e, $d, $avant) {
            $e->fill(array_intersect_key($d, array_flip(['libelle', 'type_emplacement', 'ordre_prelevement', 'actif'])))->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'emplacement', $e->id, $avant, $e->only(self::CHAMPS));

            return $e;
        });
    }
}
