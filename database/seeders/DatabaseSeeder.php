<?php

namespace Database\Seeders;

use App\Contracts\WhatsAppProviderInterface;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Tenancy\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        foreach (['admin', 'operator'] as $role) {
            $r = Role::firstOrCreate(['name' => $role]);
            foreach ($role === 'admin' ? ['admin', 'send'] : ['send'] as $p) {
                $r->permissions()->syncWithoutDetaching(Permission::firstOrCreate(['name' => $p])->id);
            }
        }
        if (app()->environment('local')) {
            $this->call(AdminSeeder::class);
        } elseif (! User::exists()) {
            $password = config('sapa.password') ?: Str::password(20);
            $owner = User::create(['name' => 'Admin', 'email' => config('sapa.admin'), 'password' => $password]);
            $owner->roles()->attach(Role::whereName('admin')->first());
            $owner->forceFill(['email_verified_at' => now()])->save();
            Tenant::create($owner, 'Sapa', true);
            if (! config('sapa.password')) {
                $this->command?->warn("Password admin awal $password");
            }
        }
        if (config('sapa.provider') === 'mock') {
            app(Tenant::class)->select(User::first());
            $a = WhatsappAccount::firstOrCreate(['phone_id' => '0'], ['name' => 'Sandbox', 'phone' => '+62000000000', 'waba' => '0', 'version' => 'v23.0', 'mps' => 5, 'connected' => true, 'secret' => bin2hex(random_bytes(32)), 'token' => 'mock', 'verify' => bin2hex(random_bytes(32))]);
            app(WhatsAppProviderInterface::class)->sync($a);
        }
    }
}
