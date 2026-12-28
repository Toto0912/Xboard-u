<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_order', function (Blueprint $table): void {
            $table->bigInteger('reset_conflict_at')->nullable();
            $table->string('reset_refund_reference', 128)->nullable()->unique();
            $table->integer('reset_refund_operator_id')->nullable();
            $table->bigInteger('reset_refunded_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_order', function (Blueprint $table): void {
            $table->dropUnique(['reset_refund_reference']);
            $table->dropColumn(['reset_conflict_at', 'reset_refund_reference', 'reset_refund_operator_id', 'reset_refunded_at']);
        });
    }
};
