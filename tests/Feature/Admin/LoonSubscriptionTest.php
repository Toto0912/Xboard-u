<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;
use App\Support\LoonTemplate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LoonSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    private string $key = 'subscribe_template_loon';
    private string $api;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        SubscribeTemplate::flushCache('loon');
        $this->api = '/api/v2/'.hash('crc32b', config('app.key')).'/config';
        $this->user = User::create(['uuid'=>'488cb83e-e7f0-4c56-a939-dcb20f87422a','token'=>str_repeat('b',32),
            'email'=>'loon@example.test','password'=>'unused','group_id'=>1,'u'=>12,'d'=>34,'transfer_enable'=>10000,'expired_at'=>null,'is_admin'=>true]);
    }

    private function node(string $name, string $type, array $settings): void
    {
        Server::create(['name'=>$name,'type'=>$type,'host'=>'node.example','port'=>443,'server_port'=>443,'group_ids'=>[1],
            'show'=>true,'enabled'=>true,'rate'=>1,'protocol_settings'=>$settings]);
    }

    public function test_migration_custom_default_repair_and_validation_before_any_writes(): void
    {
        Sanctum::actingAs($this->user);
        $default = file_get_contents(resource_path('rules/default.loon.conf'));
        $migration = require database_path('migrations/2026_12_06_000001_add_loon_subscription_template.php');
        $template = SubscribeTemplate::whereName('loon');
        $template->delete();
        $migration->up();
        $this->assertNull($template->value('content'));
        $this->postJson("$this->api/save", [$this->key=>$default])->assertOk();
        $migration->up();
        $this->assertSame(1,$template->count());
        $this->assertSame($default,$template->value('content'));
        $this->getJson("$this->api/fetch?key=subscribe_template_meta")->assertOk()->assertJsonPath('data.subscribe_template_meta.loon.source','custom');
        admin_setting(['app_url'=>'https://panel.test']);
        $external = $default."\n[Remote Proxy]\nother = https://other.test/s/".str_repeat('a',32);
        $this->assertNotEmpty(LoonTemplate::compile($external));
        foreach ([
            str_replace('$loon_nodes_url', '$subs_link', $default),
            str_replace('[Proxy]', "[Proxy]\n\$proxies", $default),
            str_replace('NameRegex, Xboard,', 'NameRegex, Missing,', $default),
            str_replace('select,ALL_Filter','select,absent-member',$default),
            str_replace('FINAL,Available','FINAL,missing',$default),
            $default."\n[Host]\na=1.2.3.4",
            $default."\n[DNS]\ndns-server=system",
            $default."\n[Remote Proxy]\ncopy = https://panel.test/s/".str_repeat('a',32),
            str_replace('[General]','# [General]',$default),
        ] as $invalid) {
            $this->postJson("$this->api/save",['app_name'=>'wrong-name',$this->key=>$invalid])->assertUnprocessable()->assertJsonValidationErrors($this->key);
            $this->assertNotSame('wrong-name',admin_setting('app_name'));
            $this->assertSame($default,$template->value('content'));
        }
        SubscribeTemplate::setContent('loon', "[General]\n[Host]\nbad = 127.0.0.1");
        $this->getJson("$this->api/fetch")->assertOk()->assertJsonPath('data.subscribe_template_meta.loon.source','fallback_default')
            ->assertJsonPath('data.subscribe_template.'.$this->key,"[General]\n[Host]\nbad = 127.0.0.1");
        $this->assertStringContainsString('line 3',LoonTemplate::state()['error']);
        $this->assertStringContainsString('FINAL,Available',$this->get('/s/'.$this->user->token,['User-Agent'=>'Loon/1014'])->getContent());
        $custom=$default."\n# custom\n[Host]\n# no active entries\n";
        $this->postJson("$this->api/save",[$this->key=>$custom])->assertOk();
        $this->postJson("$this->api/save",['subscribe_template_surge'=>'other draft'])->assertOk();
        $this->assertSame($custom,LoonTemplate::state()['text']);
        foreach (['   ',null] as $empty) {
            $this->postJson("$this->api/save",[$this->key=>$empty])->assertOk();
            $this->assertNull($template->value('content'));
            $this->assertSame('default',LoonTemplate::state()['source']);
        }
    }

    private function decodeNodeList(string $encoded): string
    {
        $decoded = base64_decode($encoded, true);
        $this->assertIsString($decoded);
        $this->assertSame(base64_encode($decoded), $encoded);
        return $decoded;
    }

    public function test_real_routes_filter_versions_and_emit_only_valid_group_members(): void
    {
        $this->node('legacy-HY','hysteria',['version'=>1]);
        $this->node('hy-two','hysteria',['version'=>2]);
        $this->node('reality-T','trojan',['tls'=>2,'reality_settings'=>['server_name'=>'cover.test','public_key'=>'pk','short_id'=>'ab']]);
        $this->node('ordinary-T','trojan',['tls'=>1]);
        $this->node('not-xhttp','vless',['network'=>'xhttp']);
        $this->node('valid-ws','vless',['network'=>'ws','network_settings'=>['path'=>'/ws']]);
        $this->node('重复💡,$proxies','shadowsocks',['cipher'=>'aes-128-gcm']);
        $this->node('重复💡,$proxies','vmess',['network'=>'tcp']);
        $this->node('DIRECT','anytls',[]);
        $this->node('Available','vless',['network'=>'tcp']);
        foreach ([
            ['Loon/3.1.2',false,false],['Loon/636',false,false],['Loon/3.1.3',true,false],
            ['Loon/3.2.1',true,false],['Loon/637',true,false],['Loon/969',true,false],
            ['Loon/970',true,true],['Loon/3.5.0',true,true],['Loon/3.5.0 (969)',true,false],
            ['Loon/1014 CFNetwork/3896 Darwin/27',true,true],['CFNetwork/3896',true,false]
        ] as [$ua,$hy,$reality]) {
            $r=$this->get('/s/'.$this->user->token.'?loon_nodes=1',['User-Agent'=>$ua])->assertOk();
            $body = $this->decodeNodeList($r->getContent());
            $this->assertSame($hy,str_contains($body,'hy-two=Hysteria2'),$ua);
            $this->assertSame($reality,str_contains($body,'reality-T=trojan'),$ua);
            foreach (['legacy-HY','not-xhttp'] as $name) $this->assertStringNotContainsString($name,$body);
            foreach (['valid-ws=VLESS','transport=ws','DIRECT (2)=anytls','Available (2)=VLESS','重复💡 $proxies (2)'] as $str) $this->assertStringContainsString($str,$body);
            $this->assertStringNotContainsString('VLESS,node.example,443,'.$this->user->uuid.',alterId',$body);
            $this->assertSame('text/plain; charset=utf-8',$r->headers->get('Content-Type'));
            $this->assertTrue($r->headers->hasCacheControlDirective('no-store'));
            $this->assertTrue($r->headers->hasCacheControlDirective('private'));
            $this->assertContains('User-Agent',$r->getVary());
            $this->assertSame('upload=12; download=34; total=10000',$r->headers->get('Subscription-Userinfo'));
            if ($ua === 'CFNetwork/3896') $this->assertStringContainsString('ordinary-T=trojan',$body);
        }
        $this->user->update(['expired_at'=>time()+3600]);
        $r=$this->get('/api/v1/client/subscribe?token='.$this->user->token.'&types=naive',['User-Agent'=>'Loon/1014'])->assertOk();
        $this->assertStringContainsString('Available = select,ALL_Filter', $r->getContent());
        $this->assertSame('', $this->get('/api/v1/client/subscribe?token='.$this->user->token.'&types=naive&loon_nodes=1')->assertOk()->getContent());
        $this->assertStringNotContainsString('node.example,443', $r->getContent());
        $this->assertStringContainsString('expire='.$this->user->expired_at,$r->headers->get('Subscription-Userinfo'));
        $this->user->update(['expired_at'=>time()-1]);
        $this->get('/s/'.$this->user->token,['User-Agent'=>'Loon/1014'])->assertForbidden();
        $this->get('/s/'.$this->user->token.'?loon_nodes=1')->assertForbidden();
    }

    public function test_full_profile_points_to_a_refreshable_per_user_source(): void
    {
        admin_setting(['subscribe_url' => '', 'app_url' => '']);
        $base = 'http://panel.test:8123/api/v1/client/subscribe';
        $url = $base.'?token='.$this->user->token.'&filter=Hong%20Kong&flag=loon';
        $profile = $this->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/^Xboard = ([^,\r\n]+),enabled=true$/m', $profile, $match));
        $source = $match[1];
        $this->assertStringStartsWith($base.'?', $source);
        parse_str(parse_url($source, PHP_URL_QUERY), $query);
        $this->assertSame($this->user->token, $query['token']);
        $this->assertSame('Hong Kong', $query['filter']);
        $this->assertSame('1', $query['loon_nodes']);
        $this->assertStringContainsString('HK_Filter = NameRegex, Xboard,', $profile);
        $this->assertSame('', $this->get($source)->assertOk()->getContent());

        $this->node('Hong Kong A','shadowsocks',['cipher'=>'aes-128-gcm']);
        $this->node('Tokyo B','shadowsocks',['cipher'=>'aes-128-gcm']);
        $body = $this->decodeNodeList($this->get($source)->assertOk()->getContent());
        $this->assertStringContainsString('Hong Kong A=Shadowsocks', $body);
        $this->assertStringNotContainsString('Tokyo B', $body);
        $this->assertStringNotContainsString('[Remote Proxy]', $body);
        $this->assertStringNotContainsString('[General]', $body);
        $this->assertSame($profile, $this->get($url)->assertOk()->getContent());
        $node = Server::where('name', 'Hong Kong A')->firstOrFail();
        $node->update(['name' => 'Hong Kong B']);
        $refreshed = $this->decodeNodeList($this->get($source)->assertOk()->getContent());
        $this->assertSame(str_replace('Hong Kong A=', 'Hong Kong B=', $body), $refreshed);
        $node->delete();
        $this->assertSame('', $this->get($source)->assertOk()->getContent());
        $this->assertSame($profile, $this->get($url)->assertOk()->getContent());

        $other = User::create(['uuid'=>'dcc2d877-c9b9-4acb-bff9-5e2caa33e857','token'=>str_repeat('c',32),
            'email'=>'second@example.test','password'=>'unused','group_id'=>2,'transfer_enable'=>10000,'expired_at'=>null]);
        $otherUrl = '/s/'.$other->token;
        $otherProfile = $this->get($otherUrl,['User-Agent'=>'Loon/1014'])->assertOk()->getContent();
        $this->assertStringContainsString($otherUrl.'?loon_nodes=1', $otherProfile);
        $this->assertStringNotContainsString($this->user->token, $otherProfile);
        $this->assertSame('', $this->get($otherUrl.'?loon_nodes=1')->assertOk()->getContent());
        $this->get('/s/'.str_repeat('d',32).'?loon_nodes=1')->assertForbidden();
    }

    public function test_reverse_proxy_renders_public_node_url_and_direct_rule(): void
    {
        admin_setting(['subscribe_url' => 'https://subscriptions.example.test:8443/edge']);
        $this->node('Hong Kong A', 'shadowsocks', ['cipher'=>'aes-128-gcm']);
        $this->node('Tokyo B', 'shadowsocks', ['cipher'=>'aes-128-gcm']);
        $origin = 'http://backend.test:8080';
        $token = $this->user->token;
        foreach (["/s/$token?", "/api/v1/client/subscribe?token=$token&"] as $endpoint) {
            $profile = $this->get($origin.$endpoint.'types=shadowsocks&filter=Hong%20Kong&flag=loon')->assertOk()->getContent();
            $this->assertSame(1, preg_match('/^Xboard = ([^,\r\n]+),enabled=true$/m', $profile, $match));
            $this->assertSame("https://subscriptions.example.test:8443/edge/s/$token", explode('?', $match[1])[0]);
            parse_str(parse_url($match[1], PHP_URL_QUERY), $query);
            $this->assertSame('1', $query['loon_nodes']);
            $this->assertSame('Hong Kong', $query['filter']);
            $this->assertSame('shadowsocks', $query['types']);
            $this->assertArrayNotHasKey('token', $query);
            $this->assertStringNotContainsString('DOMAIN,subscriptions.example.test,DIRECT', $profile);
            $this->assertStringNotContainsString('backend.test', $profile);
            // The reverse proxy removes its public /edge prefix and substitutes its upstream Host.
            $response = $this->get($origin.substr(parse_url($match[1], PHP_URL_PATH), strlen('/edge')).'?'.parse_url($match[1], PHP_URL_QUERY));
            $nodes = $this->decodeNodeList($response->assertOk()->getContent());
            $this->assertStringContainsString('Hong Kong A=Shadowsocks', $nodes);
            $this->assertStringNotContainsString('Tokyo B', $nodes);
        }
    }

    public function test_existing_inline_template_keeps_its_nodes(): void
    {
        admin_setting(['subscribe_url' => 'https://published.example.test:8443/edge']);
        SubscribeTemplate::setContent('loon', "[General]\n[Proxy]\n\$proxies\n[Proxy Group]\nAll = select,\$proxy_group\n[Rule]\nFINAL,All\n");
        $this->node('inline-A', 'shadowsocks', ['cipher'=>'aes-128-gcm']);
        $body = $this->get('http://origin.test/s/'.$this->user->token.'?flag=loon')->assertOk()->getContent();
        $this->assertStringContainsString('inline-A=Shadowsocks', $body);
        $this->assertStringNotContainsString("DOMAIN,published.example.test,DIRECT", $body);
        $this->assertStringContainsString("FINAL,All", $body);
        $this->assertStringNotContainsString('origin.test', $body);
        $this->assertStringNotContainsString('[Remote Proxy]', $body);
    }

    public function test_empty_dynamic_groups_still_reference_valid_policies(): void
    {
        $body="[General]\n[Proxy]\n\$proxies\nstatic = Shadowsocks,localhost,8000,aes-128-gcm,pw\n[Proxy Group]\nA = url-test,\$proxy_group,url=https://test.example\nB = fallback,static,\$proxy_group,interval=30\n[Rule]\nFINAL,A";
        $result=LoonTemplate::render(LoonTemplate::compile($body),[],'panel.test');
        $this->assertStringContainsString("A = select,REJECT\nB = fallback,static,interval=30",$result);
    }
}

