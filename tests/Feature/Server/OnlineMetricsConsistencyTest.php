<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\ServerService;
use App\Services\ServerTrafficActivity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class OnlineMetricsConsistencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->assertSame(14, (int) config('database.redis.default.database'));
        Redis::flushdb();
    }

    private function user(int $id): User
    {
        return User::forceCreate([
            'id' => $id, 'email' => "online-{$id}@example.test", 'password' => 'test-hash',
            'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
            'token' => sprintf('%032d', $id), 'online_count' => 0,
        ]);
    }

    private function node(string $name = 'online-metrics'): Server
    {
        return Server::withoutEvents(fn () => Server::create([
            'name' => $name, 'type' => 'vless', 'host' => 'example.test',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'enabled' => true,
        ]));
    }

    public function test_node_activity_and_dashboard_device_snapshot_are_distinct_metrics(): void
    {
        $this->user(1);
        $this->user(2);
        $this->user(3);
        $node = $this->node();

        ServerTrafficActivity::record($node, [
            1 => [70000, 0],
            2 => [1024, 0],
        ]);
        app(DeviceStateService::class)->replaceNodeDevices($node->id, [
            2 => ['192.0.2.2'],
            3 => ['192.0.2.3'],
        ]);

        $this->assertSame(1, (int) $node->online);
        $listed = ServerService::getAllServers()->firstWhere('id', $node->id);
        $this->assertSame(1, (int) $listed->online);
        $this->assertSame(['users' => 2, 'devices' => 2], app(DeviceStateService::class)->onlineSummary());
        $this->assertSame(0, (int) User::find(1)->online_count);
        $this->assertSame(1, (int) User::find(2)->online_count);
        $this->assertSame(1, (int) User::find(3)->online_count);
    }

    public function test_node_activity_window_ignores_reports_older_than_ten_minutes(): void
    {
        $node = $this->node();
        $now = now()->timestamp;
        ServerTrafficActivity::recordBatch('vless', $node->id, ['1'], $now - 599);
        $this->assertSame(1, ServerTrafficActivity::counts([ServerTrafficActivity::key('vless', $node->id)])[ServerTrafficActivity::key('vless', $node->id)]);
        Redis::flushdb();
        ServerTrafficActivity::recordBatch('vless', $node->id, ['1'], $now - 601);
        $this->assertSame(0, ServerTrafficActivity::counts([ServerTrafficActivity::key('vless', $node->id)])[ServerTrafficActivity::key('vless', $node->id)]);
        $this->assertSame(0, (int) $this->node('empty-window')->online);
    }

    public function test_cleanup_online_status_uses_device_snapshot_ttl(): void
    {
        $this->user(1);
        $this->user(2);
        $this->user(3);
        app(DeviceStateService::class)->replaceNodeDevices(10, [
            1 => ['192.0.2.1'],
            2 => ['192.0.2.2'],
        ]);
        User::whereKey(1)->update(['last_online_at' => now()->subSeconds(DeviceStateService::TTL - 5)]);
        User::whereKey(2)->update(['last_online_at' => now()->subSeconds(DeviceStateService::TTL + 5)]);
        User::whereKey(3)->update(['online_count' => 2, 'last_online_at' => null]);

        $this->artisan('cleanup:online-status')->assertSuccessful();

        $this->assertSame(1, (int) User::find(1)->online_count);
        $this->assertSame(0, (int) User::find(2)->online_count);
        $this->assertSame(0, (int) User::find(3)->online_count);
    }

    public function test_dashboard_ignores_expired_device_entries_before_sql_cleanup(): void
    {
        $this->user(1);
        app(DeviceStateService::class)->replaceNodeDevices(10, [1 => ['192.0.2.1']]);
        Redis::hset('user_devices:1', '10:192.0.2.1', time() - DeviceStateService::TTL - 1);

        $this->assertSame(['users' => 0, 'devices' => 0], app(DeviceStateService::class)->onlineSummary());
        $this->assertSame(1, (int) User::find(1)->online_count);

        User::whereKey(1)->update(['last_online_at' => now()->subSeconds(DeviceStateService::TTL + 1)]);
        $this->artisan('cleanup:online-status')->assertSuccessful();
        $this->assertSame(0, (int) User::find(1)->online_count);
    }
}
