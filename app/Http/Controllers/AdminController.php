<?php

namespace App\Http\Controllers;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\LinkedDevice;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappAccount as Account;
use App\Services\WhatsApp\EmbeddedSignup;
use App\Tenancy\Quota;
use App\Tenancy\Tenant;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminController
{
    public function index(Request $request)
    {
        $users = $request->is('users') ? User::join('workspace_users as m', 'users.id', '=', 'm.user_id')
            ->where('m.workspace_id', Tenant::id())
            ->get(['users.id', 'users.name', 'users.enabled', 'users.email', 'm.role', 'users.super_admin'])
            ->map(fn ($user) => $user->setAttribute('manageable', $request->user()->can('manage', $user))->makeHidden('super_admin')) : [];

        return inertia('Admin', [
            'devices' => $request->is('accounts') ? LinkedDevice::latest('id')->get() : [],
            'signup' => EmbeddedSignup::options(),
            'settings' => Setting::current(),
            'accounts' => $request->is('accounts') ? Account::all() : [],
            'users' => $users,
        ]);
    }

    public function settings(Request $r)
    {

        $values = $r->validate(['workspace' => 'required|string|max:50', 'enabled' => 'required|boolean']);
        DB::transaction(function () use ($values) {
            DB::table('workspaces')->whereId(Tenant::id())->update(['name' => $values['workspace'], 'updated_at' => now()]);
            Setting::updateOrCreate(['workspace_id' => Tenant::id()], $values);
        });

        return back();
    }

    public function user(Request $r, ?User $user = null)
    {
        if ($user) {
            \Gate::authorize('manage', $user);
        }
        $d = $r->validate(['role' => 'required|string|in:admin,operator', 'enabled' => 'boolean'] + ($user ? [] : [
            'email' => 'bail|required|string|max:200|not_regex:/[\r\n]/|email|lowercase|unique:users', 'name' => 'required|string|max:100', 'password' => 'required|string|min:12|max:72',
        ]));
        abort_if($d['role'] === 'admin' && app(Tenant::class)->role !== 'owner', 403);
        $member = DB::transaction(function () use ($d, $user) {
            $member = $user ?? new User;
            if (! $user) {
                $member->fill($d);
            }
            $member->enabled = $d['enabled'] ?? true;
            $member->save();
            DB::table('workspace_users')->updateOrInsert(['workspace_id' => Tenant::id(), 'user_id' => $member->id], ['role' => $d['role']]);

            return $member;
        });
        if (! $user) {
            event(new Registered($member));
        }

        return back();
    }

    public function account(Request $r, ?Account $account = null)
    {
        abort_if($account?->coexistence, 403);
        $d = $r->validate(['name' => 'required|string|max:100', 'phone' => 'required|string|max:25', 'waba' => 'required|regex:/^[0-9]{1,40}$/', 'phone_id' => ['required', 'regex:/^[0-9]{1,40}$/', Rule::unique('whatsapp_accounts')->ignore($account)], 'version' => 'required|regex:/^v\d{1,3}\.\d$/', 'mps' => 'required|integer|min:1|max:80'] + array_fill_keys(['token', 'verify', 'secret'], ($account && ! $account->disconnected_at ? 'nullable' : 'required').'|string|max:4096'));
        if (! $account && ! Tenant::internal()) {
            Quota::check('accounts');
            try {
                $verified = app(WhatsAppProviderInterface::class)->test(new Account($d));
            } catch (\Throwable) {
                $verified = false;
            }
            if (! $verified) {
                return back()->withErrors(['phone_id' => 'Meta belum memverifikasi akses ke nomor ini.']);
            }
        }
        if ($account && ($account->phone_id !== $d['phone_id'] || $account->waba !== $d['waba'])) {
            return back()->withErrors(['phone_id' => 'Buat akun baru untuk ID berbeda']);
        }
        $values = array_filter($d, fn ($v) => filled($v)) + ['connected' => false];
        if ($account) {
            DB::transaction(function () use ($account, $values) {
                $current = Account::lockForUpdate()->findOrFail($account->id);
                abort_if((bool) $current->disconnected_at !== (bool) $account->disconnected_at, 409);
                $current->fill($values + ['disconnected_at' => null])->save();
            });
        } else {
            Account::create($values);
        }

        return back();
    }

    public function connect(Account $account, string $action, WhatsAppProviderInterface $provider)
    {
        try {
            $ok = ! $account->disconnected_at && $provider->test($account);
            if ($ok && $action === 'sync') {
                $provider->sync($account);
            }
        } catch (\Throwable) {
            $ok = false;
        }
        Account::whereKey($account->id)->whereNull('disconnected_at')->update(['connected' => $ok]);

        return $ok ? back()->with('notice', $account->provider === 'mock' ? 'Simulasi berhasil' : 'Koneksi berhasil') : back()->withErrors(['api' => 'Koneksi atau sinkronisasi gagal']);
    }
}
