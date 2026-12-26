<?php

namespace App\Tenancy;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Tenant
{
    public ?object $workspace = null;

    public ?string $role = null;

    public static function id(): int
    {
        $id = app(self::class)->workspace?->id;
        abort_unless($id, 403);

        return $id;
    }

    public static function internal(): bool
    {
        return (bool) app(self::class)->workspace?->internal;
    }

    public function select(?User $user, ?int $id = null): void
    {
        $this->workspace = null;
        $this->role = null;
        if (! $user || $user->super_admin || $user->enabled === false || $user->platform_blocked) {
            return;
        }
        $membership = DB::table('workspaces as w')->join('workspace_users as m', 'w.id', '=', 'm.workspace_id')
            ->where('m.user_id', $user->id)->where('w.enabled', true)->when($id, fn ($q) => $q->where('w.id', $id))
            ->orderBy('w.id')->first(['w.*', 'm.role']);
        $this->workspace = $membership;
        $this->role = $membership?->role;
    }

    public static function run(int $id, callable $callback): mixed
    {
        $context = app(self::class);
        $previous = [$context->workspace, $context->role];
        try {
            $context->role = null;
            $context->workspace = DB::table('workspaces')->whereId($id)->whereEnabled(true)->first();

            return $context->workspace ? $callback() : null;
        } finally {
            [$context->workspace,$context->role] = $previous;
        }
    }

    public static function each(callable $callback): void
    {
        foreach (DB::table('workspaces')->whereEnabled(true)->lazyById() as $w) {
            self::run($w->id, $callback);
        }
    }

    public static function create(User $owner, string $name, bool $internal = false): int
    {
        return DB::transaction(function () use ($owner, $name, $internal) {
            User::lockForUpdate()->findOrFail($owner->id);
            $plan = DB::table('plans')->whereName('Free')->first();
            if (DB::table('workspace_users')->whereUserId($owner->id)->whereRole('owner')->count() >= $plan->workspaces) {
                throw ValidationException::withMessages(['name' => 'Batas workspace paket Free tercapai.']);
            }
            $id = DB::table('workspaces')->insertGetId(['name' => $name, 'internal' => $internal, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('workspace_users')->insert(['workspace_id' => $id, 'user_id' => $owner->id, 'role' => 'owner']);
            DB::table('workspace_subscriptions')->insert(['workspace_id' => $id, 'plan_id' => $plan->id, 'started_at' => now()]);
            DB::table('settings')->insert(['workspace_id' => $id, 'workspace' => $name, 'enabled' => true]);

            return $id;
        });
    }
}
