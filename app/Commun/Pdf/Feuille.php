<?php

namespace App\Commun\Pdf;

/**
 * Mise en page commune à tous les documents imprimés : en-tête de la société et du document (numéro en code-barres),
 * blocs d'informations, cadres, tableaux qui continuent sur les pages suivantes (en-têtes de colonnes répétés),
 * zones de signature, pied de page « Imprimé le … par … — Page 1 / 3 » et filigrane (ANNULÉ, DUPLICATA, PROJET…).
 */
final class Feuille
{
    public const MARGE = 12.0;

    private const HAUT_CONTENU = 42.0;       // sous l'en-tête

    private const PIED = 10.0;               // hauteur réservée au pied de page

    public readonly Pdf $pdf;

    /** Position verticale courante (mm depuis le haut de la page). */
    public float $y = 0;

    /**
     * @param  array{societe?: string, service?: string, adresse?: string, contact?: string, pied?: string, pied_2?: string,
     *     couleur?: string|null, logo?: Image|null, qr?: string|null}  $entete  réglages des documents (Paramétrage → Documents) ;
     *     « qr » : adresse ouverte en scannant le document (sa page dans l'application)
     */
    public function __construct(
        private readonly array $entete,
        private readonly string $titre,
        private readonly string $numero = '',
        string $orientation = 'P',
        private readonly ?string $filigrane = null,
        private readonly string $imprimeLe = '',
        private readonly string $imprimePar = '',
    ) {
        $this->pdf = new Pdf($orientation, trim("{$titre} {$numero}"), $imprimePar);
        $this->nouvellePage();
    }

    public function largeurUtile(): float
    {
        return $this->pdf->largeur - 2 * self::MARGE;
    }

    private function bas(): float
    {
        return $this->pdf->hauteur - self::MARGE - self::PIED;
    }

    public function nouvellePage(): void
    {
        $this->pdf->nouvellePage();
        $pdf = $this->pdf;
        $x = self::MARGE;
        $droite = $pdf->largeur - self::MARGE;
        $l = $this->largeurUtile();

        $couleur = $this->entete['couleur'] ?? null;
        $logo = $this->entete['logo'] ?? null;
        $qr = $this->entete['qr'] ?? null;

        // À gauche : logo puis société, service, adresse, contact
        $xTexte = $x;
        if ($logo instanceof Image) {
            [$lLogo, $hLogo] = $logo->ajuster(40, 21);
            $pdf->image($x, self::MARGE, $lLogo, $hLogo, $logo);
            $xTexte = $x + $lLogo + 4;
        }
        $largeurGauche = $x + $l * 0.52 - $xTexte;
        // Nom de la société : réduit jusqu'à 9 pt pour tenir sur la ligne, coupé seulement au-delà
        $societe = $this->entete['societe'] ?? '';
        $tailleSociete = 13.0;
        while ($tailleSociete > 9 && $pdf->largeurTexte($societe, $tailleSociete, true) > $largeurGauche) {
            $tailleSociete -= 0.5;
        }
        $pdf->texte($xTexte, self::MARGE, $societe, $tailleSociete, true, 'G', $largeurGauche, 0, $couleur);
        $y = self::MARGE + 6;
        foreach (['service' => [8.5, false], 'adresse' => [7.5, false], 'contact' => [7.5, false]] as $cle => [$taille, $gras]) {
            foreach ($pdf->couper($this->entete[$cle] ?? '', $largeurGauche, $taille, $gras) as $ligne) {
                if ($ligne !== '' && $y < self::MARGE + 23) {
                    $pdf->texte($xTexte, $y, $ligne, $taille, $gras, 'G', $largeurGauche, 0.25);
                    $y += Pdf::interligne($taille);
                }
            }
        }

        // À droite : code QR (s'il est activé), titre, numéro et son code-barres
        $finDroite = $droite;
        if ($qr !== null && $qr !== '' && $pdf->qr($droite - 21, self::MARGE, 21, $qr)) {
            $finDroite = $droite - 24;
        }
        $largeurDroite = $finDroite - ($x + $l * 0.52);
        $pdf->texte($finDroite - $largeurDroite, self::MARGE, $this->titre, 13, true, 'D', $largeurDroite, 0, $couleur);
        if ($this->numero !== '') {
            $pdf->texte($finDroite - $largeurDroite, self::MARGE + 6.5, 'N° '.$this->numero, 10.5, true, 'D', $largeurDroite);
            $pdf->codeBarres($finDroite - min(58, $largeurDroite), self::MARGE + 12, min(58, $largeurDroite), 9, $this->numero);
        }
        $pdf->ligne($x, self::MARGE + 25, $droite, self::MARGE + 25, $couleur !== null ? 0.7 : 0.4, 0, $couleur);
        $this->y = self::MARGE + 29;
    }

