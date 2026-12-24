<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('message_logs',function(Blueprint $table){
            $table->longText('provider_response')->nullable();
            $table->string('external_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('message_logs',fn(Blueprint $table)=>$table->dropColumn(['provider_response','external_id']));
    }
};
