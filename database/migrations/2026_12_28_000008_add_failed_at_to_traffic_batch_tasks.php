<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('v2_traffic_batch_tasks')) {
            return;
        }
        if (!Schema::hasColumn('v2_traffic_batch_tasks', 'failed_at')) {
            Schema::table('v2_traffic_batch_tasks', function (Blueprint $table) {
                $table->unsignedBigInteger('failed_at')->nullable()->after('available_at');
            });
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('v2_traffic_batch_tasks') || !Schema::hasColumn('v2_traffic_batch_tasks', 'failed_at')) {
            return;
        }
        Schema::table('v2_traffic_batch_tasks', function (Blueprint $table) {
            $table->dropColumn('failed_at');
        });
    }
};
