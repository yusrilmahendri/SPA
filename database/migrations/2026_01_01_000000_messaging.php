<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('role_user', function (Blueprint $t) {
            $t->id();
            $t->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $t->unique(['role_id', 'user_id']);
            $t->timestamps();
        });
        Schema::create('permission_role', function (Blueprint $t) {
            $t->id();
            $t->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();
            $t->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $t->unique(['permission_id', 'role_id']);
            $t->timestamps();
        });
        Schema::create('contacts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('phone')->unique();
            $t->string('email')->nullable();
            $t->string('city')->nullable();
            $t->string('company')->nullable();
            $t->text('notes')->nullable();
            $t->string('status')->index();
            $t->boolean('consent');
            $t->string('source')->nullable();
            $t->dateTime('consent_at')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });
        Schema::create('contact_groups', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->timestamps();
        });
        Schema::create('contact_group_members', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $t->foreignId('contact_group_id')->constrained('contact_groups')->cascadeOnDelete();
            $t->unique(['contact_id', 'contact_group_id']);
            $t->timestamps();
        });
        Schema::create('contact_custom_fields', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contact_id')->constrained('contacts')->cascadeOnDelete();
            $t->string('name');
            $t->string('value');
            $t->unique(['contact_id', 'name']);
            $t->timestamps();
        });
        Schema::create('contact_consents', function (Blueprint $t) {
            $t->id();
            $t->foreignId('contact_id')->constrained('contacts');
            $t->boolean('consent');
            $t->string('source')->nullable();
            $t->string('status')->index();
            $t->timestamps();
        });
        Schema::create('suppressions', function (Blueprint $t) {
            $t->id();
            $t->string('phone')->unique();
            $t->timestamps();
        });
        Schema::create('whatsapp_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('waba');
            $t->string('phone_id')->unique();
            $t->string('phone');
            $t->string('version');
            $t->text('token');
            $t->text('secret');
            $t->text('verify');
            $t->boolean('connected');
            $t->integer('mps');
            $t->timestamps();
        });
        Schema::create('message_templates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts');
            $t->string('name');
            $t->string('language');
            $t->string('category');
            $t->string('status')->index();
            $t->json('components');
            $t->unique(['whatsapp_account_id', 'name', 'language']);
            $t->timestamps();
        });
        Schema::create('broadcasts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained('users');
            $t->string('title');
            $t->text('description')->nullable();
            $t->foreignId('whatsapp_account_id')->nullable()->constrained('whatsapp_accounts');
            $t->foreignId('message_template_id')->nullable()->constrained('message_templates');
            $t->json('config');
            $t->string('status')->index();
            $t->dateTime('scheduled_at')->nullable()->index();
            $t->dateTime('started_at')->nullable();
            $t->dateTime('finished_at')->nullable();
            $t->timestamps();
        });
        Schema::create('message_attachments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('broadcast_id')->constrained('broadcasts');
            $t->string('path');
            $t->string('mime');
            $t->timestamps();
        });
        Schema::create('broadcast_recipients', function (Blueprint $t) {
            $t->id();
            $t->foreignId('broadcast_id')->constrained('broadcasts');
            $t->foreignId('contact_id')->constrained('contacts');
            $t->string('phone');
            $t->string('name');
            $t->json('payload');
            $t->string('status')->index();
            $t->string('external_id')->nullable()->unique();
            $t->string('error')->nullable();
            $t->boolean('retryable');
            $t->integer('attempts');
            $t->dateTime('sent_at')->nullable()->index();
            $t->unique(['broadcast_id', 'contact_id']);
            $t->timestamps();
        });
        Schema::create('message_logs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('broadcast_recipient_id')->constrained('broadcast_recipients');
            $t->string('status')->index();
            $t->string('error')->nullable();
            $t->timestamps();
        });
        Schema::create('webhook_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('whatsapp_account_id')->constrained('whatsapp_accounts');
            $t->string('fingerprint')->unique();
            $t->longText('payload');
            $t->dateTime('processed_at')->nullable();
            $t->timestamps();
        });
        Schema::create('activity_logs', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('user_id');
            $t->string('action');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('activity_logs');
        Schema::dropIfExists('webhook_events');
        Schema::dropIfExists('message_logs');
        Schema::dropIfExists('broadcast_recipients');
        Schema::dropIfExists('message_attachments');
        Schema::dropIfExists('broadcasts');
        Schema::dropIfExists('message_templates');
        Schema::dropIfExists('whatsapp_accounts');
        Schema::dropIfExists('suppressions');
        Schema::dropIfExists('contact_consents');
        Schema::dropIfExists('contact_custom_fields');
        Schema::dropIfExists('contact_group_members');
        Schema::dropIfExists('contact_groups');
        Schema::dropIfExists('contacts');
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('role_user');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
