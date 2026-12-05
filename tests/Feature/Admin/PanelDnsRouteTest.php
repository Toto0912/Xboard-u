<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PanelDnsRouteTest extends TestCase
{
    use RefreshDatabase;

    private function adminPath(): string
    {
        return '/api/v2/' . hash('crc32b', config('app.key')) . '/server/manage';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::create([
            'uuid' => '7f894d8b-0d1c-4612-a901-b1475c06f513', 'token' => str_repeat('b', 32),
            'email' => 'native-admin@example.test', 'password' => bcrypt('local-test'), 'is_admin' => true,
            'u' => 0, 'd' => 0, 'transfer_enable' => 1073741824,
        ]));
        admin_setting(['server_ws_enable' => 0, 'server_token' => 'local-server-token']);
    }

    public function test_bound_resolver_can_be_maintained_offline_and_requires_fresh_negotiation(): void
    {
        $manage = $this->adminPath();
        $route = str_replace('/manage', '/route', $manage);
        $rule = \App\Models\ServerRoute::create(['remarks'=>'resolve','action'=>'resolve','match'=>['example.test'],'action_value'=>'127.0.0.1:53']);
        $machine = \App\Models\ServerMachine::create(['name'=>'m','token'=>'destination','is_active'=>true]);
        $node = Server::create(['name'=>'origin','type'=>'vless','host'=>'localhost','port'=>443,'server_port'=>443,'rate'=>1,'enabled'=>true,'protocol_settings'=>['network'=>'tcp']]);
        \App\Support\PanelDnsRoute::observe($node, true);
        $node->update(['route_ids'=>[$rule->id]]);
        $this->postJson("$manage/copy", ['id'=>$node->id])->assertOk();
        $clone = Server::where('id','!=',$node->id)->firstOrFail();
        $this->assertFalse($clone->enabled);
        $this->assertEquals([$rule->id],$clone->route_ids);
        $node->update(['machine_id'=>$machine->id]);
        $this->assertFalse(\App\Support\PanelDnsRoute::confirmed($node));
        $node->update(['enabled'=>false]);
        $this->travel(61)->minutes();
        $node->update(['enabled'=>true]);
        $this->assertTrue($node->fresh()->enabled);
        $this->postJson("$route/save", ['id'=>$rule->id,'remarks'=>'edit','action'=>'resolve','match'=>['*.example.test'],'action_value'=>'::1'])->assertOk();
        $url = "/api/v2/server/config?node_id={$node->id}&machine_id={$machine->id}&token=destination";
        $this->getJson($url)->assertConflict()->assertHeader('X-Xboard-Config-Error','dns_resolve_unsupported');
        $this->getJson($url,['X-Xboard-DNS-Resolve'=>'1'])->assertOk();
        $this->assertTrue(\App\Support\PanelDnsRoute::confirmed($node));
        foreach (['splithttp',' XHTTP ','xhttp'] as $network) {
            $node->protocol_settings = ['network'=>$network];
            $this->assertFalse(\App\Support\PanelDnsRoute::supportsTransport($node));
        }
    }

    public function test_dns_validation_binding_negotiation_and_order(): void
    {
        $base = str_replace('/manage','/route',$this->adminPath());
        $data = ['remarks'=>'resolver', 'match'=>['*.example.com','geosite:cn'], 'action'=>'resolve','action_value'=>'[::1]:5353'];
        foreach (['', 'bad', '127.0.0.1:65536', '[::1]:0'] as $value) {
            $this->postJson("$base/save",array_replace($data,['action_value'=>$value]))->assertUnprocessable();
        }
        foreach (['*.geosite:cn','geoip:cn','10.0.0.0/8','127.0.0.1','::1'] as $match) {
            $this->postJson("$base/save",array_replace($data,['match'=>[$match]]))->assertUnprocessable();
        }
        $this->postJson("$base/save",$data)->assertOk()->assertJson(['data'=>true]);
        $rule = \App\Models\ServerRoute::firstWhere('remarks','resolver');
        $this->assertSame('[::1]:5353',$rule->action_value);
        $second=\App\Models\ServerRoute::create(['remarks'=>'later','match'=>['example.com'],'action'=>'direct']);
        $this->assertSame([$second->id,$rule->id],\App\Services\ServerService::getRoutes([$second->id,$rule->id])->pluck('id')->all());
        $node = Server::create(['name'=>'node','type'=>'vless','host'=>'localhost','port'=>1234,'server_port'=>1234,'rate'=>1,'protocol_settings'=>['network'=>'tcp']]);
        $unsupported = $node->replicate();$unsupported->name='xray';$unsupported->save();
        $machine = \App\Models\ServerMachine::create(['name' => 'DNS machine', 'token' => 'dns-machine-token', 'is_active' => true]);
        $node->update(['machine_id' => $machine->id]);
        $url = "/api/v2/server/config?node_id={$node->id}";
        $single = "$url&token=local-server-token";
        $child = "$url&machine_id={$machine->id}&token=dns-machine-token";
        $capability = ['X-Xboard-DNS-Resolve' => '1'];
        $this->getJson($single, $capability)->assertOk();
        $node->update(['route_ids'=>[$rule->id]]);
        $this->getJson($single, $capability)->assertOk();
        try {$unsupported->update(['route_ids'=>[$rule->id]]);$this->fail('Xray accepted unsupported rule');}
        catch(\App\Exceptions\ApiException $e){$this->assertStringContainsString('xray',$e->getMessage());}
        $this->assertEmpty($unsupported->fresh()->route_ids);
        $socket = \Mockery::mock(\Workerman\Connection\TcpConnection::class);
        $socket->shouldReceive('send')->once()->withArgs(function ($message) use ($node) {
            $frame = json_decode($message, true);
            return $frame['event'] === 'config.pending' && $frame['data'] === ['node_id' => $node->id];
        });
        \App\Services\NodeRegistry::add($node->id, $socket);
        try {
            $this->assertTrue(\App\Services\NodeRegistry::send($node->id, 'sync.config',
                ['config' => \App\Services\ServerService::buildNodeConfig($node)]));
        } finally {
            \App\Services\NodeRegistry::remove($node->id, $socket);
        }
        foreach ([$single, $child] as $endpoint) {
            $this->getJson($endpoint)->assertConflict()->assertHeader('X-Xboard-Config-Error', 'dns_resolve_unsupported');
            $this->getJson($endpoint, $capability)->assertOk()->assertHeaderMissing('X-Xboard-Config-Error');
        }
        $this->getJson("$url&token=incorrect")->assertUnprocessable()->assertHeaderMissing('X-Xboard-Config-Error');
        $legacy=\App\Models\ServerRoute::create(['remarks'=>'legacy','match'=>['example.com'],'action'=>'dns','action_value'=>'my-out']);
        \Illuminate\Support\Facades\DB::table('v2_server')->where('id',$node->id)->update(['route_ids'=>json_encode([$legacy->id])]);
        $this->getJson("$base/fetch")->assertOk()->assertJsonFragment(['action'=>'dns']);
        $node->refresh()->update(['route_ids'=>[]]);
        $this->postJson("$base/save",['id'=>$legacy->id,'remarks'=>'migrated','match'=>['example.com'],'action'=>'proxy','action_value'=>'my-out'])->assertOk();
        $this->assertSame('proxy',$legacy->fresh()->action);
    }
}
