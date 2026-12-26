<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class WebhookEvent extends Model
{
    use InWorkspace;

    protected $table = 'webhook_events';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['payload' => 'encrypted:array', 'processed_at' => 'datetime'];

    public function whatsappAccount()
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }
}
