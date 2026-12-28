<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_mail_log', function (Blueprint $table) {
            $table->string('delivery_id', 64)->nullable()->index();
            $table->unsignedSmallInteger('attempt')->nullable();
            $table->boolean('is_final')->nullable();
            $table->string('error_stage', 32)->nullable();
            $table->string('error_code', 64)->nullable();
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::table('v2_mail_log', function (Blueprint $table) {
            $table->dropIndex(['delivery_id']);
            $table->dropIndex(['created_at']);
            $table->dropColumn(['delivery_id', 'attempt', 'is_final', 'error_stage', 'error_code']);
        });
    }
};
