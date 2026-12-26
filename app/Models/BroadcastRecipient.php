<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;

class BroadcastRecipient extends Model
{
    use InWorkspace;

    protected $table = 'broadcast_recipients';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['payload' => 'array', 'retryable' => 'boolean', 'sent_at' => 'datetime'];

    public function canArchive(): bool
    {
        return ! $this->archived_at && ! in_array($this->status, ['pending', 'processing'], true)
            && in_array($this->broadcast?->status, Broadcast::FINISHED, true);
    }

    public function logs()
    {
        return $this->hasMany(MessageLog::class, 'broadcast_recipient_id');
    }

    public function broadcast()
    {
        return $this->belongsTo(Broadcast::class, 'broadcast_id')->withTrashed();
    }

    public function contact()
    {
        return $this->belongsTo(Contact::class, 'contact_id');
    }
}
