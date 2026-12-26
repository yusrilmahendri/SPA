<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AudienceController;
use App\Http\Controllers\CampaignController;
use App\Http\Controllers\ConnectionController;
use App\Http\Controllers\LinkedDeviceController;
use App\Http\Controllers\PlatformController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RemovalController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SponsorController;
use App\Http\Controllers\WebhookController;
use App\Http\Controllers\WorkspaceController;
use App\Http\Middleware\Audit;
use App\Models\MessageTemplate;
use Illuminate\Support\Facades\Route;

Route::get('/', [SponsorController::class, 'home'])->name('home');
Route::get('sponsor/{nonce}/{kind}', [SponsorController::class, 'banner'])->whereIn('kind', ['image'])->middleware('throttle:60,1');
Route::post('sponsor/{nonce}/{kind}', [SponsorController::class, 'banner'])->whereIn('kind', ['click', 'impression'])->middleware('throttle:30,1');
Route::middleware(['auth', 'verified', 'throttle:90,1'])->group(function () {
    Route::post('workspaces/{id}', [WorkspaceController::class, 'switch'])->whereNumber('id');
    Route::post('workspaces', [WorkspaceController::class, 'store'])->middleware(['can:admin', Audit::class]);
    Route::middleware(['can:platform', Audit::class])->group(function () {
        Route::get('platform', [PlatformController::class, 'index']);
        Route::post('platform/{section}', [PlatformController::class, 'update']);
    });
});
Route::match(['get', 'post'], 'hooks/meta', WebhookController::class)->middleware('throttle:600,1');
Route::match(['get', 'post'], 'hooks/{account}', WebhookController::class)->whereNumber('account')->middleware('throttle:600,1');
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
    Route::middleware(['verified', 'can:send', 'throttle:180,1', Audit::class])->group(function () {
        Route::get('dashboard', [ReportController::class, 'dashboard'])->name('dashboard');
        Route::get('analytics', [ReportController::class, 'dashboard']);
        foreach (['contacts', 'groups'] as $path) {
            Route::get($path, [AudienceController::class, 'index']);
        }
        Route::post('contacts/compose', [AudienceController::class, 'compose']);
        Route::post('contacts/import', [AudienceController::class, 'upload']);
        Route::post('contacts/bulk', [AudienceController::class, 'bulk']);
        Route::post('contacts/{contact}/consent', [AudienceController::class, 'consent']);
        Route::post('contacts/{contact?}', [AudienceController::class, 'store']);
        Route::match(['post', 'delete'], 'groups/{group?}', [AudienceController::class, 'group']);
        Route::get('templates', fn () => inertia('Templates', ['templates' => MessageTemplate::whereHas('whatsappAccount')->with('whatsappAccount:id,name')->get()]));
        foreach (['broadcasts', 'scheduled', 'history'] as $path) {
            Route::get($path, [ReportController::class, 'index']);
        }
        Route::get('compose/senders/{id}', [CampaignController::class, 'status'])->whereNumber('id');
        Route::get('broadcasts/{broadcast}/media', [CampaignController::class, 'attachment']);
        Route::get('compose/{broadcast?}', [CampaignController::class, 'edit']);
        Route::post('compose/consents', [AudienceController::class, 'consent']);
        Route::post('compose/manual', [CampaignController::class, 'manual']);
        Route::post('broadcasts', [CampaignController::class, 'store']);
        Route::post('broadcasts/{broadcast}/{action}', [CampaignController::class, 'action']);
        Route::delete('broadcasts/{id?}', [RemovalController::class, 'broadcasts'])->whereNumber('id');
        Route::get('logs/{broadcast?}', [ReportController::class, 'logs'])->withTrashed();
        Route::middleware('can:admin')->group(function () {
            Route::delete('logs/{id?}', [RemovalController::class, 'archive'])->whereNumber('id');
            Route::delete('accounts/{account}', [RemovalController::class, 'account']);
            Route::delete('linked-devices/{linked}', [RemovalController::class, 'linked']);
            foreach (['accounts', 'users', 'settings'] as $path) {
                Route::get($path, [AdminController::class, 'index']);
            }
            Route::middleware('can:internal')->prefix('linked-devices')->group(function () {
                Route::post('/', [LinkedDeviceController::class, 'create'])->middleware('throttle:10,1');
                Route::get('{linked}/{action}', [LinkedDeviceController::class, 'state'])->whereIn('action', ['status', 'qr']);
                Route::post('{linked}/{action}', [LinkedDeviceController::class, 'state'])->whereIn('action', ['connect', 'reconnect', 'disconnect']);
                Route::post('{linked}/contacts/preview', [LinkedDeviceController::class, 'preview'])->middleware('throttle:10,1');
                Route::post('{linked}/contacts/save', [LinkedDeviceController::class, 'save']);
            });
            Route::post('accounts/signup', [ConnectionController::class, 'signup'])->middleware('throttle:8,1');
            Route::post('accounts/{account}/contacts', [ConnectionController::class, 'sync']);
            Route::post('accounts/{account}/disconnect', [ConnectionController::class, 'disconnect']);
            Route::post('settings', [AdminController::class, 'settings']);
            Route::post('users/{user?}', [AdminController::class, 'user']);
            Route::post('accounts/{account?}', [AdminController::class, 'account']);
            Route::post('accounts/{account}/{action}', [AdminController::class, 'connect'])->whereIn('action', ['sync', 'test']);
        });
    });
});
require __DIR__.'/auth.php';
