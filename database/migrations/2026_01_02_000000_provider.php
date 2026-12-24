<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', fn (Blueprint $t) => $t->string('provider')->default('mock')->index());
        Schema::create('settings', function (Blueprint $t) {
            $t->id();
            $t->string('workspace');
            $t->boolean('enabled');
        });
        Schema::table('users', fn (Blueprint $t) => $t->boolean('enabled')->default(true));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('enabled'));
        Schema::dropIfExists('settings');
        Schema::table('whatsapp_accounts', fn (Blueprint $t) => $t->dropColumn('provider'));
    }
};
