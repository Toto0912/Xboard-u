<?php

namespace Tests\Feature\Admin;

use App\Jobs\SyncUserGroupJob;
use App\Models\Plan;
use App\Models\Server;
use App\Models\User;
use App\WebSocket\NodeWorker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserModuleAuditTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($attributes + [
            'email' => Str::random(10).'@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
        ]));
    }

    private function root(): string
    {
        Sanctum::actingAs($this->user(['is_admin' => true]));
        return '/api/v2/'.hash('crc32b', config('app.key')).'/user';
    }

    public function test_details_preserve_legacy_cents_with_explicit_yuan_opt_in(): void
    {
        $root = $this->root();
        $user = $this->user(['balance' => 1234, 'commission_balance' => 567]);
        $this->getJson($root.'/getUserInfoById?id='.$user->id)->assertOk()
            ->assertJsonPath('data.balance', 1234)->assertJsonPath('data.commission_balance', 567);
        $this->getJson($root.'/getUserInfoById?id='.$user->id.'&amount_unit=yuan')->assertOk()
            ->assertJsonPath('data.balance', 12.34)->assertJsonPath('data.commission_balance', 5.67)
            ->assertJsonPath('data.amount_unit', 'yuan');
        $this->postJson($root.'/fetch', ['filter' => [['id' => 'id', 'value' => 'eq:'.$user->id]]])
            ->assertOk()->assertJsonPath('data.0.balance', 12.34)->assertJsonPath('data.0.commission_balance', 5.67);
        $this->getJson($root.'/getUserInfoById?id=999999')->assertStatus(400)
            ->assertJsonPath('message', '用户不存在');
        $this->getJson($root.'/getUserInfoById?id=1.5')->assertUnprocessable();
        $this->postJson($root.'/resetSecret', ['id' => [$user->id]])->assertUnprocessable();
        $this->assertSame($user->token, $user->fresh()->token);
    }

    public function test_missing_explicit_plan_does_not_create_single_or_batch_users(): void
    {
        $root = $this->root();
        $data = [
            'email_prefix' => 'audit', 'email_suffix' => 'example.test', 'plan_id' => 999999,
            'password_mode' => 'random', 'plan_mode' => 'explicit',
        ];
        $this->postJson($root.'/generate', $data)->assertStatus(400);
        $this->postJson($root.'/generate', $data + ['generate_count' => 2])->assertStatus(400);
        $this->assertSame(1, User::count());
        $plan = Plan::create(['name' => 'audit', 'group_id' => 7, 'transfer_enable' => 10, 'capacity_limit' => 0]);
        $this->postJson($root.'/generate', array_replace($data, ['plan_id' => $plan->id]))->assertOk();
        $this->assertSame($plan->id, User::byEmail('audit@example.test')->firstOrFail()->plan_id);
    }

    public function test_non_string_passwords_are_rejected_without_account_changes(): void
    {
        $root = $this->root();
        $user = $this->user();
        $this->postJson($root.'/update', ['id' => $user->id, 'password' => array_fill(0, 8, 'x')])->assertUnprocessable();
        $this->postJson($root.'/generate', ['email_prefix' => 'audit', 'email_suffix' => 'example.test', 'password' => ['invalid']])->assertUnprocessable();
        $this->assertSame('unused', $user->fresh()->password);
        $this->assertSame(2, User::count());
    }

    public function test_export_distinguishes_expired_permanent_and_no_plan(): void
    {
        $root = $this->root();
        $expired = $this->user(['plan_id' => 7, 'expired_at' => 0]);
        $permanent = $this->user(['plan_id' => 7, 'expired_at' => null]);
        $none = $this->user(['plan_id' => null, 'expired_at' => 0]);
        $csv = $this->postJson($root.'/dumpCSV', ['scope' => 'selected', 'user_ids' => [$expired->id, $permanent->id, $none->id]])
            ->assertOk()->streamedContent();
        $rows = array_map(fn ($line) => str_getcsv($line, escape: '\\'), explode("\n", trim($csv)));
        $this->assertSame('已到期', $rows[1][5]);
        $this->assertSame('长期有效', $rows[2][5]);
        $this->assertSame('无订阅', $rows[3][5]);
    }

    public function test_failed_bulk_ban_notification_queues_retry_that_reads_latest_authorization(): void
    {
        $root = $this->root();
        $user = $this->user(['plan_id' => 7, 'group_id' => 7, 'expired_at' => null, 'transfer_enable' => 100]);
        $node = Server::withoutEvents(fn () => Server::create([
            'name' => 'audit-node', 'type' => 'vless', 'host' => 'example.test',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'group_ids' => [7],
        ]));
        Cache::put(NodeWorker::HEARTBEAT_CACHE_KEY, time(), 30);
        Cache::put("node_ws_alive:{$node->id}", true, 60);
        Bus::fake([SyncUserGroupJob::class]);
        Redis::shouldReceive('publish')->once()->andThrow(new \RuntimeException('temporary outage'));
        $this->postJson($root.'/ban', ['scope' => 'selected', 'user_ids' => [$user->id]])->assertOk();
        $this->assertTrue($user->fresh()->banned);
        Bus::assertDispatchedTimes(SyncUserGroupJob::class, 1);
        $job = Bus::dispatched(SyncUserGroupJob::class)->first();
        // The user was unbanned before the queued retry: send current authorization, not stale removal.
        User::whereKey($user->id)->update(['banned' => false]);
        Redis::shouldReceive('publish')->once()->withArgs(function ($channel, $payload) use ($user) {
            $event = json_decode($payload, true);
            return $channel === 'node:push' && $event['data']['action'] === 'add'
                && $event['data']['users'][0]['id'] === $user->id;
        })->andReturn(1);
        $job->handle();
    }
}
