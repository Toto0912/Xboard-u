<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('v2_stat_traffic_archive', function (Blueprint $table) {
            $table->unsignedBigInteger('record_at')->primary();
            $table->bigInteger('u')->default(0);
            $table->bigInteger('d')->default(0);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('v2_stat_traffic_archive');
    }
};
