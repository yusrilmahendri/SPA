<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessageAttachment extends Model
{
    protected $table = 'message_attachments';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];

    public function broadcast()
    {
        return $this->belongsTo(Broadcast::class, 'broadcast_id');
    }
}
