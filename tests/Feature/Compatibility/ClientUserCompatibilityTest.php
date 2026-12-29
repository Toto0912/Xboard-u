<?php

namespace Tests\Feature\Compatibility;

use App\Models\Order;
use App\Models\Plan;
use App\Models\Server;
use App\Models\Ticket;
use App\Models\User;
use App\Services\OrderService;
use App\Utils\CacheKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class ClientUserCompatibilityTest extends TestCase
{
    use RefreshDatabase, IsolatesCompatibilityInfrastructure;

    protected function setUp(): void
    {
        parent::setUp();

        // Isolate the settings cache and live node counters, not the HTTP controllers,
        // node authorization query, configuration builders or resource serialization.
        $this->isolateSettingsCache();
        $this->isolateNodeActivityCounters();
    }

    private function user(array $attributes = []): User
    {
        return User::withoutEvents(fn () => User::forceCreate($attributes + [
            'email' => Str::random(12).'@example.test',
            'password' => 'not-a-real-password',
            'uuid' => (string) Str::uuid(),
            'token' => bin2hex(random_bytes(16)),
            'group_id' => 7,
            'u' => 123,
            'd' => 456,
            'transfer_enable' => 10737418240,
            'expired_at' => null,
            'banned' => false,
            'balance' => 1250,
            'commission_balance' => 375,
            'remind_expire' => true,
            'remind_traffic' => false,
            'speed_limit' => 100,
            'device_limit' => 3,
        ]));
    }

    private function server(string $name, string $type, array $settings, array $attributes = []): Server
    {
        return Server::withoutEvents(fn () => Server::create($attributes + [
            'name' => $name,
            'type' => $type,
            'host' => strtolower($name).'.example.test',
            'port' => 443,
            'server_port' => 443,
            'group_ids' => [7],
            'show' => true,
            'enabled' => true,
            'rate' => 1.25,
            'tags' => ['fixture'],
            'protocol_settings' => $settings,
        ]));
    }

    private function clientConfig(User $user): array
    {
        // Local custom templates are optional deployment state, not part of the fixed default contract.
        File::partialMock()->shouldReceive('exists')->with(base_path('resources/rules/custom.app.clash.yaml'))->andReturn(false);
        $response = $this->get('/api/v1/client/app/getConfig?token='.$user->token)->assertOk();
        // An original App expects YAML itself, not a JSON success envelope.
        $data = Yaml::parse($response->getContent());
        $this->assertIsArray($data);
        $this->assertArrayNotHasKey('data', $data);
        $this->assertIsArray($data['proxies']);
        $this->assertIsArray($data['proxy-groups']);
        $this->assertIsArray($data['rules']);
        return $data;
    }

    public function test_app_config_returns_legacy_yaml_and_only_authorized_supported_nodes(): void
    {
        $user = $this->user();
        $this->server('SS', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->server('VMess', 'vmess', ['network' => 'tcp', 'tls' => 0]);
        $this->server('Trojan', 'trojan', ['network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'trojan.example.test']]);
        $this->server('OtherGroup', 'shadowsocks', ['cipher' => 'aes-128-gcm'], ['group_ids' => [8]]);
        $this->server('Hidden', 'shadowsocks', ['cipher' => 'aes-128-gcm'], ['show' => false]);
        $this->server('Unsupported', 'vless', ['network' => 'tcp']);

        $config = $this->clientConfig($user);
        $proxies = array_column($config['proxies'], null, 'name');
        $this->assertEqualsCanonicalizing(['SS', 'VMess', 'Trojan'], array_keys($proxies));
        $this->assertSame('ss', $proxies['SS']['type']);
        $this->assertSame('ss.example.test', $proxies['SS']['server']);
        $this->assertSame(443, $proxies['SS']['port']);
        $this->assertSame('aes-128-gcm', $proxies['SS']['cipher']);
        $this->assertSame($user->uuid, $proxies['SS']['password']);
        $this->assertSame('vmess', $proxies['VMess']['type']);
        $this->assertSame($user->uuid, $proxies['VMess']['uuid']);
        $this->assertSame('trojan', $proxies['Trojan']['type']);
        $this->assertSame($user->uuid, $proxies['Trojan']['password']);
        foreach ($config['proxy-groups'] as $group) {
            foreach (array_keys($proxies) as $name) {
                $this->assertContains($name, $group['proxies']);
            }
            $this->assertNotContains('OtherGroup', $group['proxies']);
            $this->assertNotContains('Hidden', $group['proxies']);
        }
    }

    public function test_app_version_retains_platform_and_legacy_desktop_response_shapes(): void
    {
        $user = $this->user();
        $settings = [
            'windows_version' => '1.2.3',
            'windows_download_url' => 'https://download.example.test/windows',
            'macos_version' => '2.3.4',
            'macos_download_url' => 'https://download.example.test/macos',
            'android_version' => '3.4.5',
            'android_download_url' => 'https://download.example.test/android',
        ];
        admin_setting($settings);
        $url = '/api/v1/client/app/getVersion?token='.$user->token;
        $this->getJson($url, ['User-Agent' => 'GenericApp/1.0'])
            ->assertOk()->assertJsonPath('status', 'success')->assertJsonPath('data', $settings);

        foreach (['tidalab', 'tunnelab'] as $client) {
            foreach (['Win64' => 'windows', 'Darwin' => 'macos'] as $ua => $platform) {
                $this->getJson($url, ['User-Agent' => "$client/4.0.0 $ua"])
                    ->assertOk()->assertJsonPath('data', [
                        'version' => $settings[$platform.'_version'],
                        'download_url' => $settings[$platform.'_download_url'],
                    ]);
            }
        }
    }

    public function test_app_token_errors_and_inactive_users_do_not_expose_node_credentials(): void
    {
        $this->server('SS', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        foreach (['', 'bad-token', str_repeat('f', 32)] as $token) {
            foreach (['getConfig', 'getVersion'] as $endpoint) {
                $this->get('/api/v1/client/app/'.$endpoint.($token === '' ? '' : '?token='.$token))
                    ->assertForbidden();
            }
        }
        foreach ([['expired_at' => time()-60], ['banned' => true], ['transfer_enable' => 0]] as $attributes) {
            // Original getConfig uses valid token + empty configuration for inactive users;
            // version discovery remains available even when users cannot obtain nodes.
            $user = $this->user($attributes);
            $this->assertSame([], $this->clientConfig($user)['proxies']);
            $this->getJson('/api/v1/client/app/getVersion?token='.$user->token)->assertOk();
        }
    }

    public function test_user_info_and_subscription_keep_existing_types_units_and_sensitive_boundaries(): void
    {
        admin_setting(['app_url' => 'https://panel.example.test']);
        $plan = $this->createSalePlan([
            'name' => 'Legacy',
            'group_id' => 7,
            'transfer_enable' => 10,
            'prices' => [Plan::PERIOD_MONTHLY => 12.5],
            'reset_traffic_method' => Plan::RESET_TRAFFIC_NEVER,
            'show' => true, 'sell' => true, 'renew' => true,
        ]);
        $expiry = time()+86400;
        $user = $this->user(['plan_id' => $plan->id, 'expired_at' => $expiry]);
        Sanctum::actingAs($user);

        foreach (['/api/v1/user/info', '/api/v2/user/info'] as $path) {
            $info = $this->getJson($path)->assertOk()->assertJsonPath('status', 'success')->json('data');
            foreach (['email' => $user->email, 'uuid' => $user->uuid, 'plan_id' => $plan->id,
                'balance' => 1250, 'commission_balance' => 375, 'transfer_enable' => 10737418240,
                'expired_at' => $expiry, 'banned' => false, 'remind_expire' => true, 'remind_traffic' => false] as $key => $value) {
                $this->assertArrayHasKey($key, $info);
                $this->assertSame($value, $info[$key], $key);
            }
            $this->assertIsInt($info['created_at']);
            $this->assertIsString($info['avatar_url']);
            foreach (['last_login_at', 'discount', 'commission_rate', 'telegram_id'] as $key) {
                $this->assertArrayHasKey($key, $info);
            }
            $this->assertArrayNotHasKey('password', $info);
            $this->assertArrayNotHasKey('token', $info);
        }

        $subscription = $this->getJson('/api/v1/user/getSubscribe')->assertOk()
            ->assertJsonPath('status', 'success')->json('data');
        foreach (['plan_id' => $plan->id, 'token' => $user->token, 'uuid' => $user->uuid,
            'email' => $user->email, 'expired_at' => $expiry, 'u' => 123, 'd' => 456,
            'transfer_enable' => 10737418240, 'device_limit' => 3, 'speed_limit' => 100,
            'reset_day' => null, 'can_purchase_reset' => false] as $key => $value) {
            $this->assertArrayHasKey($key, $subscription);
            $this->assertSame($value, $subscription[$key], $key);
        }
        $this->assertSame($plan->id, $subscription['plan']['id']);
        $this->assertSame('Legacy', $subscription['plan']['name']);
        $this->assertSame('https://panel.example.test/s/'.$user->token, $subscription['subscribe_url']);
        $this->assertArrayNotHasKey('password', $subscription);
        $this->assertArrayNotHasKey('banned', $subscription);
    }

    public function test_user_stat_returns_original_positional_integer_counts_for_own_records(): void
    {
        $plan = $this->createSalePlan([
            'name' => 'Plan', 'group_id' => 7, 'transfer_enable' => 1,
            'prices' => [Plan::PERIOD_MONTHLY => 10], 'show' => true, 'sell' => true, 'renew' => true,
        ]);
        $user = $this->user(['balance' => 0]);
        $other = $this->user(['balance' => 0]);
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/user/getStat')->assertOk()->assertJsonPath('data', [0, 0, 0]);
        OrderService::createFromRequest($user, $plan, 'monthly');
        OrderService::createFromRequest($other, $plan, 'monthly');
        Ticket::create(['user_id' => $user->id, 'subject' => 'Open', 'level' => 1, 'status' => 0]);
        Ticket::create(['user_id' => $user->id, 'subject' => 'Closed', 'level' => 1, 'status' => 1]);
        Ticket::create(['user_id' => $other->id, 'subject' => 'Other', 'level' => 1, 'status' => 0]);
        $this->user(['invite_user_id' => $user->id]);
        $this->user(['invite_user_id' => $user->id]);
        $this->user(['invite_user_id' => $other->id]);
        $this->getJson('/api/v1/user/getStat')->assertOk()->assertJsonPath('data', [1, 1, 2]);
    }

    public function test_user_server_fetch_keeps_bare_data_etag_and_node_field_types(): void
    {
        $user = $this->user();
        $node = $this->server('SS', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $this->server('Private', 'shadowsocks', ['cipher' => 'aes-128-gcm'], ['group_ids' => [8]]);
        $checkTime = time();
        Cache::put(CacheKey::get('SERVER_SHADOWSOCKS_LAST_CHECK_AT', $node->id), $checkTime, 600);
        Sanctum::actingAs($user);

        $response = $this->getJson('/api/v1/user/server/fetch')->assertOk();
        $this->assertSame(['data'], array_keys($response->json()));
        $rows = $response->json('data');
        $this->assertCount(1, $rows);
        $row = $rows[0];
        foreach (['id' => $node->id, 'type' => 'shadowsocks', 'name' => 'SS',
            'rate' => 1.25, 'tags' => ['fixture'], 'is_online' => 1, 'last_check_at' => $checkTime] as $key => $value) {
            $this->assertArrayHasKey($key, $row);
            $this->assertSame($value, $row[$key], $key);
        }
        $this->assertArrayHasKey('version', $row);
        $this->assertIsString($row['cache_key']);
        foreach (['password', 'server_key', 'protocol_settings'] as $key) {
            $this->assertArrayNotHasKey($key, $row);
        }
        $etag = $response->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"[a-f0-9]{40}"$/', $etag);
        $cached = $this->getJson('/api/v1/user/server/fetch', ['If-None-Match' => $etag]);
        $cached->assertStatus(304);
        $this->assertSame('', $cached->getContent());
    }

    public function test_user_endpoints_require_authentication_and_do_not_list_servers_for_expired_accounts(): void
    {
        $this->server('SS', 'shadowsocks', ['cipher' => 'aes-128-gcm']);
        $paths = ['/api/v1/user/info', '/api/v1/user/getSubscribe', '/api/v1/user/getStat', '/api/v1/user/server/fetch', '/api/v2/user/info'];
        foreach ($paths as $path) {
            $this->getJson($path)->assertForbidden();
        }
        Sanctum::actingAs($this->user(['banned' => true]));
        foreach ($paths as $path) {
            $this->getJson($path)->assertForbidden();
        }
        Sanctum::actingAs($this->user(['expired_at' => time()-60]));
        $this->getJson('/api/v1/user/info')->assertOk();
        $this->getJson('/api/v1/user/server/fetch')->assertOk()->assertJsonPath('data', []);
    }
}
