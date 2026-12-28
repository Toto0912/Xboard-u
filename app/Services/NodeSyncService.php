<?php

namespace App\Services;

use App\Jobs\RefreshNodeUsersJob;
use App\Models\Server;
use App\Models\ServerMachine;
use App\Models\User;
use App\Support\NodeRosterLock;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;

class NodeSyncService
{
    public const MACHINE_AUTH_CHANGED = 'machine.auth.changed';
    public const NODE_REVOKED = 'node.revoke';
    public const PENDING_PUSH_KEY = 'node:push_pending';
    public const PENDING_PUSH_TTL = 604800;

    public static function markPendingPush(int $nodeId, string $reason): void
    {
        try {
            Redis::hset(self::PENDING_PUSH_KEY, (string) $nodeId, (string) time());
        } catch (\Throwable $e) {
            Log::warning('[NodePush] Failed to record pending push', [
                'node_id' => $nodeId, 'reason' => $reason, 'exception' => $e::class,
            ]);
        }
        Log::info('[NodePush] Deferred sync for node', ['node_id' => $nodeId, 'reason' => $reason]);
    }

    public static function pendingPushAt(int $nodeId): ?string
    {
        try {
            $value = Redis::hget(self::PENDING_PUSH_KEY, (string) $nodeId);
            return is_string($value) && $value !== '' ? $value : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function clearPendingPush(int $nodeId, ?string $expectedQueuedAt = null): void
    {
        try {
            if ($expectedQueuedAt !== null
                && (string) Redis::hget(self::PENDING_PUSH_KEY, (string) $nodeId) !== $expectedQueuedAt) {
                return;
            }
            Redis::hdel(self::PENDING_PUSH_KEY, (string) $nodeId);
        } catch (\Throwable $e) {
            Log::warning('[NodePush] Failed to clear pending push', [
                'node_id' => $nodeId, 'exception' => $e::class,
            ]);
        }
    }

    public static function pendingPushCount(): int
    {
        try {
            return (int) Redis::hlen(self::PENDING_PUSH_KEY);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    public static function notifyMachineCredentialsChanged(int $machineId): void
    {
        DB::afterCommit(fn () => self::pushMachine($machineId, self::MACHINE_AUTH_CHANGED, []));
    }

    /**
     * Check if node has active WS connection
     */
    public static function isNodeOnline(int $nodeId): bool
    {
        $nodeKey = "node_ws_alive:{$nodeId}";
        $workerKey = \App\WebSocket\NodeWorker::HEARTBEAT_CACHE_KEY;
        $state = Cache::many([$workerKey, $nodeKey]);
        return !empty($state[$workerKey]) && !empty($state[$nodeKey]);
    }

    /**
     * Push node config update
     */
    public static function notifyConfigUpdated(int $nodeId): void
    {
        $node = Server::query()->useWritePdo()->find($nodeId);
        if (!$node || !$node->enabled)
            return;

        if (!self::isNodeOnline($nodeId)) {
            self::markPendingPush($nodeId, 'offline');
            return;
        }

        self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);
    }

    /**
     * Push all users to all nodes in the group
     */
    public static function notifyUsersUpdatedByGroup(int $groupId, bool $retryOnFailure = false): int
    {
        $servers = Server::whereInGroup($groupId)->useWritePdo()->get();

        $notified = 0;
        foreach ($servers as $server) {
            if (self::pushNodeUsers($server, $retryOnFailure)) $notified++;
        }
        return $notified;
    }

    public static function queueRosterRefreshes(array $groupIds): void
    {
        $queued = [];
        foreach ($groupIds as $groupId) {
            foreach (Server::whereInGroup($groupId)->useWritePdo()->pluck('id') as $nodeId) {
                if (!isset($queued[$nodeId])) {
                    $queued[$nodeId] = true;
                    RefreshNodeUsersJob::dispatch((int) $nodeId);
                }
            }
        }
    }

    public static function pushNodeUsers(Server $server, bool $retryOnFailure = false): bool
    {
        return self::publishRoster($server->id, false, $retryOnFailure);
    }

    /**
     * Push user changes (add/remove) to affected nodes
     */
    public static function notifyUserChanged(User $user): void
    {
        if ($user->group_id) {
            self::syncUserIdsInGroup([$user->id], $user->group_id);
        }
    }

    /**
     * Push removal for multiple users from a specific group's online nodes.
     */
    public static function notifyUsersRemovedFromGroup(array $userIds, int $groupId, bool $retryOnFailure = false): int
    {
        $normalizedIds = array_values(array_unique(array_filter(
            array_map('intval', $userIds),
            fn (int $id): bool => $id > 0
        )));
        if ($normalizedIds === [] || $groupId <= 0) {
            return 0;
        }
        return self::syncUserIdsInGroup($normalizedIds, $groupId, $retryOnFailure);
    }

    private static function syncUserIdsInGroup(array $ids, int $groupId, bool $retryOnFailure = false): int
    {
        // Plugins can base their decision on other users in the same roster.
        if (HookManager::hasHook('server.users.get')) {
            return self::notifyUsersUpdatedByGroup($groupId, $retryOnFailure);
        }

        $notified = 0;
        foreach (Server::whereInGroup($groupId)->useWritePdo()->pluck('id') as $nodeId) {
            if (!self::isNodeOnline($nodeId)) {
                self::markPendingPush((int) $nodeId, 'offline');
                continue;
            }

            $sent = NodeRosterLock::run($nodeId, static function () use ($nodeId, $ids, $retryOnFailure) {
                $node = Server::query()->useWritePdo()->find($nodeId);
                if (!$node) return false;

                foreach (array_chunk($ids, 500) as $chunk) {
                    $authorized = ServerService::getAuthorizedUserRows($node, $chunk);
                    $removed = array_values(array_diff($chunk, $authorized->pluck('id')->all()));
                    if ($removed) {
                        self::push($nodeId, 'sync.user.delta', [
                            'action' => 'remove',
                            'users' => array_map(static fn (int $id) => ['id' => $id], $removed),
                        ], $retryOnFailure);
                    }
                    if ($authorized->isNotEmpty()) {
                        self::push($nodeId, 'sync.user.delta', [
                            'action' => 'add',
                            'users' => $authorized->all(),
                        ], $retryOnFailure);
                    }
                }
                return true;
            });
            if ($sent) $notified++;
        }
        return $notified;
    }

    /**
     * Push user removal from a specific group's nodes
     */
    public static function notifyUserRemovedFromGroup(int $userId, int $groupId): void
    {
        self::notifyUsersRemovedFromGroup([$userId], $groupId);
    }

    /**
     * Full sync: push config + users to a node
     */
    public static function notifyFullSync(int $nodeId): void
    {
        self::publishRoster($nodeId, true);
    }

    public static function notifyStandaloneNodeDisabled(int $nodeId): void
    {
        try {
            app(DeviceStateService::class)->clearAllNodeDevices($nodeId);
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Failed to clear devices for disabled node#{$nodeId}", [
                'exception' => $e::class,
            ]);
        }
        self::push($nodeId, self::NODE_REVOKED, ['reason' => 'disabled']);
    }

    public static function notifyStandaloneNodeDeleted(int $nodeId): void
    {
        $revoked = NodeRosterLock::run($nodeId, static function () use ($nodeId) {
            if (Server::query()->useWritePdo()->whereKey($nodeId)->exists()) return false;
            self::push($nodeId, 'sync.users', ['users' => []]);
            self::push($nodeId, self::NODE_REVOKED, ['reason' => 'deleted']);
            return true;
        });
        if (!$revoked) {
            return;
        }
        try {
            app(DeviceStateService::class)->clearAllNodeDevices($nodeId);
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Failed to clear devices for deleted node#{$nodeId}", [
                'exception' => $e::class,
            ]);
        }
    }

    private static function publishRoster(int $nodeId, bool $includeConfig, bool $retryOnFailure = false): bool
    {
        if (!self::isNodeOnline($nodeId)) {
            self::markPendingPush($nodeId, 'offline');
            return false;
        }

        return NodeRosterLock::run($nodeId, static function () use ($nodeId, $includeConfig, $retryOnFailure) {
            $node = Server::query()->useWritePdo()->find($nodeId);
            if (!$node) return false;
            if ($includeConfig) {
                self::push($nodeId, 'sync.config', ['config' => ServerService::buildNodeConfig($node)]);
            }
            $users = ServerService::getAvailableUsers($node)->all();
            self::push($nodeId, 'sync.users', ['users' => $users], $retryOnFailure);
            return true;
        });
    }

    /**
     * Notify machine that its node set has changed.
     * Always publishes via Redis so the WS process can update its in-memory registry.
     */
    public static function notifyMachineNodesChanged(int $machineId): void
    {
        $machine = ServerMachine::query()->useWritePdo()->find($machineId);

        $nodeList = [];
        if ($machine) {
            $nodes = ServerService::getMachineNodes($machine);
            $nodeList = $nodes->map(fn($n) => [
                'id' => $n->id,
                'type' => $n->type,
                'name' => $n->name,
            ])->values()->toArray();
        }

        // Always publish via Redis so the WS process can update its in-memory registry
        self::pushMachine($machineId, 'sync.nodes', ['nodes' => $nodeList]);
    }

    /**
     * Publish a push command to Redis — picked up by the Workerman WS server
     */
    public static function push(int $nodeId, string $event, array $data, bool $retryOnFailure = false): void
    {
        try {
            $result = Redis::publish('node:push', json_encode([
                'node_id' => $nodeId,
                'event' => $event,
                'data' => $data,
            ], JSON_THROW_ON_ERROR));
            if ($result === false) throw new \RuntimeException('Redis did not accept the notification');
        } catch (\Throwable $e) {
            if (str_starts_with($event, 'sync.')) {
                self::markPendingPush($nodeId, 'publish_failed');
            }
            if ($retryOnFailure) throw $e;
            Log::warning("[NodePush] Redis publish failed: {$e->getMessage()}", [
                'node_id' => $nodeId,
                'event' => $event,
            ]);
        }
    }

    /**
     * Publish a machine-level push command to Redis — picked up by the Workerman WS server
     */
    public static function pushMachine(int $machineId, string $event, array $data): void
    {
        try {
            Redis::publish('node:push', json_encode([
                'machine_id' => $machineId,
                'event' => $event,
                'data' => $data,
            ]));
        } catch (\Throwable $e) {
            Log::warning("[NodePush] Redis machine publish failed: {$e->getMessage()}", [
                'machine_id' => $machineId,
                'event' => $event,
            ]);
        }
    }
}
