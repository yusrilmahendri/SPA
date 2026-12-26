<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class WhatsappAccount extends Model
{
    use InWorkspace;
    use SoftDeletes;

    protected static function booted(): void
    {
        static::addGlobalScope('provider', fn ($q) => $q->where('provider', config('sapa.provider')));
        static::creating(function ($a) {
            $a->provider = config('sapa.provider');
        });
    }

    protected $table = 'whatsapp_accounts';

    protected $guarded = ['id'];

    protected $hidden = ['token', 'secret', 'verify', 'session_id', 'owner_id'];

    protected $casts = ['token' => 'encrypted', 'secret' => 'encrypted', 'verify' => 'encrypted', 'connected' => 'boolean', 'coexistence' => 'boolean', 'onboarded_at' => 'datetime', 'last_synced_at' => 'datetime', 'sync_requested_at' => 'datetime', 'disconnected_at' => 'datetime'];
}
