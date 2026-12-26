<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_flags', function (Blueprint $t) {
            $t->string('name')->primary();
            $t->boolean('enabled')->default(false);
        });
        DB::table('feature_flags')->insert(['name' => 'advertisements', 'enabled' => false]);
        Schema::create('advertisers', function (Blueprint $t) {
            $t->id();
            $t->string('name')->unique();
            $t->boolean('active')->default(true);
        });
        Schema::create('ad_placements', function (Blueprint $t) {
            $t->id();
            $t->string('slot')->unique();
        });
        DB::table('ad_placements')->insert([['slot' => 'articles'], ['slot' => 'faq']]);
        Schema::create('advertisements', function (Blueprint $t) {
            $t->id();
            $t->foreignId('advertiser_id')->constrained();
            $t->foreignId('ad_placement_id')->constrained();
            $t->string('banner');
            $t->text('destination');
            $t->date('starts');
            $t->date('ends');
            $t->boolean('active')->default(false);
            $t->index(['active', 'starts', 'ends']);
        });
        Schema::create('ad_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('advertisement_id')->constrained();
            $t->string('kind', 12);
            $t->timestamp('created_at')->index();
            $t->index(['advertisement_id', 'kind'], 'ad_kind');
        });
        Schema::create('platform_entries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('advertisement_id')->nullable()->constrained();
            $t->date('recorded_on')->index();
            $t->unsignedBigInteger('rupiah');
            $t->string('reference')->unique();
        });
    }

    public function down(): void
    {
        throw new LogicException('Restore a verified backup to retain sponsor records.');
    }
};
