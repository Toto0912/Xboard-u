<?php

namespace Tests\Feature\Admin;

use App\Models\Payment;
use App\Models\User;
use App\Services\PaymentService;
use App\Services\Plugin\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PaymentGatewayAliasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        admin_setting(['app_url' => 'https://panel.example.test']);
        require_once base_path('plugins-core/Epay/Plugin.php');
        require_once base_path('plugins-core/AlipayF2f/Plugin.php');
        $epay = new \Plugin\Epay\Plugin('epay');
        $epay->boot();
        $alipay = new \Plugin\AlipayF2f\Plugin('alipay_f2f');
        $alipay->boot();
        $plugins = $this->mock(PluginManager::class);
        $plugins->shouldReceive('initializeEnabledPlugins')->andReturnNull();
        $plugins->shouldReceive('getEnabledPaymentPlugins')->andReturn([$epay, $alipay]);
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

    private function adminRoot(): string
    {
        Sanctum::actingAs($this->user(['is_admin' => true]));
        return '/api/v2/'.hash('crc32b', config('app.key')).'/payment';
    }

    private function payment(array $attributes = []): Payment
    {
        return Payment::create($attributes + [
            'payment' => 'epay',
            'uuid' => Str::random(16),
            'name' => '易支付 · 支付宝',
            'icon' => null,
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'secret', 'type' => 'alipay'],
            'notify_domain' => null,
            'handling_fee_fixed' => null,
            'handling_fee_percent' => null,
            'enable' => true,
            'sort' => null,
        ]);
    }

    public function test_legacy_gateway_channel_can_be_loaded_and_saved_as_canonical_name(): void
    {
        $root = $this->adminRoot();
        $legacy = $this->payment(['payment' => 'epay', 'name' => '易支付 · 支付宝']);

        $this->postJson($root.'/getPaymentForm', ['payment' => 'epay', 'id' => $legacy->id])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        $list = $this->getJson($root.'/fetch')->assertOk()->json('data');
        $row = collect($list)->firstWhere('id', $legacy->id);
        $this->assertNotNull($row);
        $this->assertSame('EPay', $row['payment']);
        $this->assertStringContainsString('/payment/notify/EPay/'.$legacy->uuid, $row['notify_url']);

        $this->postJson($root.'/save', [
            'id' => $legacy->id,
            'name' => '易支付 · 支付宝（改）',
            'payment' => 'epay',
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'rotated', 'type' => 'alipay'],
        ])->assertOk()->assertJsonPath('data', true);

        $fresh = $legacy->fresh();
        $this->assertSame('EPay', $fresh->payment);
        $this->assertSame('易支付 · 支付宝（改）', $fresh->name);
        $this->assertSame('rotated', $fresh->config['key']);
    }

    public function test_legacy_aliases_are_resolved_by_service_and_save(): void
    {
        $root = $this->adminRoot();
        $this->assertSame('AlipayF2F', PaymentService::resolvePaymentMethod('alipay_f2f'));
        $this->assertSame('MGate', PaymentService::resolvePaymentMethod('mgate'));
        $this->assertSame('BTCPay', PaymentService::resolvePaymentMethod('btcpay'));
        $this->assertSame('CoinPayments', PaymentService::resolvePaymentMethod('coinpayments'));

        $legacy = $this->payment(['payment' => 'alipay_f2f', 'name' => '支付宝当面付']);
        $this->postJson($root.'/save', [
            'id' => $legacy->id,
            'name' => '支付宝当面付',
            'payment' => 'alipay_f2f',
            'config' => ['app_id' => '123', 'private_key' => 'private', 'public_key' => 'public'],
        ])->assertOk();
        $this->assertSame('AlipayF2F', $legacy->fresh()->payment);

        $service = new PaymentService('epay', $this->payment()->id);
        $this->assertSame('EPay', $service->method);

        $this->postJson($root.'/save', [
            'name' => 'Unknown',
            'payment' => 'unknown_gateway',
            'config' => ['url' => 'https://pay.example.test'],
        ])->assertStatus(422)->assertJsonPath('message', '不支持的支付方式');
    }

    public function test_enabled_legacy_channel_is_listed_for_user_checkout(): void
    {
        $legacy = $this->payment(['payment' => 'epay', 'name' => '历史易支付', 'enable' => true]);
        $this->payment(['payment' => 'mgate', 'name' => '历史 MGate', 'enable' => false]);

        Sanctum::actingAs($this->user());
        $this->getJson('/api/v1/user/order/getPaymentMethod')
            ->assertOk()
            ->assertJsonFragment(['id' => $legacy->id, 'payment' => 'EPay']);
    }

    public function test_migration_normalizes_legacy_gateway_names(): void
    {
        $legacy = $this->payment(['payment' => 'epay']);
        $lowerAlipay = $this->payment(['payment' => 'alipay_f2f']);
        $upper = $this->payment(['payment' => 'EPay']);

        $migration = require database_path('migrations/2026_12_28_000010_normalize_payment_gateway_names.php');
        $migration->up();

        $this->assertSame('EPay', $legacy->fresh()->payment);
        $this->assertSame('AlipayF2F', $lowerAlipay->fresh()->payment);
        $this->assertSame('EPay', $upper->fresh()->payment);
    }
}
