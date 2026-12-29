<?php

namespace Tests\Feature\Compatibility;

use App\Models\Order;
use App\Models\Plan;
use App\Models\User;
use App\Services\OrderService;
use App\Services\PlanService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanOrderCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($attributes + [
            'email' => Str::random(10).'@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'balance' => 0,
            'transfer_enable' => 10000,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
        ]));
    }

    private function plan(array $attributes = []): Plan
    {
        return $this->createSalePlan($attributes + [
            'name' => 'Compat Plan',
            'group_id' => 1,
            'transfer_enable' => 1048576,
            'speed_limit' => 100,
            'device_limit' => 3,
            'prices' => [
                Plan::PERIOD_MONTHLY => 10,
                Plan::PERIOD_QUARTERLY => 25,
                Plan::PERIOD_HALF_YEARLY => 45,
                Plan::PERIOD_YEARLY => 80,
                Plan::PERIOD_TWO_YEARLY => 150,
                Plan::PERIOD_THREE_YEARLY => 210,
                Plan::PERIOD_ONETIME => 100,
                Plan::PERIOD_RESET_TRAFFIC => 5,
            ],
            'show' => true,
            'sell' => true,
            'renew' => true,
            'sort' => 1,
            'capacity_limit' => null,
            'tags' => ['compat'],
            'content' => 'transfer {{transfer}} speed {{speed}} devices {{devices}} {{reset_method}}',
        ]);
    }

    public function test_public_and_user_plan_lists_keep_legacy_price_keys_and_units(): void
    {
        $plan = $this->plan();
        $user = $this->user();

        foreach (['/api/v1/guest/plan/fetch', '/api/v1/user/plan/fetch'] as $path) {
            auth()->forgetGuards();
            if (str_starts_with($path, '/api/v1/user/')) {
                Sanctum::actingAs($user);
            }
            $response = $this->getJson($path)->assertOk()->assertJsonPath('status', 'success');
            $data = $response->json('data');
            $this->assertCount(1, $data);
            $row = $data[0];
            $this->assertSame($plan->id, $row['id']);
            $this->assertSame('Compat Plan', $row['name']);
            $this->assertEquals(1000, $row['month_price']);
            $this->assertEquals(2500, $row['quarter_price']);
            $this->assertEquals(4500, $row['half_year_price']);
            $this->assertEquals(8000, $row['year_price']);
            $this->assertEquals(15000, $row['two_year_price']);
            $this->assertEquals(21000, $row['three_year_price']);
            $this->assertEquals(10000, $row['onetime_price']);
            $this->assertEquals(500, $row['reset_price']);
            $this->assertSame(1048576, $row['transfer_enable']);
            $this->assertSame(100, $row['speed_limit']);
            $this->assertSame(3, $row['device_limit']);
            $this->assertNull($row['capacity_limit']);
            $this->assertTrue($row['show']);
            $this->assertTrue($row['sell']);
            $this->assertTrue($row['renew']);
            $this->assertSame(['compat'], $row['tags']);
            $this->assertStringNotContainsString('{{', $row['content']);
            $this->assertStringContainsString('transfer 1048576', $row['content']);
            $this->assertStringContainsString('speed 100', $row['content']);
            $this->assertStringContainsString('devices 3', $row['content']);
            $this->assertArrayHasKey('created_at', $row);
            $this->assertArrayHasKey('updated_at', $row);
        }

        auth()->forgetGuards();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/plan/fetch?id='.$plan->id)
            ->assertOk()
            ->assertJsonPath('data.id', $plan->id)
            ->assertJsonPath('data.month_price', 1000);
    }

    public function test_legacy_period_keys_purchase_and_order_resources_keep_contract(): void
    {
        $plan = $this->plan();
        $cases = [
            'month_price' => ['monthly', 1000],
            'quarter_price' => ['quarterly', 2500],
            'half_year_price' => ['half_yearly', 4500],
            'year_price' => ['yearly', 8000],
            'two_year_price' => ['two_yearly', 15000],
            'three_year_price' => ['three_yearly', 21000],
            'onetime_price' => ['onetime', 10000],
        ];
        foreach ($cases as $legacy => [$stored, $cents]) {
            $user = $this->user();
            Sanctum::actingAs($user);
            $tradeNo = $this->postJson('/api/v1/user/order/save', [
                'plan_id' => $plan->id,
                'period' => $legacy,
            ])->assertOk()->assertJsonPath('status', 'success')->json('data');
            $this->assertIsString($tradeNo);
            $order = Order::where('trade_no', $tradeNo)->firstOrFail();
            $this->assertSame($stored, $order->period, $legacy);
            $this->assertSame($cents, (int) $order->total_amount, $legacy);
            $this->assertSame(Order::TYPE_NEW_PURCHASE, $order->type, $legacy);
        }

        $member = $this->user([
            'plan_id' => $plan->id,
            'group_id' => 1,
            'expired_at' => time() + 86400,
            'transfer_enable' => 1024,
        ]);
        Sanctum::actingAs($member);
        $tradeNo = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id,
            'period' => 'reset_price',
        ])->assertOk()->json('data');
        $resetOrder = Order::where('trade_no', $tradeNo)->firstOrFail();
        $this->assertSame('reset_traffic', $resetOrder->period);
        $this->assertSame(Order::TYPE_RESET_TRAFFIC, $resetOrder->type);
        $this->assertSame(500, (int) $resetOrder->total_amount);

        $renew = $this->user([
            'plan_id' => $plan->id,
            'group_id' => 1,
            'expired_at' => time() + 86400,
            'transfer_enable' => 1024,
        ]);
        Sanctum::actingAs($renew);
        $renewNo = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id,
            'period' => 'month_price',
        ])->assertOk()->json('data');
        $renewOrder = Order::where('trade_no', $renewNo)->firstOrFail();
        $this->assertSame(Order::TYPE_RENEWAL, $renewOrder->type);
        $this->assertSame(1000, (int) $renewOrder->total_amount);

        $this->getJson('/api/v1/user/order/fetch')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.0.id', $renewOrder->id)
            ->assertJsonPath('data.0.period', 'month_price')
            ->assertJsonPath('data.0.plan.month_price', 1000);
        $this->getJson('/api/v1/user/order/detail?trade_no='.$renewNo)
            ->assertOk()
            ->assertJsonPath('data.period', 'month_price')
            ->assertJsonPath('data.status', Order::STATUS_PENDING);
        $this->getJson('/api/v1/user/order/check?trade_no='.$renewNo)
            ->assertOk()
            ->assertJsonPath('data', Order::STATUS_PENDING);
        $this->postJson('/api/v1/user/order/cancel', ['trade_no' => $renewNo])
            ->assertOk()
            ->assertJsonPath('data', true);
        $this->assertSame(Order::STATUS_CANCELLED, $renewOrder->fresh()->status);
    }

    public function test_period_mapping_and_invalid_requests_fail_without_side_effects(): void
    {
        $this->assertSame('monthly', PlanService::getPeriodKey('month_price'));
        $this->assertSame('monthly', PlanService::getPeriodKey('monthly'));
        $this->assertSame('month_price', PlanService::getLegacyPeriod('monthly'));

        $plan = $this->plan();
        $user = $this->user();
        Sanctum::actingAs($user);

        $internal = OrderService::createFromRequest($user, $plan, 'yearly');
        $this->assertSame('yearly', $internal->period);
        $this->assertSame(8000, (int) $internal->total_amount);
        $internal->delete();

        $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id,
            'period' => 'weekly',
        ])->assertUnprocessable()->assertJsonValidationErrors('period');
        $this->assertSame(0, Order::count());

        $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $plan->id,
            'period' => 'month_price',
            'coupon_code' => 'NOT-EXISTS',
        ])->assertStatus(400)->assertJsonPath('status', 'fail');
        $this->assertSame(0, Order::count());

        $limited = $this->plan([
            'name' => 'Monthly only',
            'prices' => [Plan::PERIOD_MONTHLY => 10],
        ]);
        $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $limited->id,
            'period' => 'quarter_price',
        ])->assertStatus(400)->assertJsonPath('status', 'fail');
        $this->assertSame(0, Order::count());
        $this->assertSame(0, (int) $user->fresh()->balance);
        $this->assertNull($user->fresh()->plan_id);
    }
}
