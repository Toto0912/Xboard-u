<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_user_balance_log', function (Blueprint $table): void {
            $table->integer('operator_id')->nullable();
            $table->string('reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_user_balance_log', function (Blueprint $table): void {
            $table->dropColumn(['operator_id', 'reason']);
        });
    }
};
