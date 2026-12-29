<?php

namespace Tests\Feature\Traffic;

use App\Models\Server;
use App\Services\Plugin\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TrafficBatchHookBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v2/server/traffic-batch';
    private const UUID = '8f0f2c4d-5e6a-4b7c-8d9e-0f1a2b3c4d5e';

    private Server $node;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('a', 32))]);
        admin_setting(['server_token' => 'test-token', 'server_ws_enable' => 0]);
        $this->node = Server::create([
            'name' => 'hook-boundary', 'type' => Server::TYPE_VMESS, 'host' => 'localhost',
            'port' => 443, 'server_port' => 443, 'rate' => 0.5, 'enabled' => true,
        ]);
    }

    private function payload(string $batchId = self::UUID): array
    {
        return [
            'token' => 'test-token', 'node_id' => $this->node->id,
            'batch_id' => $batchId, 'traffic' => [[1, 5, 7]],
        ];
    }

    public function test_filters_run_without_the_receipt_transaction_or_row_lock(): void
    {
        $levels = [];
        HookManager::registerFilter('traffic.process.before', function ($input) use (&$levels) {
            $levels[] = DB::transactionLevel();
            return $input;
        });
        HookManager::registerFilter('traffic.before_process', function ($input) use (&$levels) {
            $levels[] = DB::transactionLevel();
            return $input;
        });

        $this->postJson(self::URL, $this->payload())->assertOk();

        $this->assertSame([1, 1], $levels);
        $this->assertDatabaseHas('v2_traffic_batches', ['batch_id' => self::UUID]);
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 5);
    }

    public function test_failed_filter_releases_the_reservation_so_the_batch_can_be_retried(): void
    {
        $fail = true;
        HookManager::registerFilter('traffic.before_process', function ($input) use (&$fail) {
            if ($fail) {
                throw new \RuntimeException('fixture hook failure');
            }
            return $input;
        });

        $this->postJson(self::URL, $this->payload())->assertStatus(500);
        $this->assertDatabaseCount('v2_traffic_batches', 0);
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 0);

        $fail = false;
        $this->postJson(self::URL, $this->payload())->assertOk();
        $this->assertDatabaseHas('v2_traffic_batches', ['batch_id' => self::UUID, 'duplicate_count' => 0]);
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 5);
    }

    public function test_duplicate_arriving_while_the_receipt_is_pending_gets_a_retryable_status(): void
    {
        $receiptId = $this->pendingReceipt();
        Cache::put("traffic_batch_lease:{$receiptId}", 'other-worker', 120);

        $this->postJson(self::URL, $this->payload())->assertStatus(503);
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 0);
    }

    public function test_abandoned_pending_receipt_is_taken_over_after_the_lease_expires(): void
    {
        $receiptId = $this->pendingReceipt();
        Cache::put("traffic_batch_lease:{$receiptId}", 'crashed-worker', 120);

        $this->postJson(self::URL, $this->payload())->assertStatus(503);
        $this->travel(121)->seconds();
        $this->postJson(self::URL, $this->payload())->assertOk();

        $receipt = DB::table('v2_traffic_batches')->where('id', $receiptId)->first();
        $this->assertNotNull($receipt->payload);
        $this->assertSame(0, (int) $receipt->duplicate_count);
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 5);
    }

    public function test_pending_receipt_with_a_different_digest_is_a_conflict(): void
    {
        $this->pendingReceipt();

        $this->postJson(self::URL, array_replace($this->payload(), ['traffic' => [[1, 5, 8]]]))
            ->assertStatus(409);
        $this->assertSame(1, (int) DB::table('v2_traffic_batches')->value('conflict_count'));
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 0);
    }

    public function test_stale_owner_cannot_write_after_its_lease_is_taken_over(): void
    {
        $steal = true;
        HookManager::registerFilter('traffic.process.before', function ($input) use (&$steal) {
            if ($steal) {
                $id = DB::table('v2_traffic_batches')->value('id');
                Cache::put("traffic_batch_lease:{$id}", 'thief', 120);
            }
            return $input;
        });

        $this->postJson(self::URL, $this->payload())->assertStatus(503);
        $receipt = DB::table('v2_traffic_batches')->first();
        $this->assertNull($receipt->payload);
        $this->assertSame('thief', Cache::get("traffic_batch_lease:{$receipt->id}"));
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 0);

        $steal = false;
        Cache::put("traffic_batch_lease:{$receipt->id}", 'other-owner', 120);
        $this->travel(121)->seconds();
        $this->postJson(self::URL, $this->payload())->assertOk();
        $this->assertNotNull(DB::table('v2_traffic_batches')->where('id', $receipt->id)->value('payload'));
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 5);
    }

    public function test_stale_owner_acknowledges_a_successor_that_already_committed_same_digest(): void
    {
        $first = true;
        HookManager::registerFilter('traffic.process.before', function ($input) use (&$first) {
            if ($first) {
                $first = false;
                $this->travel(121)->seconds();
                app(\App\Services\TrafficBatchReceiver::class)->accept($this->node, self::UUID, [[1, 5, 7]]);
            }
            return $input;
        });
        $this->postJson(self::URL, $this->payload())->assertOk()->assertJson(['batch_id' => self::UUID]);
        $this->assertDatabaseCount('v2_traffic_batches', 1);
        $this->assertDatabaseCount('v2_traffic_batch_tasks', 5);
    }

    private function pendingReceipt(): int
    {
        $received = time();
        return DB::table('v2_traffic_batches')->insertGetId([
            'server_id' => $this->node->id, 'batch_id' => self::UUID,
            'digest' => hash('sha256', json_encode([1 => [5, 7]])),
            'source' => 'client', 'received_at' => $received, 'record_at' => $received,
            'activity_type' => $this->node->type, 'stat_server_id' => $this->node->id,
            'protocol' => $this->node->type, 'rate' => 0,
        ]);
    }
}
