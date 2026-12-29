<?php

namespace Tests\Feature\Compatibility;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WithdrawalTransferCompatibilityTest extends TestCase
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
            'commission_balance' => 0,
            'transfer_enable' => 10000,
            'u' => 0,
            'd' => 0,
        ]));
    }

    public function test_legacy_ticket_withdraw_endpoint_stays_deprecated_without_side_effects(): void
    {
        $user = $this->user(['commission_balance' => 1200]);
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/user/ticket/withdraw', [
            'withdraw_method' => 'alipay',
            'withdraw_account' => 'legacy@example.test',
        ]);

        $response->assertStatus(410)
            ->assertJsonPath('status', 'fail')
            ->assertJsonPath('message', '佣金提现功能已升级，请登录网页端提交提现申请。')
            ->assertJsonPath('error.code', 'WITHDRAWAL_ENDPOINT_DEPRECATED');

        $this->assertSame(1200, (int) $user->fresh()->commission_balance);
        $this->assertDatabaseCount('v2_ticket', 0);
        $this->assertDatabaseCount('v2_ticket_message', 0);
        $this->assertDatabaseCount('v2_withdrawal', 0);
        $this->assertDatabaseCount('v2_commission_balance_log', 0);

        $this->postJson('/api/v1/user/ticket/withdraw', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['withdraw_method', 'withdraw_account']);
        $this->assertDatabaseCount('v2_ticket', 0);
        $this->assertSame(1200, (int) $user->fresh()->commission_balance);
    }

    public function test_commission_transfer_keeps_old_request_field_units_and_balance_logs(): void
    {
        $user = $this->user(['commission_balance' => 1000, 'balance' => 100]);
        Sanctum::actingAs($user);

        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => 400])
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data', true);

        $fresh = $user->fresh();
        $this->assertSame(600, (int) $fresh->commission_balance);
        $this->assertSame(500, (int) $fresh->balance);

        $this->assertDatabaseHas('v2_user_balance_log', [
            'user_id' => $user->id,
            'amount' => 400,
            'balance_after' => 500,
            'type' => 'commission_transfer',
        ]);
        $this->assertDatabaseHas('v2_commission_balance_log', [
            'user_id' => $user->id,
            'amount' => -400,
            'balance_after' => 600,
            'type' => 'transfer',
            'description' => '转入普通余额',
        ]);

        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => '601'])
            ->assertStatus(400)
            ->assertJsonPath('status', 'fail');
        $this->assertSame(600, (int) $fresh->fresh()->commission_balance);
        $this->assertSame(500, (int) $fresh->fresh()->balance);
        $this->assertDatabaseCount('v2_user_balance_log', 1);
        $this->assertDatabaseCount('v2_commission_balance_log', 1);

        $this->postJson('/api/v1/user/transfer', ['transfer_amount' => '100'])
            ->assertOk()
            ->assertJsonPath('status', 'success');
        $this->assertSame(500, (int) $user->fresh()->commission_balance);
        $this->assertSame(600, (int) $user->fresh()->balance);

        foreach ([0, -1, 'abc', 1.5, ['1']] as $invalid) {
            $this->postJson('/api/v1/user/transfer', ['transfer_amount' => $invalid])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('transfer_amount');
        }
    }
}
