<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class WithdrawalModuleAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_withdrawal_replay_survives_settings_changes_and_does_not_debit_twice(): void
    {
        admin_setting([
            'withdraw_close_enable' => 0,
            'commission_withdraw_method' => ['bank'],
            'commission_withdraw_limit' => 1,
        ]);
        $user = User::withoutEvents(fn () => User::create([
            'email' => 'withdraw@example.test',
            'password' => 'fixture',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'commission_balance' => 1000,
        ]));
        Sanctum::actingAs($user);
        $path = '/api/v1/user/withdrawal/create';
        $payload = [
            'amount' => 250,
            'withdraw_method' => 'bank',
            'withdraw_account' => 'fixture account',
            'idempotency_key' => 'withdraw-fixture',
        ];
        $original = $this->postJson($path, $payload)->assertOk()->json('data.id');

        admin_setting([
            'withdraw_close_enable' => 1,
            'commission_withdraw_method' => [],
            'commission_withdraw_limit' => 500,
        ]);
        $this->postJson($path, $payload)->assertOk()->assertJsonPath('data.id', $original);
        $this->postJson($path, ['amount' => 251] + $payload)->assertStatus(409);
        $this->postJson($path, ['idempotency_key' => 'new-request'] + $payload)->assertStatus(422);
        $this->assertSame(750, (int) $user->fresh()->commission_balance);
        $this->assertDatabaseCount('v2_withdrawal', 1);
        $this->assertDatabaseCount('v2_commission_balance_log', 1);

        $user->update(['commission_balance' => 2147483647]);
        $this->postJson('/api/v1/user/withdrawal/cancel', ['id' => $original])->assertStatus(409);
        $this->assertDatabaseHas('v2_withdrawal', ['id' => $original, 'status' => 'pending_review']);
        $this->assertDatabaseCount('v2_commission_balance_log', 1);

        $user->update(['commission_balance' => 750]);
        $this->postJson('/api/v1/user/withdrawal/cancel', ['id' => $original])->assertOk();
        $this->postJson('/api/v1/user/withdrawal/cancel', ['id' => $original])->assertStatus(409);
        $this->assertSame(1000, (int) $user->fresh()->commission_balance);
        $this->assertDatabaseCount('v2_commission_balance_log', 2);
    }
}
