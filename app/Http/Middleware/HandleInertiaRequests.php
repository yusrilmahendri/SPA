<?php

namespace App\Http\Middleware;

use App\Tenancy\Tenant;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that is loaded on the first page visit.
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determine the current asset version.
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'workspace' => app(Tenant::class)->workspace?->name ?? 'Sapa',
            'internalGateway' => Tenant::internal(),
            'membership' => app(Tenant::class)->role,
            'spaces' => $request->user()?->hasVerifiedEmail() && !$request->user()->super_admin ? \DB::table('workspaces')->join('workspace_users', 'workspaces.id', '=', 'workspace_users.workspace_id')->whereUserId($request->user()->id)->whereEnabled(true)->get(['workspaces.id', 'workspaces.name']) : [],
            'admin' => $request->user()?->admin(),
            'provider' => config('sapa.provider'),
            'notice' => session('notice'),
            'auth' => [
                'user' => $request->user(),
            ],
        ];
    }
}
