<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\User;
use App\Services\StatisticalService;
use App\Services\TrafficArchiveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class TrafficRetentionWindowTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = User::withoutEvents(fn () => User::forceCreate([
            'email' => 'stat-admin@example.test', 'password' => 'fixture', 'is_admin' => true,
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => str_repeat('s', 32),
        ]));
        User::withoutEvents(fn () => User::forceCreate([
            'id' => 2, 'email' => 'stat-user@example.test', 'password' => 'fixture',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => str_repeat('u', 32),
        ]));
        Sanctum::actingAs($admin);
        $this->base = '/api/v2/'.hash('crc32b', config('app.key'));
    }

    public function test_rankings_and_user_history_are_clamped_to_the_detail_retention_window(): void
    {
        $now = time();
        $retention = TrafficArchiveService::detailRetentionStart($now);
        $old = $retention - 86400;
        $recent = $now - 3600;
        Server::withoutEvents(fn () => Server::forceCreate([
            'id' => 1, 'name' => 'stats-node', 'type' => 'vless', 'host' => 'example.test',
            'port' => 443, 'server_port' => 443, 'rate' => 1, 'enabled' => true,
        ]));
        foreach ([[$old, 100], [$recent, 50]] as [$recordAt, $bytes]) {
            DB::table('v2_stat_server')->insert([
                'server_id' => 1, 'server_type' => 'vless', 'u' => $bytes, 'd' => 0,
                'record_type' => 'd', 'record_at' => $recordAt, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('v2_stat_user')->insert([
                'user_id' => 2, 'server_rate' => 1, 'u' => $bytes, 'd' => 0,
                'record_type' => 'd', 'record_at' => $recordAt, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table(TrafficArchiveService::TABLE)->insert(['record_at' => $old, 'u' => 100, 'd' => 0]);

        $nodeRank = $this->getJson($this->base."/stat/getTrafficRank?type=node&start_time={$old}&end_time={$now}")
            ->assertOk()->assertJsonPath('truncated', true)->assertJsonCount(1, 'data');
        $this->assertEquals(50, $nodeRank->json('data.0.value'));
        $this->assertSame($retention, $nodeRank->json('retention_start'));

        $userRank = $this->getJson($this->base."/stat/getTrafficRank?type=user&start_time={$old}&end_time={$now}")
            ->assertOk()->assertJsonCount(1, 'data');
        $this->assertEquals(50, $userRank->json('data.0.value'));

        $history = $this->getJson($this->base.'/stat/getStatUser?user_id=2&pageSize=10')
            ->assertOk()->assertJsonCount(1, 'data');
        $this->assertEquals(50, $history->json('data.0.u'));
        $this->assertSame($retention, $history->json('retention_start'));

        $service = app(StatisticalService::class);
        $service->setStartAt($old);
        $service->setEndAt($now + 1);
        $this->assertEquals(50, (int) $service->getRanking('server_traffic_rank', 10)->first()->u);
        $this->assertEquals(50, (int) $service->getRanking('user_consumption_rank', 10)->first()->u);
        $serverRank = StatisticalService::getServerRank($old, $now + 1);
        $this->assertCount(1, $serverRank);
        $this->assertSame(50, (int) $serverRank[0]['total']);
    }
}
