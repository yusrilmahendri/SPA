<?php

namespace App\Policies;

use App\Models\Broadcast;
use App\Models\User;
use App\Tenancy\Tenant;

class BroadcastPolicy
{
    public function manage(User $user, Broadcast $broadcast): bool
    {
        return $broadcast->workspace_id === Tenant::id() && ($user->admin() || $broadcast->user_id === $user->id);
    }
}
