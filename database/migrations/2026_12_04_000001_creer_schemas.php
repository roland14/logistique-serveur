<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Un schéma PostgreSQL par module : les tables de chaque module sont rangées à part
 * (socle.utilisateurs, stock.mouvements…), à l'écart des tables de l'application bureau (schéma public).
 */
return new class extends Migration
{
    private const SCHEMAS = ['socle', 'catalogue', 'stock', 'demandes', 'achats', 'transport', 'parc', 'equipements', 'analyses'];

    public function up(): void
    {
        foreach (self::SCHEMAS as $schema) {
            DB::statement("create schema if not exists {$schema}");
        }
    }

    public function down(): void
    {
        // Volontairement vide : on ne supprime jamais un schéma automatiquement (il pourrait contenir des données).
    }
};
