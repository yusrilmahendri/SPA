<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class CreateSuperAdmin extends Command
{
    protected $signature = 'sapa:super-admin';
    protected $description = 'Buat akun khusus platform tanpa keanggotaan workspace';

    public function handle(): int
    {
        $email = Str::lower(trim((string)$this->ask('Email Super Admin')));
        $validator = Validator::make(compact('email'), [
            'email' => ['bail','required','max:254','not_regex:/[\r\n]/','email','unique:users,email'],
        ]);
        if ($validator->fails()) {
            $this->error('Masukkan alamat email valid yang belum terdaftar.');
            return self::FAILURE;
        }
        $password = $this->secret('Kata sandi (minimal 16 karakter)', false);
        $confirmation = $this->secret('Ulangi kata sandi', false);
        if (!is_string($password) || mb_strlen($password)<16 || strlen($password)>72 ||
            blank($password) || $password !== $confirmation) {
            $this->error('Kata sandi harus sama, minimal 16 karakter dan maksimal 72 byte.');
            return self::FAILURE;
        }

        // Console operators provision a trusted identity. Never elevate an existing user.
        $admin = new User(['name'=>'Super Admin','email'=>$email]);
        $admin->password = \Illuminate\Support\Facades\Hash::make($password);
        $admin->enabled = true;
        $admin->email_verified_at = now();
        $admin->super_admin = true;
        $admin->saveOrFail();
        Log::notice('Platform administrator created via console', ['user_id'=>$admin->id]);
        $this->info('Super Admin dibuat. Masuk melalui /login untuk membuka /platform.');
        return self::SUCCESS;
    }
}
