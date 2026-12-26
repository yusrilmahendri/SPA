<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class Suppression extends Model
{
    use InWorkspace;

    protected $table = 'suppressions';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];
}
