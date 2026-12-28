<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function createSalePlan(array $attributes): \App\Models\Plan
    {
        if ((int) ($attributes['group_id'] ?? 0) > 0) {
            \Illuminate\Support\Facades\DB::table('v2_server_group')->insertOrIgnore([
                'id' => $attributes['group_id'], 'name' => 'Fixture group '.$attributes['group_id'],
                'created_at' => time(), 'updated_at' => time(),
            ]);
        }
        return \App\Models\Plan::create($attributes);
    }
}
