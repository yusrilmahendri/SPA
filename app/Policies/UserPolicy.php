<?php

namespace App\Policies;

use App\Models\User;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\DB;

class UserPolicy
{
    public function manage(User $actor, User $target): bool
    {
        if (! $actor->admin() || $target->is($actor) || $target->super_admin) {
            return false;
        }
        $memberships = DB::table('workspace_users')->whereUserId($target->id)->get();
        if ($memberships->count() !== 1 || $memberships->first()->workspace_id !== Tenant::id()) {
            return false;
        }

        return $memberships->first()->role === 'operator' || (app(Tenant::class)->role === 'owner' && $memberships->first()->role === 'admin');
    }
}
