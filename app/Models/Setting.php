<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Setting extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected $casts = ['enabled' => 'boolean'];

    public static function current()
    {
        return self::find(1) ?? new self(['workspace' => 'Sapa', 'enabled' => true]);
    }
}
