<?php

namespace App\Modules\Socle\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Models\Direction;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Support\Facades\DB;

/** Sites et directions. */
class Referentiels
{
    private const CHAMPS_SITE = ['code', 'nom', 'type_site', 'localite', 'adresse', 'telephone', 'actif'];

    public function __construct(private readonly Journal $journal) {}

    public function creerSite(Connecte $c, array $d): Site
    {
        $code = Texte::code($d['code']);
        if (Site::where('code', $code)->exists()) {
            throw ErreurMetier::conflit("Le code de site « {$code} » existe déjà.", 'SITE_EXISTANT');
        }

        return DB::transaction(function () use ($c, $d, $code) {
            $s = Site::create([
                'code' => $code,
                'nom' => Texte::nettoyer($d['nom']),
                'type_site' => $d['type_site'] ?? 'MAGASIN',
                'localite' => Texte::nettoyer($d['localite'] ?? null),
                'adresse' => Texte::nettoyer($d['adresse'] ?? null),
                'telephone' => Texte::nettoyer($d['telephone'] ?? null),
                'actif' => $d['actif'] ?? true,
            ])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'site', $s->id, apres: $s->only(self::CHAMPS_SITE));

            return $s;
        });
    }

    public function modifierSite(Connecte $c, Site $s, array $d): Site
    {
        $avant = $s->only(self::CHAMPS_SITE);
        foreach (['nom', 'localite', 'adresse', 'telephone'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $d[$champ] = Texte::nettoyer($d[$champ]);
            }
        }

        return DB::transaction(function () use ($c, $s, $d, $avant) {
            $s->fill(array_intersect_key($d, array_flip(['nom', 'type_site', 'localite', 'adresse', 'telephone', 'actif'])))->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'site', $s->id, $avant, $s->only(self::CHAMPS_SITE));

            return $s;
        });
    }

    public function creerDirection(Connecte $c, array $d): Direction
    {
        $code = Texte::code($d['code']);
        if (Direction::where('code', $code)->exists()) {
            throw ErreurMetier::conflit("Le code de direction « {$code} » existe déjà.", 'DIRECTION_EXISTANTE');
        }

        return DB::transaction(function () use ($c, $d, $code) {
            $x = Direction::create(['code' => $code, 'nom' => Texte::nettoyer($d['nom']), 'actif' => $d['actif'] ?? true])->refresh();
            $this->journal->ecrire($c->id(), 'CREATION', 'direction', $x->id, apres: $x->only(['code', 'nom', 'actif']));

            return $x;
        });
    }

    public function modifierDirection(Connecte $c, Direction $x, array $d): Direction
    {
        $avant = $x->only(['code', 'nom', 'actif']);
        if (array_key_exists('nom', $d)) {
            $d['nom'] = Texte::nettoyer($d['nom']);
        }

        return DB::transaction(function () use ($c, $x, $d, $avant) {
            $x->fill(array_intersect_key($d, array_flip(['nom', 'actif'])))->save();
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'direction', $x->id, $avant, $x->only(['code', 'nom', 'actif']));

            return $x;
        });
    }
}
