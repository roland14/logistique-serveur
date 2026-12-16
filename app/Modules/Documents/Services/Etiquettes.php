<?php

namespace App\Modules\Documents\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Pdf\Format;
use App\Commun\Pdf\Pdf;
use App\Modules\Catalogue\Services\Conditionnements;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Stock\Services\Consultation;
use App\Modules\Stock\Services\Quantites;
use Illuminate\Support\Facades\DB;

/**
 * Étiquettes à code-barres (Code 128) sur planches A4 autocollantes (3 × 8 par défaut, réglable dans config/documents.php).
 *
 * - articles : code-barres = référence de l'article ;
 * - conditionnements (cartons…) : code-barres du carton, ou « RÉFÉRENCE*CODE » ;
 * - emplacements : code-barres = « SITE/EMPLACEMENT » (ex. BZV/A-01-02) ;
 * - matériel d'un bon d'entrée : une étiquette par numéro de série (code-barres = numéro de série),
 *   ou par ligne (référence, lot et péremption) pour les autres articles.
 *
 * Option (Paramétrage → Documents) : un code QR sur les étiquettes d'articles et de cartons, qui ouvre la fiche de l'article
 * avec l'appareil photo d'un téléphone (et dans l'application).
 *
 * $decalage : nombre d'étiquettes déjà utilisées en haut de la planche (on commence plus loin, pour finir une planche entamée).
 */
class Etiquettes
{
    public function __construct(private readonly Consultation $consultation, private readonly ReglagesDocuments $reglages) {}

    /** Adresse de la fiche article pour le code QR de l'étiquette, si l'option est activée. */
    private function qrArticle(string $articleId): ?string
    {
        return $this->reglages->etiquettesAvecQr() ? $this->reglages->lien("/articles/{$articleId}") : null;
    }

    /** @return array{nom: string, contenu: string} */
    public function articles(Connecte $c, array $articleIds, int $copies = 1, int $decalage = 0, bool $cadre = false): array
    {
        $articles = DB::table('catalogue.articles as a')->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->whereIn('a.id', array_unique($articleIds))->orderBy('a.reference')
            ->get(['a.id', 'a.reference', 'a.designation', 'a.marque', 'a.modele', 'u.code as unite']);
        if ($articles->count() !== count(array_unique($articleIds))) {
            throw ErreurMetier::introuvable('Article introuvable.');
        }
        $etiquettes = [];
        foreach ($articles as $a) {
            for ($i = 0; $i < $copies; $i++) {
                $etiquettes[] = ['code' => $a->reference, 'titre' => $a->designation, 'texte' => $a->reference,
                    'bas' => trim(implode(' ', array_filter([$a->marque, $a->modele]))), 'droite' => "Unité : {$a->unite}",
                    'qr' => $this->qrArticle($a->id)];
            }
        }

        return ['nom' => 'etiquettes-articles.pdf', 'contenu' => $this->planches($etiquettes, $decalage, $cadre)];
    }

    /** Étiquettes de cartons (et autres conditionnements) : le code-barres donne l'article et le contenu en une lecture. */
    public function conditionnements(Connecte $c, array $ids, int $copies = 1, int $decalage = 0, bool $cadre = false): array
    {
        $liste = DB::table('catalogue.conditionnements as k')->join('catalogue.articles as a', 'a.id', '=', 'k.article_id')
            ->join('catalogue.unites as u', 'u.id', '=', 'a.unite_id')
            ->whereIn('k.id', array_unique($ids))->orderBy('a.reference')->orderBy('k.code')
            ->get(['k.*', 'a.reference', 'a.designation', 'u.code as unite']);
        if ($liste->count() !== count(array_unique($ids))) {
            throw ErreurMetier::introuvable('Conditionnement introuvable.');
        }
        $etiquettes = [];
        foreach ($liste as $k) {
            $texte = $k->code.' de '.Quantites::texte(Quantites::milliemes($k->quantite)).' '.$k->unite;
            for ($i = 0; $i < $copies; $i++) {
                $etiquettes[] = ['code' => Conditionnements::codeEtiquette($k, $k->reference), 'titre' => $k->designation, 'texte' => $texte,
                    'bas' => $k->reference, 'droite' => $k->libelle ?? '', 'qr' => $this->qrArticle($k->article_id)];
            }
        }

        return ['nom' => 'etiquettes-conditionnements.pdf', 'contenu' => $this->planches($etiquettes, $decalage, $cadre)];
    }

    /** @return array{nom: string, contenu: string} */
    public function emplacements(Connecte $c, string $siteId, ?array $emplacementIds = null, int $decalage = 0, bool $cadre = false): array
    {
        $site = DB::table('socle.sites')->where('id', $siteId)->first(['id', 'code', 'nom']);
        if ($site === null || ! $c->droits()->aSurSite('stock.consulter', $siteId)) {
            throw ErreurMetier::introuvable('Site introuvable.');
        }
        $q = DB::table('stock.emplacements')->where('site_id', $siteId)->orderBy('ordre_prelevement')->orderBy('code');
        if ($emplacementIds === null) {
            $q->where('actif', true);
        } else {
            $q->whereIn('id', array_unique($emplacementIds));
        }
        $liste = $q->get(['code', 'libelle', 'type_emplacement']);
        if ($emplacementIds !== null && $liste->count() !== count(array_unique($emplacementIds))) {
            throw ErreurMetier::introuvable('Emplacement introuvable sur ce site.');
        }
        $etiquettes = $liste->map(fn ($e) => ['code' => "{$site->code}/{$e->code}", 'grand' => $e->code,
            'titre' => $e->libelle ?? '', 'texte' => "{$site->code}/{$e->code}",
            'bas' => $site->nom, 'droite' => $e->type_emplacement === 'STOCKAGE' ? '' : ucfirst(mb_strtolower($e->type_emplacement))])->all();

        return ['nom' => "etiquettes-emplacements-{$site->code}.pdf", 'contenu' => $this->planches($etiquettes, $decalage, $cadre)];
    }