    /** Passe à la page suivante s'il reste moins de $hauteur mm. Renvoie true si une page a été ajoutée. */
    public function assurer(float $hauteur): bool
    {
        if ($this->y + $hauteur <= $this->bas()) {
            return false;
        }
        $this->nouvellePage();

        return true;
    }

    public function espace(float $mm): void
    {
        $this->y += $mm;
    }

    /** Titre de section. */
    public function intertitre(string $texte): void
    {
        $this->assurer(12);
        $this->pdf->texte(self::MARGE, $this->y, $texte, 9.5, true);
        $this->y += 5.5;
    }

    /**
     * Paires « libellé : valeur » sur plusieurs colonnes. Les valeurs vides ne sont pas affichées.
     *
     * @param  array<string, string|null>  $paires
     */
    public function infos(array $paires, int $colonnes = 2): void
    {
        $paires = array_filter($paires, fn ($v) => $v !== null && trim((string) $v) !== '');
        if ($paires === []) {
            return;
        }
        $largeurColonne = $this->largeurUtile() / $colonnes;
        $libelle = min(34, $largeurColonne * 0.4);
        $rangees = array_chunk($paires, $colonnes, true);
        foreach ($rangees as $rangee) {
            $hauteur = 0;
            $blocs = [];
            foreach ($rangee as $cle => $valeur) {
                $lignes = $this->pdf->couper((string) $valeur, $largeurColonne - $libelle - 3, 8.5);
                $blocs[] = [$cle, $lignes];
                $hauteur = max($hauteur, count($lignes) * Pdf::interligne(8.5));
            }
            $this->assurer($hauteur + 1);
            foreach ($blocs as $i => [$cle, $lignes]) {
                $x = self::MARGE + $i * $largeurColonne;
                $this->pdf->texte($x, $this->y, $cle, 8, false, 'G', $libelle - 1, 0.35);
                foreach ($lignes as $k => $ligne) {
                    $this->pdf->texte($x + $libelle, $this->y + $k * Pdf::interligne(8.5), $ligne, 8.5, true);
                }
            }
            $this->y += $hauteur + 1;
        }
        $this->y += 2;
    }

    /**
     * Cadres côte à côte (fournisseur et livraison, expéditeur et destinataire…).
     *
     * @param  list<array{0: string, 1: list<string|null>}>  $cadres  [titre, lignes] ; la première ligne est en gras
     */
    public function cadres(array $cadres): void
    {
        $n = count($cadres);
        $ecart = 4;
        $largeur = ($this->largeurUtile() - ($n - 1) * $ecart) / $n;
        $contenus = [];
        $hauteur = 0;
        foreach ($cadres as [$titre, $lignes]) {
            $sortie = [];
            foreach (array_values(array_filter($lignes, fn ($v) => $v !== null && trim($v) !== '')) as $k => $ligne) {
                foreach ($this->pdf->couper($ligne, $largeur - 5, 8.5, $k === 0) as $morceau) {
                    $sortie[] = [$morceau, $k === 0];
                }
            }
            $contenus[] = [$titre, $sortie];
            $hauteur = max($hauteur, 8 + count($sortie) * Pdf::interligne(8.5));
        }
        $this->assurer($hauteur + 2);
        foreach ($contenus as $i => [$titre, $lignes]) {
            $x = self::MARGE + $i * ($largeur + $ecart);
            $this->pdf->rectangle($x, $this->y, $largeur, $hauteur, null, true, 0.25);
            $this->pdf->rectangle($x, $this->y, $largeur, 5, 0.9, true, 0.25);
            $this->pdf->texte($x + 2, $this->y + 1.1, mb_strtoupper($titre), 7.5, true, 'G', $largeur - 4);
            foreach ($lignes as $k => [$ligne, $gras]) {
                $this->pdf->texte($x + 2.5, $this->y + 6.5 + $k * Pdf::interligne(8.5), $ligne, 8.5, $gras);
            }
        }
        $this->y += $hauteur + 4;
    }

