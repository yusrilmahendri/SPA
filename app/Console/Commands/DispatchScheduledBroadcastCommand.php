<?php

namespace App\Console\Commands;

use App\Jobs\ProcessBroadcastJob;
use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use App\Services\Broadcast\Progress;
use App\Tenancy\Tenant;
use Illuminate\Console\Command;

class DispatchScheduledBroadcastCommand extends Command
{
    protected $signature = 'broadcasts:dispatch';

    public function handle()
    {
        Tenant::each(fn () => $this->processWorkspace());
    }

    private function processWorkspace(): void
    {
        Broadcast::whereStatus('scheduled')->where('scheduled_at', '<=', now())->chunkById(100, function ($batch) {
            foreach ($batch as $b) {
                \DB::transaction(function () use ($b) {
                    if (Broadcast::whereKey($b->id)->whereStatus('scheduled')->update(['status' => 'queued'])) {
                        ProcessBroadcastJob::dispatch($b->id);
                    }
                });
            }
        });
        foreach (BroadcastRecipient::whereStatus('processing')->where('updated_at', '<', now()->subMinutes(5))->lazyById() as $m) {
            Progress::interrupted($m->id, 'Waktu proses terlampaui');
            Progress::finish($m->broadcast_id);
        }
    }
}
