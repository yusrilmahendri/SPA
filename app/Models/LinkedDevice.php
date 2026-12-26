<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use App\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

// Separate query scope keeps linked devices out of the Cloud API sender pool.
class LinkedDevice extends Model
{
    use InWorkspace;
    use SoftDeletes;

    protected $table = 'whatsapp_accounts';

    protected $guarded = ['id'];

    protected $visible = ['id', 'name', 'phone', 'connection_status', 'connected_at', 'disconnected_at', 'last_activity_at'];

    protected $casts = ['token' => 'encrypted', 'secret' => 'encrypted', 'verify' => 'encrypted', 'connected' => 'boolean', 'connected_at' => 'datetime', 'disconnected_at' => 'datetime', 'last_activity_at' => 'datetime'];

    protected static function booted(): void
    {
        static::addGlobalScope('linked', fn ($q) => $q->whereRaw(Tenant::internal() ? '1=1' : '1=0')->where('provider', 'linked')->where('owner_id', auth()->id()));
    }
}