    /**
     * Tableau. Colonnes : ['titre' => …, 'largeur' => mm ou null (se partagent la place restante), 'align' => G|C|D].
     * Cellule : texte, ou [texte, détail] — le détail (lot, numéros de série…) s'écrit en petit dessous.
     * $total : [libellé, [indice de colonne => valeur]] ajouté en dernière ligne, en gras.
     *
     * @param  list<array{titre: string, largeur?: float|null, align?: string}>  $colonnes
     * @param  list<list<string|array{0: string, 1?: string|null}|null>>  $lignes
     */
    public function tableau(array $colonnes, array $lignes, ?array $total = null, string $vide = 'Aucune ligne.'): void
    {
        $fixe = array_sum(array_map(fn ($c) => $c['largeur'] ?? 0, $colonnes));
        $souples = count(array_filter($colonnes, fn ($c) => ($c['largeur'] ?? null) === null));
        $reste = max(10, $this->largeurUtile() - $fixe);
        $largeurs = array_map(fn ($c) => $c['largeur'] ?? $reste / max(1, $souples), $colonnes);
        $taille = 8;
        $tailleDetail = 6.8;
        $marge = 1.4;
        $hauteurMax = $this->bas() - self::HAUT_CONTENU - 8;

        $enTetes = function () use ($colonnes, $largeurs, $marge): void {
            $h = 0;
            $titres = [];
            foreach ($colonnes as $i => $c) {
                $titres[$i] = $this->pdf->couper($c['titre'], $largeurs[$i] - 2 * $marge, 7.5, true);
                $h = max($h, count($titres[$i]) * Pdf::interligne(7.5) + 2 * $marge);
            }
            $x = self::MARGE;
            foreach ($colonnes as $i => $c) {
                $this->pdf->rectangle($x, $this->y, $largeurs[$i], $h, 0.88, true, 0.2);
                foreach ($titres[$i] as $k => $t) {
                    $this->pdf->texte($x + $marge, $this->y + $marge + $k * Pdf::interligne(7.5), $t, 7.5, true,
                        $c['align'] ?? 'G', $largeurs[$i] - 2 * $marge);
                }
                $x += $largeurs[$i];
            }
            $this->y += $h;
        };

        $this->assurer(20);
        $enTetes();
        if ($lignes === [] && $total === null) {
            $this->pdf->rectangle(self::MARGE, $this->y, $this->largeurUtile(), 7, null, true, 0.2);
            $this->pdf->texte(self::MARGE + 2, $this->y + 1.8, $vide, 8, false, 'G', null, 0.4);
            $this->y += 9;

            return;
        }
        if ($total !== null) {
            $cellules = array_fill(0, count($colonnes), '');
            foreach ($total[1] as $i => $v) {
                $cellules[$i] = $v;
            }
            $premiere = $total[1] === [] ? count($colonnes) : min(array_keys($total[1]));
            $cellules[0] = $total[0];
            $lignes[] = ['__total' => true, 'fusion' => max(1, $premiere), ...$cellules];
        }

        foreach ($lignes as $n => $ligne) {
            $estTotal = isset($ligne['__total']);
            $fusion = $estTotal ? $ligne['fusion'] : 1;
            unset($ligne['__total'], $ligne['fusion']);
            $ligne = array_values($ligne);
            // Mise en forme de chaque cellule (largeur fusionnée pour le libellé du total)
            $blocs = [];
            $h = 0;
            foreach ($colonnes as $i => $c) {
                if ($estTotal && $i > 0 && $i < $fusion) {
                    continue;
                }
                $largeur = $estTotal && $i === 0 ? array_sum(array_slice($largeurs, 0, $fusion)) : $largeurs[$i];
                $cellule = $ligne[$i] ?? '';
                [$texte, $detail] = is_array($cellule) ? [$cellule[0] ?? '', $cellule[1] ?? null] : [(string) $cellule, null];
                $principal = $this->pdf->couper($texte, $largeur - 2 * $marge, $taille, $estTotal);
                $petit = $detail !== null && trim($detail) !== '' ? $this->pdf->couper($detail, $largeur - 2 * $marge, $tailleDetail) : [];
                $hauteur = count($principal) * Pdf::interligne($taille) + count($petit) * Pdf::interligne($tailleDetail) + 2 * $marge;
                if ($hauteur > $hauteurMax) {
                    // Cellule démesurée (des centaines de numéros de série) : on tronque plutôt que de déborder de la page
                    $garder = max(1, (int) floor(($hauteurMax - count($principal) * Pdf::interligne($taille)) / Pdf::interligne($tailleDetail)) - 1);
                    $petit = [...array_slice($petit, 0, $garder), '… (liste complète dans l\'application)'];
                    $hauteur = $hauteurMax;
                }
                $blocs[$i] = [$largeur, $principal, $petit, $estTotal && $i === 0 ? 'D' : ($c['align'] ?? 'G')];
                $h = max($h, $hauteur);
            }
            if ($this->assurer($h)) {
                $enTetes();
            }
            $x = self::MARGE;
            foreach ($blocs as $i => [$largeur, $principal, $petit, $align]) {
                $this->pdf->rectangle($x, $this->y, $largeur, $h, $estTotal ? 0.94 : null, true, 0.2);
                $yy = $this->y + $marge;
                foreach ($principal as $t) {
                    $this->pdf->texte($x + $marge, $yy, $t, $taille, $estTotal, $align, $largeur - 2 * $marge);
                    $yy += Pdf::interligne($taille);
                }
                foreach ($petit as $t) {
                    $this->pdf->texte($x + $marge, $yy, $t, $tailleDetail, false, 'G', $largeur - 2 * $marge, 0.3);
                    $yy += Pdf::interligne($tailleDetail);
                }
                $x += $largeur;
            }
            $this->y += $h;
        }
        $this->y += 3;
    }

