<?php

namespace Tests\Feature\Compatibility;

use App\Support\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

/**
 * Contract tests need authoritative database settings and actual HTTP responses,
 * not a live Redis server. Redis durability, activity and rate-limit integration
 * remain the responsibility of the existing dedicated integration tests.
 */
trait IsolatesCompatibilityInfrastructure
{
    protected function isolateSettingsCache(): void
    {
        config(['cache.stores.redis' => ['driver' => 'array']]);
        Cache::forgetDriver('redis');
        $this->app->forgetInstance(Setting::class);
    }

    protected function isolateNodeActivityCounters(): void
    {
        Redis::shouldReceive('pipeline')->andReturnUsing(function (callable $callback) {
            $pipeline = new class {
                public array $counts = [];

                public function zcount($key, $min, $max): void
                {
                    $this->counts[] = 0;
                }
            };
            $callback($pipeline);

            return $pipeline->counts;
        });
    }
}
