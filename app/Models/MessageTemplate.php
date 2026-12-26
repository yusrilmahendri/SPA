<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class MessageTemplate extends Model
{
    use InWorkspace;

    protected $table = 'message_templates';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['components' => 'array'];

    public function whatsappAccount()
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id');
    }
}
