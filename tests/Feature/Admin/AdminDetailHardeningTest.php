<?php

namespace Tests\Feature\Admin;

use App\Models\Coupon;
use App\Models\GiftCardCode;
use App\Models\GiftCardTemplate;
use App\Models\Knowledge;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminDetailHardeningTest extends TestCase
{
    use RefreshDatabase;

    private function adminRoot(): string
    {
        $admin = User::withoutEvents(fn () => User::forceCreate([
            'email' => 'admin@example.test',
            'password' => 'unused',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'is_admin' => 1,
        ]));
        Sanctum::actingAs($admin);
        return '/api/v2/'.hash('crc32b', config('app.key'));
    }

    public function test_knowledge_endpoints_return_business_errors_and_roll_back_sort(): void
    {
        $root = $this->adminRoot();
        $this->getJson($root.'/knowledge/fetch?id=999999')
            ->assertStatus(400)->assertJsonPath('message', '知识不存在');

        $article = ['category' => 'Guides', 'title' => 'Title', 'body' => 'Body', 'language' => 'en-US', 'show' => true];
        $this->postJson($root.'/knowledge/save', ['id' => 999999] + $article)
            ->assertStatus(400)->assertJsonPath('message', '知识不存在');

        $first = Knowledge::create($article + ['sort' => 5]);
        $second = Knowledge::create(array_merge($article, ['title' => 'Title 2']) + ['sort' => 6]);
        $this->postJson($root.'/knowledge/sort', ['ids' => [$first->id, 999999]])
            ->assertStatus(400)->assertJsonPath('message', '知识不存在');
        $this->assertSame(5, (int) $first->fresh()->sort);
        $this->postJson($root.'/knowledge/sort', ['ids' => ['bad']])->assertUnprocessable();
    }

    public function test_config_secrets_are_masked_preserved_and_revealable(): void
    {
        $root = $this->adminRoot();
        admin_setting([
            'app_url' => 'https://panel.example.test',
            'server_token' => 'server-secret-token-123456',
            'email_password' => 'mail-secret',
            'telegram_bot_token' => 'tg-secret',
        ]);

        $config = $this->getJson($root.'/config/fetch')->assertOk()->json('data');
        $this->assertSame('********', $config['server']['server_token']);
        $this->assertSame('********', $config['email']['email_password']);
        $this->assertSame('********', $config['telegram']['telegram_bot_token']);
        $this->assertSame('https://panel.example.test', $config['site']['app_url']);

        $this->postJson($root.'/config/save', [
            'server_token' => '********',
            'email_password' => '********',
            'telegram_bot_token' => '********',
            'app_name' => 'Renamed',
        ])->assertOk();
        $this->assertSame('server-secret-token-123456', admin_setting('server_token'));
        $this->assertSame('mail-secret', admin_setting('email_password'));
        $this->assertSame('tg-secret', admin_setting('telegram_bot_token'));
        $this->assertSame('Renamed', admin_setting('app_name'));

        $this->postJson($root.'/config/revealSecret', ['key' => 'server_token'])
            ->assertOk()->assertJsonPath('data.value', 'server-secret-token-123456');
        $this->postJson($root.'/config/revealSecret', ['key' => 'app_name'])->assertUnprocessable();
    }

    public function test_payment_config_secrets_are_masked_and_preserved_on_edit(): void
    {
        $root = $this->adminRoot();
        $payment = Payment::create([
            'payment' => 'EPay',
            'uuid' => Str::random(8),
            'name' => '主渠道',
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1001', 'key' => 'secret-key'],
            'enable' => true,
        ]);

        $row = collect($this->getJson($root.'/payment/fetch')->assertOk()->json('data'))
            ->firstWhere('id', $payment->id);
        $this->assertSame('********', $row['config']['key']);
        $this->assertSame('1001', $row['config']['pid']);

        $this->postJson($root.'/payment/save', [
            'id' => $payment->id,
            'name' => '主渠道2',
            'payment' => 'EPay',
            'config' => ['url' => 'https://pay.example.test', 'pid' => '1002', 'key' => '********'],
        ])->assertOk();
        $fresh = $payment->fresh();
        $this->assertSame('secret-key', $fresh->config['key']);
        $this->assertSame('1002', $fresh->config['pid']);
        $this->assertSame('主渠道2', $fresh->name);
    }

    public function test_admin_list_pagination_is_bounded_and_enveloped(): void
    {
        $root = $this->adminRoot();
        $this->postJson($root.'/order/fetch', ['pageSize' => 101])->assertUnprocessable();
        $this->postJson($root.'/coupon/fetch', ['pageSize' => 101])->assertUnprocessable();
        $this->postJson($root.'/ticket/fetch', ['pageSize' => 101])->assertUnprocessable();
        $this->getJson($root.'/stat/getStatUser?user_id=1&pageSize=101')->assertUnprocessable();
        $this->getJson($root.'/system/getAuditLog?page_size=101')->assertUnprocessable();

        $this->postJson($root.'/ticket/fetch', ['current' => 1, 'pageSize' => 10])->assertOk()
            ->assertJsonPath('status', 'success')->assertJsonPath('total', 0);
    }

    public function test_coupon_generation_csv_escapes_spreadsheet_formulas(): void
    {
        $root = $this->adminRoot();
        $content = $this->postJson($root.'/coupon/generate', [
            'name' => '=1+1',
            'type' => 1,
            'value' => 100,
            'started_at' => time() - 30,
            'ended_at' => time() + 3600,
            'generate_count' => 2,
        ])->assertOk()->streamedContent();
        $this->assertStringContainsString("'=1+1", $content);
        $this->assertSame(2, Coupon::count());
    }

    public function test_gift_card_reenable_restores_expired_or_used_state(): void
    {
        $root = $this->adminRoot();
        $template = GiftCardTemplate::create([
            'name' => 'T', 'type' => 1, 'status' => true, 'rewards' => ['balance' => 100],
            'admin_id' => 1, 'created_at' => time(), 'updated_at' => time(),
        ]);
        $expired = GiftCardCode::create([
            'template_id' => $template->id, 'code' => 'EXPIREDCODE', 'batch_id' => 'b1',
            'status' => GiftCardCode::STATUS_DISABLED, 'expires_at' => time() - 60,
            'usage_count' => 0, 'max_usage' => 1,
        ]);
        $used = GiftCardCode::create([
            'template_id' => $template->id, 'code' => 'USEDCODE', 'batch_id' => 'b1',
            'status' => GiftCardCode::STATUS_DISABLED, 'usage_count' => 1, 'max_usage' => 1,
        ]);

        $this->postJson($root.'/gift-card/toggle-code', ['id' => $expired->id, 'action' => 'enable'])->assertOk();
        $this->assertSame(GiftCardCode::STATUS_EXPIRED, (int) $expired->fresh()->status);
        $this->postJson($root.'/gift-card/toggle-code', ['id' => $used->id, 'action' => 'enable'])->assertOk();
        $this->assertSame(GiftCardCode::STATUS_USED, (int) $used->fresh()->status);
    }

    public function test_mail_template_test_rejects_invalid_email(): void
    {
        $root = $this->adminRoot();
        $this->postJson($root.'/mail/template/test', ['name' => 'notify', 'email' => 'not-an-email'])
            ->assertUnprocessable();
    }

    public function test_dashboard_commission_pending_counts_are_consistent(): void
    {
        $root = $this->adminRoot();
        DB::table('v2_order')->insert([
            'created_at' => time() - 10, 'updated_at' => time(), 'paid_at' => time(),
            'status' => Order::STATUS_DISCOUNTED, 'total_amount' => 1000, 'trade_no' => (string) Str::uuid(),
            'user_id' => 1, 'plan_id' => 1, 'period' => 'month_price', 'type' => 1,
            'invite_user_id' => 9, 'commission_status' => 0, 'commission_balance' => 100,
        ]);
        $override = $this->getJson($root.'/stat/getOverride')->assertOk()
            ->assertJsonPath('status', 'success')->json('data');
        $stats = $this->getJson($root.'/stat/getStats')->assertOk()
            ->assertJsonPath('status', 'success')->json('data');
        $this->assertSame(1, (int) $override['commission_pending_total']);
        $this->assertSame(1, (int) $stats['commissionPendingTotal']);
    }
}
