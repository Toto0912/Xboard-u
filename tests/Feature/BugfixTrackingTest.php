<?php

namespace Tests\Feature;

use App\Jobs\SendEmailJob;
use App\Models\MailLog;
use App\Models\StatServer;
use App\Models\User;
use App\Models\UserLoginLog;
use App\Services\Auth\EmailChallenge;
use App\Services\Auth\LoginLogService;
use App\Services\TrafficArchiveService;
use App\Services\MailService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class BugfixTrackingTest extends TestCase
{
    use RefreshDatabase;

    public function test_superseded_verification_task_is_not_delivered(): void
    {
        $email = 'challenge@example.org';
        $key = CacheKey::get('EMAIL_VERIFY_CODE', $email);
        Cache::put($key, ['id' => 'current', 'code' => 123456, 'purpose' => 'register'], 300);
        $this->assertTrue(EmailChallenge::canDeliver($email, ['id' => 'current', 'purpose' => 'register'], '123456'));
        Mail::shouldReceive('send')->never();
        (new SendEmailJob([
            'email' => $email, 'subject' => 'verify', 'template_name' => 'verify',
            'template_value' => ['code' => 123456],
            'challenge' => ['type' => 'verify', 'id' => 'previous', 'purpose' => 'register'],
        ]))->handle();
        $this->assertSame(0, MailLog::count());
        Cache::forget($key);
        $this->assertFalse(EmailChallenge::canDeliver($email, ['id' => 'current', 'purpose' => 'register'], '123456'));
    }

    public function test_duplicate_reminder_is_not_reported_as_queued(): void
    {
        Queue::fake();
        $user = User::forceCreate([
            'email' => 'reminder@example.org', 'password' => 'unused',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
            'remind_traffic' => true, 'remind_expire' => false, 'transfer_enable' => 100, 'u' => 85, 'd' => 0,
        ]);
        $service = app(MailService::class);
        $this->assertTrue($service->remindTraffic($user));
        $this->assertFalse($service->remindTraffic($user));
        Queue::assertPushed(SendEmailJob::class, 1);
    }

    public function test_smtp_permanent_failure_is_classified_without_leaking_message(): void
    {
        Mail::shouldReceive('send')->once()->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('secret response', 550));
        $result = MailService::sendEmail([
            'email' => 'mail@example.org', 'subject' => 'test', 'template_name' => 'notify',
            'template_value' => ['name' => 'Test', 'content' => 'test', 'url' => 'https://example.org'],
            'attempt' => 1, 'max_attempts' => 3, 'delivery_id' => 'test-delivery',
        ]);
        $this->assertFalse($result['retryable']);
        $this->assertSame('smtp_550', $result['error_code']);
        $this->assertTrue(MailLog::sole()->is_final);
        $this->assertStringNotContainsString('secret response', MailLog::sole()->toJson());
    }

    public function test_archive_preserves_total_and_is_idempotent_for_late_traffic(): void
    {
        $service = app(TrafficArchiveService::class);
        $day = strtotime('today -100 days');
        $row = ['server_id' => 1, 'server_type' => 'vless', 'record_type' => 'd', 'record_at' => $day];
        StatServer::create($row + ['u' => 10, 'd' => 20]);
        $service->archiveBefore(time() - 60 * 86400);
        $this->assertSame(0, StatServer::count());
        $this->assertEquals(10, $service->dailyRows()->sum('u'));
        $service->archiveBefore(time() - 60 * 86400);
        $this->assertEquals(20, $service->dailyRows()->sum('d'));
        StatServer::create($row + ['u' => 3, 'd' => 4]);
        $service->archiveBefore(time() - 60 * 86400);
        $this->assertEquals(13, $service->dailyRows()->sum('u'));
        $this->assertEquals(24, $service->dailyRows()->sum('d'));
    }

    public function test_registration_ip_budget_is_shared_with_verification_precheck(): void
    {
        Queue::fake();
        admin_setting([
            'captcha_enable' => 0, 'email_verify' => 0, 'stop_register' => 0, 'invite_force' => 0,
            'register_limit_by_ip_enable' => 1, 'register_limit_count' => 1, 'register_limit_expire' => 60,
        ]);
        $path = '/api/v1/passport/auth/register';
        $this->postJson($path, ['email' => 'one@example.org', 'password' => 'test-password'])->assertOk();
        $this->postJson($path, ['email' => 'two@example.org', 'password' => 'test-password'])->assertStatus(429);
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'two@example.org', 'purpose' => 'register',
        ])->assertStatus(429);
        Queue::assertNotPushed(SendEmailJob::class);
    }

    public function test_history_cleanup_only_prunes_expired_records(): void
    {
        admin_setting(['mail_log_retention_days' => 90, 'failed_jobs_retention_days' => 30, 'expired_token_retention_days' => 1]);
        foreach ([100, 2] as $age) {
            DB::table('v2_mail_log')->insert([
                'email' => 'test@example.org', 'subject' => 'test', 'template_name' => 'notify',
                'created_at' => time() - $age * 86400, 'updated_at' => time() - $age * 86400,
            ]);
            DB::table('failed_jobs')->insert([
                'connection' => 'redis', 'queue' => 'send_email', 'payload' => '{}', 'exception' => 'test',
                'failed_at' => now()->subDays($age),
            ]);
        }
        $user = User::forceCreate([
            'email' => 'cleanup@example.org', 'password' => 'unused',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32),
        ]);
        $user->createToken('expired', ['*'], now()->subDays(2));
        $user->createToken('active', ['*'], now()->addDay());
        $this->artisan('cleanup:history')->assertSuccessful();
        $this->assertSame(1, MailLog::count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertSame(['active'], $user->tokens()->pluck('name')->all());
    }

    public function test_login_record_updates_last_login_and_keeps_twenty_latest(): void
    {
        $user = User::forceCreate([
            'email' => 'log@example.org', 'password' => 'unused',
            'uuid' => (string) Str::uuid(), 'token' => Str::random(32), 'last_login_at' => time() - 86400,
        ]);
        $service = app(LoginLogService::class);
        for ($i = 0; $i < 21; $i++) {
            $service->record($user, Request::create('/'), 'quick_login');
        }
        $this->assertGreaterThan(time() - 60, $user->fresh()->last_login_at);
        $records = UserLoginLog::where('user_id', $user->id)->orderBy('id')->get();
        $this->assertCount(20, $records);
        $this->assertSame('quick_login', $records->last()->login_method);
    }
}
