<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Broadcast extends Model
{
    use InWorkspace;
    use SoftDeletes;

    public const FINISHED = ['completed', 'completed_with_errors', 'failed', 'cancelled'];

    public const REMOVABLE = ['draft', ...self::FINISHED];

    public function deletionBlock(): ?string
    {
        return match (true) {
            $this->status === 'scheduled' => 'Batalkan jadwal terlebih dahulu.',
            ! in_array($this->status, self::REMOVABLE, true) => 'Batalkan atau tunggu hingga pengiriman selesai.',
            $this->sending_exists ?? $this->sending()->exists() => 'Tunggu hingga pesan yang sedang diproses selesai.',
            default => null,
        };
    }

    public function sending()
    {
        return $this->recipients()->where('status', 'processing');
    }

    protected $table = 'broadcasts';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['config' => 'array', 'scheduled_at' => 'datetime', 'started_at' => 'datetime', 'finished_at' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function whatsappAccount()
    {
        return $this->belongsTo(WhatsappAccount::class, 'whatsapp_account_id')->withoutGlobalScope('provider')->withTrashed();
    }

    public function messageTemplate()
    {
        return $this->belongsTo(MessageTemplate::class, 'message_template_id');
    }

    public function recipients()
    {
        return $this->hasMany(BroadcastRecipient::class);
    }

    public function scopeVisible($q)
    {
        return $q->when(! auth()->user()->admin(), fn ($q) => $q->whereUserId(auth()->id()));
    }
}
