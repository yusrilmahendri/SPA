<?php

namespace App\Providers;

use App\Contracts\WhatsAppProviderInterface;
use App\Services\WhatsApp\MetaWhatsAppProvider;
use App\Services\WhatsApp\MockWhatsAppProvider;
use App\Tenancy\Tenant;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(Tenant::class);
        $this->app->bind(WhatsAppProviderInterface::class, fn () => app()->runningUnitTests()
            ? new MockWhatsAppProvider
            : new MetaWhatsAppProvider);
    }

    public function boot(): void
    {
        Password::defaults(fn () => Password::min(12));
        Gate::define('platform', fn ($u) => $u->super_admin && $u->enabled && !$u->platform_blocked && $u->hasVerifiedEmail() && !\DB::table('workspace_users')->whereUserId($u->id)->exists());
        Gate::define('internal', fn ($u) => $u->admin() && Tenant::internal());
        Gate::define('send', fn ($u) => $u->enabled !== false && auth()->id() === $u->id && in_array(app(Tenant::class)->role, ['owner', 'admin', 'operator'], true));
        Gate::define('admin', fn ($u) => $u->admin());
    }
}
