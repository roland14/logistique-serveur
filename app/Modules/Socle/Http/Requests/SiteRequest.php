<?php

namespace App\Modules\Socle\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class SiteRequest extends FormRequest
{
    public function rules(): array
    {
        $creation = $this->isMethod('post');
        $requis = $creation ? 'required' : 'sometimes';

        return [
            'code' => $creation ? ['nullable', 'string', 'max:20'] : ['prohibited'],          // vide : proposé à partir du nom
            'nom' => [$requis, 'string', 'max:120'],
            'type_site' => ['sometimes', 'string', function (string $champ, mixed $v, \Closure $echec) {
                if ($v !== null && ! DB::table('socle.types_site')->where('code', $v)->exists()) {
                    $echec('Type de site inconnu.');
                }
            }],              // liste gérée à l'écran
            'localite_id' => ['sometimes', 'nullable', 'uuid', function (string $champ, mixed $v, \Closure $echec) {
                if ($v !== null && ! DB::table('socle.localites')->where('id', $v)->exists()) {
                    $echec('Localité inconnue.');
                }
            }],
            'localite' => ['sometimes', 'nullable', 'string', 'max:80'],
            'adresse' => ['sometimes', 'nullable', 'string', 'max:250'],
            'telephone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'actif' => ['sometimes', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return ['code.prohibited' => "Le code d'un site ne se modifie pas (il figure sur les bons déjà émis)."];
    }
}
