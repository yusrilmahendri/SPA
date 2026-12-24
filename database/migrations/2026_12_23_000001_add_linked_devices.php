<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $t) {
            $t->foreignId('owner_id')->nullable()->constrained('users');
            $t->uuid('session_id')->nullable()->unique();
            $t->string('connection_status', 24)->nullable();
            $t->timestamp('connected_at')->nullable();
            $t->timestamp('last_activity_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $t) {
            $t->dropConstrainedForeignId('owner_id');
            $t->dropColumn(['session_id', 'connection_status', 'connected_at', 'last_activity_at']);
        });
    }
};
