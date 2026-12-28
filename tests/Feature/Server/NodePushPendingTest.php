<?php

namespace Tests\Feature\Server;

use App\Models\Server;
use App\Services\NodeRegistry;
use App\Services\NodeSyncService;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Mockery;
use Tests\TestCase;
use Workerman\Connection\TcpConnection;

class NodePushPendingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Redis::hdel(NodeSyncService::PENDING_PUSH_KEY, '1', '2', '3', '4', '5', '6', '7', '8', '9');
    }

    private function node(array $fields = []): Server
    {
        return Server::withoutEvents(fn () => Server::forceCreate($fields + [
            'name' => 'pending-node', 'type' => 'vless', 'host' => 'example.test', 'port' => 443,
            'server_port' => 443, 'rate' => 1, 'enabled' => true, 'group_ids' => ['9'],
        ]));
    }

    public function test_offline_config_update_records_a_pending_sync_for_the_node(): void
    {
        $node = $this->node();
        $this->assertFalse(NodeSyncService::isNodeOnline($node->id));

        NodeSyncService::notifyConfigUpdated($node->id);

        $this->assertNotNull(Redis::hget(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id));
        $this->assertGreaterThanOrEqual(1, NodeSyncService::pendingPushCount());
    }

    public function test_publish_failure_while_online_records_a_pending_sync(): void
    {
        $node = $this->node();
        Cache::put(NodeWorker::HEARTBEAT_CACHE_KEY, time(), 30);
        Cache::put("node_ws_alive:{$node->id}", 'owner', 120);
        Redis::shouldReceive('publish')->once()->andThrow(new \RuntimeException('redis down'));
        Redis::shouldReceive('hset')->once()
            ->with(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id, Mockery::type('string'))
            ->andReturn(1);

        NodeSyncService::notifyConfigUpdated($node->id);
    }

    public function test_worker_replay_resends_full_sync_and_clears_the_pending_marker(): void
    {
        $node = $this->node();
        Redis::hset(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id, (string) time());
        $events = [];
        $conn = Mockery::mock(TcpConnection::class);
        $conn->wsOwner = 'owner-replay';
        $conn->machineId = null;
        $conn->machineNodeIds = [];
        $conn->shouldReceive('send')->andReturnUsing(function ($payload) use (&$events) {
            $events[] = json_decode($payload, true);
            return true;
        });
        NodeRegistry::add($node->id, $conn);
        Cache::put("node_ws_alive:{$node->id}", $conn->wsOwner, 120);
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $method = (new \ReflectionClass(NodeWorker::class))->getMethod('publishPendingNodeSyncs');
        try {
            $method->invoke($worker);
            $this->assertSame(['sync.config', 'sync.users'], array_column($events, 'event'));
            $this->assertFalse(Redis::hget(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id));
        } finally {
            NodeRegistry::remove($node->id, $conn);
        }
    }

    public function test_replay_drops_markers_for_removed_nodes(): void
    {
        Redis::hset(NodeSyncService::PENDING_PUSH_KEY, '999999', (string) time());
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $method = (new \ReflectionClass(NodeWorker::class))->getMethod('publishPendingNodeSyncs');
        $method->invoke($worker);
        $this->assertFalse(Redis::hget(NodeSyncService::PENDING_PUSH_KEY, '999999'));
    }

    public function test_failed_full_sync_send_keeps_the_pending_marker(): void
    {
        $node = $this->node();
        Redis::hset(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id, (string) time());
        $conn = Mockery::mock(TcpConnection::class);
        $conn->wsOwner = 'owner-failed';
        $conn->machineId = null;
        $conn->machineNodeIds = [];
        $conn->shouldReceive('send')->andReturn(false);
        NodeRegistry::add($node->id, $conn);
        Cache::put("node_ws_alive:{$node->id}", $conn->wsOwner, 120);
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $method = (new \ReflectionClass(NodeWorker::class))->getMethod('publishPendingNodeSyncs');
        try {
            $method->invoke($worker);
            $this->assertNotFalse(Redis::hget(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id));
        } finally {
            NodeRegistry::remove($node->id, $conn);
        }
    }

    public function test_full_sync_keeps_a_newer_pending_generation(): void
    {
        $node = $this->node();
        $old = (string) (time() - 1);
        $new = (string) time();
        Redis::hset(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id, $old);
        $conn = Mockery::mock(TcpConnection::class);
        $conn->wsOwner = 'owner-generation';
        $conn->machineId = null;
        $conn->machineNodeIds = [];
        $conn->shouldReceive('send')->andReturnUsing(function () use ($node, $new) {
            Redis::hset(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id, $new);
            return true;
        });
        NodeRegistry::add($node->id, $conn);
        Cache::put("node_ws_alive:{$node->id}", $conn->wsOwner, 120);
        $worker = (new \ReflectionClass(NodeWorker::class))->newInstanceWithoutConstructor();
        $method = (new \ReflectionClass(NodeWorker::class))->getMethod('publishPendingNodeSyncs');
        try {
            $method->invoke($worker);
            $this->assertSame($new, (string) Redis::hget(NodeSyncService::PENDING_PUSH_KEY, (string) $node->id));
        } finally {
            NodeRegistry::remove($node->id, $conn);
        }
    }
}