    /** @return array{nom: string, contenu: string} */
    public function bon(Connecte $c, string $pieceId, int $copies = 1, int $decalage = 0, bool $cadre = false): array
    {
        $b = $this->consultation->bon($c, $pieceId);
        $etiquettes = [];
        foreach ($b['lignes'] as $l) {
            if ($l['sens'] < 0) {
                continue;                                    // on n'étiquette que ce qui entre
            }
            $lot = $l['lot'] ? 'Lot '.$l['lot'].($l['date_peremption'] ? ' — pér. '.Format::date($l['date_peremption']) : '') : '';
            if ($l['series'] !== []) {
                foreach ($l['series'] as $serie) {
                    $etiquettes[] = ['code' => $serie, 'titre' => $l['designation'], 'texte' => "N° de série : {$serie}",
                        'bas' => $l['reference'], 'droite' => $b['numero']];
                }
                continue;
            }
            for ($i = 0; $i < $copies; $i++) {
                $etiquettes[] = ['code' => $l['reference'], 'titre' => $l['designation'], 'texte' => $l['reference'],
                    'bas' => $lot, 'droite' => $b['numero']];
            }
        }

        return ['nom' => "etiquettes-{$b['numero']}.pdf", 'contenu' => $this->planches($etiquettes, $decalage, $cadre)];
    }

    // ------------------------------------------------------------------ mise en planche

    /** @param  list<array{code: string, titre: string, texte: string, bas?: string, droite?: string, grand?: string}>  $etiquettes */
    private function planches(array $etiquettes, int $decalage, bool $cadre): string
    {
        $g = config('documents.etiquettes');
        $parPlanche = $g['colonnes'] * $g['lignes'];
        $decalage %= $parPlanche;
        if ($etiquettes === []) {
            throw ErreurMetier::regle('AUCUNE_ETIQUETTE', 'Rien à étiqueter.');
        }
        if (count($etiquettes) > $g['maximum']) {
            throw ErreurMetier::regle('TROP_D_ETIQUETTES', "Au plus {$g['maximum']} étiquettes à la fois (demandé : ".count($etiquettes).').',
                ['maximum' => $g['maximum'], 'demande' => count($etiquettes)]);
        }
        $pdf = new Pdf('P', 'Étiquettes');
        foreach ($etiquettes as $n => $e) {
            $position = ($n + $decalage) % $parPlanche;
            if ($n === 0 || $position === 0) {
                $pdf->nouvellePage();
            }
            $x = $g['marge_gauche'] + ($position % $g['colonnes']) * ($g['largeur'] + $g['ecart_horizontal']);
            $y = $g['marge_haut'] + intdiv($position, $g['colonnes']) * ($g['hauteur'] + $g['ecart_vertical']);
            $this->etiquette($pdf, $x, $y, $g['largeur'], $g['hauteur'], $e, $cadre);
        }

        return $pdf->rendu();
    }

    private function etiquette(Pdf $pdf, float $x, float $y, float $l, float $h, array $e, bool $cadre): void
    {
        if ($cadre) {
            $pdf->rectangle($x, $y, $l, $h, null, true, 0.1);
        }
        $m = 3.0;
        // Code QR à gauche (option) : le reste de l'étiquette se décale à droite
        if (($e['qr'] ?? null) !== null) {
            $cote = min($h - 2 * $m, $l * 0.36);
            if ($pdf->qr($x + $m, $y + ($h - $cote) / 2, $cote, $e['qr'])) {
                $x += $cote + 2;
                $l -= $cote + 2;
            }
        }
        $utile = $l - 2 * $m;
        $yy = $y + $m;
        if (($e['grand'] ?? '') !== '') {
            $pdf->texte($x + $m, $yy, $e['grand'], 15, true, 'C', $utile);
            $yy += 6.5;
            $pdf->texte($x + $m, $yy, $e['titre'], 7, false, 'C', $utile, 0.3);
            $yy += 3.4;
        } else {
            foreach (array_slice($pdf->couper($e['titre'], $utile, 7.5, true), 0, 2) as $ligne) {
                $pdf->texte($x + $m, $yy, $ligne, 7.5, true, 'G', $utile);
                $yy += Pdf::interligne(7.5);
            }
            $yy = max($yy, $y + $m + 2 * Pdf::interligne(7.5)) + 0.6;
        }
        $hauteurCode = max(6, $y + $h - $m - 8.5 - $yy);
        if (! $pdf->codeBarres($x + $m - 1, $yy, $utile + 2, $hauteurCode, $e['code'])) {
            $pdf->texte($x + $m, $yy + $hauteurCode / 2 - 2, '(code-barres impossible : caractères spéciaux)', 6.5, false, 'C', $utile, 0.4);
        }
        $yy += $hauteurCode + 0.6;
        $pdf->texte($x + $m, $yy, $e['texte'], 8.5, true, 'C', $utile);
        $yy += Pdf::interligne(8.5);
        $droite = $e['droite'] ?? '';
        $largeurDroite = $droite === '' ? 0 : min($utile * 0.5, $pdf->largeurTexte($droite, 6.5) + 1);
        $pdf->texte($x + $m, $yy, $e['bas'] ?? '', 6.5, false, 'G', $utile - $largeurDroite - 1, 0.3);
        $pdf->texte($x + $m + $utile - $largeurDroite, $yy, $droite, 6.5, false, 'D', $largeurDroite, 0.3);
    }
}
