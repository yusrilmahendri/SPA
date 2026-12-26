<?php

namespace App\Jobs;

use App\Models\WhatsappAccount;
use App\Services\WhatsApp\MetaWhatsAppProvider;
use App\Services\WhatsApp\MockWhatsAppProvider;
use App\Tenancy\Tenant;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SyncWhatsAppContacts implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 55;

    public int $workspaceId;

    public function __construct(public int $accountId)
    {
        $this->workspaceId = Tenant::id();
    }

    public function handle(): void
    {
        Tenant::run($this->workspaceId, fn () => $this->processInWorkspace());
    }

    private function processInWorkspace(): void
    {
        $q = WhatsappAccount::whereKey($this->accountId)->where('connected', true)->whereNull('disconnected_at');
        if (! (clone $q)->where('sync_status', 'queued')->update(['sync_status' => 'requesting', 'sync_requested_at' => now()])) {
            return;
        }
        $a = $q->first();
        if (! $a) {
            return;
        }
        if ($a->provider === 'mock') {
            app(MockWhatsAppProvider::class)->simulateContacts($a);

            return;
        }
        if (! $a->coexistence || ! $a->onboarded_at || $a->onboarded_at->lte(now()->subDay())) {
            $this->error('Jendela sinkronisasi awal sudah berakhir.');

            return;
        }
        try {
            $id = app(MetaWhatsAppProvider::class)->requestContacts($a);
            (clone $q)->update(['sync_request_id' => $id]);
            $q->where('sync_status', 'requesting')->update(['sync_status' => 'waiting']);
        } catch (\Throwable) {
            $this->error('Permintaan tidak terkonfirmasi. Periksa izin dan status sinkronisasi di Meta.');
        }
    }

    public function failed(?\Throwable $e): void
    {
        Tenant::run($this->workspaceId, fn () => $this->failInWorkspace($e));
    }

    private function failInWorkspace(?\Throwable $e): void
    {
        $this->error('Worker sinkronisasi gagal. Periksa antrean.');
    }

    private function error(string $message): void
    {
        WhatsappAccount::whereKey($this->accountId)->whereIn('sync_status', ['queued', 'requesting'])->update(['sync_status' => 'failed', 'sync_error' => $message]);
    }
}
