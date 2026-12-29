<?php

namespace Tests\Feature\Compatibility;

use App\Jobs\OrderHandleJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrderPaymentCompatibilityTest extends TestCase
{
    use RefreshDatabase, IsolatesCompatibilityInfrastructure;

    private Plan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateSettingsCache();
        admin_setting(['app_url' => 'https://panel.example.test', 'currency' => 'CNY']);
        require_once base_path('plugins-core/Epay/Plugin.php');
        $epay = new \Plugin\Epay\Plugin('epay');
        $epay->boot();
        $plugins = $this->mock(PluginManager::class);
        $plugins->shouldReceive('initializeEnabledPlugins')->andReturnNull();
        $plugins->shouldReceive('getEnabledPaymentPlugins')->andReturn([$epay]);
        Bus::fake([OrderHandleJob::class]);
        $this->plan = $this->createSalePlan([
            'name' => 'Monthly',
            'group_id' => 1,
            'transfer_enable' => 1024,
            'prices' => [Plan::PERIOD_MONTHLY => 10],
            'capacity_limit' => null,
            'show' => true,
            'sell' => true,
            'renew' => true,
        ]);
    }

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($attributes + [
            'email' => Str::random(10).'@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'balance' => 0,
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
        ]));
    }

    private function gateway(array $attributes = []): Payment
    {
        return Payment::create($attributes + [
            'payment' => 'epay',
            'uuid' => bin2hex(random_bytes(16)),
            'name' => 'channel-a',
            'enable' => true,
            'handling_fee_fixed' => 21,
            'handling_fee_percent' => 0,
            'config' => [
                'url' => 'https://gateway.invalid',
                'pid' => 'channel-a',
                'key' => 'test-channel-a',
                'type' => 'alipay',
            ],
        ]);
    }

    private function order(User $user): Order
    {
        $response = $this->postJson('/api/v1/user/order/save', [
            'plan_id' => $this->plan->id,
            'period' => 'month_price',
        ]);
        $response->assertOk()->assertJsonPath('status', 'success');
        $tradeNo = $response->json('data');
        $this->assertIsString($tradeNo);
        return Order::where('trade_no', $tradeNo)->firstOrFail();
    }

    public function test_payment_method_list_and_legacy_checkout_keep_fields_units_and_bare_response(): void
    {
        $payment = $this->gateway();
        $user = $this->user();
        Sanctum::actingAs($user);

        $methods = $this->getJson('/api/v1/user/order/getPaymentMethod')
            ->assertOk()
            ->assertJsonPath('status', 'success');
        $row = collect($methods->json('data'))->firstWhere('id', $payment->id);
        $this->assertNotNull($row);
        $this->assertSame('EPay', $row['payment']);
        $this->assertSame('channel-a', $row['name']);
        foreach (['id', 'name', 'payment', 'icon', 'handling_fee_fixed', 'handling_fee_percent'] as $key) {
            $this->assertArrayHasKey($key, $row);
        }

        $order = $this->order($user);
        $this->assertSame('monthly', $order->period);
        $this->assertSame(1000, (int) $order->total_amount);

        $checkout = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
            'method' => $payment->id,
        ])->assertOk();
        $payload = $checkout->json();
        $this->assertSame(['type', 'data'], array_keys($payload));
        $this->assertSame(1, $payload['type']);
        $this->assertStringStartsWith('https://gateway.invalid/submit.php?', $payload['data']);
        parse_str(parse_url($payload['data'], PHP_URL_QUERY), $query);
        $this->assertSame('channel-a', $query['pid']);
        $this->assertSame('10.21', $query['money']);
        $this->assertNotEmpty($query['out_trade_no']);
        $this->assertStringEndsWith('/#/order/'.$order->trade_no, $query['return_url']);
        $this->assertStringContainsString('/api/v1/guest/payment/notify/EPay/'.$payment->uuid, $query['notify_url']);

        $stringMethod = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
            'method' => (string) $payment->id,
        ])->assertOk();
        $this->assertSame(['type', 'data'], array_keys($stringMethod->json()));
        $this->assertSame(1, $stringMethod->json('type'));

        foreach (['abc', '1.5', ['1']] as $invalidMethod) {
            $this->postJson('/api/v1/user/order/checkout', [
                'trade_no' => $order->trade_no,
                'method' => $invalidMethod,
            ])->assertUnprocessable()->assertJsonValidationErrors('method');
        }
        $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => ['bad'],
            'method' => $payment->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('trade_no');
        $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
            'method' => 999999,
        ])->assertStatus(400)->assertJsonPath('status', 'fail');
        $this->assertSame(Order::STATUS_PENDING, $order->fresh()->status);
    }

    public function test_zero_amount_checkout_without_method_returns_legacy_zero_type(): void
    {
        $user = $this->user(['balance' => 1000]);
        Sanctum::actingAs($user);
        $order = $this->order($user);
        $this->assertSame(0, (int) $order->total_amount);
        $this->assertSame(0, (int) $user->fresh()->balance);

        $response = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
        ])->assertOk();
        $this->assertSame(['type' => -1, 'data' => true], $response->json());
        $this->assertSame(Order::STATUS_PROCESSING, $order->fresh()->status);
        $this->assertSame($order->trade_no, $order->fresh()->callback_no);
    }

    public function test_legacy_lowercase_notify_path_accepts_signed_callback(): void
    {
        $payment = $this->gateway();
        $user = $this->user();
        Sanctum::actingAs($user);
        $order = $this->order($user);
        $checkout = $this->postJson('/api/v1/user/order/checkout', [
            'trade_no' => $order->trade_no,
            'method' => $payment->id,
        ])->assertOk();
        parse_str(parse_url($checkout->json('data'), PHP_URL_QUERY), $link);

        $message = [
            'money' => $link['money'],
            'out_trade_no' => $link['out_trade_no'],
            'pid' => $payment->name,
            'trade_no' => 'gateway-a',
            'trade_status' => 'TRADE_SUCCESS',
        ];
        ksort($message);
        $message['sign'] = md5(urldecode(http_build_query($message)).'test-channel-a');

        $notify = $this->postJson('/api/v1/guest/payment/notify/epay/'.$payment->uuid, $message);
        $notify->assertOk();
        $this->assertSame('success', $notify->getContent());
        $paid = $order->fresh();
        $this->assertSame($payment->id, $paid->payment_id);
        $this->assertSame('gateway-a', $paid->callback_no);
        $this->assertSame(21, (int) $paid->handling_amount);
    }
}
