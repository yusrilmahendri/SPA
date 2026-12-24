<?php

namespace App\Services\Broadcast;

use App\Models\Broadcast;
use App\Models\BroadcastRecipient;
use Illuminate\Support\Facades\DB;

class Progress
{
    public static function record(BroadcastRecipient $row, array $update)
    {
        DB::transaction(function () use ($row, $update) {
            $response = $update['provider_response'] ?? null;
            unset($update['provider_response']);
            $row->update($update);
            $row->logs()->create(['status' => $row->status, 'error' => $row->error, 'external_id' => $row->external_id, 'provider_response' => $response]);
        });
    }

    public static function interrupted(int $id, string $reason): void
    {
        DB::transaction(function () use ($id, $reason) {
            $row = BroadcastRecipient::whereStatus('processing')->lockForUpdate()->find($id);
            if ($row) {
                self::record($row, ['status' => 'unknown', 'error' => $reason, 'retryable' => false]);
            }
        });
    }

    public static function finish(int $id)
    {
        DB::transaction(function () use ($id) {
            $b = Broadcast::lockForUpdate()->find($id);
            if (! $b || ! in_array($b->status, ['processing', 'completed', 'completed_with_errors']) || $b->recipients()->whereIn('status', ['pending', 'processing'])->exists()) {
                return;
            }
            $errors = $b->recipients()->whereIn('status', ['failed', 'unknown', 'skipped'])->exists();
            $b->update(['status' => $errors ? 'completed_with_errors' : 'completed', 'finished_at' => $b->finished_at ?? now()]);
        });
    }
}
