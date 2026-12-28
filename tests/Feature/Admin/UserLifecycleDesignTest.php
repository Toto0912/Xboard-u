<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class UserLifecycleDesignTest extends TestCase
{
    use RefreshDatabase;

    private function user(array $fields = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($fields + [
            'email' => Str::random(10).'@example.test', 'password' => 'fixture',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ]));
    }

    private function root(?User $admin = null): string
    {
        Sanctum::actingAs($admin ?? $this->user(['is_admin' => true]));
        return '/api/v2/'.hash('crc32b', config('app.key')).'/user';
    }

    public function test_current_admin_and_last_admin_protected_without_partial_ban(): void
    {
        $admin = $this->user(['is_admin' => true]);
        $root = $this->root($admin);
        $regular = $this->user();
        $this->postJson($root.'/update', ['id' => $admin->id, 'is_admin' => false])->assertStatus(409);
        $this->postJson($root.'/update', ['id' => $admin->id, 'banned' => true])->assertStatus(409);
        $this->postJson($root.'/ban', ['scope' => 'all'])->assertStatus(409);
        $this->assertFalse($regular->fresh()->banned);
        $this->postJson($root.'/destroy', ['id' => $admin->id])->assertStatus(409);
        $other = $this->user(['is_admin' => true]);
        $this->postJson($root.'/update', ['id' => $other->id, 'is_admin' => false])->assertOk();
        $this->assertTrue($admin->fresh()->is_admin);
        $this->assertFalse($other->fresh()->is_admin);
    }

    public function test_delete_and_cleanup_preserve_business_records_and_preview_is_read_only(): void
    {
        $root = $this->root();
        $old = ['created_at' => time()-40*86400, 'expired_at' => 0];
        $empty = $this->user($old);
        $funded = $this->user($old + ['balance' => 100]);
        $inviter = $this->user($old);
        $child = $this->user(['invite_user_id' => $inviter->id]);
        $logged = $this->user($old + ['last_login_at' => time() - 60]);
        $buyer = $this->user($old);
        $order = \App\Models\Order::create(['user_id' => $buyer->id, 'plan_id' => 7, 'type' => 1,
            'period' => 'monthly', 'trade_no' => Str::random(32), 'total_amount' => 0, 'status' => 2]);
        $this->postJson($root.'/destroy', ['id' => $buyer->id])->assertStatus(409);
        $this->postJson($root.'/destroy', ['id' => $funded->id])->assertStatus(409);
        $this->postJson($root.'/destroy', ['id' => $inviter->id])->assertStatus(409);
        $this->postJson($root.'/destroy', ['id' => $logged->id])->assertStatus(409);
        $this->artisan('clear:user')->assertSuccessful();
        $this->assertNotNull($empty->fresh());
        $this->artisan('clear:user --execute')->assertSuccessful();
        $this->assertNull($empty->fresh());
        $this->assertNotNull($funded->fresh());
        $this->assertNotNull($inviter->fresh());
        $this->assertNotNull($child->fresh());
        $this->assertNotNull($logged->fresh());
        $this->assertNotNull($buyer->fresh());
        $this->assertNotNull($order->fresh());
        $this->assertDatabaseHas('v2_admin_audit_log', ['target_user_id' => $empty->id, 'action' => 'user.cleanup', 'outcome' => 'success']);
        $fresh = $this->user();
        $this->postJson($root.'/destroy', ['id' => $fresh->id])->assertOk();
        $this->assertNull($fresh->fresh());
    }

    public function test_unknown_plugin_blocks_permanent_deletion_until_its_data_is_reviewed(): void
    {
        $root = $this->root();
        $user = $this->user();
        \App\Models\Plugin::create(['code' => 'unknown_history', 'name' => 'History fixture', 'version' => '1.0', 'is_enabled' => false]);
        $this->postJson($root.'/destroy', ['id' => $user->id])->assertStatus(409);
        $this->assertNotNull($user->fresh());
    }

    public function test_spreadsheet_export_is_opt_in_and_keeps_raw_legacy_csv(): void
    {
        $root = $this->root();
        $plan = Plan::create(['name' => '=1+1', 'group_id' => 7, 'transfer_enable' => 1]);
        $user = $this->user(['plan_id' => $plan->id]);
        $payload = ['scope' => 'selected','user_ids' => [$user->id]];
        $raw = $this->postJson($root.'/dumpCSV', $payload)->assertOk()->streamedContent();
        $safe = $this->postJson($root.'/dumpCSV', $payload + ['spreadsheet_safe' => true])->assertOk()->streamedContent();
        $this->assertStringContainsString(',=1+1,', $raw);
        $this->assertStringContainsString(",'=1+1,", $safe);
    }

    public function test_new_generation_delivers_real_unique_passwords_and_preserves_old_contract(): void
    {
        // Test trial allocation with isolated settings cache; production Redis behavior is unchanged.
        config(['cache.stores.redis' => ['driver' => 'array']]);
        \Illuminate\Support\Facades\Cache::forgetDriver('redis');
        $this->app->forgetInstance(\App\Support\Setting::class);
        $root = $this->root();
        $plan = Plan::create(['name' => 'trial', 'group_id' => 7, 'transfer_enable' => 1, 'capacity_limit' => 1]);
        admin_setting(['try_out_plan_id' => $plan->id, 'try_out_hour' => 1]);
        $base = ['email_suffix' => 'example.test', 'password_mode' => 'random', 'plan_mode' => 'none'];
        $row = $this->postJson($root.'/generate', $base + ['email_prefix' => 'single'])->assertOk()->json('data');
        $this->assertSame(20, strlen($row['password']));
        $this->assertTrue(password_verify($row['password'], User::byEmail($row['email'])->firstOrFail()->password));
        $this->assertNull(User::byEmail($row['email'])->firstOrFail()->plan_id);
        $rows = $this->postJson($root.'/generate', $base + ['email_prefix' => 'batch','generate_count' => 2])->assertOk()->json('data');
        $this->assertNotSame($rows[0]['password'], $rows[1]['password']);
        foreach ($rows as $entry) $this->assertTrue(password_verify($entry['password'], User::byEmail($entry['email'])->firstOrFail()->password));
        $this->postJson($root.'/generate', array_replace($base, ['email_prefix' => 'trials','plan_mode' => 'trial','generate_count' => 2]))->assertStatus(409);
        $this->assertFalse(User::byEmail('trials_1@example.test')->exists());
        $legacyRow = $this->postJson($root.'/generate', ['email_prefix' => 'legacy','email_suffix' => 'example.test'])
            ->assertOk()->json('data');
        $this->assertSame('legacy@example.test', $legacyRow['email']);
        $this->assertNotSame('legacy@example.test', $legacyRow['password']);
        $this->assertTrue(password_verify($legacyRow['password'], User::byEmail('legacy@example.test')->firstOrFail()->password));
        $this->assertEquals($plan->id, User::byEmail('legacy@example.test')->firstOrFail()->plan_id);
        $csv = $this->postJson($root.'/generate', $base + ['email_prefix' => 'csv','generate_count' => 1,'download_csv' => true])->assertOk()->streamedContent();
        $row = str_getcsv(explode("\n", trim($csv))[1], escape: '\\');
        $this->assertTrue(password_verify($row[1], User::byEmail($row[0])->firstOrFail()->password));
        $this->assertStringNotContainsString($row[1], AdminAuditLog::all()->toJson());
    }

    public function test_email_revokes_only_target_sessions_and_keeps_subscription(): void
    {
        $root = $this->root();
        $user = $this->user();
        $user->createToken('old');
        $this->postJson($root.'/update', ['id' => $user->id, 'email' => 'new-email@example.test'])->assertOk();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame($user->token, $user->fresh()->token);
        $this->assertSame($user->uuid, $user->fresh()->uuid);
        $audit = AdminAuditLog::where('target_user_id', $user->id)->latest('id')->firstOrFail();
        $this->assertSame('success', $audit->outcome);
        $this->assertStringNotContainsString('new-email@example.test', $audit->request_data);
    }

    public function test_explicit_scope_unban_idempotency_and_numeric_bounds(): void
    {
        $root = $this->root();
        $user = $this->user(['banned' => true, 'expired_at' => 123]);
        $this->postJson($root.'/ban', [])->assertUnprocessable();
        $this->postJson($root.'/sendMail', ['subject' => 'hello', 'content' => 'hello'])->assertUnprocessable();
        $this->postJson($root.'/unban', ['user_ids' => [$user->id]])->assertOk()->assertJsonPath('data.changed', 1);
        $this->postJson($root.'/unban', ['scope' => 'selected', 'user_ids' => [$user->id]])->assertOk()->assertJsonPath('data.skipped', 1);
        $this->assertSame(123, $user->fresh()->expired_at);
        $this->postJson($root.'/update', ['id' => $user->id, 'u' => -1])->assertUnprocessable();
        $this->postJson($root.'/fetch', ['pageSize' => 501])->assertUnprocessable();
    }
}
