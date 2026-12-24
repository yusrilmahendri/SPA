<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('broadcasts', fn (Blueprint $t) => $t->uuid('confirmation')->nullable()->unique());
        Schema::table('contact_consents', fn (Blueprint $t) => $t->dateTime('consent_at')->nullable());
    }

    public function down(): void
    {
        Schema::table('broadcasts', fn (Blueprint $t) => $t->dropColumn('confirmation'));
        Schema::table('contact_consents', fn (Blueprint $t) => $t->dropColumn('consent_at'));
    }
};
