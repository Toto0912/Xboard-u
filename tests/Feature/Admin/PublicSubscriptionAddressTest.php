<?php

namespace Tests\Feature\Admin;

use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Services\Plugin\HookManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class PublicSubscriptionAddressTest extends TestCase
{
    use RefreshDatabase;

    private string $path;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::create(['uuid'=>'488cb83e-e7f0-4c56-a939-dcb20f87422a','token'=>str_repeat('e',32),
            'email'=>'address@example.test','password'=>'unused','group_id'=>1,'transfer_enable'=>10000,'expired_at'=>null]);
        $this->path = '/s/'.$user->token;
        foreach (['singbox','clash','clashmeta','stash','surge','surfboard','loon'] as $name) {
            SubscribeTemplate::flushCache($name);
        }
    }

    protected function tearDown(): void
    {
        foreach (['singbox','clash','clashmeta','stash','surge','surfboard','loon'] as $name) {
            SubscribeTemplate::flushCache($name);
        }
        parent::tearDown();
    }

    private function profile(string $base = 'http://origin.example.test:8080', array $headers = []): array
    {
        return $this->get($base.$this->path.'?flag=sing-box', $headers)->assertOk()->json();
    }

    private function template(array $route, array $outbounds): void
    {
        SubscribeTemplate::setContent('singbox', json_encode(compact('route', 'outbounds'), JSON_THROW_ON_ERROR));
    }

    public function test_update_host_and_parameters_follow_one_selection_without_adding_rules(): void
    {
        admin_setting(['subscribe_url' => 'https://a.example.test, https://b.example.test:8443/edge, https://a.example.test']);
        $count = 0;
        HookManager::registerFilter('subscribe.url', function () use (&$count) {
            $count++;
            return 'https://b.example.test:8443/edge'.$this->path.'?source=%2B%2F&flag=old';
        });
        $body = $this->get('https://a.example.test'.$this->path.'?flag=surge&filter=HK&entry=west&private=secret')->assertOk()->getContent();
        $this->assertSame(1, $count);
        $this->assertMatchesRegularExpression('~^#!MANAGED-CONFIG https://b\.example\.test:8443/edge/s/\w+\?(\S+) ~', $body);
        preg_match('~^#!MANAGED-CONFIG (\S+) ~', $body, $match);
        parse_str(parse_url($match[1], PHP_URL_QUERY), $query);
        $this->assertEquals(['flag'=>'surge','source'=>'+/','filter'=>'HK'], $query);
        foreach (['a.example.test','b.example.test'] as $host) {
            $this->assertSame(0, substr_count($body, "DOMAIN,$host,DIRECT"));
        }
        $this->template(['final'=>'wire'], [['type'=>'direct','tag'=>'wire']]);
        $this->assertSame(['final'=>'wire'], $this->profile()['route']);
        $this->assertSame(1, $count);
    }

    public function test_partial_coverage_restricted_and_shadowed_rules_and_repeat_refresh(): void
    {
        admin_setting(['subscribe_url'=>'https://a.test,https://b.test']);
        $early = ['domain'=>'a.test','outbound'=>'wire'];
        $restricted = ['inbound'=>'lan','domain'=>['b.test'],'outbound'=>'wire'];
        $proxy = ['outbound'=>'proxy'];
        $late = ['domain'=>['b.test'],'outbound'=>'wire'];
        $original = [['action'=>'sniff'], $early, $restricted, $proxy, $late];
        $outbounds = [['type'=>'socks','tag'=>'proxy','server'=>'127.0.0.1','server_port'=>1080],
            ['type'=>'direct','tag'=>'wire']];
        $this->template(['final'=>'proxy','rules'=>$original], $outbounds);
        $config = $this->profile();
        $this->assertSame($outbounds, $config['outbounds']);
        $this->assertSame('proxy', $config['route']['final']);
        $this->assertSame($original, $config['route']['rules']);
        $this->assertSame($config, $this->profile());
        $this->assertSame($original, json_decode(SubscribeTemplate::getContent('singbox'), true)['route']['rules']);
    }

    public function test_public_ips_and_outbound_name_collisions(): void
    {
        admin_setting(['subscribe_url'=>'https://192.0.2.4:9443,https://[2001:db8::5]:8443/edge']);
        $proxy = ['type'=>'socks','tag'=>'direct','server'=>'127.0.0.1','server_port'=>1080];
        $this->template(['final'=>'direct'], [$proxy, ['type'=>'direct','tag'=>'xboard-empty-direct','detour'=>'direct']]);
        $config = $this->profile();
        $this->assertSame('direct', $config['route']['final']);
        $this->assertSame($proxy, $config['outbounds'][0]);
        $this->assertCount(2, $config['outbounds']);
        $this->assertArrayNotHasKey('rules', $config['route']);
        $yaml = Yaml::parse($this->get($this->path.'?flag=meta')->assertOk()->getContent());
        $this->assertNotContains('IP-CIDR,192.0.2.4/32,DIRECT,no-resolve', $yaml['rules']);
        $this->assertNotContains('IP-CIDR6,2001:db8::5/128,DIRECT,no-resolve', $yaml['rules']);
        foreach (['loon', 'surge', 'surfboard'] as $format) {
            $body = $this->get($this->path.'?flag='.$format)->assertOk()->getContent();
            $this->assertStringNotContainsString('192.0.2.4/32,DIRECT', $body);
            $this->assertStringNotContainsString('2001:db8::5/128,DIRECT', $body);
            $template = $format === 'loon' ? file_get_contents(resource_path('rules/default.loon.conf')) : SubscribeTemplate::getContent($format);
            $marker = "DOMAIN,hard.test,DIRECT\nDOMAIN,\$subs_domain,DIRECT,no-resolve\nDOMAIN,\$subs_domain,REJECT\nDOMAIN,\$subs_domain,DIRECT\nDOMAIN,hard.test,DIRECT";
            $custom = str_replace('[Rule]', "[Rule]\n".$marker, $template);
            try {
                SubscribeTemplate::setContent($format, $custom);
                $output = $this->get($this->path.'?flag='.$format)->assertOk()->getContent();
                $this->assertEquals(2, substr_count($output,'DOMAIN,hard.test,DIRECT'));
                foreach (['IP-CIDR,192.0.2.4/32','IP-CIDR6,2001:db8::5/128'] as $ip) {
                    $this->assertEquals(2, substr_count($output, "$ip,DIRECT,no-resolve"));
                    $this->assertDoesNotMatchRegularExpression('~^'.preg_quote("$ip,DIRECT",'~').'\r?$~m',$output);
                }
                $this->assertMatchesRegularExpression('~^DOMAIN,(192\.0\.2\.4|2001:db8::5),REJECT\r?$~m',$output);
                $this->assertSame($custom, SubscribeTemplate::getContent($format));
            } finally {
                SubscribeTemplate::setContent($format, null);
            }
        }
    }

    public function test_direct_and_forwarded_hosts_and_dynamic_ranges(): void
    {
        SubscribeTemplate::setContent('surge', "[Rule]\nDOMAIN,\$subs_domain,DIRECT\nFINAL,Proxy");
        try {
            admin_setting(['subscribe_url'=>'','app_url'=>'']);
            $domain = function ($remote, $forwarded) {
                $this->withServerVariables(['REMOTE_ADDR'=>$remote]);
                return $this->get('http://origin.test:8080'.$this->path.'?flag=surge', ['X-Forwarded-Host'=>$forwarded])->assertOk()->getContent();
            };
            $this->assertStringContainsString('DOMAIN,origin.test,DIRECT', $domain('192.0.2.10','outside.test'));
            $this->assertStringContainsString('DOMAIN,public.test,DIRECT', $domain('10.1.2.3','public.test:8443'));
            admin_setting(['subscribe_url'=>'https://[uuid].n[2-9].test:8443/edge']);
            $uuid = '11111111-2222-4333-8444-555555555555';
            foreach (["$uuid.n4.test"=>true, "$uuid.n40.test"=>false, 'origin.test'=>false] as $name=>$expected) {
                $result=$domain('10.1.2.3',$name);
                $this->assertSame($expected,str_contains($result,"DOMAIN,$name,DIRECT"));
                $this->assertSame($expected ? 2 : 1,substr_count($result,'DOMAIN,'));
            }
        } finally {
            SubscribeTemplate::setContent('surge', null);
            admin_setting(['subscribe_url' => '', 'app_url' => '']);
        }
    }

    public function test_empty_group_gets_unique_direct_without_adding_subscription_rules(): void
    {
        admin_setting(['subscribe_url'=>'https://a.test']);
        $selector = ['type'=>'selector','tag'=>'direct','outbounds'=>[]];
        $endpoint = ['type'=>'wireguard','tag'=>'xboard-empty-direct'];
        SubscribeTemplate::setContent('singbox', json_encode(['outbounds'=>[$selector], 'endpoints'=>[$endpoint],
            'route'=>['final'=>'direct']], JSON_THROW_ON_ERROR));
        $config = $this->profile();
        $tag = 'xboard-empty-direct-fallback';
        $this->assertCount(2, $config['outbounds']);
        $this->assertSame([$tag], $config['outbounds'][0]['outbounds']);
        $this->assertSame(['type'=>'direct','tag'=>$tag], $config['outbounds'][1]);
        $this->assertArrayNotHasKey('rules', $config['route']);
        $this->assertSame([$endpoint], $config['endpoints']);
        $this->assertSame('direct', $config['route']['final']);
    }
    public function test_first_link_respects_plugin_results_and_only_advertises_browser_path_at_fallback(): void
    {
        $user = User::whereEmail('address@example.test')->firstOrFail();
        \Laravel\Sanctum\Sanctum::actingAs($user);
        $endpoint = 'http://origin.test:8080/api/v1/user/getSubscribe';
        foreach ([
            [' , ', '  ', 'http://origin.test:8080', true],
            ['', ' https://panel.test:9443/site ', 'https://panel.test:9443/site', false],
            [' broken, https://sub.test:8443/edge, ', 'https://panel.test:9443/site', 'https://sub.test:8443/edge', false],
        ] as [$subs, $site, $base, $useBrowser]) {
            admin_setting(['subscribe_url'=>$subs, 'app_url'=>$site]);
            $data = $this->getJson($endpoint)->assertOk()->json('data');
            $this->assertSame($base.$this->path, $data['subscribe_url']);
            $this->assertSame($useBrowser ? '.'.$this->path : null, $data['subscribe_browser_path'] ?? null);
        }
        admin_setting(['subscribe_url'=>'', 'app_url'=>'']);
        $signed = 'https://plugin.test/a%2Fb?sig=%2B%2F&extra=a&extra=b';
        HookManager::registerFilter('subscribe.url', fn () => $signed);
        $data = $this->getJson($endpoint)->assertOk()->json('data');
        $this->assertSame($signed, $data['subscribe_url']);
        $this->assertArrayNotHasKey('subscribe_browser_path', $data);
        app()->forgetInstance('hook.filters');
        HookManager::registerFilter('user.subscribe.response', function ($result) use ($signed) {
            $result['subscribe_url'] = $signed;
            return $result;
        });
        $data = $this->getJson($endpoint)->assertOk()->json('data');
        $this->assertSame($signed, $data['subscribe_url']);
        $this->assertArrayNotHasKey('subscribe_browser_path', $data);
    }

    public function test_same_origin_entry_and_opaque_query_survive_managed_refresh(): void
    {
        admin_setting(['subscribe_url'=>'https://public.test:8443/base?sig=%2B%2F&k=a&k=b&flag=one&flag=two']);
        foreach (['https://public.test:8443'=>true, 'https://public.test:8444'=>false] as $base=>$same) {
            $url = $base.$this->path.'?flag=surge&entry=west&private=secret&filter=%2B%2F&types=shadowsocks';
            $body = $this->get($url)->assertOk()->getContent();
            preg_match('/^#!MANAGED-CONFIG (\S+)/m', $body, $m);
            $this->assertStringContainsString('/base'.$this->path.'?sig=%2B%2F&k=a&k=b', $m[1]);
            $this->assertSame(1, substr_count($m[1], 'flag='));
            $this->assertSame($same, str_contains($m[1], 'entry=west'));
            $this->assertStringNotContainsString('private=', $m[1]);
            parse_str(parse_url($m[1], PHP_URL_QUERY), $q);
            $this->assertSame('+/', $q['filter']);
        }
    }

    public function test_managed_profiles_and_loon_source_keep_the_legacy_route_unless_a_subscription_origin_is_set(): void
    {
        $token = basename($this->path);
        $legacy = '/api/v1/client/subscribe';
        $calls = 0;
        HookManager::registerFilter('subscribe.url', function ($url) use (&$calls) {
            ++$calls;
            return $url;
        });
        foreach ([
            [' , ', '', 'http://visit.test:7443'.$legacy, true],
            ['', 'https://site.test:9443/site', 'https://site.test:9443/site'.$legacy, true],
            ['https://sub.test:8443/edge', 'https://site.test', 'https://sub.test:8443/edge'.$this->path, false],
        ] as [$origin, $site, $target, $queryToken]) {
            admin_setting(['subscribe_url' => $origin, 'app_url' => $site]);
            foreach (['surge', 'surfboard', 'loon'] as $format) {
                $before = $calls;
                $profile = $this->get("http://visit.test:7443$legacy?token=$token&flag=$format")->assertOk()->getContent();
                $this->assertSame($before + 1, $calls);
                $pattern = $format === 'loon' ? '/^Xboard = ([^,\r\n]+)/m' : '/^#!MANAGED-CONFIG (\S+)/m';
                $this->assertSame(1, preg_match($pattern, $profile, $match));
                [$endpoint, $query] = explode('?', $match[1], 2);
                $this->assertSame($target, $endpoint);
                $this->assertSame($queryToken ? 1 : 0, substr_count($query, 'token='));
                parse_str($query, $params);
                $expected = $format === 'loon' ? ['loon_nodes' => '1'] : ['flag' => $format];
                $this->assertEquals($queryToken ? ['token' => $token] + $expected : $expected, $params);
            }
        }
    }

    public function test_browser_path_is_relative_and_a_trusted_public_prefix_replaces_the_real_mount(): void
    {
        admin_setting(['subscribe_url' => '', 'app_url' => '']);
        $original = request();
        $proxies = $original::getTrustedProxies();
        $headers = $original::getTrustedHeaderSet();
        try {
            foreach ([0, $original::HEADER_X_FORWARDED_PREFIX] as $mask) {
                $original::setTrustedProxies(['10.0.0.1'], $mask);
                foreach ([
                    [null, '10.0.0.1', '/internal'],
                    ['/edge/tenant/', '10.0.0.1', '/edge/tenant'],
                    ['/', '10.0.0.1', ''],
                    ['/portal', '192.0.2.1', '/internal'],
                    ['//foreign.test', '10.0.0.1', ''],
                    ['/first,/second', '10.0.0.1', ''],
                ] as [$prefix, $peer, $mount]) {
                    $request = \Illuminate\Http\Request::create('https://visit.test/internal'.$this->path, 'GET', [], [], [], [
                        'SCRIPT_NAME' => '/internal/index.php', 'SCRIPT_FILENAME' => '/www/public/index.php',
                        'PHP_SELF' => '/internal/index.php', 'REMOTE_ADDR' => $peer,
                    ]);
                    if ($prefix !== null) $request->headers->set('x-forwarded-prefix', $prefix);
                    $this->app->instance('request', $request);
                    $address = \App\Support\SubscriptionAddress::forToken(basename($this->path));
                    $this->assertSame('https://visit.test'.$mount.$this->path, $address->url);
                    $this->assertSame('.'.$this->path, $address->browserPath);
                }
            }
        } finally {
            $original::setTrustedProxies($proxies, $headers);
            $this->app->instance('request', $original);
        }
    }

    public function test_templates_without_address_variables_make_no_address_hook_calls(): void
    {
        $calls = 0;
        HookManager::registerFilter('subscribe.url', function ($url) use (&$calls) { $calls++; return $url; });
        try {
            foreach (['surge','surfboard'] as $kind) SubscribeTemplate::setContent($kind, "[Rule]\nFINAL,DIRECT");
            SubscribeTemplate::setContent('loon', "[General]\n[Proxy]\n\$proxies\n[Proxy Group]\nAvailable = select,\$proxy_group\n[Rule]\nFINAL,Available");
            foreach (['clash','meta','stash','sing-box','hiddify','loon','surge','surfboard','quantumult-x','shadowrocket'] as $kind) {
                $this->get($this->path.'?flag='.$kind)->assertOk();
            }
            $this->get($this->path.'?loon_nodes=1')->assertOk();
            $this->assertSame(0, $calls);
        } finally {
            foreach (['surge','surfboard','loon'] as $kind) SubscribeTemplate::setContent($kind, null);
        }
    }

    public function test_invalid_app_url_falls_back_to_browser_origin_and_mixed_hosts_dedupe_no_resolve(): void
    {
        $user = User::whereEmail('address@example.test')->firstOrFail();
        \Laravel\Sanctum\Sanctum::actingAs($user);
        foreach (['panel.test', 'ftp://panel.test', 'javascript:alert(1)', 'https://'] as $badAppUrl) {
            admin_setting(['subscribe_url' => '', 'app_url' => $badAppUrl]);
            $data = $this->getJson('http://visit.example.test:8080/api/v1/user/getSubscribe')->assertOk()->json('data');
            $this->assertSame('http://visit.example.test:8080'.$this->path, $data['subscribe_url']);
            $this->assertSame('.'.$this->path, $data['subscribe_browser_path'] ?? null);
        }
        admin_setting(['app_url' => '']);

        admin_setting(['subscribe_url' => 'https://sub.example.test,https://192.0.2.10:8443,https://[2001:db8::10]:9443']);
        try {
            foreach (['surge', 'surfboard', 'loon'] as $format) {
                $opt = $format === 'loon' ? 'force-remote-dns' : 'extended-matching';
                $base = $format === 'loon' ? file_get_contents(resource_path('rules/default.loon.conf')) : SubscribeTemplate::getContent($format);
                $custom = str_replace('[Rule]', "[Rule]\nDOMAIN,\$subs_domain,DIRECT,{$opt}\nDOMAIN,\$subs_domain,DIRECT,NO-RESOLVE,{$opt}", $base);
                try {
                    SubscribeTemplate::setContent($format, $custom);
                    $out = $this->get('http://visit.example.test:8080'.$this->path.'?flag='.$format)->assertOk()->getContent();
                    $this->assertStringContainsString("DOMAIN,sub.example.test,DIRECT,{$opt}", $out);
                    $this->assertStringContainsString("DOMAIN,sub.example.test,DIRECT,NO-RESOLVE,{$opt}", $out);
                    $this->assertStringContainsString("IP-CIDR,192.0.2.10/32,DIRECT,{$opt},no-resolve", $out);
                    $this->assertStringContainsString("IP-CIDR6,2001:db8::10/128,DIRECT,{$opt},no-resolve", $out);
                    $this->assertStringContainsString("IP-CIDR,192.0.2.10/32,DIRECT,NO-RESOLVE,{$opt}", $out);
                    $this->assertStringContainsString("IP-CIDR6,2001:db8::10/128,DIRECT,NO-RESOLVE,{$opt}", $out);
                    $this->assertStringNotContainsString(',no-resolve,no-resolve', strtolower($out));
                } finally {
                    SubscribeTemplate::setContent($format, null);
                }
            }
        } finally {
            admin_setting(['subscribe_url' => '', 'app_url' => '']);
        }
    }

    public function test_idn_hosts_are_normalized_to_punycode_ascii_for_rules_only(): void
    {
        admin_setting(['subscribe_url' => 'https://bücher.example:8443/sub,https://xn--bcher-kva.example:8443/sub,https://[2001:db8::5]:8443']);
        SubscribeTemplate::setContent('surge', "[Rule]\nDOMAIN,\$subs_domain,DIRECT\nFINAL,DIRECT");
        try {
            $user = User::whereEmail('address@example.test')->firstOrFail();
            \Laravel\Sanctum\Sanctum::actingAs($user);
            $subData = $this->getJson('https://origin.test/api/v1/user/getSubscribe')->assertOk()->json('data');
            $this->assertMatchesRegularExpression('~^https://(?:bücher\.example|xn--bcher-kva\.example|\[2001:db8::5\]):8443~u', $subData['subscribe_url']);

            $out = $this->get($this->path.'?flag=surge')->assertOk()->getContent();
            $this->assertSame(1, substr_count($out, 'DOMAIN,xn--bcher-kva.example,DIRECT'));
            $this->assertStringNotContainsString('DOMAIN,bücher.example,DIRECT', $out);
            $this->assertSame(1, substr_count($out, 'IP-CIDR6,2001:db8::5/128,DIRECT,no-resolve'));
        } finally {
            SubscribeTemplate::setContent('surge', null);
            admin_setting(['subscribe_url' => '', 'app_url' => '']);
        }
    }
}
