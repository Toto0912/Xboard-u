<?php

namespace Tests\Feature\Compatibility;

use App\Jobs\SendEmailJob;
use App\Models\User;
use App\Support\Setting;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthPassportCompatibilityTest extends TestCase
{
    use RefreshDatabase, IsolatesCompatibilityInfrastructure;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateSettingsCache();
        Cache::flush();
        app(Setting::class)->flush();
        Queue::fake();
        Http::fake(['*' => Http::response(['success' => true, 'score' => 0.9])]);
    }

    private function user(string $email, array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($attributes + [
            'email' => $email,
            'password' => password_hash('test-password', PASSWORD_DEFAULT),
            'uuid' => (string) Str::uuid(),
            'token' => Str::random(32),
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
        ]));
    }

    public function test_old_client_login_register_and_session_fields_work_without_new_parameters(): void
    {
        admin_setting([
            'captcha_enable' => 0,
            'email_verify' => 0,
            'stop_register' => 0,
            'invite_force' => 0,
        ]);
        $user = $this->user('legacy-login@example.test');

        $login = $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->assertSame($user->token, $login->json('data.token'));
        $this->assertStringStartsWith('Bearer ', $login->json('data.auth_data'));
        $this->assertFalse($login->json('data.is_admin'));

        auth()->forgetGuards();
        $this->withHeader('Authorization', $login->json('data.auth_data'))
            ->getJson('/api/v1/user/checkLogin')
            ->assertOk()
            ->assertJsonPath('data.is_login', true);

        $register = $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'legacy-register@example.test',
            'password' => 'test-password',
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame(
            ['token', 'auth_data', 'is_admin'],
            array_keys($register->json('data'))
        );
        $this->assertDatabaseHas('v2_user', ['email' => 'legacy-register@example.test']);

        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'legacy-register@example.test',
            'password' => 'test-password',
        ])->assertStatus(400)->assertJsonPath('status', 'fail');

        $v2 = $this->postJson('/api/v2/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertOk()->assertJsonPath('status', 'success');
        $this->assertSame($user->token, $v2->json('data.token'));
    }

    public function test_email_verification_without_purpose_infers_reset_and_register_flows(): void
    {
        admin_setting(['captcha_enable' => 0, 'email_verify' => 1, 'stop_register' => 0]);
        $user = $this->user('reset-legacy@example.test');

        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email,
        ])->assertOk()->assertJsonPath('status', 'success');

        $challenge = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $user->email));
        $this->assertSame('reset', $challenge['purpose']);

        $this->postJson('/api/v1/passport/auth/forget', [
            'email' => $user->email,
            'email_code' => $challenge['code'],
            'password' => 'new-password',
        ])->assertOk()->assertJsonPath('data', true);

        $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertStatus(400);
        $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'new-password',
        ])->assertOk();

        $freshEmail = 'register-legacy@example.test';
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $freshEmail,
        ])->assertOk();

        $challenge = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $freshEmail));
        $this->assertSame('register', $challenge['purpose']);

        $this->postJson('/api/v1/passport/auth/register', [
            'email' => $freshEmail,
            'password' => 'test-password',
            'email_code' => $challenge['code'],
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email,
            'purpose' => 'register',
        ])->assertStatus(400)->assertJsonPath('message', __('Email already exists'));
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => 'missing@example.test',
            'purpose' => 'reset',
        ])->assertStatus(400)->assertJsonPath('message', __('This email is not registered in the system'));

        Cache::flush();
        $crossEmail = 'cross-purpose@example.test';
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $crossEmail,
            'purpose' => 'register',
        ])->assertOk();
        $challenge = Cache::get(CacheKey::get('EMAIL_VERIFY_CODE', $crossEmail));
        $this->user($crossEmail);
        $this->postJson('/api/v1/passport/auth/forget', [
            'email' => $crossEmail,
            'email_code' => $challenge['code'],
            'password' => 'other-password',
        ])->assertStatus(400)->assertJsonPath('message', __('Incorrect email verification code'));
    }

    public function test_duplicate_registration_reports_existing_email_before_email_code_validation(): void
    {
        admin_setting([
            'captcha_enable' => 0,
            'email_verify' => 1,
            'stop_register' => 0,
            'invite_force' => 0,
            'register_limit_by_ip_enable' => 0,
        ]);
        $user = $this->user('duplicate@example.test');
        $key = CacheKey::get('EMAIL_VERIFY_CODE', $user->email);
        $resetChallenge = ['purpose' => 'reset', 'code' => 123456, 'id' => 'reset-challenge'];
        Cache::put($key, $resetChallenge, 300);

        foreach (['v1', 'v2'] as $version) {
            foreach ([[], ['email_code' => '000000'], ['email_code' => '123456']] as $code) {
                $this->postJson("/api/{$version}/passport/auth/register", [
                    'email' => 'DUPLICATE@example.test',
                    'password' => 'test-password',
                ] + $code)->assertStatus(400)
                    ->assertJsonPath('status', 'fail')
                    ->assertJsonPath('message', __('Email already exists'));
            }
        }

        $this->assertSame($resetChallenge, Cache::get($key));
        $this->assertSame(0, RateLimiter::attempts($key . ':register'));
        $this->assertSame(1, User::byEmail($user->email)->count());

        // A new address still requires the correct registration-specific code.
        $newEmail = 'new-verified@example.test';
        Cache::put(CacheKey::get('EMAIL_VERIFY_CODE', $newEmail), [
            'purpose' => 'register', 'code' => 654321, 'id' => 'register-challenge',
        ], 300);
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => $newEmail,
            'password' => 'test-password',
            'email_code' => '000000',
        ])->assertStatus(400)->assertJsonPath('message', __('Incorrect email verification code'));
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => $newEmail,
            'password' => 'test-password',
            'email_code' => '654321',
        ])->assertOk()->assertJsonPath('status', 'success');
    }

    public function test_duplicate_registration_does_not_bypass_captcha_scope(): void
    {
        admin_setting([
            'captcha_enable' => 1,
            'captcha_scope_user_register' => 1,
            'captcha_type' => 'turnstile',
            'turnstile_secret_key' => 'fixture',
            'email_verify' => 1,
            'stop_register' => 0,
            'invite_force' => 0,
            'register_limit_by_ip_enable' => 0,
        ]);
        $user = $this->user('duplicate-captcha@example.test');
        $payload = ['email' => $user->email, 'password' => 'test-password'];

        $this->postJson('/api/v1/passport/auth/register', $payload)
            ->assertStatus(400)->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/auth/register', $payload + ['turnstile_token' => 'token'])
            ->assertStatus(400)->assertJsonPath('message', __('Email already exists'));
    }

    public function test_default_captcha_scopes_keep_legacy_login_open_and_guard_register_reset(): void
    {
        admin_setting([
            'captcha_enable' => 1,
            'captcha_type' => 'turnstile',
            'turnstile_secret_key' => 'fixture',
            'turnstile_site_key' => 'site-fixture',
            'email_verify' => 0,
            'stop_register' => 0,
        ]);
        $user = $this->user('captcha-legacy@example.test');

        $this->getJson('/api/v1/guest/comm/config')
            ->assertOk()
            ->assertJsonPath('data.is_captcha', 1)
            ->assertJsonPath('data.is_recaptcha', 1)
            ->assertJsonPath('data.captcha_type', 'turnstile')
            ->assertJsonPath('data.turnstile_site_key', 'site-fixture')
            ->assertJsonPath('data.captcha_scopes.user_login', false)
            ->assertJsonPath('data.captcha_scopes.user_register', true)
            ->assertJsonPath('data.captcha_scopes.password_recovery', true)
            ->assertJsonPath('data.captcha_scopes.user_entry', false);

        $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email,
        ])->assertStatus(400)->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/comm/sendEmailVerify', [
            'email' => $user->email,
            'turnstile_token' => 'token',
        ])->assertOk();

        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'captcha-register@example.test',
            'password' => 'test-password',
        ])->assertStatus(400)->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/auth/register', [
            'email' => 'captcha-register@example.test',
            'password' => 'test-password',
            'turnstile_token' => 'token',
        ])->assertOk()->assertJsonPath('status', 'success');

        admin_setting(['captcha_scope_user_login' => 1]);
        $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertStatus(400)->assertJsonPath('message', __('Invalid code is incorrect'));
        $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
            'turnstile_token' => 'token',
        ])->assertOk()->assertJsonPath('status', 'success');
    }

    public function test_quick_login_mail_link_and_bare_token_login_response_keep_legacy_shape(): void
    {
        admin_setting(['captcha_enable' => 0, 'login_with_mail_link_enable' => 1, 'app_url' => 'https://panel.example.test']);
        $user = $this->user('quick-login@example.test');

        $login = $this->postJson('/api/v1/passport/auth/login', [
            'email' => $user->email,
            'password' => 'test-password',
        ])->assertOk();

        $quick = $this->postJson('/api/v1/passport/auth/getQuickLoginUrl', [], [
            'Authorization' => $login->json('data.auth_data'),
        ])->assertOk()->assertJsonPath('status', 'success');
        $url = $quick->json('data');
        parse_str(parse_url((string) parse_url($url, PHP_URL_FRAGMENT), PHP_URL_QUERY), $query);

        $tokenLogin = $this->get('/api/v1/passport/auth/token2Login?verify='.urlencode($query['verify']))
            ->assertOk();
        $payload = $tokenLogin->json();
        $this->assertArrayNotHasKey('status', $payload);
        $this->assertSame($user->token, $payload['data']['token']);
        $this->assertStringStartsWith('Bearer ', $payload['data']['auth_data']);
        $this->assertFalse($payload['data']['is_admin']);

        $this->postJson('/api/v1/passport/auth/loginWithMailLink', [
            'email' => $user->email,
        ])->assertOk()->assertJsonPath('status', 'success');
        Queue::assertPushed(SendEmailJob::class);
    }
}
