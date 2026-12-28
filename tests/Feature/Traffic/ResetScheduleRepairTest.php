<?php

namespace Tests\Feature\Traffic;

use App\Models\Plan;
use App\Models\TrafficResetLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ResetScheduleRepairTest extends TestCase
{
    use RefreshDatabase;

    private function plan(int $mode): Plan
    {
        return Plan::forceCreate([
            'name' => 'Plan '.$mode, 'group_id' => 1, 'transfer_enable' => 100, 'reset_traffic_method' => $mode,
        ]);
    }

    private function user(Plan $plan, array $fields = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($fields + [
            'email' => Str::random(8).'@example.test',
            'password' => 'fixture',
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'plan_id' => $plan->id,
            'group_id' => 1,
            'expired_at' => time() + 10 * 86400,
            'transfer_enable' => 100 * 1073741824,
            'u' => 12,
            'd' => 34,
            'next_reset_at' => 1000,
        ]));
    }

    public function test_unbanning_recalculates_a_stale_next_reset_at(): void
    {
        $plan = $this->plan(Plan::RESET_TRAFFIC_MONTHLY);
        $user = $this->user($plan, ['banned' => 1, 'next_reset_at' => 1000]);

        $user->update(['banned' => 0]);

        $next = (int) $user->fresh()->next_reset_at;
        $this->assertGreaterThan(time(), $next);
        $this->assertSame(date('d H:i', $user->fresh()->expired_at), date('d H:i', $next));
        $this->assertSame(46, $user->fresh()->getTotalUsedTraffic());
    }

    public function test_unbanning_on_a_never_reset_plan_clears_the_stale_schedule(): void
    {
        $plan = $this->plan(Plan::RESET_TRAFFIC_NEVER);
        $user = $this->user($plan, ['banned' => 1, 'next_reset_at' => 1000]);

        $user->update(['banned' => 0]);

        $this->assertNull($user->fresh()->next_reset_at);
    }

    public function test_banning_does_not_rewrite_the_schedule(): void
    {
        $plan = $this->plan(Plan::RESET_TRAFFIC_MONTHLY);
        $user = $this->user($plan, ['banned' => 0, 'next_reset_at' => 1000]);

        $user->update(['banned' => 1]);

        $this->assertSame(1000, (int) $user->fresh()->next_reset_at);
    }

    public function test_all_flag_repairs_inactive_users_and_never_reset_schedules_without_usage_changes(): void
    {
        $monthly = $this->plan(Plan::RESET_TRAFFIC_MONTHLY);
        $never = $this->plan(Plan::RESET_TRAFFIC_NEVER);
        $banned = $this->user($monthly, ['banned' => 1, 'next_reset_at' => null]);
        $expired = $this->user($monthly, ['expired_at' => time() - 3 * 86400, 'next_reset_at' => 1000]);
        $neverBanned = $this->user($never, ['banned' => 1, 'next_reset_at' => 1000]);
        $healthy = $this->user($monthly, ['next_reset_at' => 1000]);

        $this->artisan('reset:traffic', ['--all' => true])->assertSuccessful();

        $this->assertNotNull($banned->fresh()->next_reset_at);
        $this->assertGreaterThan(time(), $banned->fresh()->next_reset_at);
        $this->assertGreaterThan(1000, $expired->fresh()->next_reset_at);
        $this->assertNull($neverBanned->fresh()->next_reset_at);
        $this->assertGreaterThan(time(), $healthy->fresh()->next_reset_at);
        foreach ([$banned, $expired, $neverBanned, $healthy] as $user) {
            $this->assertSame(46, $user->fresh()->getTotalUsedTraffic());
        }
        $this->assertSame(0, TrafficResetLog::count());
    }
}
