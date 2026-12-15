<?php

namespace App\Modules\Historique\Services;

use App\Commun\Texte;
use App\Modules\Imports\Services\Lecteur;
use App\Modules\Socle\Securite\Connecte;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Historique repris du fichier Excel (table stock.historique_excel) : journal des entrées et sorties d'avant l'application.
 *
 *  - Lecture seule pour la gestion : il ne touche jamais au stock (le stock de départ vient de l'import « Stock initial »).
 *  - Il compte dans la consommation (rapports, analyses M10) pour les lignes marquées « consommation ».
 *  - Un nouvel import REMPLACE l'historique des sites présents dans le fichier (on corrige l'Excel, on réimporte).
 *  - Import en masse (requêtes groupées) : 36 000 lignes passent en quelques secondes, même avec une base distante.
 */
class HistoriqueExcel
{
    public const PERMISSION_IMPORT = 'stock.inventaire.valider';

    private const MAX_ERREURS = 300;

    private const LONGUEURS = ['emploi' => 10, 'emploi_libelle' => 80, 'document' => 60, 'fournisseur' => 150, 'demandeur' => 150,
        'beneficiaire' => 150, 'projet' => 200, 'commentaire' => 500, 'magasin' => 60];

    /**
     * @param  array<int, array<string, string>>  $donnees  [numéro de ligne => colonnes]
     */
    public function importer(Connecte $c, array $donnees, array &$rapport, bool $appliquer): void
    {
        $c->droits()->exiger(self::PERMISSION_IMPORT);
        $sites = $this->sitesParCode();
        $articles = $this->articlesParCode(array_map(fn ($l) => Texte::code($l['reference'] ?? ''), $donnees));
        $lignes = [];
        $nbErreurs = 0;
        $erreur = function (int $numero, string $message) use (&$rapport, &$nbErreurs) {
            if (++$nbErreurs <= self::MAX_ERREURS) {
                $rapport['erreurs'][] = ['ligne' => $numero, 'code' => 'VALEUR_INVALIDE', 'message' => $message];
            }
        };
        $sitesAutorises = [];
        foreach ($donnees as $numero => $l) {
            try {
                foreach (['date', 'site', 'reference', 'sens', 'quantite'] as $champ) {
                    if (($l[$champ] ?? '') === '') {
                        throw new \InvalidArgumentException("La colonne « {$champ} » est vide.");
                    }
                }
                $site = $sites[Texte::code($l['site'])] ?? throw new \InvalidArgumentException("Site « {$l['site']} » inconnu.");
                if (! isset($sitesAutorises[$site])) {
                    if (! $c->droits()->aSurSite(self::PERMISSION_IMPORT, $site)) {
                        throw new \InvalidArgumentException("Vous n'avez pas le droit d'importer l'historique du site « {$l['site']} ».");
                    }
                    $sitesAutorises[$site] = true;
                }
                $article = $articles[Texte::code($l['reference'])]
                    ?? throw new \InvalidArgumentException("Article « {$l['reference']} » inconnu (importez d'abord les articles).");
                $sens = self::sens($l['sens']);
                $quantite = Lecteur::nombre($l['quantite']);
                if ((float) $quantite <= 0) {
                    throw new \InvalidArgumentException("Quantité « {$l['quantite']} » : elle doit être positive (le sens dit entrée ou sortie).");
                }
                $date = Lecteur::date($l['date']);
                if ($date > now()->toDateString()) {
                    throw new \InvalidArgumentException("Date {$date} dans le futur.");
                }
                $emploi = Texte::nettoyer($l['emploi'] ?? null);
                $consommation = ($l['consommation'] ?? '') !== ''
                    ? Lecteur::booleen($l['consommation'])
                    : $sens === -1 && strtoupper((string) $emploi) !== 'N';
                $ligne = ['article_id' => $article, 'site_id' => $site, 'date_mouvement' => $date, 'sens' => $sens,
                    'quantite' => $quantite, 'consommation' => $consommation, 'ligne_source' => self::entier($l['ligne_source'] ?? null),
                    'importe_par' => $c->id()];
                foreach (self::LONGUEURS as $champ => $max) {
                    $v = $champ === 'emploi' ? $emploi : Texte::nettoyer($l[$champ] ?? null);
                    $ligne[$champ] = $v === null ? null : mb_substr($v, 0, $max);
                }
                $lignes[] = $ligne;
            } catch (\InvalidArgumentException $e) {
                $erreur($numero, $e->getMessage());
            }
        }
        if ($nbErreurs > self::MAX_ERREURS) {
            $rapport['avertissements'][] = ['ligne' => 0, 'message' => ($nbErreurs - self::MAX_ERREURS).' autres lignes en erreur ne sont pas listées.'];
        }
        $siteIds = array_keys($sitesAutorises);
        $rapport['supprimees'] = $siteIds === [] ? 0 : DB::table('stock.historique_excel')->whereIn('site_id', $siteIds)->count();
        $rapport['creees'] = count($lignes);
        $rapport['consommation'] = count(array_filter($lignes, fn ($l) => $l['consommation']));
        if ($lignes !== []) {
            $dates = array_column($lignes, 'date_mouvement');
            $rapport['periode'] = ['du' => min($dates), 'au' => max($dates)];
        }
        if ($rapport['supprimees'] > 0) {
            $rapport['avertissements'][] = ['ligne' => 0, 'message' => "L'historique déjà importé de ces sites ({$rapport['supprimees']} lignes) sera remplacé."];
        }
        if (! $appliquer || $nbErreurs > 0) {
            return;                                         // simulation, ou erreurs : rien n'est écrit
        }
        DB::table('stock.historique_excel')->whereIn('site_id', $siteIds)->delete();
        foreach (array_chunk($lignes, 1000) as $paquet) {
            DB::table('stock.historique_excel')->insert($paquet);
        }
    }

