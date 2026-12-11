<?php

namespace App\Modules\Equipements\Services;

use App\Commun\Dates;
use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Mouvements;
use App\Modules\Stock\Services\Suivi;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Parc installé : lieux, poses, déposes (avec retour au magasin), remplacements.
 *
 * Une pose part d'un appareil numéroté SORTI du magasin (bon de sortie) : on sait ainsi, pour chaque appareil,
 * par quel bon il est sorti, où il est posé, depuis quand, et ce qu'il est devenu.
 */
class Installations
{
    public const TYPES_LIEU = ['SITE_TECHNIQUE' => 'Site technique', 'CLIENT' => 'Client', 'AGENCE' => 'Agence', 'AUTRE' => 'Autre'];

    public const MOTIFS = ['PANNE' => 'Panne', 'REMPLACEMENT' => 'Remplacement', 'RESILIATION' => 'Résiliation', 'AUTRE' => 'Autre'];

    public function __construct(private readonly Journal $journal, private readonly Mouvements $mouvements) {}

    // ------------------------------------------------------------------ lieux
    public function lieux(Connecte $c, array $f): Builder
    {
        $q = DB::table('equipements.lieux as l')->join('socle.sites as si', 'si.id', '=', 'l.site_id')
            ->select('l.*', 'si.code as site', DB::raw("(select count(*) from equipements.poses p where p.lieu_id = l.id and p.statut = 'EN_SERVICE') as nb_equipements"));
        $c->droits()->filtrerSites($q, 'equipements.consulter', 'l.site_id');
        foreach (['site_id', 'type_lieu'] as $champ) {
            if ($v = $f[$champ] ?? null) {
                $q->where("l.{$champ}", $v);
            }
        }
        if (! ($f['avec_inactifs'] ?? false)) {
            $q->where('l.actif', true);
        }
        if (($r = trim($f['recherche'] ?? '')) !== '') {
            $motif = '%'.addcslashes($r, '%_\\').'%';
            $q->where(fn ($w) => $w->where('l.code', 'ilike', $motif)->orWhere('l.nom', 'ilike', $motif)->orWhere('l.client', 'ilike', $motif)
                ->orWhere('l.reference_contrat', 'ilike', $motif));
        }

        return $q->orderBy('l.code');
    }

    public static function lieu(object $l): array
    {
        return [
            'id' => $l->id, 'code' => $l->code, 'nom' => $l->nom, 'type_lieu' => $l->type_lieu, 'libelle_type' => self::TYPES_LIEU[$l->type_lieu],
            'site_id' => $l->site_id, 'site' => $l->site, 'adresse' => $l->adresse, 'client' => $l->client,
            'reference_contrat' => $l->reference_contrat,
            'latitude' => $l->latitude === null ? null : (float) $l->latitude, 'longitude' => $l->longitude === null ? null : (float) $l->longitude,
            'actif' => (bool) $l->actif, 'nb_equipements' => (int) ($l->nb_equipements ?? 0),
        ];
    }

    public function creerLieu(Connecte $c, array $d): string
    {
        $d['site_id'] = strtolower($d['site_id']);
        $c->droits()->exigerSite('equipements.lieux.gerer', $d['site_id']);
        Site::whereKey($d['site_id'])->exists() || throw ErreurMetier::introuvable('Site introuvable.');
        $code = Texte::code($d['code']);
        if (DB::table('equipements.lieux')->where('code', $code)->exists()) {
            throw ErreurMetier::conflit("Le lieu {$code} existe déjà.", 'LIEU_EXISTANT');
        }

        return DB::transaction(function () use ($c, $d, $code) {
            $id = (string) Str::uuid();
            DB::table('equipements.lieux')->insert([
                'id' => $id, 'code' => $code, 'nom' => Texte::nettoyer($d['nom']), 'type_lieu' => $d['type_lieu'], 'site_id' => $d['site_id'],
                'adresse' => Texte::nettoyer($d['adresse'] ?? null), 'client' => Texte::nettoyer($d['client'] ?? null),
                'reference_contrat' => Texte::nettoyer($d['reference_contrat'] ?? null),
                'latitude' => $d['latitude'] ?? null, 'longitude' => $d['longitude'] ?? null,
            ]);
            $this->journal->ecrire($c->id(), 'CREATION', 'lieu', $id, apres: ['code' => $code, 'nom' => $d['nom']]);

            return $id;
        });
    }

