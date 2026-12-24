<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['broadcasts', 'whatsapp_accounts'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->softDeletes()->index());
        }
        Schema::table('broadcast_recipients', fn (Blueprint $t) => $t->timestamp('archived_at')->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('broadcast_recipients', fn (Blueprint $t) => $t->dropColumn('archived_at'));
        foreach (['broadcasts', 'whatsapp_accounts'] as $name) {
            Schema::table($name, fn (Blueprint $t) => $t->dropSoftDeletes());
        }
    }
};
