<?php

namespace App\Policies;

use App\Models\Broadcast;
use App\Models\User;

class BroadcastPolicy
{
    public function manage(User $user, Broadcast $broadcast): bool
    {
        return $user->admin() || $broadcast->user_id === $user->id;
    }
}
