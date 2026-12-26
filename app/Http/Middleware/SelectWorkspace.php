<?php

namespace App\Http\Middleware;

use App\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

class SelectWorkspace
{
    public function handle($request, $next)
    {
        $user = $request->user();
        app(Tenant::class)->select($user, $request->session()->get('workspace_id'));
        if ($user && ! $user->super_admin && $user->hasVerifiedEmail() && app(Tenant::class)->workspace && $user->enabled !== false && ! $user->platform_blocked && (! $user->last_active_at || ! $user->last_active_at->isToday() || now()->subMinutes(5)->gt($user->last_active_at))) {
            DB::table('user_days')->insertOrIgnore(['day' => now()->toDateString(), 'user_id' => $user->id]);
            DB::table('users')->whereId($user->id)->update(['last_active_at' => now()]);
        }

        return $next($request);
    }
}
