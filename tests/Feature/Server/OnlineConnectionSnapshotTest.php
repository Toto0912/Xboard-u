<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\ServerService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class OnlineConnectionSnapshotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Cache::flush();
    }

    public function test_disappeared_users_are_cleared_on_the_next_online_snapshot(): void
    {
        $node = Server::withoutEvents(fn () => Server::create([
            'name' => 'online-conn', 'type' => 'vless', 'host' => 'example.test',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'enabled' => true,
        ]));
        $key = fn (int $uid) => CacheKey::get("USER_ONLINE_CONN_{$node->type}_{$node->id}", $uid);

        ServerService::processOnline($node, [1 => 3, 2 => 1, 'bad' => 5]);
        $this->assertSame(3, Cache::get($key(1)));
        $this->assertSame(1, Cache::get($key(2)));

        ServerService::processOnline($node, [2 => 4]);
        $this->assertFalse(Cache::has($key(1)));
        $this->assertSame(4, Cache::get($key(2)));

        ServerService::processOnline($node, []);
        $this->assertFalse(Cache::has($key(2)));
    }
}