    /** Résumé par site visible : nombre de lignes, période, date d'import. */
    public function resume(Connecte $c): array
    {
        $q = DB::table('stock.historique_excel as h')->join('socle.sites as s', 's.id', '=', 'h.site_id')
            ->groupBy('s.id', 's.code', 's.nom')->orderBy('s.code')
            ->select('s.id as site_id', 's.code', 's.nom', DB::raw('count(*) as lignes'),
                DB::raw('count(*) filter (where h.consommation) as consommation'),
                DB::raw('min(h.date_mouvement) as du'), DB::raw('max(h.date_mouvement) as au'), DB::raw('max(h.importe_le) as importe_le'));
        $c->droits()->filtrerSites($q, 'stock.consulter', 'h.site_id');

        return $q->get()->map(fn ($r) => [...(array) $r, 'lignes' => (int) $r->lignes, 'consommation' => (int) $r->consommation])->all();
    }

    /** Lignes d'un article, les plus récentes d'abord ; site facultatif (sinon tous les sites visibles). */
    public function requeteArticle(Connecte $c, string $articleId, ?string $siteId): Builder
    {
        $q = DB::table('stock.historique_excel as h')->join('socle.sites as s', 's.id', '=', 'h.site_id')
            ->where('h.article_id', $articleId)
            ->when($siteId, fn ($q) => $q->where('h.site_id', $siteId))
            ->orderByDesc('h.date_mouvement')->orderByDesc('h.id')
            ->select('h.id', 'h.date_mouvement', 'h.sens', 'h.quantite', 'h.consommation', 'h.emploi', 'h.emploi_libelle', 'h.document',
                'h.fournisseur', 'h.demandeur', 'h.beneficiaire', 'h.projet', 'h.commentaire', 's.code as site_code', 'h.site_id');
        $c->droits()->filtrerSites($q, 'stock.consulter', 'h.site_id');

        return $q;
    }

    public static function enTableau(object $r): array
    {
        return [
            'id' => (int) $r->id, 'date' => $r->date_mouvement, 'sens' => (int) $r->sens === 1 ? 'ENTREE' : 'SORTIE',
            'quantite' => (float) $r->quantite, 'consommation' => (bool) $r->consommation,
            'emploi' => $r->emploi, 'emploi_libelle' => $r->emploi_libelle, 'document' => $r->document,
            'fournisseur' => $r->fournisseur, 'demandeur' => $r->demandeur, 'beneficiaire' => $r->beneficiaire,
            'projet' => $r->projet, 'commentaire' => $r->commentaire, 'site_id' => $r->site_id, 'site_code' => $r->site_code,
        ];
    }

    private static function sens(string $v): int
    {
        return match (strtoupper(Texte::pourRecherche($v))) {
            'E', 'ENTREE', 'ENTREES', '+', '1' => 1,
            'S', 'SORTIE', 'SORTIES', '-', '-1' => -1,
            default => throw new \InvalidArgumentException("Sens « {$v} » : attendu E (entrée) ou S (sortie)."),
        };
    }

    private static function entier(?string $v): ?int
    {
        return $v !== null && ctype_digit(trim($v)) ? (int) trim($v) : null;
    }

    /** @return array<string, string> code du site => id */
    private function sitesParCode(): array
    {
        return DB::table('socle.sites')->pluck('id', 'code')->mapWithKeys(fn ($id, $code) => [Texte::code($code) => $id])->all();
    }

    /**
     * Articles des références du fichier, en quelques requêtes : référence actuelle ou ancien code.
     *
     * @return array<string, string> code => article_id
     */
    private function articlesParCode(array $codes): array
    {
        $codes = array_values(array_unique(array_filter($codes)));
        $resultat = [];
        foreach (array_chunk($codes, 1000) as $paquet) {
            foreach (DB::table('catalogue.codes_articles')->whereIn('code', $paquet)->pluck('article_id', 'code') as $code => $id) {
                $resultat[$code] = $id;
            }
            foreach (DB::table('catalogue.articles')->whereIn('reference', $paquet)->pluck('id', 'reference') as $code => $id) {
                $resultat[$code] = $id;                     // la référence actuelle l'emporte sur un ancien code
            }
        }

        return $resultat;
    }
}
