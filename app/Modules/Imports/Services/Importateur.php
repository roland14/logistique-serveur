<?php

namespace App\Modules\Imports\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Achats\Models\Fournisseur;
use App\Modules\Achats\Services\Fournisseurs;
use App\Modules\Catalogue\Models\Article;
use App\Modules\Catalogue\Models\Famille;
use App\Modules\Catalogue\Models\Unite;
use App\Modules\Catalogue\Services\Catalogue;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Parc\Models\Vehicule;
use App\Modules\Referentiels\Services\Codes;
use App\Modules\Referentiels\Services\SousFamilles;
use App\Modules\Parc\Services\Flotte;
use App\Modules\Socle\Models\Site;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use App\Modules\Stock\Services\Emplacements;
use App\Modules\Stock\Services\Mouvements;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Import de données depuis Excel ou CSV : familles, articles, fournisseurs, véhicules, stock initial.
 *
 * Règles :
 *  - « tout ou rien » : s'il y a la moindre erreur, rien n'est enregistré ; le rapport donne chaque erreur avec son
 *    numéro de ligne dans le fichier ;
 *  - une simulation (par défaut) fait exactement les mêmes contrôles sans rien enregistrer ;
 *  - ce qui existe déjà (même code, même référence, même immatriculation) est ignoré, jamais écrasé ;
 *  - chaque ligne passe par les mêmes règles que la saisie à l'écran (mêmes services, mêmes droits, même journal).
 */
class Importateur
{
    /** Colonnes reconnues par type : nom interne => [en-têtes acceptés], « * » = obligatoire. */
    public const COLONNES = [
        'familles' => [
            'code*' => ['code', 'code_famille'], 'nom*' => ['nom', 'libelle', 'designation'],
            'parent' => ['parent', 'famille_parente', 'code_parent'],
        ],
        'articles' => [
            // Référence vide : automatique. Famille et sous-famille : par code ou par nom (créées si besoin).
            'reference' => ['reference', 'ref', 'code_article', 'code'], 'designation*' => ['designation', 'article', 'libelle', 'nom'],
            'unite' => ['unite', 'code_unite', 'u', 'unit'], 'famille' => ['famille', 'code_famille'],
            'sous_famille' => ['sous_famille', 'code_sous_famille'],
            'fournisseur' => ['fournisseur', 'code_fournisseur', 'fournisseur_habituel'],
            'type' => ['type', 'type_article'], 'suivi' => ['suivi', 'mode_suivi'], 'perissable' => ['perissable'],
            'marque' => ['marque'], 'modele' => ['modele'], 'code_barres' => ['code_barres', 'ean', 'gencod'],
            'anciens_codes' => ['anciens_codes', 'ancien_code', 'codes'],
        ],
        'fournisseurs' => [
            'code*' => ['code', 'code_fournisseur'], 'nom*' => ['nom', 'raison_sociale', 'fournisseur'], 'nif' => ['nif'],
            'telephone' => ['telephone', 'tel'], 'email' => ['email', 'e_mail', 'courriel'], 'adresse' => ['adresse'],
            'contact' => ['contact'], 'delai_jours' => ['delai_jours', 'delai', 'delai_livraison'],
        ],
        'vehicules' => [
            'immatriculation*' => ['immatriculation', 'immat'], 'site*' => ['site', 'code_site'], 'marque*' => ['marque'],
            'modele' => ['modele'], 'type' => ['type', 'type_vehicule'], 'energie' => ['energie', 'carburant'], 'annee' => ['annee'],
            'kilometrage' => ['kilometrage', 'km', 'compteur'], 'capacite_reservoir' => ['capacite_reservoir', 'reservoir'],
            'numero_chassis' => ['numero_chassis', 'chassis'], 'date_mise_service' => ['date_mise_service', 'mise_en_service'],
        ],
        'conditionnements' => [
            'reference*' => ['reference', 'ref', 'code_article', 'article'], 'code*' => ['code', 'conditionnement', 'code_conditionnement'],
            'quantite*' => ['quantite', 'contenu', 'nombre_unites', 'qte'], 'libelle' => ['libelle', 'designation'],
            'code_barres' => ['code_barres', 'ean', 'itf14', 'gencod'], 'par_defaut' => ['par_defaut', 'defaut'],
        ],
        'stock_initial' => [
            'site*' => ['site', 'code_site'], 'reference*' => ['reference', 'ref', 'code_article', 'article'],
            'quantite*' => ['quantite', 'qte', 'stock'], 'emplacement' => ['emplacement', 'code_emplacement'],
            'lot' => ['lot', 'numero_lot'], 'date_peremption' => ['date_peremption', 'peremption'],
            'numero_serie' => ['numero_serie', 'serie', 'sn'], 'prix_unitaire' => ['prix_unitaire', 'prix', 'cout_unitaire', 'pu'],
        ],
        // Journal repris du fichier Excel : consultation et consommation, jamais le stock (voir HistoriqueExcel)
        'historique' => [
            'date*' => ['date', 'date_mouvement'], 'site*' => ['site', 'code_site'],
            'reference*' => ['reference', 'ref', 'code_article', 'article'], 'sens*' => ['sens', 'mouvement'],
            'quantite*' => ['quantite', 'qte'], 'consommation' => ['consommation'],
            'emploi' => ['emploi', 'code_emploi'], 'emploi_libelle' => ['emploi_libelle', 'libelle_emploi'],
            'document' => ['document', 'ref_bl_bs', 'bon', 'numero_bon'], 'fournisseur' => ['fournisseur'],
            'demandeur' => ['demandeur'], 'beneficiaire' => ['beneficiaire'], 'projet' => ['projet'],
            'commentaire' => ['commentaire', 'observation'], 'magasin' => ['magasin'], 'ligne_source' => ['ligne_source', 'ligne_excel'],
        ],
    ];

