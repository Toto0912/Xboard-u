<?php

namespace Tests\Feature\Admin;

use App\Http\Middleware\SubscriptionResponseHeaders;
use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

class SubscriptionResponseHeadersTest extends TestCase
{
    use RefreshDatabase;

    private User $permanentUser;
    private User $timedUser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->permanentUser = User::create([
            'uuid' => '488cb83e-e7f0-4c56-a939-dcb20f87422a',
            'token' => str_repeat('a', 32),
            'email' => 'perm@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 111,
            'd' => 222,
            'transfer_enable' => 3333,
            'expired_at' => null,
        ]);
        $this->timedUser = User::create([
            'uuid' => 'dcc2d877-c9b9-4acb-bff9-5e2caa33e857',
            'token' => str_repeat('b', 32),
            'email' => 'timed@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 444,
            'd' => 555,
            'transfer_enable' => 6666,
            'expired_at' => time() + 86400,
        ]);
        Server::create([
            'name' => 'SS-1',
            'type' => 'shadowsocks',
            'host' => 'ss.example.test',
            'port' => 8388,
            'server_port' => 8388,
            'group_ids' => [1],
            'show' => true,
            'enabled' => true,
            'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm'],
        ]);
    }

    public function test_unknown_explicit_types_fall_back_to_no_type_filter(): void
    {
        $url = '/s/'.$this->permanentUser->token.'?flag=general&types=';
        $invalid = $this->get($url.'unsupported')->assertOk()->getContent();
        $supported = $this->get($url.'unsupported,shadowsocks')->assertOk()->getContent();

        $this->assertStringContainsString('ss://', (string) base64_decode($invalid));
        $this->assertStringContainsString('ss://', (string) base64_decode($supported));
    }

    public function test_all_subscription_formats_and_routes_emit_unified_cache_vary_and_userinfo_headers(): void
    {
        $formats = [
            ['flag' => 'loon'],
            ['loon_nodes' => '1'],
            ['flag' => 'surfboard'],
            ['flag' => 'surge'],
            ['flag' => 'clash'],
            ['flag' => 'meta'],
            ['flag' => 'stash'],
            ['flag' => 'sing-box'],
            ['flag' => 'general'],
            ['flag' => 'quantumult-x'],
            ['flag' => 'shadowrocket'],
            ['flag' => 'shadowsocks'],
        ];

        foreach ($formats as $query) {
            foreach ([
                '/s/' . $this->permanentUser->token . '?' . http_build_query($query),
                '/api/v1/client/subscribe?token=' . $this->permanentUser->token . '&' . http_build_query($query),
            ] as $url) {
                $r = $this->get($url)->assertOk();
                $this->assertTrue($r->headers->hasCacheControlDirective('private'), $url);
                $this->assertTrue($r->headers->hasCacheControlDirective('no-store'), $url);
                $this->assertFalse($r->headers->hasCacheControlDirective('public'), $url);
                $this->assertContains('User-Agent', $r->getVary(), $url);
                $this->assertSame('upload=111; download=222; total=3333', $r->headers->get('Subscription-Userinfo'), $url);
                $this->assertStringNotContainsString('expire=', (string) $r->headers->get('Subscription-Userinfo'), $url);

                if (($query['flag'] ?? '') === 'shadowrocket') {
                    $decoded = base64_decode($r->getContent(), true);
                    $this->assertIsString($decoded);
                    $this->assertStringStartsWith('STATUS=', $decoded);
                }
                if (($query['flag'] ?? '') === 'shadowsocks') {
                    $json = json_decode($r->getContent(), true, flags: JSON_THROW_ON_ERROR);
                    $this->assertSame(1, $json['version']);
                }
                if (($query['flag'] ?? '') === 'surfboard') {
                    $this->assertStringContainsString("attachment;filename*=UTF-8''", (string) $r->headers->get('Content-Disposition'));
                }
            }

            // Timed user alternating on same route
            $rTimed = $this->get('/s/' . $this->timedUser->token . '?' . http_build_query($query))->assertOk();
            $this->assertSame(
                'upload=444; download=555; total=6666; expire=' . $this->timedUser->expired_at,
                $rTimed->headers->get('Subscription-Userinfo')
            );
        }

        // UA routing without flag
        $uaResp = $this->get('/s/' . $this->permanentUser->token, ['User-Agent' => 'Clash/1.18.0'])->assertOk();
        $this->assertTrue($uaResp->headers->hasCacheControlDirective('private'));
        $this->assertTrue($uaResp->headers->hasCacheControlDirective('no-store'));
        $this->assertContains('User-Agent', $uaResp->getVary());
    }

    public function test_rejected_subscription_requests_have_cache_headers_without_userinfo(): void
    {
        $invalidToken = $this->get('/s/' . str_repeat('z', 32))->assertForbidden();
        $this->assertTrue($invalidToken->headers->hasCacheControlDirective('private'));
        $this->assertTrue($invalidToken->headers->hasCacheControlDirective('no-store'));
        $this->assertContains('User-Agent', $invalidToken->getVary());
        $this->assertNull($invalidToken->headers->get('Subscription-Userinfo'));

        $this->timedUser->update(['expired_at' => time() - 10]);
        $expired = $this->get('/api/v1/client/subscribe?token=' . $this->timedUser->token)->assertForbidden();
        $this->assertTrue($expired->headers->hasCacheControlDirective('private'));
        $this->assertTrue($expired->headers->hasCacheControlDirective('no-store'));
        $this->assertContains('User-Agent', $expired->getVary());
        $this->assertNull($expired->headers->get('Subscription-Userinfo'));
    }

    public function test_vary_and_cache_control_merging_is_idempotent_and_preserves_existing_headers(): void
    {
        $middleware = new SubscriptionResponseHeaders();
        $req = Request::create('/s/test', 'GET');

        // Origin + Accept-Encoding preserved, User-Agent added once
        $res1 = $middleware->handle($req, fn () => response('ok', 200, [
            'Cache-Control' => 'public, max-age=60, no-transform',
            'Vary' => 'Origin, Accept-Encoding',
        ]));
        $res1 = $middleware->handle($req, fn () => $res1);
        $this->assertTrue($res1->headers->hasCacheControlDirective('private'));
        $this->assertTrue($res1->headers->hasCacheControlDirective('no-store'));
        $this->assertTrue($res1->headers->hasCacheControlDirective('no-transform'));
        $this->assertFalse($res1->headers->hasCacheControlDirective('public'));
        $this->assertFalse($res1->headers->hasCacheControlDirective('max-age'));
        $this->assertSame(['Origin', 'Accept-Encoding', 'User-Agent'], $res1->getVary());

        // Wildcard Vary: * stays *
        $res2 = $middleware->handle($req, fn () => response('ok', 200, ['Vary' => '*']));
        $res2 = $middleware->handle($req, fn () => $res2);
        $this->assertSame(['*'], $res2->getVary());
    }
}
