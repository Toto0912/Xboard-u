<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('v2_admin_audit_log', function (Blueprint $table) {
            $table->unsignedInteger('target_user_id')->nullable()->index();
            $table->string('operation_id', 36)->nullable()->index();
            $table->string('outcome', 16)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_admin_audit_log', function (Blueprint $table) {
            $table->dropIndex(['target_user_id']);
            $table->dropIndex(['operation_id']);
            $table->dropColumn(['target_user_id','operation_id','outcome']);
        });
    }
};
