<?php

namespace Tests\Feature\Admin;

use App\Contracts\PaymentInterface;
use App\Models\Order;
use App\Models\OrderPaymentAttempt;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\User;
use App\Services\Plugin\AbstractPlugin;
use App\Services\Plugin\HookManager;
use App\Services\Plugin\PluginManager;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentModuleAuditTest extends TestCase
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
            'transfer_enable' => 0,
            'u' => 0,
            'd' => 0,
            'banned' => 0,
        ]));
    }

    private function root(): string
    {
        Sanctum::actingAs($this->user(['is_admin' => true]));
        return '/api/v2/'.hash('crc32b', config('app.key')).'/payment';
    }

    private function payment(array $attributes = []): Payment
    {
        return Payment::create($attributes + [
            'payment' => 'EPay',
            'uuid' => Str::random(16),
            'name' => '易支付',
            'icon' => null,
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'secret'],
            'notify_domain' => null,
            'handling_fee_fixed' => null,
            'handling_fee_percent' => null,
            'enable' => true,
            'sort' => null,
        ]);
    }

    private function order(Payment $payment): Order
    {
        $buyer = $this->user();
        $plan = $this->createSalePlan([
            'name' => 'audit',
            'group_id' => 1,
            'transfer_enable' => 100,
            'prices' => ['monthly' => 10],
            'show' => true,
            'sell' => true,
        ]);
        return Order::create([
            'user_id' => $buyer->id,
            'plan_id' => $plan->id,
            'type' => Order::TYPE_NEW_PURCHASE,
            'period' => Plan::PERIOD_MONTHLY,
            'trade_no' => uniqid('pay_', true),
            'total_amount' => 1000,
            'balance_amount' => 0,
            'status' => Order::STATUS_PENDING,
            'payment_id' => $payment->id,
            'commission_status' => 0,
            'commission_balance' => 0,
            'created_at' => time(),
            'updated_at' => time(),
        ]);
    }

    public function test_referenced_channels_can_be_deleted_and_order_keeps_channel_name(): void
    {
        $root = $this->root();
        $referenced = $this->payment(['name' => '使用中']);
        $order = $this->order($referenced);
        $order->update(['payment_name' => '使用中']);

        $this->postJson($root.'/drop', ['id' => $referenced->id])->assertOk()->assertJsonPath('data', true);
        $this->assertDatabaseMissing('v2_payment', ['id' => $referenced->id]);
        $this->assertSame('使用中', $order->fresh()->payment_name);

        $byAttempt = $this->payment(['name' => '报价引用']);
        OrderPaymentAttempt::create([
            'order_id' => $order->id,
            'payment_id' => $byAttempt->id,
            'total_amount' => 1000,
            'handling_amount' => null,
            'created_at' => time(),
        ]);
        $this->postJson($root.'/drop', ['id' => $byAttempt->id])->assertOk();
        $this->assertDatabaseMissing('v2_payment', ['id' => $byAttempt->id]);

        $byReceipt = $this->payment(['name' => '回执引用']);
        DB::table('v2_order_payment_receipts')->insert([
            'order_id' => $order->id, 'trade_no' => $order->trade_no, 'payment_id' => $byReceipt->id,
            'attempt_id' => null, 'reference_hash' => str_repeat('a', 64), 'transaction_no' => 'tx-1',
            'callback_no' => 'tx-1', 'kind' => 'applied', 'expected_amount' => 1000,
            'verified_amount' => 1000, 'quote_currency' => null, 'received_at' => time(),
        ]);
        $this->postJson($root.'/drop', ['id' => $byReceipt->id])->assertOk();
        $this->assertDatabaseMissing('v2_payment', ['id' => $byReceipt->id]);

        $byCancelled = $this->payment(['name' => '取消单到账引用']);
        DB::table('v2_cancelled_order_payments')->insert([
            'order_id' => $order->id, 'trade_no' => $order->trade_no, 'payment_id' => $byCancelled->id,
            'reference_hash' => str_repeat('b', 64), 'transaction_no' => 'tx-2', 'callback_no' => 'tx-2',
            'expected_amount' => 1000, 'received_at' => time(),
        ]);
        $this->postJson($root.'/drop', ['id' => $byCancelled->id])->assertOk();
        $this->assertDatabaseMissing('v2_payment', ['id' => $byCancelled->id]);

        $unused = $this->payment(['name' => '未使用']);
        $this->postJson($root.'/drop', ['id' => $unused->id])->assertOk()->assertJsonPath('data', true);
        $this->assertDatabaseMissing('v2_payment', ['id' => $unused->id]);

        $this->postJson($root.'/drop', ['id' => [$unused->id]])->assertStatus(400);
    }

    public function test_admin_payment_endpoints_reject_invalid_ids_and_sort_rolls_back(): void
    {
        $root = $this->root();
        $first = $this->payment(['name' => 'A', 'sort' => 1]);
        $second = $this->payment(['name' => 'B', 'sort' => 2]);

        $this->postJson($root.'/show', ['id' => [$first->id]])->assertStatus(400);
        $this->postJson($root.'/show', ['id' => 'not-a-number'])->assertStatus(400);
        $this->postJson($root.'/show', ['id' => $first->id])->assertOk();
        $this->assertFalse($first->fresh()->enable);

        $this->postJson($root.'/save', [
            'id' => [$first->id],
            'name' => 'A',
            'payment' => 'EPay',
            'config' => ['pid' => '1'],
        ])->assertStatus(400);
        $this->postJson($root.'/getPaymentForm', ['payment' => ['EPay']])->assertStatus(400);
        $this->postJson($root.'/getPaymentForm', ['payment' => 'EPay', 'id' => [$first->id]])->assertStatus(400);
        $this->postJson($root.'/drop', ['id' => 'bad'])->assertStatus(400);

        foreach ([
            ['a' => $first->id],
            [$first->id, $first->id],
            [0],
            ['bad'],
            [[$first->id]],
        ] as $ids) {
            $this->postJson($root.'/sort', ['ids' => $ids])->assertUnprocessable();
        }

        $this->postJson($root.'/sort', ['ids' => [$second->id, 99999]])->assertStatus(500);
        $this->assertSame(1, (int) $first->fresh()->sort);
        $this->assertSame(2, (int) $second->fresh()->sort);

        $this->postJson($root.'/sort', ['ids' => [$second->id, $first->id]])->assertOk();
        $this->assertSame(1, (int) $second->fresh()->sort);
        $this->assertSame(2, (int) $first->fresh()->sort);
    }

    public function test_save_validates_config_notify_domain_and_allows_channel_changes(): void
    {
        $root = $this->root();
        admin_setting(['app_url' => 'https://panel.example.test']);

        $payload = [
            'name' => '易支付主通道',
            'payment' => 'EPay',
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'secret'],
            'notify_domain' => 'https://notify.example.test/',
            'handling_fee_percent' => '1.5',
        ];
        $this->postJson($root.'/save', $payload)->assertOk();
        $payment = Payment::where('name', '易支付主通道')->firstOrFail();
        $this->assertSame('https://notify.example.test', $payment->notify_domain);
        $this->assertSame('EPay', $payment->payment);

        $this->getJson($root.'/fetch')->assertOk()
            ->assertJsonPath('data.0.notify_url', 'https://notify.example.test/api/v1/guest/payment/notify/EPay/'.$payment->uuid);

        $this->postJson($root.'/save', ['id' => $payment->id, 'name' => '易支付主通道2'] + $payload)->assertOk();
        $this->assertSame('易支付主通道2', $payment->fresh()->name);

        DB::table('v2_order_payment_attempts')->insert([
            'order_id' => 100, 'payment_id' => $payment->id, 'total_amount' => 100, 'created_at' => time(),
        ]);
        $this->postJson($root.'/save', ['id' => $payment->id, 'config' => ['pid' => 1001, 'key' => 'secret']] + $payload)
            ->assertOk();
        $this->postJson($root.'/save', ['id' => $payment->id, 'config' => ['pid' => 1001, 'key' => 'rotated']] + $payload)
            ->assertOk();
        $this->assertSame('rotated', $payment->fresh()->config['key']);

        $this->postJson($root.'/save', ['id' => $payment->id, 'payment' => 'MGate'] + $payload)
            ->assertOk();
        $this->assertSame('MGate', $payment->fresh()->payment);
        $this->postJson($root.'/save', ['id' => $payment->id, 'payment' => 'UnknownGateway'] + $payload)
            ->assertStatus(422);
        $this->assertSame('MGate', $payment->fresh()->payment);

        $this->postJson($root.'/save', ['payment' => 'UnknownGateway'] + $payload)->assertStatus(422);
        $this->postJson($root.'/save', ['name' => str_repeat('长', 256)] + $payload)->assertUnprocessable();
        $this->postJson($root.'/save', ['config' => 'not-json'] + $payload)->assertStatus(422);
        $this->postJson($root.'/save', ['config' => '"scalar"'] + $payload)->assertStatus(422);
        $this->postJson($root.'/save', ['notify_domain' => 'https://notify.example.test/path'] + $payload)->assertStatus(422);
        $this->postJson($root.'/save', ['notify_domain' => 'ftp://notify.example.test'] + $payload)->assertStatus(422);

        $this->postJson($root.'/save', array_replace($payload, [
            'name' => 'JSON配置',
            'config' => '{"url":"https://pay.example.test","pid":"1002"}',
        ]))->assertOk();
        $this->assertSame(['url' => 'https://pay.example.test', 'pid' => '1002'], Payment::where('name', 'JSON配置')->firstOrFail()->config);
    }

    public function test_pay_uses_single_slash_for_notify_domain_and_callback_errors_are_unified(): void
    {
        $payment = $this->payment(['notify_domain' => 'https://notify.example.test/']);
        $captured = new \ArrayObject();
        $plugin = new class('fake') extends AbstractPlugin implements PaymentInterface {
            public static \ArrayObject $captured;
            public function boot(): void {}
            public function form(): array { return []; }
            public function pay($order): array {
                self::$captured[] = $order;
                return ['type' => 1, 'data' => 'https://pay.example.test/checkout'];
            }
            public function notify($params) { return false; }
        };
        $plugin::$captured = $captured;
        HookManager::registerFilter('available_payment_methods', static fn ($methods) => $methods + ['EPay' => ['plugin_code' => 'fake']]);
        $manager = $this->mock(PluginManager::class);
        $manager->shouldReceive('initializeEnabledPlugins')->andReturnNull();
        $manager->shouldReceive('getEnabledPaymentPlugins')->andReturn([$plugin]);
        try {
            admin_setting(['app_url' => 'https://panel.example.test']);
            $service = new PaymentService('EPay', $payment->id);
            $service->pay([
                'trade_no' => 'order-1',
                'merchant_reference' => 'pref-1',
                'quote_currency' => null,
                'total_amount' => 1000,
                'user_id' => 1,
                'stripe_token' => null,
            ]);
        } finally {
            HookManager::remove('available_payment_methods');
            HookManager::remove('payment.notify.before');
        }
        $this->assertSame(
            'https://notify.example.test/api/v1/guest/payment/notify/EPay/'.$payment->uuid,
            (string) $captured[0]['notify_url']
        );

        $this->postJson('/api/v1/guest/payment/notify/temp/any')->assertStatus(500)->assertJsonPath('message', 'fail');
        $this->postJson('/api/v1/guest/payment/notify/EPay/missing-uuid')->assertStatus(500)->assertJsonPath('message', 'fail');

        HookManager::register('payment.notify.before', static function () {
            throw new \RuntimeException('hook failure');
        });
        $this->postJson('/api/v1/guest/payment/notify/EPay/'.$payment->uuid)->assertStatus(500)->assertJsonPath('message', 'fail');
        HookManager::remove('payment.notify.before');
    }
}