    /** Texte libre (observations, commentaire, conditions), précédé d'un libellé. */
    public function paragraphe(string $libelle, ?string $texte, float $taille = 8.5): void
    {
        if ($texte === null || trim($texte) === '') {
            return;
        }
        $lignes = $this->pdf->couper($texte, $this->largeurUtile() - 2, $taille);
        $this->assurer(5 + min(3, count($lignes)) * Pdf::interligne($taille));
        $this->pdf->texte(self::MARGE, $this->y, $libelle, 8, true, 'G', null, 0.3);
        $this->y += 4.2;
        foreach ($lignes as $ligne) {
            $this->assurer(Pdf::interligne($taille));
            $this->pdf->texte(self::MARGE, $this->y, $ligne, $taille);
            $this->y += Pdf::interligne($taille);
        }
        $this->y += 2.5;
    }

    /** Cadre vide pour écrire à la main (observations à la livraison, réserves…). */
    public function zoneLibre(string $libelle, float $hauteur = 18): void
    {
        $this->assurer($hauteur + 2);
        $this->pdf->rectangle(self::MARGE, $this->y, $this->largeurUtile(), $hauteur, null, true, 0.25);
        $this->pdf->texte(self::MARGE + 2, $this->y + 1.5, $libelle, 7.5, true, 'G', null, 0.3);
        $this->y += $hauteur + 3;
    }

    /**
     * Zones de signature côte à côte. Libellé : « Magasinier » ou [« Magasinier », « Nom déjà connu »].
     *
     * @param  list<string|array{0: string, 1?: string|null}>  $zones
     */
    public function signatures(array $zones): void
    {
        $n = max(1, count($zones));
        $ecart = 4;
        $largeur = ($this->largeurUtile() - ($n - 1) * $ecart) / $n;
        $hauteur = 27;
        $this->assurer($hauteur + 4);
        $this->y += 2;
        foreach ($zones as $i => $zone) {
            [$libelle, $nom] = is_array($zone) ? [$zone[0], $zone[1] ?? null] : [$zone, null];
            $x = self::MARGE + $i * ($largeur + $ecart);
            $this->pdf->rectangle($x, $this->y, $largeur, $hauteur, null, true, 0.25);
            $this->pdf->texte($x + 2, $this->y + 1.5, $libelle, 8, true, 'G', $largeur - 4);
            $this->pdf->texte($x + 2, $this->y + 5.3, $nom !== null && $nom !== '' ? $nom : 'Nom :', 7.5, false, 'G', $largeur - 4,
                $nom ? 0 : 0.45);
            $this->pdf->texte($x + 2, $this->y + $hauteur - 4.5, 'Date et signature', 6.8, false, 'G', $largeur - 4, 0.45);
        }
        $this->y += $hauteur + 3;
    }

    /** Le PDF terminé : pieds de page (avec le nombre total de pages) et filigrane sur chaque page. */
    public function rendu(): string
    {
        $total = $this->pdf->nombrePages();
        $l = $this->largeurUtile();
        $y = $this->pdf->hauteur - self::MARGE - 4;
        for ($p = 1; $p <= $total; $p++) {
            $this->pdf->allerPage($p);
            if ($this->filigrane !== null && $this->filigrane !== '') {
                $this->pdf->filigrane($this->filigrane, mb_strlen($this->filigrane) > 9 ? 64 : 84);
            }
            $this->pdf->ligne(self::MARGE, $y - 1.5, self::MARGE + $l, $y - 1.5, 0.2, 0.5, $this->entete['couleur'] ?? null);
            $imprime = trim('Imprimé le '.$this->imprimeLe.($this->imprimePar !== '' ? ' par '.$this->imprimePar : ''));
            $this->pdf->texte(self::MARGE, $y, $imprime, 6.8, false, 'G', $l * 0.38, 0.35);
            $this->pdf->texte(self::MARGE + $l * 0.38, $y, $this->entete['pied'] ?? '', 6.8, false, 'C', $l * 0.44, 0.35);
            $this->pdf->texte(self::MARGE + $l * 0.82, $y, "Page {$p} / {$total}", 6.8, true, 'D', $l * 0.18, 0.2);
            if (($this->entete['pied_2'] ?? '') !== '') {
                $this->pdf->texte(self::MARGE, $y + 3.4, $this->entete['pied_2'], 6.3, false, 'C', $l, 0.4);
            }
        }

        return $this->pdf->rendu();
    }
}
