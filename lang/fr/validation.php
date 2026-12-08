<?php

/*
| Messages de validation en français (APP_LOCALE=fr).
*/
return [
    'accepted' => 'Le champ :attribute doit être accepté.',
    'after_or_equal' => 'Le champ :attribute doit être une date postérieure ou égale au :date.',
    'array' => 'Le champ :attribute doit être une liste.',
    'before_or_equal' => 'Le champ :attribute doit être une date antérieure ou égale au :date.',
    'boolean' => 'Le champ :attribute doit être vrai ou faux.',
    'date' => "Le champ :attribute n'est pas une date valide.",
    'date_format' => 'Le champ :attribute doit respecter le format :format.',
    'decimal' => 'Le champ :attribute doit avoir :decimal décimales.',
    'distinct' => 'Le champ :attribute contient une valeur en double.',
    'email' => 'Le champ :attribute doit être une adresse e-mail valide.',
    'exists' => 'La valeur choisie pour :attribute est introuvable.',
    'in' => "La valeur du champ :attribute n'est pas permise.",
    'integer' => 'Le champ :attribute doit être un nombre entier.',
    'max' => [
        'array' => 'Le champ :attribute ne peut pas contenir plus de :max éléments.',
        'numeric' => 'Le champ :attribute ne peut pas dépasser :max.',
        'string' => 'Le champ :attribute ne peut pas dépasser :max caractères.',
    ],
    'min' => [
        'array' => 'Le champ :attribute doit contenir au moins :min élément(s).',
        'numeric' => 'Le champ :attribute doit être au moins :min.',
        'string' => 'Le champ :attribute doit contenir au moins :min caractères.',
    ],
    'numeric' => 'Le champ :attribute doit être un nombre.',
    'present' => 'Le champ :attribute doit être présent.',
    'prohibited' => "Le champ :attribute n'est pas autorisé.",
    'prohibited_if' => "Le champ :attribute n'est pas autorisé quand :other vaut :value.",
    'regex' => "Le format du champ :attribute n'est pas valide.",
    'required' => 'Le champ :attribute est obligatoire.',
    'required_if' => 'Le champ :attribute est obligatoire quand :other vaut :value.',
    'required_with' => 'Le champ :attribute est obligatoire quand :values est présent.',
    'string' => 'Le champ :attribute doit être un texte.',
    'uuid' => 'Le champ :attribute doit être un identifiant valide.',
    'gt' => ['numeric' => 'Le champ :attribute doit être supérieur à :value.'],
    'gte' => ['numeric' => 'Le champ :attribute doit être supérieur ou égal à :value.'],

    'attributes' => [
        'identifiant' => 'identifiant',
        'nom_complet' => 'nom complet',
        'mot_de_passe' => 'mot de passe',
        'date_debut' => 'date de début',
        'date_fin' => 'date de fin',
        'site_ids' => 'sites',
        'role_id' => 'rôle',
    ],
];