    /** Exemple affiché dans le modèle à télécharger. */
    public const EXEMPLES = [
        'familles' => ['CABLES', 'Câbles et fibres', ''],
        'articles' => ['', 'Câble fibre optique 12 brins', 'M', 'TECHNIQUE', 'CONSOMMABLE TECHNIQUE', 'CONSOMMABLE', 'AUCUN', 'non', 'Prysmian', '', '', 'ANC-0045'],
        'fournisseurs' => ['HUAWEI', 'Huawei Technologies Congo', 'M2006110000123A', '+242 06 000 00 00', 'contact@exemple.cg',
            'Brazzaville', 'M. Exemple', '30'],
        'vehicules' => ['123-AB-4', 'BZV-MAG', 'Toyota', 'Hilux', 'PICKUP', 'DIESEL', '2022', '45000', '80', '', '15/01/2022'],
        'conditionnements' => ['CAB-FO-12', 'TOURET', '2000', 'Touret de 2 km', '', 'oui'],
        'stock_initial' => ['BZV-MAG', 'CAB-FO-12', '2000', 'GENERAL', '', '', '', '850'],
        'historique' => ['15/03/2026', 'BZV-MAG', 'CAB-FO-12', 'S', '120', 'oui', 'R', 'Raccordement', 'BS094', '', 'DEW', 'M. Exemple',
            '', 'Raccordement client', 'MAGASIN', '125'],
    ];

    public function __construct(
        private readonly Journal $journal,
        private readonly Catalogue $catalogue,
        private readonly Fournisseurs $fournisseurs,
        private readonly Flotte $flotte,
        private readonly Mouvements $mouvements,
        private readonly Conditionnements $conditionnements,
        private readonly \App\Modules\Historique\Services\HistoriqueExcel $historique,
    ) {}

    /** Modèle CSV (séparateur « ; », UTF-8 avec BOM : Excel l'ouvre directement avec les accents). */
    public static function modele(string $type): string
    {
        $entetes = array_map(fn ($c) => str_ends_with($c, '*') ? rtrim($c, '*').' (*)' : $c, array_keys(self::COLONNES[$type]));

        return "\u{FEFF}".implode(';', $entetes)."\r\n".implode(';', array_map(
            fn ($v) => str_contains($v, ';') ? '"'.$v.'"' : $v, self::EXEMPLES[$type]))."\r\n";
    }

    /** Articles déjà présents : mis à jour avec les colonnes remplies (au lieu d'être ignorés). */
    private bool $mettreAJour = false;

    /**
     * Familles, unités, fournisseurs DÉJÀ EN BASE retrouvés pendant cet import : une seule requête par valeur au lieu d'une
     * par ligne. Ce qui est créé pendant l'import n'y entre pas (une ligne en erreur annule sa création).
     *
     * @var array<string, string>
     */
    private array $connus = [];

    /** Lignes au plus renvoyées pour être corrigées à l'écran (au-delà : corriger le fichier). */
    public const MAX_LIGNES_CORRIGEABLES = 2000;

    public function importer(Connecte $c, string $type, string $chemin, string $nomOriginal, bool $appliquer, bool $mettreAJour = false): array
    {
        if ($type === 'historique') {
            // Un journal d'une année (≈ 36 000 lignes) prend environ 150 Mo et quelques secondes
            @ini_set('memory_limit', '512M');
        }
        [$entetes, $lignes] = Lecteur::lire($chemin, $nomOriginal,
            $type === 'historique' ? Lecteur::MAX_LIGNES_HISTORIQUE : Lecteur::MAX_LIGNES);

        return $this->importerLignes($c, $type, $entetes, $lignes, $nomOriginal, $appliquer, $mettreAJour);
    }

