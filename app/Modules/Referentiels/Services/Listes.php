<?php

namespace App\Modules\Referentiels\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Support\Facades\DB;

/** Localités, types de site et emplois : petites listes gérées à l'écran, toutes sur le même modèle. */
final class Listes
{
    public function __construct(private readonly Journal $journal) {}

    // ------------------------------------------------------------------ localités
    public function localites(bool $activesSeulement): array
    {
        return DB::table('socle.localites as l')
            ->when($activesSeulement, fn ($q) => $q->where('l.actif', true))
            ->orderBy('l.nom')
            ->get(['l.id', 'l.code', 'l.nom', 'l.region', 'l.actif',
                DB::raw('(select count(*) from socle.sites s where s.localite_id = l.id) as nb_sites')])
            ->map(fn ($l) => [...(array) $l, 'actif' => (bool) $l->actif, 'nb_sites' => (int) $l->nb_sites])->all();
    }

    public function creerLocalite(Connecte $c, array $d): array
    {
        $code = Texte::code(($d['code'] ?? '') ?: Codes::proposer('localite', $d['nom']));
        if (DB::table('socle.localites')->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("La localité « {$code} » existe déjà.", 'LOCALITE_EXISTANTE');
        }
        $id = DB::table('socle.localites')->insertGetId(['code' => $code, 'nom' => Texte::nettoyer($d['nom']),
            'region' => Texte::nettoyer($d['region'] ?? null)], 'id');
        $this->journal->ecrire($c->id(), 'CREATION', 'localite', $id, apres: ['code' => $code, 'nom' => $d['nom']]);

        return $this->localite($id);
    }

    public function modifierLocalite(Connecte $c, string $id, array $d): array
    {
        $avant = (array) (DB::table('socle.localites')->where('id', $id)->first(['nom', 'region', 'actif'])
            ?? throw ErreurMetier::introuvable('Localité introuvable.'));
        $maj = array_intersect_key($d, array_flip(['nom', 'region', 'actif']));
        foreach (['nom', 'region'] as $ch) {
            if (array_key_exists($ch, $maj)) {
                $maj[$ch] = Texte::nettoyer($maj[$ch]);
            }
        }
        DB::transaction(function () use ($c, $id, $maj, $avant) {
            DB::table('socle.localites')->where('id', $id)->update([...$maj, 'modifie_le' => now()]);
            // L'ancienne colonne texte des sites suit le nom de la localité
            if (isset($maj['nom'])) {
                DB::table('socle.sites')->where('localite_id', $id)->update(['localite' => $maj['nom']]);
            }
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'localite', $id, $avant, $maj);
        });

        return $this->localite($id);
    }

    private function localite(string $id): array
    {
        return collect($this->localites(false))->firstWhere('id', $id);
    }

    // ------------------------------------------------------------------ types de site
    public function typesSite(bool $actifsSeulement): array
    {
        return DB::table('socle.types_site as t')
            ->when($actifsSeulement, fn ($q) => $q->where('t.actif', true))
            ->orderBy('t.ordre')->orderBy('t.libelle')
            ->get(['t.code', 't.libelle', 't.ordre', 't.actif', DB::raw('(select count(*) from socle.sites s where s.type_site = t.code) as nb_sites')])
            ->map(fn ($t) => ['id' => $t->code, ...(array) $t, 'actif' => (bool) $t->actif, 'nb_sites' => (int) $t->nb_sites])->all();
    }

    public function creerTypeSite(Connecte $c, array $d): array
    {
        $code = Texte::code(($d['code'] ?? '') ?: Codes::proposer('type_site', $d['libelle']));
        if (DB::table('socle.types_site')->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("Le type « {$code} » existe déjà.", 'TYPE_EXISTANT');
        }
        DB::table('socle.types_site')->insert(['code' => $code, 'libelle' => Texte::nettoyer($d['libelle']), 'ordre' => $d['ordre'] ?? 100]);
        $this->journal->ecrire($c->id(), 'CREATION', 'type_site', $code, apres: ['libelle' => $d['libelle']]);

        return collect($this->typesSite(false))->firstWhere('code', $code);
    }

    public function modifierTypeSite(Connecte $c, string $code, array $d): array
    {
        $avant = (array) (DB::table('socle.types_site')->where('code', $code)->first(['libelle', 'ordre', 'actif'])
            ?? throw ErreurMetier::introuvable('Type de site introuvable.'));
        $maj = array_intersect_key($d, array_flip(['libelle', 'ordre', 'actif']));
        if (isset($maj['libelle'])) {
            $maj['libelle'] = Texte::nettoyer($maj['libelle']);
        }
        DB::table('socle.types_site')->where('code', $code)->update($maj);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'type_site', $code, $avant, $maj);

        return collect($this->typesSite(false))->firstWhere('code', $code);
    }

    // ------------------------------------------------------------------ emplois
    public function emplois(bool $actifsSeulement): array
    {
        return DB::table('stock.emplois as e')
            ->when($actifsSeulement, fn ($q) => $q->where('e.actif', true))
            ->orderBy('e.ordre')->orderBy('e.libelle')
            ->get(['e.id', 'e.code', 'e.libelle', 'e.ordre', 'e.actif'])
            ->map(fn ($e) => [...(array) $e, 'actif' => (bool) $e->actif])->all();
    }

    public function creerEmploi(Connecte $c, array $d): array
    {
        $code = Texte::code(($d['code'] ?? '') ?: Codes::proposer('emploi', $d['libelle']));
        if (DB::table('stock.emplois')->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("L'emploi « {$code} » existe déjà.", 'EMPLOI_EXISTANT');
        }
        $id = DB::table('stock.emplois')->insertGetId(['code' => $code, 'libelle' => Texte::nettoyer($d['libelle']),
            'ordre' => $d['ordre'] ?? 100], 'id');
        $this->journal->ecrire($c->id(), 'CREATION', 'emploi', $id, apres: ['code' => $code, 'libelle' => $d['libelle']]);

        return collect($this->emplois(false))->firstWhere('id', $id);
    }

    public function modifierEmploi(Connecte $c, string $id, array $d): array
    {
        $avant = (array) (DB::table('stock.emplois')->where('id', $id)->first(['code', 'libelle', 'ordre', 'actif'])
            ?? throw ErreurMetier::introuvable('Emploi introuvable.'));
        $maj = array_intersect_key($d, array_flip(['code', 'libelle', 'ordre', 'actif']));
        if (isset($maj['code'])) {
            $maj['code'] = Texte::code($maj['code']);
            if (DB::table('stock.emplois')->where('code', $maj['code'])->where('id', '<>', $id)->exists()) {
                throw ErreurMetier::conflit("Le code « {$maj['code']} » est déjà pris.", 'EMPLOI_EXISTANT');
            }
        }
        if (isset($maj['libelle'])) {
            $maj['libelle'] = Texte::nettoyer($maj['libelle']);
        }
        DB::table('stock.emplois')->where('id', $id)->update([...$maj, 'modifie_le' => now()]);
        $this->journal->ecrire($c->id(), 'MODIFICATION', 'emploi', $id, $avant, $maj);

        return collect($this->emplois(false))->firstWhere('id', $id);
    }
}
