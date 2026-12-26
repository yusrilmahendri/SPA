<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->boolean('platform_blocked')->default(false);
            $t->boolean('super_admin')->default(false);
            $t->timestamp('last_active_at')->nullable()->index();
        });
        Schema::create('user_days', function (Blueprint $t) {
            $t->date('day');
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->primary(['day', 'user_id']);
        });
        Schema::create('plans', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            foreach (['workspaces', 'accounts', 'contacts', 'messages'] as $key) {
                $t->unsignedInteger($key);
            }
        });
        DB::table('plans')->insert(['name' => 'Free', 'workspaces' => 1, 'accounts' => 5, 'contacts' => 1000, 'messages' => 1000]);
        Schema::create('workspaces', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->boolean('enabled')->default(true);
            $t->boolean('internal')->default(false);
            $t->timestamps();
        });
        Schema::create('workspace_users', function (Blueprint $t) {
            $t->foreignId('workspace_id')->constrained();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('role', 20);
            $t->primary(['workspace_id', 'user_id']);
            $t->index(['user_id', 'role']);
        });
        Schema::create('workspace_subscriptions', function (Blueprint $t) {
            $t->foreignId('workspace_id')->primary()->constrained();
            $t->foreignId('plan_id')->constrained();
            $t->timestamp('started_at');
        });
        Schema::create('usage_records', function (Blueprint $t) {
            $t->foreignId('workspace_id')->constrained();
            $t->date('period');
            $t->unsignedInteger('messages')->default(0);
            $t->primary(['workspace_id', 'period']);
        });
        $legacy = DB::table('users')->exists() || DB::table('whatsapp_accounts')->exists() || DB::table('contacts')->exists() || DB::table('settings')->exists();
        if ($legacy) {
            DB::table('workspaces')->insert(['id' => 1, 'name' => DB::table('settings')->value('workspace') ?: 'Sapa', 'internal' => true, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('workspace_subscriptions')->insert(['workspace_id' => 1, 'plan_id' => 1, 'started_at' => now()]);
            $admins = DB::table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')->where('roles.name', 'admin')->orderBy('user_id')->pluck('user_id');
            $owner = $admins->first() ?? DB::table('users')->min('id');
            foreach (DB::table('users')->orderBy('id')->lazyById() as $user) {
                DB::table('workspace_users')->insert(['workspace_id' => 1, 'user_id' => $user->id, 'role' => $user->id === $owner ? 'owner' : ($admins->contains($user->id) ? 'admin' : 'operator')]);
            }
        }
        foreach (['contacts', 'contact_groups', 'contact_custom_fields', 'contact_consents', 'suppressions', 'whatsapp_accounts', 'message_templates', 'broadcasts', 'message_attachments', 'broadcast_recipients', 'message_logs', 'webhook_events', 'activity_logs', 'settings'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->foreignId('workspace_id')->nullable()->index()->constrained());
            DB::table($table)->update(['workspace_id' => 1]);
            Schema::table($table, fn (Blueprint $t) => $t->unsignedBigInteger('workspace_id')->nullable(false)->change());
        }
        foreach (['contacts' => 'phone', 'contact_groups' => 'name', 'suppressions' => 'phone'] as $table => $field) {
            Schema::table($table, function (Blueprint $t) use ($field) {
                $t->unique(['workspace_id', $field]);
                $t->dropUnique([$field]);
            });
        }
        Schema::table('broadcast_recipients', fn (Blueprint $t) => $t->index(['created_at', 'status']));
        Schema::table('users', fn (Blueprint $t) => $t->index('created_at'));
        Schema::table('settings', fn (Blueprint $t) => $t->unique('workspace_id'));
        if ($legacy) {
            $period = now()->startOfMonth();
            DB::table('usage_records')->insert(['workspace_id' => 1, 'period' => $period->toDateString(), 'messages' => DB::table('broadcast_recipients')->where('sent_at', '>=', $period)->count()]);
        }
    }

    public function down(): void
    {
        throw new LogicException('Restore a verified backup to revert tenant boundaries.');
    }
};
