<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class ActivityLog extends Model
{
    use InWorkspace;

    protected $table = 'activity_logs';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];
}
