<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Tenancy\Tenant;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local')) {
            $this->command?->warn('AdminSeeder hanya tersedia di environment local.');

            return;
        }

        $data = Validator::make(config('sapa.local_admin'), [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string'],
        ])->validate();

        DB::transaction(function () use ($data) {
            $role = Role::firstOrCreate(['name' => 'admin']);
            foreach (['admin', 'send'] as $permission) {
                Permission::firstOrCreate(['name' => $permission]);
            }
            $role->permissions()->syncWithoutDetaching(Permission::pluck('id'));

            $user = User::firstOrNew(['email' => $data['email']]);
            $user->name = $data['name'];
            $user->enabled = true;
            $user->email_verified_at ??= now();

            if (! $user->exists || ! Hash::check($data['password'], $user->password) || Hash::needsRehash($user->password)) {
                $user->password = Hash::make($data['password']);
            }

            $user->save();
            if (! DB::table('workspace_users')->whereUserId($user->id)->exists()) {
                Tenant::create($user, $user->name, true);
            }
            $user->roles()->syncWithoutDetaching([$role->id]);
        });
    }
}
