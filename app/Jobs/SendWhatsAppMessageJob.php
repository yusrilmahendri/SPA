<?php

namespace App\Jobs;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient as Recipient;
use App\Models\Setting;
use App\Services\Broadcast\Progress;
use App\Services\WhatsApp\LinkedDevicesWhatsAppProvider;
use App\Tenancy\Quota;
use App\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

class SendWhatsAppMessageJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $workspaceId;

    public function __construct(public int $id)
    {
        $this->workspaceId = Tenant::id();
    }

    public int $tries = 0;

    public function handle(WhatsAppProviderInterface $provider): void
    {
        Tenant::run($this->workspaceId, fn () => $this->processInWorkspace($provider));
    }

    private function processInWorkspace(WhatsAppProviderInterface $provider): void
    {
        $row = Recipient::findOrFail($this->id);
        $b = $row->broadcast;
        if (! $b || $b->trashed() || $row->external_id || $row->status !== 'pending' || $b->status !== 'processing') {
            return;
        }
        $a = $b->whatsappAccount;
        if (! $a || $a->trashed() || $a->disconnected_at || ! Setting::current()->enabled) {
            Broadcast::whereKey($b->id)->whereStatus('processing')->update(['status' => 'paused']);

            return;
        }
        $linked = $a->provider === 'linked';
        $authorized = DB::table('workspace_users')->join('users', 'users.id', '=', 'user_id')->whereWorkspaceId($a->workspace_id)->whereUserId($b->user_id)->whereEnabled(true)->wherePlatformBlocked(false)->whereNotNull('email_verified_at')->whereIn('role', $linked ? ['owner', 'admin'] : ['owner', 'admin', 'operator'])->exists();
        if (! $authorized || ($linked && (! Tenant::internal() || $a->owner_id !== $b->user_id))) {
            Broadcast::whereKey($b->id)->whereStatus('processing')->update(['status' => 'paused']);

            return;
        }
        if ($linked) {
            $provider = app(LinkedDevicesWhatsAppProvider::class);
            $a->mps = 1;
        } elseif ($a->provider !== 'meta' && ! ($a->provider === 'mock' && app()->runningUnitTests())) {
            Progress::record($row, ['status' => 'failed', 'error' => 'Provider tidak tersedia']);
            Progress::finish($b->id);

            return;
        }
        if ($a->coexistence) {
            $a->mps = min(20, $a->mps);
        }
        $key = 'wa:'.$a->phone_id;
        if (RateLimiter::tooManyAttempts($key, $a->mps)) {
            $this->release(1);

            return;
        }
        $claim = DB::transaction(function () use ($b, $row, $key, $a, $linked) {
            if (Broadcast::lockForUpdate()->find($b->id)?->status !== 'processing') {
                return false;
            }
            $m = Recipient::lockForUpdate()->find($row->id);
            if ($m->external_id || $m->status !== 'pending') {
                return false;
            }
            $c = $m->contact;
            $test = $b->config['test'] ?? false;
            $once = $linked && $test && isset($m->payload['consent_id']) && $c?->latestConsent?->id === $m->payload['consent_id'] && $c->latestConsent->status === 'used' && $c->latestConsent->consent;
            $reason = match (true) {
                ! $c || $c->phone !== $m->phone => 'Nomor kontak berubah atau dihapus',
                $test && (! $linked || config('sapa.tests')) && ! in_array($m->phone, config('sapa.tests'), true) => 'Nomor atau provider uji tidak diizinkan',
                ! $a->connected => 'Akun tidak terhubung',
                ! $linked && ($b->messageTemplate?->status !== 'APPROVED' || $b->messageTemplate->whatsapp_account_id !== $a->id) => 'Template tidak disetujui untuk akun ini',
                $once && $c->reason() === 'Tanpa izin' => null,
                default => $c->reason(),
            };
            if ($reason) {
                Progress::record($m, ['status' => 'skipped', 'error' => $reason]);

                return false;
            }
            if (RateLimiter::hit($key, 1) > $a->mps) {
                $this->release(1);

                return false;
            }
            if (! $m->attempts && ! Quota::charge()) {
                Broadcast::whereKey($b->id)->update(['status' => 'paused']);

                return false;
            }
            Progress::record($m, ['status' => 'processing', 'attempts' => $m->attempts + 1]);

            return true;
        });
        if (! $claim) {
            Progress::finish($b->id);

            return;
        }
        $row->refresh();
        try {
            $out = $provider->send($a, $row);
        } catch (\Throwable) {
            $out = ['status' => 'unknown', 'error' => 'Hasil permintaan tidak diketahui'];
        }
        $acks = $out['acks'] ?? [];
        unset($out['acks']);
        if (! ($out['retryable'] ?? false)) {
            $out['retryable'] = false;
        }
        $retry = ($out['retryable'] ?? false) && $row->attempts < 4;
        if ($retry) {
            $out['status'] = 'pending';
        }
        Progress::record($row, $out + ['error' => null]);
        if ($linked && $row->external_id) {
            $provider->reconcile($row, ['key' => $provider->key($row), 'id' => $row->external_id, 'acks' => $acks]);
        }
        if ($retry) {
            $this->release(5 * 2 ** ($row->attempts - 1));

            return;
        }
        Progress::finish($b->id);
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->workspaceId, fn () => $this->failInWorkspace($e));
    }

    private function failInWorkspace(?\Throwable $e): void
    {
        $row = Recipient::find($this->id);
        if ($row) {
            Progress::interrupted($this->id, 'Worker terhenti');
            Progress::finish($row->broadcast_id);
        }
    }
}
