<?php

namespace App\Jobs;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient as Recipient;
use App\Services\Broadcast\Progress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

class ProcessBroadcastJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public function __construct(public int $id) {}

    public function handle(): void
    {
        if (! Broadcast::whereKey($this->id)->whereStatus('queued')->update(['status' => 'processing', 'started_at' => DB::raw('coalesce(started_at,CURRENT_TIMESTAMP)')])) {
            return;
        }
        Recipient::whereBroadcastId($this->id)->whereStatus('pending')->whereNull('external_id')->select('id')->chunkById(500, function ($rows) {
            if (Broadcast::whereKey($this->id)->value('status') !== 'processing') {
                return false;
            } Queue::bulk($rows->map(fn ($row) => new SendWhatsAppMessageJob($row->id))->all());
        });
        Progress::finish($this->id);
    }

    public function failed(?\Throwable $e): void
    {
        Broadcast::whereKey($this->id)->whereStatus('processing')->update(['status' => 'failed', 'finished_at' => now()]);
    }
}
