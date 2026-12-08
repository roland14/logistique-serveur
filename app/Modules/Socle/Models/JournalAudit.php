<?php

namespace App\Modules\Socle\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Trace d'une action sensible. Jamais modifiée ni effacée. */
class JournalAudit extends Model
{
    protected $table = 'socle.journal_audit';

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = [
        'horodatage' => 'datetime',
        'avant' => 'array',
        'apres' => 'array',
    ];

    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }
}
