<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('v2_order', function (Blueprint $table): void {
            $table->bigInteger('service_opened_at')->nullable();
            $table->bigInteger('service_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('v2_order', function (Blueprint $table): void {
            $table->dropColumn(['service_opened_at', 'service_expires_at']);
        });
    }
};
