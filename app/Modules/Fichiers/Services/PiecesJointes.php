<?php

namespace App\Modules\Fichiers\Services;

use App\Commun\Erreurs\ErreurMetier;
use App\Commun\Texte;
use App\Modules\Socle\Securite\Connecte;
use App\Modules\Socle\Services\Journal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Pièces jointes rattachées aux objets des modules (déclarés dans config/modules.php, « pieces_jointes ») :
 * qui voit l'objet voit et peut ajouter ses pièces jointes. Retirer une pièce jointe : son auteur, ou le droit
 * « fichiers.retirer ».
 */
class PiecesJointes
{
    public const TAILLE_MAX = 10 * 1024 * 1024;

    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic', 'xlsx', 'xls', 'csv', 'docx', 'doc', 'txt'];

    public const DISQUE = 'local';

    public function __construct(private readonly Journal $journal) {}

    /** Vérifie que l'objet existe et que l'utilisateur le voit. */
    public static function exigerVisible(Connecte $c, string $entite, string $entiteId): void
    {
        $def = config("modules.pieces_jointes.{$entite}") ?? throw ErreurMetier::regle('ENTITE_INCONNUE',
            "On ne peut pas joindre de fichier à « {$entite} ».");
        if (! Str::isUuid($entiteId)) {
            throw ErreurMetier::introuvable('Introuvable.');
        }
        $ligne = DB::table($def['table'])->where('id', $entiteId)
            ->select(DB::raw(($def['site'] ?? 'null').' as site_id'))->first();
        $visible = $ligne !== null && ($def['site'] === null
            ? $c->droits()->a($def['permission'])
            : ($ligne->site_id !== null && $c->droits()->aSurSite($def['permission'], $ligne->site_id)));
        if (! $visible) {
            throw ErreurMetier::introuvable('Introuvable dans votre périmètre.');
        }
    }

    public function ajouter(Connecte $c, string $entite, string $entiteId, UploadedFile $fichier, ?string $description): string
    {
        $entiteId = strtolower($entiteId);
        self::exigerVisible($c, $entite, $entiteId);
        $extension = strtolower($fichier->getClientOriginalExtension());
        if (! in_array($extension, self::EXTENSIONS, true)) {
            throw ErreurMetier::regle('FICHIER_NON_AUTORISE', 'Type de fichier non accepté. Formats permis : '.implode(', ', self::EXTENSIONS).'.');
        }
        if ($fichier->getSize() > self::TAILLE_MAX) {
            throw ErreurMetier::regle('FICHIER_TROP_GROS', 'Le fichier dépasse 10 Mo.');
        }
        $id = (string) Str::uuid();
        $chemin = 'pieces-jointes/'.now()->format('Y/m')."/{$id}.{$extension}";
        Storage::disk(self::DISQUE)->putFileAs(dirname($chemin), $fichier, basename($chemin));
        try {
            DB::transaction(function () use ($c, $entite, $entiteId, $fichier, $description, $id, $chemin) {
                DB::table('socle.fichiers')->insert([
                    'id' => $id, 'entite' => $entite, 'entite_id' => $entiteId,
                    'nom_original' => mb_substr($fichier->getClientOriginalName(), 0, 200), 'type_mime' => $fichier->getMimeType(),
                    'taille' => $fichier->getSize(), 'empreinte' => hash_file('sha256', $fichier->getRealPath()), 'chemin' => $chemin,
                    'description' => Texte::nettoyer($description), 'ajoute_par' => $c->id(),
                ]);
                $this->journal->ecrire($c->id(), 'PIECE_JOINTE', $entite, $entiteId,
                    apres: ['fichier' => $id, 'nom' => $fichier->getClientOriginalName()]);
            });
        } catch (\Throwable $e) {
            Storage::disk(self::DISQUE)->delete($chemin);            // pas de fichier orphelin si l'enregistrement échoue

            throw $e;
        }

        return $id;
    }

    public function lister(Connecte $c, string $entite, string $entiteId, bool $avecRetires): array
    {
        $entiteId = strtolower($entiteId);
        self::exigerVisible($c, $entite, $entiteId);

        return DB::table('socle.fichiers as f')->join('socle.utilisateurs as u', 'u.id', '=', 'f.ajoute_par')
            ->where('f.entite', $entite)->where('f.entite_id', $entiteId)->when(! $avecRetires, fn ($q) => $q->where('f.retire', false))
            ->orderBy('f.cree_le')->get(['f.*', 'u.nom_complet as auteur'])->map(fn ($f) => self::sortie($f))->all();
    }

    public static function sortie(object $f): array
    {
        return [
            'id' => $f->id, 'entite' => $f->entite, 'entite_id' => $f->entite_id, 'nom' => $f->nom_original, 'type_mime' => $f->type_mime,
            'taille' => (int) $f->taille, 'empreinte' => $f->empreinte, 'description' => $f->description, 'ajoute_par' => $f->auteur ?? null,
            'ajoute_le' => Carbon::parse($f->cree_le)->toIso8601String(), 'retire' => (bool) $f->retire, 'motif_retrait' => $f->motif_retrait,
        ];
    }

    private static function fichier(Connecte $c, string $id): object
    {
        $f = Str::isUuid($id) ? DB::table('socle.fichiers')->where('id', $id)->first() : null;
        if ($f === null) {
            throw ErreurMetier::introuvable('Pièce jointe introuvable.');
        }
        self::exigerVisible($c, $f->entite, $f->entite_id);

        return $f;
    }

    public function telecharger(Connecte $c, string $id): StreamedResponse
    {
        $f = self::fichier($c, $id);
        if ($f->retire) {
            throw ErreurMetier::regle('FICHIER_RETIRE', 'Cette pièce jointe a été retirée.');
        }
        if (! Storage::disk(self::DISQUE)->exists($f->chemin)) {
            throw ErreurMetier::introuvable('Le fichier n\'est plus sur le serveur.');
        }

        return Storage::disk(self::DISQUE)->download($f->chemin, $f->nom_original, ['Content-Type' => $f->type_mime ?? 'application/octet-stream']);
    }

    public function retirer(Connecte $c, string $id, string $motif): array
    {
        $f = self::fichier($c, $id);
        if ($f->ajoute_par !== $c->id() && ! $c->droits()->a('fichiers.retirer')) {
            throw ErreurMetier::interdit('Seul l\'auteur d\'une pièce jointe (ou un responsable) peut la retirer.', 'RETRAIT_INTERDIT');
        }
        if ($f->retire) {
            throw ErreurMetier::regle('DEJA_RETIRE', 'Cette pièce jointe est déjà retirée.');
        }
        DB::transaction(function () use ($c, $f, $motif) {
            DB::table('socle.fichiers')->where('id', $f->id)->update(['retire' => true, 'motif_retrait' => $motif, 'retire_par' => $c->id()]);
            $this->journal->ecrire($c->id(), 'RETRAIT_PIECE_JOINTE', $f->entite, $f->entite_id, apres: ['fichier' => $f->id, 'motif' => $motif]);
        });

        return self::sortie(DB::table('socle.fichiers as f')->join('socle.utilisateurs as u', 'u.id', '=', 'f.ajoute_par')
            ->where('f.id', $f->id)->first(['f.*', 'u.nom_complet as auteur']));
    }
}
