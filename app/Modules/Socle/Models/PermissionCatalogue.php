<?php

namespace App\Modules\Socle\Models;

use Illuminate\Database\Eloquent\Model;

/** Permission déclarée par un module, recopiée en base pour être cochée dans les rôles. */
class PermissionCatalogue extends Model
{
    protected $table = 'socle.permissions';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['par_site' => 'boolean'];
}
