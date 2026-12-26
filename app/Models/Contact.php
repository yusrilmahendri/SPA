<?php

namespace App\Models;

use App\Tenancy\InWorkspace;
use App\Tenancy\Quota;
use App\Tenancy\Tenant;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Contact extends Model
{
    use InWorkspace;

    protected $table = 'contacts';

    protected $guarded = ['id'];

    protected $hidden = [];

    protected $casts = ['synced_at' => 'datetime', 'removed_at' => 'datetime', 'consent' => 'boolean', 'consent_at' => 'datetime'];

    use HasFactory, SoftDeletes;

    public static function syncRows(array $rows): void
    {
        \DB::transaction(function () use ($rows) {
            Quota::lock();
            $known = self::withTrashed()->whereIn('phone', array_column($rows, 'phone'))->lockForUpdate()->count();
            if (count($rows) > $known) {
                Quota::check('contacts', count($rows) - $known);
            }
            self::upsert(array_map(fn ($row) => ['workspace_id' => Tenant::id()] + $row, $rows), ['workspace_id', 'phone'], ['synced_at']);
        });
    }

    public function groups()
    {
        return $this->belongsToMany(ContactGroup::class, 'contact_group_members');
    }

    public function fields()
    {
        return $this->hasMany(ContactCustomField::class);
    }

    public function suppression()
    {
        return $this->hasOne(Suppression::class, 'phone', 'phone');
    }

    public function scopeListed($query)
    {
        return $query->whereNull('contacts.removed_at')
            ->when(config('sapa.provider') !== 'mock', fn ($q) => $q->where('contacts.origin', '!=', 'mock'));
    }

    public function latestConsent()
    {
        return $this->hasOne(ContactConsent::class)->latestOfMany();
    }

    public function testAllowed(): bool
    {
        $permission = $this->latestConsent;

        return $this->reason() === null || ($this->reason() === 'Tanpa izin' && $permission?->status === 'test_once'
            && $permission->consent && $permission->consent_at && $permission->consent_at <= now()->toDateTimeString() && filled($permission->source));
    }

    public function broadcastPermissions(): array
    {
        $reason = $this->reason();
        $test = $this->testAllowed();
        $numbers = config('sapa.tests');

        return [
            'id' => $this->id,
            'phone' => $this->phone,
            'reason' => $reason,
            'can_record' => in_array($reason, ['Tanpa izin', 'Sumber izin belum dicatat', 'Waktu izin belum valid'], true),
            'can_record_test' => $reason === 'Tanpa izin' && ! $test,
            'test_once' => $reason !== null && $test,
            'test_allowed' => $test && (! $numbers || in_array($this->phone, $numbers, true)),
        ];
    }

    public function reason()
    {
        return match (true) {
            ! preg_match('/^\+[1-9]\d{6,14}$/D', $this->phone) => 'Nomor tidak valid',
            $this->removed_at !== null => 'Dihapus dari WhatsApp',
            $this->origin === 'mock' && config('sapa.provider') !== 'mock' => 'Hanya simulasi',

            $this->status === 'unsubscribe' || $this->suppression !== null => 'Unsubscribe',
            $this->status !== 'active' => 'Kontak tidak aktif',
            ! $this->consent => 'Tanpa izin',
            blank($this->source) => 'Sumber izin belum dicatat',
            ! $this->consent_at || $this->consent_at->isFuture() => 'Waktu izin belum valid',
            default => null
        };
    }
}