    /**
     * Même traitement, sur des lignes déjà lues : celles d'un fichier, ou celles corrigées à l'écran après un contrôle
     * (les numéros de ligne du fichier sont conservés, pour que les messages restent les mêmes).
     *
     * @param  list<string>  $entetes
     * @param  array<int, array<string, string>>  $lignes  [numéro de ligne => [en-tête => valeur]]
     */
    public function importerLignes(Connecte $c, string $type, array $entetes, array $lignes, string $nomOriginal, bool $appliquer,
        bool $mettreAJour = false): array
    {
        $this->mettreAJour = $mettreAJour;
        // Chaque ligne fait plusieurs allers-retours avec la base (distante) : on laisse le temps de finir.
        // Au-delà de 120 s, le relais Vercel coupe la connexion : l'outil de conversion découpe les gros fichiers.
        @set_time_limit(300);
        if ($lignes === []) {
            throw ErreurMetier::regle('FICHIER_VIDE', 'Aucune ligne à importer.');
        }
        $correspondance = self::correspondance($type, $entetes);
        $donnees = [];
        foreach ($lignes as $numero => $brute) {
            $donnees[$numero] = array_map(fn ($entete) => trim($brute[$entete] ?? ''), $correspondance);
        }
        $rapport = ['type' => $type, 'fichier' => $nomOriginal, 'simulation' => ! $appliquer, 'lignes_lues' => count($donnees),
            'creees' => 0, 'modifiees' => 0, 'ignorees' => 0, 'mise_a_jour' => $mettreAJour, 'erreurs' => [], 'avertissements' => [], 'bons' => []];

        DB::beginTransaction();
        try {
            match ($type) {
                'familles' => $this->familles($c, $donnees, $rapport),
                'articles' => $this->articles($c, $donnees, $rapport),
                'fournisseurs' => $this->fournisseursDe($c, $donnees, $rapport),
                'vehicules' => $this->vehicules($c, $donnees, $rapport),
                'conditionnements' => $this->conditionnementsDe($c, $donnees, $rapport),
                'stock_initial' => $this->stockInitial($c, $donnees, $rapport),
                'historique' => $this->historique->importer($c, $donnees, $rapport, $appliquer),
            };
            usort($rapport['erreurs'], fn ($a, $b) => $a['ligne'] <=> $b['ligne']);
            $rapport['avertissements'] = self::regrouper($rapport['avertissements']);
            $rapport['applique'] = $appliquer && $rapport['erreurs'] === [];
            if ($rapport['applique']) {
                $this->journal->ecrire($c->id(), 'IMPORT', 'import', null,
                    apres: ['type' => $type, 'fichier' => $nomOriginal, 'creees' => $rapport['creees'], 'modifiees' => $rapport['modifiees'],
                        'ignorees' => $rapport['ignorees'], 'supprimees' => $rapport['supprimees'] ?? 0]);
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        if (! $rapport['applique']) {
            $rapport['bons'] = [];          // numéros provisoires : rien n'a été enregistré
            // Le contenu revient avec le rapport pour être corrigé à l'écran (pas pour l'historique, trop volumineux)
            if ($type !== 'historique' && count($lignes) <= self::MAX_LIGNES_CORRIGEABLES) {
                $rapport['contenu'] = ['entetes' => array_values($entetes), 'lignes' => array_map(
                    fn ($numero, $brute) => ['numero' => $numero, 'valeurs' => array_map(fn ($e) => (string) ($brute[$e] ?? ''), array_combine($entetes, $entetes))],
                    array_keys($lignes), $lignes)];
            }
        }

        return $rapport;
    }

    /** @return array<string, string> [colonne interne => en-tête du fichier] */
    private static function correspondance(string $type, array $entetes): array
    {
        $resultat = [];
        $manquantes = [];
        foreach (self::COLONNES[$type] as $colonne => $alias) {
            $nom = rtrim($colonne, '*');
            $trouve = collect($alias)->first(fn ($a) => in_array($a, $entetes, true));
            if ($trouve !== null) {
                $resultat[$nom] = $trouve;
            } elseif (str_ends_with($colonne, '*')) {
                $manquantes[] = $nom;
            }
        }
        if ($manquantes !== []) {
            throw ErreurMetier::regle('COLONNES_MANQUANTES', 'Colonnes obligatoires absentes du fichier : '.implode(', ', $manquantes)
                .'. Téléchargez le modèle pour voir les en-têtes attendus.', $manquantes);
        }

        return $resultat;
    }

    /** Exécute une ligne dans son propre point de sauvegarde ; une erreur est notée et n'arrête pas les suivantes. */
    private static function ligne(int $numero, array &$rapport, callable $action): void
    {
        try {
            DB::transaction($action);
        } catch (ErreurMetier $e) {
            $rapport['erreurs'][] = ['ligne' => $numero, 'code' => $e->codeErreur, 'message' => $e->getMessage()];
        } catch (ValidationException $e) {
            $rapport['erreurs'][] = ['ligne' => $numero, 'code' => 'DONNEES_INVALIDES', 'message' => collect($e->errors())->flatten()->implode(' ')];
        } catch (\InvalidArgumentException $e) {
            $rapport['erreurs'][] = ['ligne' => $numero, 'code' => 'VALEUR_INVALIDE', 'message' => $e->getMessage()];
        } catch (QueryException $e) {
            $rapport['erreurs'][] = ['ligne' => $numero, 'code' => 'REFUS_BASE', 'message' => 'Donnée refusée par la base : vérifiez les longueurs et valeurs.'];
        }
    }

    /**
     * Le même avertissement sur beaucoup de lignes (« Sans fournisseur » sur 150 articles) devient une seule ligne :
     * « 150 lignes (2 à 151) : Sans fournisseur… ». Au plus 3 lignes, on les garde une par une.
     */
    private static function regrouper(array $avertissements): array
    {
        $groupes = [];
        foreach ($avertissements as $a) {
            $groupes[$a['message']][] = (int) ($a['ligne'] ?? 0);
        }
        $resultat = [];
        foreach ($groupes as $message => $lignes) {
            $lignes = array_values(array_unique($lignes));
            sort($lignes);
            if (count($lignes) <= 3 || in_array(0, $lignes, true)) {
                foreach ($lignes as $l) {
                    $resultat[] = ['ligne' => $l, 'message' => $message];
                }

                continue;
            }
            $resultat[] = ['ligne' => 0, 'nombre' => count($lignes), 'lignes' => $lignes,
                'message' => count($lignes).' lignes ('.self::plages($lignes).') : '.$message];
        }

        return $resultat;
    }

    /** [2,3,4,5,9,10] → « 2 à 5, 9, 10 » ; au-delà de 8 plages : « … » */
    private static function plages(array $lignes): string
    {
        $plages = [];
        $debut = $fin = array_shift($lignes);
        foreach ([...$lignes, null] as $l) {
            if ($l === $fin + 1) {
                $fin = $l;

                continue;
            }
            $plages[] = $debut === $fin ? (string) $debut : ($fin === $debut + 1 ? "{$debut}, {$fin}" : "{$debut} à {$fin}");
            $debut = $fin = $l;
        }

        return count($plages) > 8 ? implode(', ', array_slice($plages, 0, 8)).'…' : implode(', ', $plages);
    }

    private static function obligatoire(array $l, string ...$champs): void
    {
        foreach ($champs as $champ) {
            if (($l[$champ] ?? '') === '') {
                throw new \InvalidArgumentException("La colonne « {$champ} » est vide.");
            }
        }
    }

    private static function choix(?string $valeur, array $permis, string $defaut, string $colonne): string
    {
        if ($valeur === null || trim($valeur) === '') {
            return $defaut;
        }
        $v = strtoupper(str_replace([' ', '-'], '_', Texte::pourRecherche($valeur)));
        if (! in_array($v, $permis, true)) {
            throw new \InvalidArgumentException("« {$valeur} » n'est pas permis pour « {$colonne} » (".implode(', ', $permis).').');
        }

        return $v;
    }

    private static function site(string $code): Site
    {
        return Site::where('code', Texte::code($code))->first()
            ?? throw new \InvalidArgumentException("Site « {$code} » inconnu.");
    }

    // ------------------------------------------------------------------ familles
    private function familles(Connecte $c, array $donnees, array &$rapport): void
    {
        $c->droits()->exiger('catalogue.referentiels.gerer');
        // Les familles mères d'abord, pour que les sous-familles du même fichier trouvent leur parent.
        uasort($donnees, fn ($a, $b) => ($a['parent'] ?? '') === '' ? -1 : (($b['parent'] ?? '') === '' ? 1 : 0));
        foreach ($donnees as $numero => $l) {
            self::ligne($numero, $rapport, function () use ($c, $l, &$rapport) {
                self::obligatoire($l, 'code', 'nom');
                if (Famille::where('code', Texte::code($l['code']))->exists()) {
                    $rapport['ignorees']++;

                    return;
                }
                $parent = null;
                if (($l['parent'] ?? '') !== '') {
                    $parent = Famille::where('code', Texte::code($l['parent']))->value('id')
                        ?? throw new \InvalidArgumentException("Famille parente « {$l['parent']} » inconnue.");
                }
                $this->catalogue->creerFamille($c, ['code' => $l['code'], 'nom' => $l['nom'], 'parent_id' => $parent]);
                $rapport['creees']++;
            });
        }
    }

    // ------------------------------------------------------------------ conditionnements (cartons, tourets…)
    private function conditionnementsDe(Connecte $c, array $donnees, array &$rapport): void
    {
        $c->droits()->exiger('catalogue.articles.gerer');
        foreach ($donnees as $numero => $l) {
            self::ligne($numero, $rapport, function () use ($c, $l, &$rapport) {
                self::obligatoire($l, 'reference', 'code', 'quantite');
                $article = Article::where('reference', Texte::code($l['reference']))->first()
                    ?? throw new \InvalidArgumentException("Article « {$l['reference']} » inconnu (importez d'abord les articles).");
                if (DB::table('catalogue.conditionnements')->where('article_id', $article->id)->where('code', Texte::code($l['code']))->exists()) {
                    $rapport['ignorees']++;

                    return;
                }
                $quantite = Lecteur::nombre($l['quantite']) ?? throw new \InvalidArgumentException("Quantité « {$l['quantite']} » illisible.");
                $this->conditionnements->creer($c, $article, ['code' => $l['code'], 'quantite' => (string) $quantite,
                    'libelle' => ($l['libelle'] ?? '') ?: null, 'code_barres' => ($l['code_barres'] ?? '') ?: null,
                    'par_defaut' => Lecteur::booleen($l['par_defaut'] ?? '')]);
                $rapport['creees']++;
            });
        }
    }

    // ------------------------------------------------------------------ articles
    private function articles(Connecte $c, array $donnees, array &$rapport): void
    {
        $c->droits()->exiger('catalogue.articles.gerer');
        foreach ($donnees as $numero => $l) {
            self::ligne($numero, $rapport, function () use ($c, $l, $numero, &$rapport) {
                self::obligatoire($l, 'designation');
                // Référence vide : automatique (préfixe famille + sous-famille + numéro), comme à l'écran
                $existant = ($l['reference'] ?? '') === '' ? null : Article::where('reference', Texte::code($l['reference']))->first();
                if ($existant !== null) {
                    if (! $this->mettreAJour) {
                        $rapport['ignorees']++;

                        return;
                    }
                    $this->mettreAJourArticle($c, $existant, $l, $numero, $rapport);
                    $rapport['modifiees']++;

                    return;
                }
                $unite = $this->unite($c, $l['unite'] ?? '', $numero, $rapport);
                $famille = $this->familleDe($c, $l, $numero, $rapport);
                $fournisseur = $this->fournisseurDe($c, $l['fournisseur'] ?? '', $numero, $rapport);
                $suivi = self::choix($l['suivi'] ?? null, ['AUCUN', 'SERIE', 'LOT', 'NON'], 'AUCUN', 'suivi');
                $codes = array_values(array_filter(array_map('trim', preg_split('/[|;,]/', $l['anciens_codes'] ?? ''))));
                $reference = ($l['reference'] ?? '') !== '' ? $l['reference'] : Codes::reserverReference($famille);
                $this->catalogue->creerArticle($c, [
                    'reference' => $reference, 'designation' => $l['designation'], 'unite_id' => $unite, 'famille_id' => $famille,
                    'fournisseur_id' => $fournisseur,
                    'type_article' => self::choix($l['type'] ?? null, ['CONSOMMABLE', 'EQUIPEMENT', 'OUTILLAGE', 'PIECE_VEHICULE'], 'CONSOMMABLE', 'type'),
                    'mode_suivi' => $suivi === 'NON' ? 'AUCUN' : $suivi,
                    'perissable' => Lecteur::booleen($l['perissable'] ?? ''),
                    'marque' => $l['marque'] ?? null, 'modele' => $l['modele'] ?? null,
                    'code_barres' => ($l['code_barres'] ?? '') ?: null,
                    'codes' => array_map(fn ($code) => ['code' => $code, 'origine' => 'ANCIEN'], $codes),
                ]);
                $rapport['creees']++;
            });
        }
    }

    /** Équivalences des unités des anciens fichiers (« Pcs » = pièce = unité). */
    private const UNITES_EQUIVALENTES = ['PCS' => 'U', 'PC' => 'U', 'PIECE' => 'U', 'PIECES' => 'U', 'UNITE' => 'U', 'UN' => 'U',
        'PQT' => 'PAQUET', 'BTE' => 'BOITE', 'CRT' => 'CARTON', 'RLX' => 'ROULEAU', 'MTR' => 'M', 'ML' => 'M', 'MT' => 'M'];

    /**
     * Unité d'une ligne : par code, par nom ou par équivalence connue. Vide : « U » (avec un avertissement).
     * Inconnue : créée si l'on a le droit de gérer les référentiels du catalogue, sinon erreur sur la ligne.
     */
    private function unite(Connecte $c, string $valeur, int $numero, array &$rapport): string
    {
        $valeur = trim($valeur);
        if ($valeur === '') {
            $rapport['avertissements'][] = ['ligne' => $numero, 'message' => 'Unité vide : « U » (unité) a été retenue.'];
            $valeur = 'U';
        }
        if (isset($this->connus['u|'.$valeur])) {
            return $this->connus['u|'.$valeur];
        }
        $code = Texte::code($valeur);
        $code = self::UNITES_EQUIVALENTES[strtoupper(Texte::pourRecherche($code))] ?? $code;
        $id = Unite::where('code', $code)->value('id')
            ?? Unite::whereRaw('lower(nom) = ?', [mb_strtolower($valeur)])->value('id');
        if ($id !== null) {
            return $this->connus['u|'.$valeur] = $id;
        }
        if (! $c->droits()->a('catalogue.referentiels.gerer')) {
            throw new \InvalidArgumentException("Unité « {$valeur} » inconnue (créez-la dans Paramétrage → Unités).");
        }
        $u = $this->catalogue->creerUnite($c, ['code' => substr($code, 0, 12), 'nom' => $valeur, 'decimales' => 0]);
        $rapport['avertissements'][] = ['ligne' => $numero, 'message' => "Unité « {$u->code} » créée."];

        return $u->id;
    }

    /**
     * Fournisseur habituel d'un article : par code ou par nom. Inconnu : créé (code proposé) si l'on gère les fournisseurs,
     * sinon erreur sur la ligne. Vide : l'article est importé sans fournisseur, avec un avertissement (à compléter ensuite).
     */
    private function fournisseurDe(Connecte $c, string $valeur, int $numero, array &$rapport): ?string
    {
        $valeur = trim($valeur);
        if ($valeur === '') {
            $rapport['avertissements'][] = ['ligne' => $numero, 'message' => 'Sans fournisseur : à compléter (Articles → filtre « Sans fournisseur »).'];

            return null;
        }
        if (isset($this->connus['f|'.$valeur])) {
            return $this->connus['f|'.$valeur];
        }
        $id = Fournisseur::where('code', Texte::code($valeur))->value('id')
            ?? Fournisseur::whereRaw('lower(nom) = ?', [mb_strtolower($valeur)])->value('id');
        if ($id !== null) {
            return $this->connus['f|'.$valeur] = $id;
        }
        if (! $c->droits()->a('achats.fournisseurs.gerer')) {
            throw new \InvalidArgumentException("Fournisseur « {$valeur} » inconnu (créez-le dans Achats → Fournisseurs).");
        }
        $f = $this->fournisseurs->creer($c, ['code' => Codes::proposer('fournisseur', $valeur), 'nom' => $valeur]);
        $rapport['avertissements'][] = ['ligne' => $numero, 'message' => "Fournisseur « {$f->nom} » créé ({$f->code})."];

        return $f->id;
    }

    /** Famille de l'article : la sous-famille si elle est donnée (sous sa famille), sinon la famille. */
    private function familleDe(Connecte $c, array $l, int $numero, array &$rapport): ?string
    {
        $f = trim($l['famille'] ?? '');
        $sf = trim($l['sous_famille'] ?? '');
        if ($f === '' && $sf === '') {
            throw new \InvalidArgumentException('Famille et sous-famille vides : chaque article doit être rangé dans une sous-famille.');
        }
        $parent = $f === '' ? null : $this->famille($c, $f, null, $numero, $rapport);
        $id = $sf === '' ? $parent : $this->famille($c, $sf, $parent, $numero, $rapport, sousFamille: true);
        // Famille seule (ou code d'une famille) : l'article va dans sa sous-famille « GÉNÉRAL »
        $rangee = app(SousFamilles::class)->pourArticle($c, $id);
        if ($rangee !== $id) {
            $rapport['avertissements'][] = ['ligne' => $numero, 'message' => 'Sans sous-famille : rangé dans '.SousFamilles::libelle($rangee).'.'];
        }

        return $rangee;
    }

    /**
     * Trouve une famille par son code ou son nom (sans tenir compte des accents ni des majuscules) ;
     * une sous-famille est cherchée sous sa famille. Absente : créée si l'on a le droit, sinon erreur.
     */
    private function famille(Connecte $c, string $valeur, ?string $parentId, int $numero, array &$rapport, bool $sousFamille = false): string
    {
        $memo = 'fa|'.($sousFamille ? '1' : '0').'|'.$parentId.'|'.$valeur;
        if (isset($this->connus[$memo])) {
            return $this->connus[$memo];
        }
        $normalise = Texte::pourRecherche($valeur);
        // Par code : une famille ne porte qu'un code ; dans la colonne « famille », il peut désigner une sous-famille
        $parCode = Famille::where('code', Texte::code($valeur))
            ->when($sousFamille && $parentId !== null, fn ($q) => $q->where('parent_id', $parentId))->value('id');
        if ($parCode !== null) {
            return $this->connus[$memo] = $parCode;
        }
        $q = Famille::query()->whereRaw("translate(lower(nom), 'àâäáéèêëîïíôöóùûüúç', 'aaaaeeeeiiiooouuuuc') = ?", [$normalise]);
        if ($sousFamille && $parentId !== null) {
            $q->where('parent_id', $parentId);
        } elseif (! $sousFamille) {
            $q->whereNull('parent_id');
        }
        $id = $q->orderBy('code')->value('id');
        if ($id !== null) {
            return $this->connus[$memo] = $id;
        }
        if (! $c->droits()->a('catalogue.referentiels.gerer')) {
            throw new \InvalidArgumentException(($sousFamille ? 'Sous-famille' : 'Famille')." « {$valeur} » inconnue (créez-la dans Paramétrage → Familles).");
        }
        $nouvelle = $this->catalogue->creerFamille($c, ['code' => Codes::proposer('famille', $valeur, $parentId), 'nom' => $valeur, 'parent_id' => $parentId]);
        DB::table('catalogue.familles')->where('id', $nouvelle->id)->update(['prefixe' => Codes::initiale($valeur)]);
        $rapport['avertissements'][] = ['ligne' => $numero, 'message' => ($sousFamille ? 'Sous-famille' : 'Famille')." « {$valeur} » créée."];

        return $nouvelle->id;
    }

    /**
     * Mise à jour d'un article existant : seules les colonnes remplies changent. L'unité et le mode de suivi d'un article
     * déjà utilisé ne peuvent pas changer (refus sur la ligne, comme à l'écran). Les anciens codes sont ajoutés s'ils manquent.
     */
    private function mettreAJourArticle(Connecte $c, Article $a, array $l, int $numero, array &$rapport): void
    {
        $modifs = ['designation' => $l['designation']];
        if (trim($l['unite'] ?? '') !== '') {
            $unite = $this->unite($c, $l['unite'], $numero, $rapport);
            if ($unite !== $a->unite_id) {
                $modifs['unite_id'] = $unite;
            }
        }
        if (trim(($l['famille'] ?? '').($l['sous_famille'] ?? '')) !== '') {
            $modifs['famille_id'] = $this->familleDe($c, $l, $numero, $rapport);
        }
        if (trim($l['fournisseur'] ?? '') !== '') {
            $modifs['fournisseur_id'] = $this->fournisseurDe($c, $l['fournisseur'], $numero, $rapport);
        }
        if (($l['type'] ?? '') !== '') {
            $modifs['type_article'] = self::choix($l['type'], ['CONSOMMABLE', 'EQUIPEMENT', 'OUTILLAGE', 'PIECE_VEHICULE'], 'CONSOMMABLE', 'type');
        }
        if (($l['suivi'] ?? '') !== '') {
            $suivi = self::choix($l['suivi'], ['AUCUN', 'SERIE', 'LOT', 'NON'], 'AUCUN', 'suivi');
            $modifs['mode_suivi'] = $suivi === 'NON' ? 'AUCUN' : $suivi;
        }
        if (($l['perissable'] ?? '') !== '') {
            $modifs['perissable'] = Lecteur::booleen($l['perissable']);
        }
        foreach (['marque', 'modele', 'code_barres'] as $champ) {
            if (($l[$champ] ?? '') !== '') {
                $modifs[$champ] = $l[$champ];
            }
        }
        $this->catalogue->modifierArticle($c, $a, $modifs);

        foreach (array_filter(array_map('trim', preg_split('/[|;,]/', $l['anciens_codes'] ?? ''))) as $code) {
            $deja = DB::table('catalogue.codes_articles')->where('article_id', $a->id)->where('code', Texte::code($code))->exists();
            if (! $deja) {
                $this->catalogue->ajouterCode($c, $a, ['code' => $code, 'origine' => 'ANCIEN']);
            }
        }
    }

    // ------------------------------------------------------------------ fournisseurs
    private function fournisseursDe(Connecte $c, array $donnees, array &$rapport): void
    {
        $c->droits()->exiger('achats.fournisseurs.gerer');
        foreach ($donnees as $numero => $l) {
            self::ligne($numero, $rapport, function () use ($c, $l, &$rapport) {
                self::obligatoire($l, 'code', 'nom');
                if (Fournisseur::where('code', Texte::code($l['code']))->exists()) {
                    $rapport['ignorees']++;

                    return;
                }
                if (($l['email'] ?? '') !== '' && ! filter_var($l['email'], FILTER_VALIDATE_EMAIL)) {
                    throw new \InvalidArgumentException("Adresse e-mail « {$l['email']} » invalide.");
                }
                $delai = Lecteur::nombre($l['delai_jours'] ?? null);
                $this->fournisseurs->creer($c, [
                    'code' => $l['code'], 'nom' => $l['nom'], 'nif' => $l['nif'] ?? null, 'telephone' => $l['telephone'] ?? null,
                    'email' => ($l['email'] ?? '') ?: null, 'adresse' => $l['adresse'] ?? null, 'contact' => $l['contact'] ?? null,
                    'delai_jours' => $delai === null ? null : (int) $delai,
                ]);
                $rapport['creees']++;
            });
        }
    }

    // ------------------------------------------------------------------ véhicules
    private function vehicules(Connecte $c, array $donnees, array &$rapport): void
    {
        foreach ($donnees as $numero => $l) {
            self::ligne($numero, $rapport, function () use ($c, $l, &$rapport) {
                self::obligatoire($l, 'immatriculation', 'site', 'marque');
                if (Vehicule::where('immatriculation', Flotte::immatriculation($l['immatriculation']))->exists()) {
                    $rapport['ignorees']++;

                    return;
                }
                $km = Lecteur::nombre($l['kilometrage'] ?? null);
                $annee = Lecteur::nombre($l['annee'] ?? null);
                $this->flotte->creerVehicule($c, array_filter([
                    'immatriculation' => $l['immatriculation'], 'site_id' => self::site($l['site'])->id, 'marque' => $l['marque'],
                    'modele' => ($l['modele'] ?? '') ?: null,
                    'type_vehicule' => self::choix($l['type'] ?? null, ['VL', 'PICKUP', 'CAMION', 'MOTO', 'ENGIN'], 'VL', 'type'),
                    'energie' => self::choix($l['energie'] ?? null, ['DIESEL', 'ESSENCE', 'GASOIL'], 'DIESEL', 'énergie') === 'ESSENCE' ? 'ESSENCE' : 'DIESEL',
                    'annee' => $annee === null ? null : (int) $annee, 'kilometrage' => $km === null ? 0 : (int) $km,
                    'capacite_reservoir' => Lecteur::nombre($l['capacite_reservoir'] ?? null),
                    'numero_chassis' => ($l['numero_chassis'] ?? '') ?: null, 'date_mise_service' => Lecteur::date($l['date_mise_service'] ?? null),
                ], fn ($v) => $v !== null));
                $rapport['creees']++;
            });
        }
    }

    // ------------------------------------------------------------------ stock initial
    /**
     * Un bon d'entrée « stock initial » par site, avec toutes ses lignes. Pour un article suivi par série, une ligne du
     * fichier par appareil (quantité 1 et son numéro) : les appareils d'un même article et emplacement sont regroupés.
     */
    private function stockInitial(Connecte $c, array $donnees, array &$rapport): void
    {
        $parSite = [];
        // Les articles du fichier en deux requêtes (référence, puis anciens codes) au lieu d'une ou deux par ligne
        $codes = array_values(array_unique(array_map(fn ($l) => Texte::code($l['reference'] ?? ''), $donnees)));
        $articles = [];
        foreach (array_chunk($codes, 1000) as $paquet) {
            foreach (DB::table('catalogue.codes_articles')->whereIn('code', $paquet)->pluck('article_id', 'code') as $code => $id) {
                $articles[$code] = $id;
            }
            foreach (DB::table('catalogue.articles')->whereIn('reference', $paquet)->pluck('id', 'reference') as $code => $id) {
                $articles[$code] = $id;
            }
        }
        foreach ($donnees as $numero => $l) {
            try {
                self::obligatoire($l, 'site', 'reference', 'quantite');
                $site = self::site($l['site']);
                $code = Texte::code($l['reference']);
                $article = (object) ['id' => $articles[$code] ?? throw new \InvalidArgumentException("Article « {$l['reference']} » inconnu.")];
                $emplacement = null;
                if (Texte::code($l['emplacement'] ?? '') === 'GENERAL') {
                    $emplacement = Emplacements::general($site->id)->id;        // créé au besoin, comme à la saisie
                } elseif (($l['emplacement'] ?? '') !== '') {
                    $emplacement = DB::table('stock.emplacements')->where('site_id', $site->id)->where('code', Texte::code($l['emplacement']))->value('id')
                        ?? throw new \InvalidArgumentException("Emplacement « {$l['emplacement']} » inconnu sur le site {$site->code}.");
                }
                $quantite = Lecteur::nombre($l['quantite']);
                $serie = ($l['numero_serie'] ?? '') !== '' ? $l['numero_serie'] : null;
                if ($serie !== null && (float) $quantite !== 1.0) {
                    throw new \InvalidArgumentException('Avec un numéro de série, la quantité est 1 : une ligne par appareil.');
                }
                $prix = Lecteur::nombre($l['prix_unitaire'] ?? null);
                $lot = ($l['lot'] ?? '') ?: null;
                $cle = $serie !== null ? "{$article->id}|{$emplacement}|serie|{$prix}" : "{$numero}";
                $ligne = &$parSite[$site->id]['lignes'][$cle];
                $ligne ??= ['article_id' => $article->id, 'quantite' => 0, 'emplacement_id' => $emplacement, 'lot' => $lot,
                    'date_peremption' => Lecteur::date($l['date_peremption'] ?? null), 'series' => [],
                    'prix_unitaire' => $prix === null ? null : (float) $prix, 'premiere_ligne' => $numero];
                $ligne['quantite'] += (float) $quantite;
                if ($serie !== null) {
                    $ligne['series'][] = $serie;
                }
                unset($ligne);
                $parSite[$site->id]['site'] = $site;
                $parSite[$site->id]['numeros'][] = $numero;
            } catch (\InvalidArgumentException $e) {
                $rapport['erreurs'][] = ['ligne' => $numero, 'code' => 'VALEUR_INVALIDE', 'message' => $e->getMessage()];
            }
        }
        foreach ($parSite as $groupe) {
            $premiere = min($groupe['numeros']);
            self::ligne($premiere, $rapport, function () use ($c, $groupe, &$rapport) {
                $bon = $this->mouvements->saisirEntree($c, [
                    'site_id' => $groupe['site']->id,
                    'nature' => 'STOCK_INITIAL',
                    'commentaire' => 'Reprise du stock initial par import de fichier',
                    'confirmer_doublon' => true,
                    'lignes' => array_values(array_map(function ($l) {
                        unset($l['premiere_ligne']);
                        $l['quantite'] = (string) $l['quantite'];

                        return $l;
                    }, $groupe['lignes'])),
                ]);
                $rapport['creees'] += count($groupe['numeros']);
                $rapport['bons'][] = ['site' => $groupe['site']->code, 'numero' => $bon->numero, 'lignes' => count($groupe['numeros'])];
            });
        }
    }
}
