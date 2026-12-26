<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class MessageLog extends Model
{
    use InWorkspace;

    protected $table = 'message_logs';

    protected $guarded = ['id'];

    protected $hidden = ['provider_response'];

    protected $casts = ['provider_response' => 'encrypted:array'];

    public function broadcastRecipient()
    {
        return $this->belongsTo(BroadcastRecipient::class, 'broadcast_recipient_id');
    }
}
