<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class MessageAttachment extends Model
{
    use InWorkspace;

    protected $table = 'message_attachments';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = [];

    public function broadcast()
    {
        return $this->belongsTo(Broadcast::class, 'broadcast_id');
    }
}
