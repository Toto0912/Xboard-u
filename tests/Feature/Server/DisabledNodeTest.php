<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Models\User;
use App\Services\DeviceStateService;
use App\Services\NodeRegistry;
use App\Services\NodeSyncService;
use App\Services\ServerService;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class DisabledNodeTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'disabled-test-token';

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        Redis::flushdb();
        admin_setting(['server_token' => self::TOKEN]);
        Cache::put(NodeWorker::HEARTBEAT_CACHE_KEY, time(), 30);
    }

    private function node(array $fields = []): Server
    {
        return Server::withoutEvents(fn () => Server::forceCreate($fields + [
            'name' => 'node', 'type' => 'vless', 'host' => 'example.test', 'port' => 443,
            'server_port' => 443, 'rate' => 1, 'enabled' => true, 'group_ids' => ['7'],
        ]));
    }

    private function user(int $id = 1): User
    {
        return User::withoutEvents(fn () => User::forceCreate([
            'id' => $id, 'email' => "disabled-node-{$id}@example.test", 'password' => 'test-hash',
            'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
            'token' => sprintf('%032d', $id), 'group_id' => 7, 'plan_id' => 1,
            'transfer_enable' => 100, 'u' => 0, 'd' => 0, 'online_count' => 0,
            'expired_at' => null, 'banned' => 0,
        ]));
    }

    public function test_disabled_standalone_node_is_rejected_by_http_endpoints(): void
    {
        $disabled = $this->node(['enabled' => false]);
        $auth = ['token' => self::TOKEN, 'node_id' => $disabled->id];

        $this->postJson('/api/v2/server/handshake', $auth)->assertStatus(410)
            ->assertHeader('X-Xboard-Node-State', 'revoked')
            ->assertJson(['message' => 'Node is disabled']);
        $this->postJson('/api/v2/server/report', $auth)
            ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked');
        $this->getJson('/api/v2/server/config?' . http_build_query($auth))
            ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked');
        $this->getJson('/api/v2/server/user?' . http_build_query($auth))
            ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked');
        $this->getJson('/api/v1/server/UniProxy/config?' . http_build_query($auth))
            ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked')
            ->assertJson(['message' => 'Node is disabled']);
        $this->getJson('/api/v1/server/UniProxy/user?' . http_build_query($auth))
            ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked');
        $this->postJson('/api/v1/server/UniProxy/alive?' . http_build_query($auth), [1 => ['192.0.2.1']])
            ->assertStatus(410)->assertHeader('X-Xboard-Node-State', 'revoked');

        $enabled = $this->node(['code' => 'enabled-code']);
        $this->getJson('/api/v1/server/UniProxy/config?node_id=enabled-code&token=' . self::TOKEN)->assertOk();
        $this->getJson('/api/v2/server/handshake?node_id=' . $enabled->id . '&token=' . self::TOKEN)->assertOk();
    }

    public function test_websocket_authentication_rejects_disabled_standalone_node(): void
    {
        $node = $this->node(['enabled' => false]);
        $conn = Mockery::mock(TcpConnection::class);
        $conn->shouldReceive('close')->once()->withArgs(function ($payload) {
            $message = json_decode($payload, true);
            return ($message['event'] ?? null) === 'error' && ($message['data']['code'] ?? null) === 403;
        });
        $conn->shouldNotReceive('send');
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(NodeWorker::class, 'authenticateNode');
        $method->setAccessible(true);
        $method->invoke($worker, $conn, ['token' => self::TOKEN, 'node_id' => (string) $node->id]);
        $this->assertNull(NodeRegistry::get($node->id));
        $this->assertFalse(Cache::has("node_ws_alive:{$node->id}"));
    }

    public function test_disabling_standalone_node_clears_devices_and_restores_on_enable(): void
    {
        $user = $this->user(1);
        $node = $this->node();
        $state = app(DeviceStateService::class);
        $state->replaceNodeDevices($node->id, [1 => ['192.0.2.1']]);
        $this->assertSame(1, (int) User::find(1)->online_count);
        $this->assertSame([1], ServerService::getAvailableUsers($node)->pluck('id')->all());

        $node->update(['enabled' => false]);
        $this->assertFalse((bool) $node->fresh()->enabled);
        $this->assertSame(0, $state->getDeviceCount(1));
        $this->assertSame(0, (int) $user->fresh()->online_count);
        $this->assertTrue(ServerService::getAvailableUsers($node->fresh())->isEmpty());

        $node->update(['enabled' => true]);
        $this->assertSame([1], ServerService::getAvailableUsers($node->fresh())->pluck('id')->all());
    }

    public function test_disabling_standalone_node_publishes_revoke_event(): void
    {
        $node = $this->node();
        $state = Mockery::mock(DeviceStateService::class);
        $state->shouldReceive('clearAllNodeDevices')->once()->with($node->id);
        $this->app->instance(DeviceStateService::class, $state);
        $messages = [];
        Redis::shouldReceive('publish')->once()->andReturnUsing(function ($channel, $payload) use (&$messages) {
            $messages[] = json_decode($payload, true);
            return 1;
        });
        $node->update(['enabled' => false]);
        $this->assertSame($node->id, $messages[0]['node_id']);
        $this->assertSame(NodeSyncService::NODE_REVOKED, $messages[0]['event']);
        $this->assertSame('disabled', $messages[0]['data']['reason']);
    }

    public function test_revoke_closes_standalone_connection_and_clears_state(): void
    {
        $this->user(1);
        $node = $this->node();
        app(DeviceStateService::class)->replaceNodeDevices($node->id, [1 => ['192.0.2.1']]);
        $conn = Mockery::mock(TcpConnection::class);
        $conn->machineId = null;
        $conn->wsOwner = 'owner-1';
        Cache::put("node_ws_alive:{$node->id}", 'owner-1', 120);
        NodeRegistry::add($node->id, $conn);
        $conn->shouldReceive('close')->once()->withArgs(function ($payload) {
            $message = json_decode($payload, true);
            return ($message['event'] ?? null) === 'error' && ($message['data']['code'] ?? null) === 403;
        });
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(NodeWorker::class, 'revokeNode');
        $method->setAccessible(true);
        $method->invoke($worker, $node->id);
        $this->assertNull(NodeRegistry::get($node->id));
        $this->assertFalse(Cache::has("node_ws_alive:{$node->id}"));
        $this->assertSame(0, app(DeviceStateService::class)->getDeviceCount(1));
    }

    public function test_legacy_alive_endpoint_replaces_the_complete_device_snapshot(): void
    {
        $this->user(1);
        $this->user(2);
        $node = $this->node();
        $url = '/api/v1/server/UniProxy/alive?node_id=' . $node->id . '&token=' . self::TOKEN;
        $service = app(DeviceStateService::class);

        $this->postJson($url, [1 => ['192.0.2.1'], 2 => ['192.0.2.22']])->assertOk();
        $this->assertEqualsCanonicalizing([1, 2], array_keys($service->getNodeDevices($node->id)));

        $this->postJson($url, [1 => ['192.0.2.9']])->assertOk();
        $this->assertSame([1 => ['192.0.2.9']], $service->getNodeDevices($node->id));
        $this->assertSame(1, (int) User::find(1)->online_count);
        $this->assertSame(0, (int) User::find(2)->online_count);

        $this->call('POST', $url, [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], '{}')
            ->assertOk();
        $this->assertSame([], $service->getNodeDevices($node->id));
    }

    public function test_deleting_standalone_node_clears_device_state(): void
    {
        $user = $this->user(1);
        $node = $this->node();
        $state = app(DeviceStateService::class);
        $state->replaceNodeDevices($node->id, [1 => ['192.0.2.1']]);
        $this->assertSame(1, $state->getDeviceCount(1));
        $this->assertSame(1, (int) $user->fresh()->online_count);

        $node->delete();

        $this->assertNull(Server::find($node->id));
        $this->assertSame(0, $state->getDeviceCount(1));
        $this->assertSame(0, (int) $user->fresh()->online_count);
    }
}