    public function modifierLieu(Connecte $c, string $id, array $d): void
    {
        $l = DB::table('equipements.lieux')->where('id', $id)->first() ?? throw ErreurMetier::introuvable('Lieu introuvable.');
        $this->exigerSurLieu($c, 'equipements.lieux.gerer', $l->site_id);
        if (isset($d['site_id'])) {
            $d['site_id'] = strtolower($d['site_id']);
            $c->droits()->exigerSite('equipements.lieux.gerer', $d['site_id']);
        }
        if (($d['actif'] ?? true) === false
            && DB::table('equipements.poses')->where('lieu_id', $id)->where('statut', 'EN_SERVICE')->exists()) {
            throw ErreurMetier::regle('LIEU_EQUIPE', 'Des équipements sont encore posés sur ce lieu : déposez-les avant de le désactiver.');
        }
        foreach (['nom', 'adresse', 'client', 'reference_contrat'] as $champ) {
            if (array_key_exists($champ, $d)) {
                $d[$champ] = Texte::nettoyer($d[$champ]);
            }
        }
        DB::transaction(function () use ($c, $id, $d) {
            DB::table('equipements.lieux')->where('id', $id)->update([...$d, 'modifie_le' => now()]);
            $this->journal->ecrire($c->id(), 'MODIFICATION', 'lieu', $id, apres: array_keys($d));
        });
    }

    private function exigerSurLieu(Connecte $c, string $permission, string $siteId): void
    {
        if (! $c->droits()->aSurSite($permission, $siteId)) {
            $c->droits()->aSurSite('equipements.consulter', $siteId) ? $c->droits()->exigerSite($permission, $siteId)
                : throw ErreurMetier::introuvable('Introuvable dans votre périmètre.');
        }
    }

    // ------------------------------------------------------------------ poses
    /** Pose d'un appareil sorti du magasin. $d : lieu_id, article_id, numero_serie, date_pose, commentaire. */
    public function poser(Connecte $c, array $d): string
    {
        return DB::transaction(fn () => $this->poserDansTransaction($c, $d));
    }

    private function poserDansTransaction(Connecte $c, array $d): string
    {
        $lieu = DB::table('equipements.lieux')->where('id', $d['lieu_id'])->first() ?? throw ErreurMetier::introuvable('Lieu introuvable.');
        $this->exigerSurLieu($c, 'equipements.gerer', $lieu->site_id);
        if (! $lieu->actif) {
            throw ErreurMetier::regle('LIEU_INACTIF', "Le lieu {$lieu->code} est désactivé.");
        }
        $numero = Suivi::numero($d['numero_serie']);
        $serie = DB::table('stock.series as x')->join('catalogue.articles as a', 'a.id', '=', 'x.article_id')
            ->where('x.article_id', $d['article_id'])->where('x.numero', $numero)->lockForUpdate()
            ->first(['x.id', 'x.statut', 'x.article_id', 'a.reference']);
        if ($serie === null) {
            throw ErreurMetier::regle('SERIE_INCONNUE', "Aucun appareil {$numero} pour cet article : il doit d'abord entrer en stock.");
        }
        if ($serie->statut === 'EN_STOCK' || $serie->statut === 'EN_TRANSIT') {
            throw ErreurMetier::regle('SERIE_PAS_SORTIE', "{$serie->reference} {$numero} est ".mb_strtolower(Suivi::STATUTS[$serie->statut])
                .' : faites d\'abord le bon de sortie du magasin.');
        }
        if ($serie->statut !== 'SORTI') {
            throw ErreurMetier::regle('SERIE_INUTILISABLE', "{$serie->reference} {$numero} est ".mb_strtolower(Suivi::STATUTS[$serie->statut]).'.');
        }
        $posee = DB::table('equipements.poses as p')->join('equipements.lieux as l', 'l.id', '=', 'p.lieu_id')
            ->where('p.serie_id', $serie->id)->where('p.statut', 'EN_SERVICE')->value('l.code');
        if ($posee) {
            throw ErreurMetier::conflit("{$serie->reference} {$numero} est déjà posé sur {$posee}.", 'SERIE_DEJA_POSEE', ['lieu' => $posee]);
        }
        $jour = $d['date_pose'] ?? Dates::aujourdhui()->toDateString();
        if ($jour > Dates::aujourdhui()->toDateString()) {
            throw ErreurMetier::regle('DATE_FUTURE', 'La date de pose ne peut pas être dans le futur.');
        }
        // Le dernier bon de sortie de cet appareil
        $bon = DB::table('stock.mouvement_series as ms')->join('stock.mouvements as m', 'm.id', '=', 'ms.mouvement_id')
            ->join('stock.pieces as pc', 'pc.id', '=', 'm.piece_id')
            ->where('ms.serie_id', $serie->id)->where('m.sens', -1)->where('pc.type_piece', 'BS')->where('pc.statut', 'VALIDE')
            ->orderByDesc('m.sequence')->value('pc.id');

        $id = (string) Str::uuid();
        DB::table('equipements.poses')->insert([
            'id' => $id, 'serie_id' => $serie->id, 'article_id' => $serie->article_id, 'lieu_id' => $lieu->id, 'date_pose' => $jour,
            'piece_sortie_id' => $bon, 'statut' => 'EN_SERVICE', 'commentaire' => Texte::nettoyer($d['commentaire'] ?? null), 'posee_par' => $c->id(),
        ]);
        $this->journal->ecrire($c->id(), 'POSE', 'equipement', $serie->id, apres: ['numero' => $numero, 'lieu' => $lieu->code]);

        return $id;
    }

