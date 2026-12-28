<?php

namespace Tests\Feature\Admin;

use App\Models\Coupon;
use App\Models\GiftCardTemplate;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PlanModuleAuditTest extends TestCase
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
        return '/api/v2/'.hash('crc32b', config('app.key')).'/plan';
    }

    private function plan(array $attributes = []): Plan
    {
        return $this->createSalePlan($attributes + [
            'name' => 'audit', 'group_id' => 1, 'transfer_enable' => 100,
            'prices' => ['monthly' => 9.9], 'show' => true, 'sell' => true, 'renew' => true,
        ]);
    }

    public function test_save_rejects_invalid_reset_method_disables_zero_regular_price_and_keeps_prices_on_null(): void
    {
        $root = $this->root();
        $base = ['name' => 'audit', 'transfer_enable' => 10, 'prices' => ['monthly' => 9.9, 'quarterly' => 0, 'reset_traffic' => 0]];
        foreach ([9, -1] as $invalidMethod) {
            $this->postJson($root.'/save', $base + ['reset_traffic_method' => $invalidMethod])
                ->assertUnprocessable()->assertJsonPath('message', '流量重置方式格式有误');
        }
        $this->assertSame(0, Plan::count());

        $this->postJson($root.'/save', $base + ['reset_traffic_method' => 2])
            ->assertOk()->assertJsonPath('data', true);
        $plan = Plan::firstOrFail();
        $this->assertSame(2, $plan->reset_traffic_method);
        $this->assertEquals(['monthly' => 9.9, 'reset_traffic' => 0], $plan->prices);

        $this->postJson($root.'/save', [
            'id' => $plan->id, 'name' => 'renamed', 'transfer_enable' => 20, 'prices' => null,
        ])->assertOk()->assertJsonPath('data', true);
        $plan->refresh();
        $this->assertSame('renamed', $plan->name);
        $this->assertSame(20, $plan->transfer_enable);
        $this->assertEquals(['monthly' => 9.9, 'reset_traffic' => 0], $plan->prices);
    }

    public function test_drop_rejects_plans_referenced_by_coupons_or_gift_cards(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $coupon = Coupon::create(['code' => 'PLAN-REF', 'name' => 'fixture', 'type' => 1, 'value' => 10,
            'show' => true, 'limit_plan_ids' => [$plan->id], 'started_at' => time() - 60, 'ended_at' => time() + 3600]);
        $blocked = '该订阅仍被优惠券或礼品卡引用，无法删除';
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertStatus(400)
            ->assertJsonPath('message', $blocked);
        $this->assertDatabaseHas('v2_plan', ['id' => $plan->id]);

        $coupon->update(['limit_plan_ids' => [999]]);
        $template = GiftCardTemplate::create(['name' => 'gift', 'type' => GiftCardTemplate::TYPE_MYSTERY,
            'status' => 1, 'rewards' => ['random_rewards' => [['plan_id' => $plan->id, 'weight' => 1]]],
            'conditions' => ['allowed_plans' => []], 'admin_id' => 1]);
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertStatus(400)->assertJsonPath('message', $blocked);

        $template->update(['rewards' => ['plan_id' => $plan->id]]);
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertStatus(400)->assertJsonPath('message', $blocked);

        $template->update(['rewards' => ['balance' => 1], 'conditions' => ['allowed_plans' => [$plan->id]]]);
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertStatus(400)->assertJsonPath('message', $blocked);

        $template->update(['conditions' => ['allowed_plans' => []]]);
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertOk()->assertJsonPath('data', true);
        $this->assertDatabaseMissing('v2_plan', ['id' => $plan->id]);
    }

    public function test_flag_update_normalizes_booleans_and_sort_validates_ids(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $other = $this->plan(['name' => 'other']);

        $this->postJson($root.'/update', ['id' => $plan->id, 'show' => false, 'sell' => '0', 'renew' => 'true'])
            ->assertOk()->assertJsonPath('data', true);
        $plan->refresh();
        $this->assertFalse($plan->show);
        $this->assertSame(0, (int) $plan->sell);
        $this->assertTrue($plan->renew);
        $this->postJson($root.'/update', ['id' => $plan->id, 'sell' => 'false', 'renew' => '0'])
            ->assertOk()->assertJsonPath('data', true);
        $plan->refresh();
        $this->assertSame(0, (int) $plan->sell);
        $this->assertFalse($plan->renew);
        $this->postJson($root.'/update', ['id' => $plan->id, 'show' => 'unknown'])
            ->assertStatus(422)->assertJsonPath('message', '参数错误');
        $this->postJson($root.'/update', ['id' => 999999])->assertStatus(400)
            ->assertJsonPath('message', '该订阅不存在');

        $this->postJson($root.'/sort', ['ids' => [$other->id, 'bad']])->assertUnprocessable();
        $this->postJson($root.'/sort', ['ids' => [$other->id, 999999]])->assertStatus(400)
            ->assertJsonPath('message', '该订阅不存在');
        $this->assertSame(0, (int) $other->fresh()->sort);
        $this->postJson($root.'/sort', ['ids' => [$other->id, $plan->id]])->assertOk();
        $this->assertSame(1, (int) $other->fresh()->sort);
        $this->assertSame(2, (int) $plan->fresh()->sort);
    }

    public function test_hidden_renewable_plan_detail_matches_order_eligibility(): void
    {
        $plan = $this->plan(['show' => false, 'sell' => true, 'renew' => true, 'prices' => ['monthly' => 5]]);
        $expired = $this->user(['plan_id' => $plan->id, 'expired_at' => time() - 10, 'transfer_enable' => 1073741824]);
        Sanctum::actingAs($expired);
        $this->getJson('/api/v1/user/plan/fetch?id='.$plan->id)->assertStatus(400);

        $active = $this->user(['plan_id' => $plan->id, 'expired_at' => time() + 3600, 'transfer_enable' => 1073741824]);
        Sanctum::actingAs($active);
        $this->getJson('/api/v1/user/plan/fetch?id='.$plan->id)->assertOk()
            ->assertJsonPath('data.id', $plan->id);
    }

    public function test_price_validation_and_scalar_ids_preserve_existing_plan(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $base = ['id' => $plan->id, 'name' => $plan->name, 'transfer_enable' => 100];
        foreach ([['monthly' => 0.001], ['reset_traffic' => 0.001], ['monthly' => 21474836.48]] as $prices) {
            $this->postJson($root.'/save', $base + ['prices' => $prices])->assertUnprocessable();
        }
        $this->postJson($root.'/save', array_replace($base, ['transfer_enable' => 8589934592]))->assertUnprocessable();
        $this->assertEquals(['monthly' => 9.9], $plan->fresh()->prices);
        foreach (['drop', 'update'] as $method) {
            $this->postJson($root.'/'.$method, ['id' => [$plan->id]])->assertUnprocessable();
        }
        $this->postJson($root.'/sort', ['ids' => ['invalid-key' => $plan->id]])->assertUnprocessable();
        $this->postJson($root.'/sort', ['ids' => [0]])->assertUnprocessable();
        $this->assertDatabaseHas('v2_plan', ['id' => $plan->id]);
    }

    public function test_trial_plan_reference_blocks_deletion_even_without_users(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        \App\Models\Setting::createOrUpdate('try_out_plan_id', $plan->id);
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertStatus(400)
            ->assertJsonPath('message', '该订阅正在作为试用套餐使用，无法删除');
        \App\Models\Setting::createOrUpdate('try_out_plan_id', 0);
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertOk();
        $this->assertDatabaseMissing('v2_plan', ['id' => $plan->id]);
    }

    public function test_reset_policy_change_updates_banned_members_without_reactivating_them(): void
    {
        $root = $this->root();
        $plan = $this->plan(['reset_traffic_method' => Plan::RESET_TRAFFIC_MONTHLY]);
        $user = $this->user(['plan_id' => $plan->id, 'banned' => true, 'expired_at' => time() + 86400 * 90,
            'next_reset_at' => time() + 60, 'u' => 10, 'd' => 20]);
        $plan->update(['reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER]);
        $this->assertNull($user->fresh()->next_reset_at);
        $plan->update(['reset_traffic_method' => Plan::RESET_TRAFFIC_FIRST_DAY_MONTH]);
        $this->assertNotNull($user->fresh()->next_reset_at);
        $this->assertTrue($user->fresh()->banned);
        $this->assertSame(30, $user->fresh()->u + $user->fresh()->d);
        $this->postJson(str_replace('/plan', '/user/unban', $root), ['scope' => 'selected', 'user_ids' => [$user->id]])->assertOk();
        $this->assertFalse($user->fresh()->banned);
        $this->assertNotNull($user->fresh()->next_reset_at);
    }

    public function test_zero_limits_render_as_unlimited_without_changing_api_fields(): void
    {
        $plan = $this->plan(['speed_limit' => 0, 'device_limit' => 0, 'content' => '{{speed}}/{{devices}}']);
        $this->getJson('/api/v1/guest/plan/fetch')->assertOk()
            ->assertJsonPath('data.0.speed_limit', 0)->assertJsonPath('data.0.device_limit', 0)
            ->assertJsonPath('data.0.content', __('No Limit').'/'.__('No Limit'));
    }

    public function test_reference_writers_reject_deleted_plan_ids(): void
    {
        $root = $this->root();
        $plan = $this->plan();
        $this->postJson($root.'/drop', ['id' => $plan->id])->assertOk();
        $base = str_replace('/plan', '', $root);
        $coupon = ['name' => 'invalid', 'type' => 1, 'value' => 100, 'started_at' => time()-10,
            'ended_at' => time()+1000, 'limit_plan_ids' => [$plan->id]];
        $this->postJson($base.'/coupon/generate', $coupon)->assertStatus(400);
        $this->postJson($base.'/coupon/generate', $coupon + ['generate_count' => 2])->assertStatus(400);
        $this->postJson($base.'/gift-card/create-template', ['name' => 'invalid', 'type' => GiftCardTemplate::TYPE_GENERAL,
            'rewards' => ['plan_id' => $plan->id]])->assertStatus(400);
        $this->assertSame(0, Coupon::count());
        $this->assertSame(0, GiftCardTemplate::count());
        $this->expectException(\App\Exceptions\ApiException::class);
        admin_setting(['try_out_plan_id' => $plan->id]);
    }

    public function test_incomplete_draft_cannot_enable_sales_but_valid_group_without_nodes_can(): void
    {
        $root = $this->root();
        $this->postJson($root.'/save', ['name' => 'draft', 'transfer_enable' => 10,
            'group_id' => null, 'prices' => ['reset_traffic' => 0]])->assertOk();
        $draft = Plan::where('name', 'draft')->sole();
        $this->postJson($root.'/update', ['id' => $draft->id, 'sell' => true])->assertUnprocessable();
        $this->assertFalse((bool) $draft->fresh()->sell);
        $this->postJson($root.'/save', ['id' => $draft->id, 'name' => 'draft', 'transfer_enable' => 10,
            'group_id' => 9876, 'prices' => ['monthly' => 1]])->assertOk();
        $this->postJson($root.'/update', ['id' => $draft->id, 'sell' => true])->assertUnprocessable();
        $this->assertFalse((bool) $draft->fresh()->sell);
        $group = \App\Models\ServerGroup::forceCreate(['name' => 'Empty group']);
        $this->postJson($root.'/save', ['id' => $draft->id, 'name' => 'draft', 'transfer_enable' => 10,
            'group_id' => $group->id, 'prices' => ['monthly' => 1]])->assertOk();
        $this->postJson($root.'/update', ['id' => $draft->id, 'sell' => true, 'show' => true])->assertOk();
        $this->assertTrue((bool) $draft->fresh()->sell);
        $this->postJson($root.'/save', ['id' => $draft->id, 'name' => 'draft', 'transfer_enable' => 10,
            'group_id' => null, 'prices' => ['monthly' => 1]])->assertUnprocessable();
        $this->assertSame($group->id, $draft->fresh()->group_id);
        $this->postJson($root.'/update', ['id' => $draft->id, 'sell' => false])->assertOk();
        $this->postJson($root.'/save', ['id' => $draft->id, 'name' => 'draft', 'transfer_enable' => 10,
            'group_id' => null, 'prices' => []])->assertOk();
    }

    public function test_public_list_and_purchase_reject_legacy_incomplete_plans_without_mutating_flags(): void
    {
        $valid = $this->plan();
        $invalid = Plan::create(['name' => 'orphan', 'group_id' => 9876, 'transfer_enable' => 100,
            'prices' => ['monthly' => 5], 'show' => true, 'sell' => true, 'renew' => true]);
        $resetOnly = $this->plan(['prices' => ['reset_traffic' => 0]]);
        $this->getJson('/api/v1/guest/plan/fetch')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $valid->id);
        $buyer = $this->user(['balance' => 500]);
        Sanctum::actingAs($buyer);
        $this->getJson('/api/v1/user/plan/fetch')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $valid->id);
        $this->getJson('/api/v1/user/plan/fetch?id='.$invalid->id)->assertStatus(400);
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $invalid->id, 'period' => 'month_price'])->assertStatus(400);
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $resetOnly->id, 'period' => 'month_price'])->assertStatus(400);
        $this->assertSame(0, \App\Models\Order::count());
        $this->assertSame(500, (int) $buyer->fresh()->balance);
        $this->assertTrue((bool) $invalid->fresh()->sell);
        $member = $this->user(['plan_id' => $resetOnly->id, 'expired_at' => time()+3600, 'transfer_enable' => 1024]);
        Sanctum::actingAs($member);
        $this->getJson('/api/v1/user/plan/fetch?id='.$resetOnly->id)->assertOk()->assertJsonPath('data.reset_price', 0);
        $this->postJson('/api/v1/user/order/save', ['plan_id' => $resetOnly->id, 'period' => 'reset_price'])->assertOk();
    }

    public function test_checkout_rejects_removed_group_without_canceling_existing_quote(): void
    {
        $plan = $this->plan();
        $member = $this->user(['balance' => 1000]);
        Sanctum::actingAs($member);
        $trade = $this->postJson('/api/v1/user/order/save', ['plan_id' => $plan->id, 'period' => 'month_price'])->assertOk()->json('data');
        $plan->update(['group_id' => null]);
        $this->postJson('/api/v1/user/order/checkout', ['trade_no' => $trade])->assertStatus(400);
        $this->assertDatabaseHas('v2_order', ['trade_no' => $trade, 'status' => \App\Models\Order::STATUS_PENDING]);
        $this->assertNull($member->fresh()->plan_id);
    }
}
