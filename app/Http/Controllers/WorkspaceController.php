<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Tenancy\Tenant;
use Illuminate\Http\Request;

class WorkspaceController
{
    public function store(Request $r)
    {
        abort_unless(app(Tenant::class)->role === 'owner', 403);
        $id = Tenant::create($r->user(), $r->validate(['name' => 'required|string|max:50'])['name']);
        $r->session()->put('workspace_id', $id);

        return redirect('/dashboard');
    }

    public function switch(Request $r, int $id)
    {
        abort_if($r->user()->super_admin,403);
        abort_unless(\DB::table('workspace_users')->join('workspaces', 'workspaces.id', '=', 'workspace_id')->whereUserId($r->user()->id)->whereWorkspaceId($id)->whereEnabled(true)->exists(), 403);
        Tenant::run($id, fn () => ActivityLog::create(['user_id' => $r->user()->id, 'action' => 'switch workspace']));
        $r->session()->put('workspace_id', $id);

        return redirect('/dashboard');
    }
}
