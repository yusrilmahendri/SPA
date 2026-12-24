<?php

namespace App\Http\Controllers;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\LinkedDevice;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Models\WhatsappAccount as Account;
use App\Services\WhatsApp\EmbeddedSignup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AdminController
{
    public function index()
    {
        return inertia('Admin', ['devices' => LinkedDevice::latest('id')->get(), 'signup' => EmbeddedSignup::options(), 'settings' => Setting::current(), 'accounts' => Account::all(), 'users' => User::with('roles')->get()]);
    }

    public function settings(Request $r)
    {
        Setting::updateOrCreate(['id' => 1], $r->validate(['workspace' => 'required|string|max:50', 'enabled' => 'required|boolean']));

        return back();
    }

    public function user(Request $r, ?User $user = null)
    {
        abort_if($user?->is(auth()->user()), 403);
        $d = $r->validate(['name' => 'required|string|max:100', 'email' => ['required', 'email', 'max:200', Rule::unique('users')->ignore($user)], 'password' => [$user ? 'nullable' : 'required', 'string', 'min:12', 'max:72'], 'enabled' => 'boolean', 'role' => 'required|in:admin,operator']);
        $user ??= new User;
        $user->enabled = $d['enabled'] ?? true;
        $user->fill(array_filter(collect($d)->only('name', 'email', 'password')->all(), fn ($v) => filled($v)))->save();
        $user->roles()->sync([Role::whereName($d['role'])->firstOrFail()->id]);

        return back();
    }

    public function account(Request $r, ?Account $account = null)
    {
        abort_if($account?->coexistence, 403);
        $d = $r->validate(['name' => 'required|string|max:100', 'phone' => 'required|string|max:25', 'waba' => 'required|regex:/^[0-9]{1,40}$/', 'phone_id' => ['required', 'regex:/^[0-9]{1,40}$/', Rule::unique('whatsapp_accounts')->ignore($account)], 'version' => 'required|regex:/^v\d{1,3}\.\d$/', 'mps' => 'required|integer|min:1|max:80'] + array_fill_keys(['token', 'verify', 'secret'], ($account && ! $account->disconnected_at ? 'nullable' : 'required').'|string|max:4096'));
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
