<?php

namespace App\Services;

use App\Models\Server;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class TrafficBatchReceiver
{
    public const SOURCE_LEGACY = 'legacy';
    public const SOURCE_CLIENT = 'client';
    // The existing daily stat tables store user_id and server_id as signed INTEGER.
    private const MAX_STAT_ID = 2147483647;
    private const RECEIPT_LEASE_TTL = 120;

    public function accept(Server $node, mixed $batchId, mixed $rows): string
    {
        abort_unless(is_string($batchId) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $batchId),
            422, 'Expected a lowercase v4 batch UUID');
        abort_unless(is_array($rows) && array_is_list($rows) && count($rows) >= 1 && count($rows) <= 1000,
            422, 'Expected 1 to 1000 traffic rows');
        $data = [];
        foreach ($rows as $row) {
            abort_unless(is_array($row) && array_is_list($row) && count($row) === 3
                && is_int($row[0]) && $row[0] > 0 && !isset($data[$row[0]]), 422, 'Invalid or duplicate user ID');
            $data[$row[0]] = [$row[1], $row[2]];
        }
        $this->totals($data);
        ksort($data);
        $digest = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $received = now()->toImmutable();

        $key = ['server_id' => $node->id, 'batch_id' => $batchId];
        $owner = Str::random(32);
        $claimedReceiptId = null;
        try {
            // The unique insert serializes duplicate submissions before any traffic filters execute.
            // The receipt is only reserved here; hooks run after this transaction so they never hold its row lock.
            [$receiptId, $conflict, $pending] = DB::transaction(function () use ($node, $key, $digest, $received, $owner, &$claimedReceiptId) {
                $receipts = DB::table('v2_traffic_batches');
                $inserted = $receipts->insertOrIgnore($key + [
                    'source' => self::SOURCE_CLIENT, 'digest' => $digest, 'received_at' => $received->timestamp,
                    'record_at' => $received->startOfDay()->timestamp,
                    'activity_type' => $node->type, 'stat_server_id' => $node->id,
                    'protocol' => $node->type, 'rate' => 0,
                ]);
                $receipt = $receipts->where($key)->lockForUpdate()->first(['id', 'digest', 'payload', 'completed_at']);
                if (!$receipt) {
                    throw new \RuntimeException('Traffic receipt could not be reserved');
                }
                if (!$inserted) {
                    if ($receipt->payload === null && $receipt->completed_at === null) {
                        if (!hash_equals($receipt->digest, $digest)) {
                            $receipts->increment('conflict_count');
                            return [null, true, false];
                        }
                        $leaseKey = self::leaseKey((int) $receipt->id);
                        if (Cache::get($leaseKey) !== null) {
                            return [null, false, true];
                        }
                        Cache::put($leaseKey, $owner, self::RECEIPT_LEASE_TTL);
                        $claimedReceiptId = (int) $receipt->id;
                        return [$claimedReceiptId, false, false];
                    }
                    $conflict = !hash_equals($receipt->digest, $digest);
                    $receipts->increment($conflict ? 'conflict_count' : 'duplicate_count');
                    return [null, $conflict, false];
                }
                $receiptId = (int) $receipt->id;
                Cache::put(self::leaseKey($receiptId), $owner, self::RECEIPT_LEASE_TTL);
                $claimedReceiptId = $receiptId;
                return [$receiptId, false, false];
            }, 3);
        } catch (\Throwable $e) {
            if ($claimedReceiptId !== null) {
                $this->releaseLease($claimedReceiptId, $owner);
            }
            throw $e;
        }
        abort_if($pending, 503, 'Traffic batch is still being processed');
        abort_if($conflict, 409, 'Batch ID already received with different traffic');
        if ($receiptId === null) {
            return $batchId;
        }

        try {
            $server = $node->toArray();
            $server['rate'] = $node->getCurrentRate($received);
            // Keep the single-argument filter contract; external effects can key on this identity.
            $server['traffic_batch'] = $key;
            $filtered = HookManager::filter('traffic.process.before', [$server, $node->type, $data]);
            $filtered[0]['traffic_batch'] = $key;
            [$server, $protocol, $usage] = HookManager::filter('traffic.before_process', $filtered);
            abort_unless(is_array($usage) && count($usage) <= 1000 && is_string($protocol) && $protocol !== ''
                && strlen($protocol) <= 11 && isset($server['id'], $server['rate'])
                && filter_var($server['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_STAT_ID]]) !== false
                && is_numeric($server['rate']), 422, 'Invalid filtered traffic metadata');
            $rate = (float) $server['rate'];
            abort_unless(is_finite($rate) && $rate >= 0 && $rate <= 99999999.99, 422, 'Invalid traffic rate');
            [$up, $down] = $this->totals($usage, $rate);
            ksort($usage);
            $payload = json_encode($usage, JSON_THROW_ON_ERROR);
            $activityUsers = json_encode(ServerTrafficActivity::activeUsers($data), JSON_THROW_ON_ERROR);

            DB::transaction(function () use ($receiptId, $received, $rate, $protocol, $server, $up, $down, $payload, $activityUsers, $owner, $digest) {
                // All reservation, submission and release operations serialize on the receipt row.
                $receipt = DB::table('v2_traffic_batches')->where('id', $receiptId)->lockForUpdate()->first();
                abort_unless($receipt, 503, 'Traffic batch reservation expired');
                abort_unless(hash_equals($receipt->digest, $digest), 409, 'Batch ID already received with different traffic');
                if ($receipt->payload !== null || $receipt->completed_at !== null) {
                    return; // A successor already committed this exact batch.
                }
                abort_unless(Cache::get(self::leaseKey($receiptId)) === $owner, 503, 'Traffic batch lease was taken over');
                DB::table('v2_traffic_batches')->where('id', $receiptId)->update([
                    'rate' => $rate, 'protocol' => $protocol, 'stat_server_id' => $server['id'],
                    'raw_u' => $up, 'raw_d' => $down,
                    'payload' => $payload,
                    'activity_users' => $activityUsers,
                ]);
                $this->stageTasks($receiptId, $received->timestamp, true);
            }, 3);
        } catch (\Throwable $e) {
            $this->releaseLease($receiptId, $owner, true);
            throw $e;
        }
        $this->releaseLease($receiptId, $owner);
        DB::afterCommit(fn () => $this->dispatchReceipt($receiptId));
        return $batchId;
    }

    /**
     * The caller has recorded raw activity and invoked the two legacy hooks once on the whole report.
     * Each HTTP submission is independent. Only retries of the resulting jobs share an identity.
     */
    public function acceptLegacy(int $nodeId, string $nodeType, array $server, mixed $protocol, array $data, int $day): bool
    {
        if (!is_string($protocol) || $protocol === '' || strlen($protocol) > 11
            || !isset($server['id'], $server['rate']) || !is_numeric($server['rate'])
            || filter_var($server['id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_STAT_ID]]) === false) {
            Log::warning('Traffic batch legacy fallback', ['node_id' => $nodeId, 'reason' => 'invalid_metadata']);
            return false;
        }
        $rate = (float) $server['rate'];
        if (!is_finite($rate) || $rate < 0 || $rate > 99999999.99) {
            Log::warning('Traffic batch legacy fallback', ['node_id' => $nodeId, 'reason' => 'invalid_rate']);
            return false;
        }

        $chunks = array_chunk($data, 1000, true);
        try {
            $totals = array_map(fn ($chunk) => $this->totals($chunk, $rate), $chunks);
        } catch (HttpException $e) {
            // Some external legacy filters return fractional byte values. Preserve their existing queue contract.
            Log::warning('Traffic batch legacy fallback', [
                'node_id' => $nodeId, 'reason' => 'non_integer_bytes', 'error' => $e->getMessage(),
            ]);
            return false;
        }

        $received = now()->timestamp;
        DB::transaction(function () use ($nodeId, $nodeType, $server, $protocol, $rate, $day, $received, $chunks, $totals) {
            foreach ($chunks as $index => $chunk) {
                $payload = json_encode($chunk, JSON_THROW_ON_ERROR);
                $id = DB::table('v2_traffic_batches')->insertGetId([
                    'server_id' => $nodeId, 'batch_id' => (string) Str::uuid(), 'digest' => hash('sha256', $payload),
                    'source' => self::SOURCE_LEGACY, 'received_at' => $received, 'record_at' => $day, 'activity_type' => $nodeType,
                    'stat_server_id' => $server['id'], 'protocol' => $protocol, 'rate' => $rate,
                    'raw_u' => $totals[$index][0], 'raw_d' => $totals[$index][1], 'payload' => $payload,
                ]);
                $this->stageTasks($id, $received, false);
                DB::afterCommit(fn () => $this->dispatchReceipt($id));
            }
        }, 3);
        return true;
    }

    private static function leaseKey(int $receiptId): string
    {
        return "traffic_batch_lease:{$receiptId}";
    }

    private function releaseLease(int $receiptId, string $owner, bool $discardPending = false): void
    {
        try {
            DB::transaction(function () use ($receiptId, $owner, $discardPending) {
                $query = DB::table('v2_traffic_batches')->where('id', $receiptId);
                $receipt = $query->lockForUpdate()->first();
                // Missing/rolled-back reservations expire naturally; do not affect a new owner.
                if (!$receipt || Cache::get(self::leaseKey($receiptId)) !== $owner) {
                    return;
                }
                if ($discardPending && $receipt->payload === null && $receipt->completed_at === null) {
                    $query->delete();
                }
                Cache::forget(self::leaseKey($receiptId));
            }, 3);
        } catch (\Throwable $error) {
            // Cleanup failure cannot reverse the durable receipt or mask the original exception.
            report($error);
        }
    }

    private function stageTasks(int $receiptId, int $receivedAt, bool $withActivity): void
    {
        $kinds = ['usage', 'user_stat', 'server_stat', 'quota_check'];
        if ($withActivity) {
            $kinds[] = 'activity';
        }
        $tasks = [];
        foreach ($kinds as $kind) {
            $tasks[] = ['receipt_id' => $receiptId, 'kind' => $kind,
                'available_at' => $kind === 'quota_check' ? null : $receivedAt];
        }
        DB::table('v2_traffic_batch_tasks')->insert($tasks);
    }

    private function dispatchReceipt(int $id): void
    {
        try {
            TrafficBatchOutbox::dispatchDue($id);
        } catch (\Throwable $error) {
            // A queue outage cannot reverse committed work. The scheduler will redispatch it.
            report($error);
        }
    }

    private function totals(array $data, ?float $rate = null): array
    {
        $totals = [0, 0];
        foreach ($data as $id => $bytes) {
            abort_unless(is_int($id) && $id > 0 && $id <= self::MAX_STAT_ID
                && is_array($bytes) && array_is_list($bytes) && count($bytes) === 2,
                422, 'Invalid traffic row');
            foreach ($bytes as $direction => $count) {
                abort_unless(is_int($count) && $count >= 0 && $count <= PHP_INT_MAX - $totals[$direction],
                    422, 'Traffic bytes exceed signed integer range');
                abort_if($rate !== null && $count * $rate >= (float) PHP_INT_MAX, 422, 'Rated traffic exceeds integer range');
                $totals[$direction] += $count;
            }
            abort_if($rate === null && $bytes === [0, 0], 422, 'Empty traffic row');
        }
        return $totals;
    }
}