    /**
     * Dépose. $d : motif_depose, etat_retour, date_depose, commentaire, et si l'appareil revient au magasin :
     * retour_magasin = true, site_id (magasin, par défaut celui du lieu), emplacement_id (par exemple la quarantaine).
     */
    public function deposer(Connecte $c, string $poseId, array $d, ?string $remplaceePar = null): void
    {
        DB::transaction(function () use ($c, $poseId, $d, $remplaceePar) {
            $p = DB::table('equipements.poses as p')->join('equipements.lieux as l', 'l.id', '=', 'p.lieu_id')
                ->join('stock.series as x', 'x.id', '=', 'p.serie_id')
                ->where('p.id', $poseId)->lockForUpdate()
                ->first(['p.*', 'l.site_id', 'l.code as lieu', 'x.numero', 'x.statut as statut_serie']) ?? throw ErreurMetier::introuvable('Pose introuvable.');
            $this->exigerSurLieu($c, 'equipements.gerer', $p->site_id);
            if ($p->statut !== 'EN_SERVICE') {
                throw ErreurMetier::regle('DEJA_DEPOSE', "L'appareil {$p->numero} a déjà été déposé de {$p->lieu}.");
            }
            $jour = $d['date_depose'] ?? Dates::aujourdhui()->toDateString();
            if ($jour < substr($p->date_pose, 0, 10) || $jour > Dates::aujourdhui()->toDateString()) {
                throw ErreurMetier::regle('DATE_INCOHERENTE', 'La date de dépose doit être entre la date de pose et aujourd\'hui.');
            }
            $retour = null;
            if ($d['retour_magasin'] ?? false) {
                // Retour au magasin : bon d'entrée « matériel récupéré » avec le numéro de série.
                $retour = $this->mouvements->saisirEntree($c, [
                    'site_id' => $d['site_id'] ?? $p->site_id,
                    'nature' => 'RECUPERATION',
                    'reference_externe' => $p->lieu,
                    'commentaire' => 'Dépose de '.$p->lieu.' ('.mb_strtolower(self::MOTIFS[$d['motif_depose']]).', état '
                        .mb_strtolower($d['etat_retour']).')',
                    'confirmer_doublon' => true,
                    'lignes' => [['article_id' => $p->article_id, 'quantite' => 1, 'series' => [$p->numero],
                        'emplacement_id' => $d['emplacement_id'] ?? null]],
                ]);
            }
            DB::table('equipements.poses')->where('id', $p->id)->update([
                'statut' => 'DEPOSE', 'date_depose' => $jour, 'motif_depose' => $d['motif_depose'], 'etat_retour' => $d['etat_retour'],
                'piece_retour_id' => $retour?->id, 'remplacee_par_id' => $remplaceePar,
                'commentaire_depose' => Texte::nettoyer($d['commentaire'] ?? null), 'deposee_par' => $c->id(), 'modifie_le' => now(),
            ]);
            $this->journal->ecrire($c->id(), 'DEPOSE', 'equipement', $p->serie_id,
                apres: ['numero' => $p->numero, 'lieu' => $p->lieu, 'motif' => $d['motif_depose'], 'bon_retour' => $retour?->numero]);
        });
    }

    /** Remplacement : le nouvel appareil est posé et l'ancien déposé (motif REMPLACEMENT), en une seule opération. */
    public function remplacer(Connecte $c, string $poseId, array $d): string
    {
        return DB::transaction(function () use ($c, $poseId, $d) {
            $ancienne = DB::table('equipements.poses')->where('id', $poseId)->first() ?? throw ErreurMetier::introuvable('Pose introuvable.');
            $nouvelle = $this->poserDansTransaction($c, ['lieu_id' => $ancienne->lieu_id, 'article_id' => $d['article_id'] ?? $ancienne->article_id,
                'numero_serie' => $d['numero_serie'], 'date_pose' => $d['date'] ?? null, 'commentaire' => $d['commentaire'] ?? null]);
            $this->deposer($c, $poseId, [...$d, 'motif_depose' => 'REMPLACEMENT', 'date_depose' => $d['date'] ?? null], $nouvelle);

            return $nouvelle;
        });
    }

