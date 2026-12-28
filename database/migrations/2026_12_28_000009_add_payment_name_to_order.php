<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('v2_order', 'payment_name')) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->string('payment_name')->nullable()->after('payment_id');
            });
        }

        DB::table('v2_order')->whereNotNull('payment_id')->whereNull('payment_name')
            ->select(['id', 'payment_id'])
            ->chunkById(500, function ($orders) {
                $ids = $orders->pluck('payment_id')->unique()->values()->all();
                $names = DB::table('v2_payment')->whereIn('id', $ids)->pluck('name', 'id');
                foreach ($orders as $order) {
                    $name = $names[$order->payment_id] ?? null;
                    if (is_string($name) && $name !== '') {
                        DB::table('v2_order')->where('id', $order->id)->update(['payment_name' => $name]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('v2_order', 'payment_name')) {
            Schema::table('v2_order', function (Blueprint $table) {
                $table->dropColumn('payment_name');
            });
        }
    }
};
