<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    use InWorkspace;

    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean'];

    public static function current()
    {
        return self::first() ?? new self(['workspace' => 'Sapa', 'enabled' => true]);
    }
}
