<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\StatServer;
use App\Models\User;
use App\Services\ServerService;
use App\Services\StatisticalService;
use App\Support\ClientVersion;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PanelWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): string
    {
        Sanctum::actingAs(User::withoutEvents(fn () => User::forceCreate([
            'email' => 'operator@example.test', 'password' => 'unused', 'is_admin' => 1,
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ])));
        return '/api/v2/' . hash('crc32b', config('app.key'));
    }

    public function test_batch_generation_preserves_order_and_reports_the_first_conflicting_email(): void
    {
        $url = $this->admin() . '/user/generate';
        $params = [
            'email_prefix' => 'Team', 'email_suffix' => 'Example.com', 'generate_count' => 2,
            'password_mode' => 'random', 'plan_mode' => 'none',
        ];
        $response = $this->postJson($url, $params)->assertOk()->assertJsonPath('code', 0)
            ->assertJsonPath('data.0.email', 'team_1@example.com')
            ->assertJsonPath('data.1.email', 'team_2@example.com');
        $rows = $response->json('data');
        $this->assertSame(20, strlen($rows[0]['password']));
        $this->assertTrue(password_verify($rows[0]['password'], User::byEmail('team_1@example.com')->firstOrFail()->password));
        $this->postJson($url, $params)->assertStatus(400)
            ->assertJsonPath('message', '邮箱 team_1@example.com 已存在于系统中');

        $csv = $this->postJson($url, [
            'email_prefix' => 'Export', 'password' => 'a,bcdefg', 'password_mode' => 'specified',
            'download_csv' => 1,
        ] + $params)->assertOk()->assertDownload('users.csv')->streamedContent();
        [$header, $first, $last] = array_map(fn ($line) => str_getcsv($line, escape: '\\'), explode("\n", trim($csv)));
        $this->assertSame(['账号', '密码', '过期时间', 'UUID', '创建时间', '订阅地址'], $header);
        $this->assertSame(['export_1@example.com', 'a,bcdefg', '长期有效'], array_slice($first, 0, 3));
        $this->assertSame('export_2@example.com', $last[0]);
        $this->assertSame(User::byEmail($last[0])->firstOrFail()->uuid, $last[3]);
    }

    public function test_failed_batch_does_not_leave_earlier_users(): void
    {
        $url = $this->admin() . '/user/generate';
        User::creating(static function (User $user) {
            if ($user->email === 'rollback_2@example.com') {
                throw new \RuntimeException('Simulated save failure');
            }
        });
        $this->postJson($url, [
            'email_prefix' => 'rollback', 'email_suffix' => 'example.com', 'generate_count' => 3,
            'password_mode' => 'random', 'plan_mode' => 'none',
        ])->assertStatus(500);
        $this->assertSame(1, User::count());
    }

    public function test_dashboard_counts_child_rows_with_a_single_heartbeat_read(): void
    {
        Bus::fake();
        $node = ['type' => 'vless', 'host' => 'example.test', 'port' => 443, 'server_port' => 443, 'rate' => 1];
        $parent = Server::create(['name' => 'parent'] + $node);
        Server::create(['name' => 'child', 'parent_id' => $parent->id] + $node);
        Server::create(['name' => 'offline'] + $node);
        Cache::shouldReceive('many')->once()->andReturnUsing(function ($keys) use ($parent) {
            $this->assertCount(2, $keys);
            $key = CacheKey::get('SERVER_VLESS_LAST_CHECK_AT', $parent->id);
            $this->assertContains($key, $keys);
            return [$key => time()] + array_fill_keys($keys, null);
        });
        Cache::shouldReceive('get')->never();
        $this->assertSame(2, ServerService::countOnlineServers());
    }

    public function test_dashboard_responses_keep_distinct_names_and_equal_shared_values(): void
    {
        $api = $this->admin();
        $this->mock(\App\Services\DeviceStateService::class, function ($mock) {
            $mock->shouldReceive('onlineSummary')->twice()->andReturn(['users' => 1, 'devices' => 4]);
        });
        StatServer::create(['server_id' => 1, 'server_type' => 'vless', 'record_type' => 'd',
            'record_at' => time() - 1, 'u' => 2, 'd' => 5]);
        $old = $this->getJson($api . '/stat/getOverride')->assertOk()->json('data');
        $new = $this->getJson($api . '/stat/getStats')->assertOk()->json('data');
        foreach (['onlineNodes', 'onlineDevices', 'onlineUsers', 'todayTraffic', 'monthTraffic', 'totalTraffic'] as $key) {
            $this->assertSame($old[Str::snake($key)], $new[$key]);
        }
        $this->assertEquals(4, $new['onlineDevices']);
        $this->assertSame(1, $new['onlineUsers']);
        $this->assertEquals(7, $new['totalTraffic']['total']);
    }

    public function test_withdrawal_stats_distinguish_paid_from_pending_review_and_payment(): void
    {
        $api = $this->admin();
        $month = now()->startOfMonth()->timestamp;
        $lastMonth = now()->subMonthNoOverflow()->startOfMonth()->timestamp;
        foreach ([['paid', 300, $month], ['paid', 200, $lastMonth], ['pending_review', 400, null],
            ['pending_payment', 500, null], ['payment_failed', 100, null], ['rejected', 1000, null]] as [$status, $amount, $paidAt]) {
            DB::table('v2_withdrawal')->insert([
                'user_id' => 1, 'amount' => $amount, 'status' => $status, 'paid_at' => $paidAt,
                'withdraw_method' => 'test', 'withdraw_account' => 'test',
                'created_at' => $lastMonth, 'updated_at' => time(),
            ]);
        }
        $this->getJson($api . '/stat/getStats')->assertOk()
            ->assertJsonPath('data.currentMonthWithdrawalPaid', 300)
            ->assertJsonPath('data.lastMonthWithdrawalPaid', 200)
            ->assertJsonPath('data.withdrawalPendingReview', 400)
            ->assertJsonPath('data.withdrawalPendingPayment', 600);
        $this->getJson($api . '/stat/getOverride')->assertOk()
            ->assertJsonPath('data.commission_month_withdrawal_paid', 300);
    }

    public function test_dashboard_and_legacy_overview_use_payment_date_for_income(): void
    {
        $api = $this->admin();
        $today = strtotime('today');
        $month = strtotime(date('Y-m-01'));
        DB::table('v2_order')->insert([
            'created_at' => $month - 300, 'updated_at' => $today, 'paid_at' => $today,
            'status' => 3, 'total_amount' => 123, 'trade_no' => (string) Str::uuid(),
            'user_id' => 1, 'plan_id' => 1, 'period' => 'month_price', 'type' => 1,
        ]);
        $this->getJson($api.'/stat/getStats')->assertOk()
            ->assertJsonPath('data.todayIncome', 123)->assertJsonPath('data.currentMonthIncome', 123);
        $this->getJson($api.'/stat/getOverride')->assertOk()
            ->assertJsonPath('data.day_income', 123)->assertJsonPath('data.month_income', 123);
        $orders = $this->getJson($api.'/stat/getOrder')->assertOk()->json('data');
        $this->assertSame([], $orders['list']);
        $this->assertNull($orders['summary']['start_date']);
        $this->assertNull($orders['summary']['end_date']);
    }

    public function test_listing_the_schedule_does_not_report_a_scheduler_heartbeat(): void
    {
        $key = CacheKey::get('SCHEDULE_LAST_CHECK_AT', null);
        Cache::forget($key);
        $this->artisan('schedule:list')->assertSuccessful();
        $this->assertNull(Cache::get($key));

        $schedule = app(\Illuminate\Console\Scheduling\Schedule::class);
        $event = collect($schedule->events())->firstWhere('description', 'scheduler-heartbeat');
        $this->assertNotNull($event);
        $event->run(app());
        $this->assertGreaterThanOrEqual(time() - 5, Cache::get($key));
    }

    public function test_daily_aggregates_separate_creation_and_payment_and_exclude_the_end(): void
    {
        $service = new StatisticalService();
        $service->setStartAt(1000);
        $service->setEndAt(2000);
        $this->assertSame(0, $service->generateStatData()['paid_total']);
        foreach ([[999, 1000, 3, 30], [1000, 2000, 3, 40], [1500, 1500, 2, 50]] as [$created, $paid, $status, $amount]) {
            DB::table('v2_order')->insert(['created_at' => $created, 'updated_at' => $paid, 'paid_at' => $paid,
                'status' => $status, 'total_amount' => $amount, 'trade_no' => (string) Str::uuid(),
                'user_id' => 1, 'plan_id' => 1, 'period' => 'month_price', 'type' => 1]);
        }
        DB::table('v2_commission_log')->insert(['invite_user_id' => 1, 'user_id' => 2, 'trade_no' => (string) Str::uuid(),
            'order_amount' => 200, 'get_amount' => 15, 'created_at' => 1000, 'updated_at' => 1000]);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $stats = $service->generateStatData();
        $this->assertCount(5, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertEquals([
            'order_count' => 2, 'order_total' => 90, 'paid_count' => 1, 'paid_total' => 30,
            'commission_count' => 1, 'commission_total' => 15,
            'register_count' => 0, 'invite_count' => 0, 'transfer_used_total' => 0,
        ], $stats);
    }

    public function test_client_versions_keep_legacy_and_normal_payloads(): void
    {
        admin_setting(['windows_version' => 'win', 'macos_version' => 'mac', 'android_version' => 'android']);
        foreach (['tidalab/4.0.0', 'tunnelab/4.0.0'] as $legacy) {
            $this->assertSame('mac', ClientVersion::forUserAgent($legacy)['version']);
            $this->assertSame('win', ClientVersion::forUserAgent("$legacy Win64")['version']);
            $this->assertCount(2, ClientVersion::forUserAgent($legacy));
        }
        $normal = ClientVersion::forUserAgent('normal');
        $this->assertCount(6, $normal);
        $this->assertSame('android', $normal['android_version']);
    }
}