    // ------------------------------------------------------------------ consultation
    private static function requetePoses(): Builder
    {
        return DB::table('equipements.poses as p')
            ->join('equipements.lieux as l', 'l.id', '=', 'p.lieu_id')
            ->join('stock.series as x', 'x.id', '=', 'p.serie_id')
            ->join('catalogue.articles as a', 'a.id', '=', 'p.article_id')
            ->leftJoin('stock.pieces as bs', 'bs.id', '=', 'p.piece_sortie_id')
            ->leftJoin('stock.pieces as br', 'br.id', '=', 'p.piece_retour_id')
            ->select('p.*', 'l.code as lieu', 'l.nom as lieu_nom', 'l.site_id', 'x.numero', 'a.reference', 'a.designation',
                'bs.numero as bon_sortie', 'br.numero as bon_retour');
    }

    /** Parc installé : ?lieu_id=&site_id=&article_id=&statut=EN_SERVICE|DEPOSE&recherche= (numéro de série) */
    public function poses(Connecte $c, array $f): Builder
    {
        $q = self::requetePoses();
        $c->droits()->filtrerSites($q, 'equipements.consulter', 'l.site_id');
        foreach (['lieu_id' => 'p.lieu_id', 'site_id' => 'l.site_id', 'article_id' => 'p.article_id', 'statut' => 'p.statut'] as $champ => $colonne) {
            if ($v = $f[$champ] ?? null) {
                $q->where($colonne, $v);
            }
        }
        if (($r = Suivi::numero($f['recherche'] ?? '')) !== '') {
            $q->where('x.numero', 'like', '%'.addcslashes($r, '%_\\').'%');
        }

        return $q->orderBy('l.code')->orderBy('a.reference')->orderByDesc('p.date_pose');
    }

    public static function pose(object $p): array
    {
        return [
            'id' => $p->id, 'statut' => $p->statut, 'lieu_id' => $p->lieu_id, 'lieu' => $p->lieu, 'lieu_nom' => $p->lieu_nom,
            'article_id' => $p->article_id, 'reference' => $p->reference, 'designation' => $p->designation, 'numero_serie' => $p->numero,
            'date_pose' => substr($p->date_pose, 0, 10), 'bon_sortie' => $p->bon_sortie,
            'date_depose' => $p->date_depose ? substr($p->date_depose, 0, 10) : null,
            'motif_depose' => $p->motif_depose, 'etat_retour' => $p->etat_retour, 'bon_retour' => $p->bon_retour,
            'remplacee_par_id' => $p->remplacee_par_id, 'commentaire' => $p->commentaire, 'commentaire_depose' => $p->commentaire_depose,
        ];
    }

    public function detailPose(Connecte $c, string $id): array
    {
        $p = self::requetePoses()->where('p.id', $id)->first();
        if ($p === null || ! $c->droits()->aSurSite('equipements.consulter', $p->site_id)) {
            throw ErreurMetier::introuvable('Pose introuvable.');
        }

        return self::pose($p);
    }

    public function detailLieu(Connecte $c, string $id): array
    {
        $l = $this->lieux($c, ['avec_inactifs' => true])->where('l.id', $id)->first() ?? throw ErreurMetier::introuvable('Lieu introuvable.');
        $poses = self::requetePoses()->where('p.lieu_id', $id)->orderByRaw("case when p.statut = 'EN_SERVICE' then 0 else 1 end")
            ->orderByDesc('p.date_pose')->get()->map(fn ($p) => self::pose($p));

        return [...self::lieu($l), 'en_service' => $poses->where('statut', 'EN_SERVICE')->values()->all(),
            'historique_poses' => $poses->where('statut', 'DEPOSE')->values()->all(),
            'historique' => Consultation::historique('lieu', $id)];
    }

    /** Vie d'un appareil : toutes ses poses, du plus récent au plus ancien. */
    public function parcoursAppareil(Connecte $c, string $articleId, string $numero): array
    {
        $poses = self::requetePoses()->where('p.article_id', $articleId)->where('x.numero', Suivi::numero($numero))
            ->orderByRaw("case when p.statut = 'EN_SERVICE' then 0 else 1 end")->orderByDesc('p.date_pose')
            ->orderByRaw('p.date_depose desc nulls first')->get()
            ->filter(fn ($p) => $c->droits()->aSurSite('equipements.consulter', $p->site_id))->map(fn ($p) => self::pose($p))->values()->all();

        return ['numero_serie' => Suivi::numero($numero), 'poses' => $poses, 'garantie' => Garanties::etat($articleId, $numero)];
    }
}
