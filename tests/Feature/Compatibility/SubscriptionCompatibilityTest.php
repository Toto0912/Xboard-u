<?php

namespace Tests\Feature\Compatibility;

use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubscriptionCompatibilityTest extends TestCase
{
    use RefreshDatabase, IsolatesCompatibilityInfrastructure;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->isolateSettingsCache();
        $this->isolateNodeActivityCounters();
        $this->user = User::create([
            'uuid' => '11111111-1111-4111-8111-111111111111',
            'token' => str_repeat('a', 32),
            'email' => 'sub-compat@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 10,
            'd' => 20,
            'transfer_enable' => 10000,
            'expired_at' => null,
        ]);
        Server::create([
            'name' => 'HK-1',
            'type' => 'shadowsocks',
            'host' => 'hk.example.test',
            'port' => 8388,
            'server_port' => 8388,
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ]);
        Server::create([
            'name' => 'JP-2',
            'type' => 'trojan',
            'host' => 'jp.example.test',
            'port' => 443,
            'server_port' => 443,
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => ['network' => 'tcp', 'tls' => 1, 'tls_settings' => ['server_name' => 'jp.example.test']],
        ]);
        Server::create([
            'name' => 'PRIVATE-3',
            'type' => 'shadowsocks',
            'host' => 'private.example.test',
            'port' => 8388,
            'server_port' => 8388,
            'group_ids' => [2],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ]);
    }

    private function fetchGeneral(array $query, bool $public = false): string
    {
        $query = $query + ['flag' => 'general'];
        $url = $public
            ? '/s/'.$this->user->token.'?'.http_build_query($query)
            : '/api/v1/client/subscribe?'.http_build_query($query + ['token' => $this->user->token]);
        $body = $this->get($url)->assertOk()->getContent();

        return (string) base64_decode($body, true);
    }

    public static function filteringCases(): array
    {
        return [
            'omit types' => [[], true, true],
            'all types' => [['types' => 'all'], true, true],
            'single supported' => [['types' => 'shadowsocks'], true, false],
            'multiple supported' => [['types' => 'shadowsocks,trojan'], true, true],
            'mixed supported and unknown' => [['types' => 'shadowsocks,unknown'], true, false],
            'all unknown' => [['types' => 'unknown'], true, true],
            'all unknown separated' => [['types' => 'unknown-one|unknown-two'], true, true],
            'filter keyword' => [['filter' => 'HK'], true, false],
            'filter excludes type' => [['types' => 'shadowsocks', 'filter' => 'JP'], false, false],
        ];
    }

    #[DataProvider('filteringCases')]
    public function test_type_and_keyword_filtering_matches_legacy_contract(array $query, bool $shadowsocks, bool $trojan): void
    {
        foreach ([false, true] as $public) {
            $content = $this->fetchGeneral($query, $public);
            $this->assertSame($shadowsocks, str_contains($content, 'ss://'), json_encode([$query, $public]));
            $this->assertSame($trojan, str_contains($content, 'trojan://'), json_encode([$query, $public]));
            $this->assertStringNotContainsString('PRIVATE-3', $content);
            $this->assertStringNotContainsString('ss://'.base64_encode('private'), $content);
        }
    }

    public function test_unavailable_accounts_and_unauthorized_nodes_remain_blocked(): void
    {
        $expired = User::create([
            'uuid' => '22222222-2222-4222-8222-222222222222',
            'token' => str_repeat('b', 32),
            'email' => 'expired-sub@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => time() - 10,
        ]);
        $banned = User::create([
            'uuid' => '33333333-3333-4333-8333-333333333333',
            'token' => str_repeat('c', 32),
            'email' => 'banned-sub@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
            'banned' => 1,
        ]);

        foreach ([$expired, $banned] as $account) {
            $this->get('/s/'.$account->token)->assertForbidden();
            $this->get('/api/v1/client/subscribe?token='.$account->token.'&types=unknown')->assertForbidden();
        }
        $this->get('/s/'.str_repeat('z', 32))->assertForbidden();
        $this->get('/api/v1/client/subscribe?token=not-a-token')->assertForbidden();
    }

    public function test_default_rate_limit_stays_disabled_for_repeated_legacy_requests(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $response = $this->get('/api/v1/client/subscribe?token='.$this->user->token.'&types=all');
            $response->assertOk();
            $this->assertNull($response->headers->get('X-RateLimit-Limit'));
        }
    }
}
