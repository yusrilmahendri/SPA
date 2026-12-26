<?php

namespace App\Tenancy;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Quota
{
    public static function plan()
    {
        return DB::table('plans')->join('workspace_subscriptions as s', 'plans.id', '=', 's.plan_id')->where('s.workspace_id', Tenant::id())->firstOrFail(['plans.*']);
    }

    private static function period(): array
    {
        return ['workspace_id' => Tenant::id(), 'period' => now()->startOfMonth()->toDateString()];
    }

    public static function used(string $resource): int
    {
        if ($resource === 'messages') {
            return (int) DB::table('usage_records')->where(self::period())->value('messages');
        }
        if ($resource === 'workspaces') {
            return DB::table('workspace_users')->whereUserId(auth()->id())->whereRole('owner')->count();
        }

        return DB::table($resource === 'accounts' ? 'whatsapp_accounts' : 'contacts')->whereWorkspaceId(Tenant::id())->whereNull('deleted_at')->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->count();
    }

    public static function summary(): array
    {
        $plan = self::plan();
        $out = [];
        foreach (['workspaces', 'accounts', 'contacts', 'messages'] as $key) {
            $out[$key] = [self::used($key), $plan->$key];
        }

        return $out;
    }

    public static function lock(): void
    {
        DB::table('workspaces')->whereId(Tenant::id())->lockForUpdate()->firstOrFail();
    }

    public static function check(string $key, int $amount = 1): void
    {
        if (self::used($key) + $amount > self::plan()->$key) {
            throw ValidationException::withMessages(['quota' => 'Kuota paket Free terlampaui. Periksa penggunaan di dashboard.']);
        }
    }

    // Charge once per recipient at the first provider attempt, including concurrent workers.
    public static function charge(): bool
    {
        self::lock();
        $period = self::period();
        DB::table('usage_records')->insertOrIgnore($period);

        return DB::table('usage_records')->where($period)->where('messages', '<', self::plan()->messages)->increment('messages') === 1;
    }
}
