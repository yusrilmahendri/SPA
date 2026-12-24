<?php

namespace App\Providers;

use App\Contracts\WhatsAppProviderInterface;
use App\Services\WhatsApp\MetaWhatsAppProvider;
use App\Services\WhatsApp\MockWhatsAppProvider;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(WhatsAppProviderInterface::class, fn () => app()->runningUnitTests()
            ? new MockWhatsAppProvider
            : new MetaWhatsAppProvider);
    }

    public function boot(): void
    {
        Gate::define('send', fn ($u) => $u->roles()->whereHas('permissions', fn ($q) => $q->whereName('send'))->exists());
        Gate::define('admin', fn ($u) => $u->admin());
    }
}
