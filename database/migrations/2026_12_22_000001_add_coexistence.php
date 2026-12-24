<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('whatsapp_accounts', function (Blueprint $t) {
            $t->boolean('coexistence')->default(false);
            $t->timestamp('onboarded_at')->nullable();
            $t->timestamp('disconnected_at')->nullable();
            $t->string('sync_status')->default('idle');
            $t->string('sync_error')->nullable();
            $t->string('sync_request_id')->nullable();
            $t->timestamp('sync_requested_at')->nullable();
            $t->timestamp('last_synced_at')->nullable();
        });
        Schema::table('contacts', function (Blueprint $t) {
            $t->string('origin')->default('local')->index();
            $t->timestamp('synced_at')->nullable();
            $t->timestamp('removed_at')->nullable();
        });
        Schema::create('whatsapp_contact_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts');
            $t->foreignId('contact_id')->nullable()->constrained();
            $t->string('phone', 24);
            $t->unsignedBigInteger('event_time');
            $t->boolean('removed');
            $t->timestamps();
            $t->unique(['whatsapp_account_id', 'phone']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_contact_links');
        Schema::table('contacts', fn (Blueprint $t) => $t->dropColumn(['origin', 'synced_at', 'removed_at']));
        Schema::table('whatsapp_accounts', fn (Blueprint $t) => $t->dropColumn(['coexistence', 'onboarded_at', 'disconnected_at', 'sync_status', 'sync_error', 'sync_request_id', 'sync_requested_at', 'last_synced_at']));
    }
};
