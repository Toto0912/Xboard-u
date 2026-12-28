<?php

namespace Tests\Feature\Traffic;

use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use App\Services\Plugin\HookManager;
use App\Services\TrafficResetService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class TrafficResetHookTest extends TestCase
{
    use RefreshDatabase;

    private function fixture(): User
    {
        $plan = Plan::forceCreate(['name' => 'Reset hook plan', 'group_id' => 1, 'transfer_enable' => 100]);
        return User::withoutEvents(fn () => User::forceCreate([
            'email' => Str::random(8).'@example.test',
            'password' => 'fixture',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'plan_id' => $plan->id,
            'group_id' => 1,
            'expired_at' => time() + 86400,
            'transfer_enable' => 100 * 1073741824,
            'u' => 123,
            'd' => 456,
            'next_reset_at' => time() - 10,
        ]));
    }

    public function test_reset_hook_runs_and_cache_is_cleared_after_commit(): void
    {
        $user = $this->fixture();
        Cache::put("user_traffic_{$user->id}", 'stale', 60);
        $hookRan = false;
        $cachedDuringHook = 'not-called';
        HookManager::register('traffic.reset.after', function (User $resetUser) use (&$hookRan, &$cachedDuringHook, $user) {
            $hookRan = true;
            $cachedDuringHook = Cache::get("user_traffic_{$user->id}");
        });

        $this->assertTrue(app(TrafficResetService::class)->performReset($user, TrafficResetLog::SOURCE_MANUAL));

        $this->assertTrue($hookRan);
        $this->assertNull($cachedDuringHook);
        $this->assertNull(Cache::get("user_traffic_{$user->id}"));
        $this->assertSame(0, (int) $user->fresh()->u);
        $this->assertSame(0, (int) $user->fresh()->d);
    }

    public function test_reset_hook_failure_keeps_the_reset_committed(): void
    {
        $user = $this->fixture();
        Cache::put("user_traffic_{$user->id}", 'stale', 60);
        HookManager::register('traffic.reset.after', fn () => throw new \RuntimeException('fixture hook failure'));

        $this->assertTrue(app(TrafficResetService::class)->performReset($user, TrafficResetLog::SOURCE_MANUAL));

        $fresh = $user->fresh();
        $this->assertSame(0, (int) $fresh->u);
        $this->assertSame(0, (int) $fresh->d);
        $this->assertSame(1, (int) $fresh->reset_count);
        $this->assertSame(1, TrafficResetLog::where('user_id', $user->id)->count());
        $this->assertNull(Cache::get("user_traffic_{$user->id}"));
    }

    public function test_reset_hook_is_skipped_when_the_outer_transaction_rolls_back(): void
    {
        $user = $this->fixture();
        $hookRan = false;
        HookManager::register('traffic.reset.after', function () use (&$hookRan) {
            $hookRan = true;
        });

        try {
            DB::transaction(function () use ($user) {
                app(TrafficResetService::class)->performReset($user, TrafficResetLog::SOURCE_MANUAL);
                throw new \RuntimeException('outer rollback fixture');
            });
            $this->fail('Outer transaction must throw');
        } catch (\RuntimeException $e) {
            $this->assertSame('outer rollback fixture', $e->getMessage());
        }

        $this->assertFalse($hookRan);
        $this->assertSame(123, (int) $user->fresh()->u);
        $this->assertSame(456, (int) $user->fresh()->d);
        $this->assertSame(0, TrafficResetLog::where('user_id', $user->id)->count());
    }
}
