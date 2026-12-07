<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\SubscribeTemplate;
use App\Models\User;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SubscriptionTemplateResetTest extends TestCase
{
    use RefreshDatabase;

    public static function clients(): array
    {
        return [
            'sing-box' => ['singbox', 'sing-box', 'sing-box/1.14.7', 'default.sing-box.json'],
            'Clash' => ['clash', 'clash', 'Clash/1.18.0', 'default.clash.yaml'],
            'Clash Meta' => ['clashmeta', 'meta', 'Clash.Meta/1.19.0', 'default.clashmeta.yaml'],
            'Stash' => ['stash', 'stash', 'Stash/3.1.0', 'default.clashmeta.yaml'],
            'Surge' => ['surge', 'surge', 'Surge/5.16.0', 'default.surge.conf'],
            'Surfboard' => ['surfboard', 'surfboard', 'Surfboard/2.24.0', 'default.surfboard.conf'],
            'Loon' => ['loon', 'loon', 'Loon/1014', 'default.loon.conf'],
        ];
    }

    protected function tearDown(): void
    {
        foreach (self::clients() as [$name]) {
            SubscribeTemplate::flushCache($name);
        }
        parent::tearDown();
    }

    public function test_upgrade_keeps_a_modified_template_and_releases_only_the_old_stock_copy(): void
    {
        $stock = file_get_contents(resource_path('rules/default.clash.yaml'));
        $windows = str_replace("\n", "\r\n", str_replace("\r\n", "\n", $stock));
        SubscribeTemplate::setContent('clash', $windows);
        $custom = $stock."\n# intentional override\n";
        SubscribeTemplate::setContent('stash', $custom);
        $migration = require database_path('migrations/2026_12_06_000002_use_bundled_subscription_defaults.php');
        $migration->up();
        $migration->up();
        $this->assertNull(SubscribeTemplate::whereName('clash')->value('content'));
        $this->assertSame($custom, SubscribeTemplate::whereName('stash')->value('content'));
    }

    #[DataProvider('clients')]
    public function test_admin_reset_and_empty_save_restore_the_real_subscription(string $name, string $flag, string $ua, string $file): void
    {
        $user = User::create(['uuid' => '488cb83e-e7f0-4c56-a939-dcb20f87422a', 'token' => str_repeat('b', 32),
            'email' => 'templates@example.test', 'password' => 'unused', 'group_id' => 1, 'u' => 0, 'd' => 0,
            'transfer_enable' => 10000, 'expired_at' => null, 'is_admin' => true]);
        Server::create(['name' => 'HK-template-node', 'type' => 'shadowsocks', 'host' => 'node.example', 'port' => 443,
            'server_port' => 443, 'group_ids' => [1], 'show' => true, 'enabled' => true, 'rate' => 1,
            'protocol_settings' => ['cipher' => 'aes-128-gcm']]);
        Sanctum::actingAs($user);
        $config = '/api/v2/'.hash('crc32b', config('app.key')).'/config';
        $key = 'subscribe_template_'.$name;
        $download = fn () => $this->get('https://panel.test/s/'.$user->token.'?flag='.$flag, ['User-Agent' => $ua])->assertOk()->getContent();
        $default = file_get_contents(resource_path('rules/'.$file));
        SubscribeTemplate::flushCache($name);
        $original = $download();
        if ($name === 'loon') {
            $general = explode('[Proxy]', str_replace("\r\n", "\n", $default), 2)[0];
            $this->assertStringStartsWith($general, $original);
            $this->assertStringContainsString('select,ALL_Filter', $original);
            $this->assertStringContainsString('loon_nodes=1', $original);
            $this->assertStringNotContainsString('HK-template-node', $original);
        } else {
            $this->assertStringContainsString('HK-template-node', $original);
        }
        $custom = match ($name) {
            'singbox' => str_replace('"level": "warn"', '"level": "debug"', $default),
            'clash', 'clashmeta', 'stash' => str_replace('mixed-port: 33333', 'mixed-port: 45678', $default),
            default => $default."\n# custom template\n",
        };
        $other = $name === 'stash' ? 'clashmeta' : 'stash';
        SubscribeTemplate::setContent($other, "mixed-port: 45000\nproxy-groups: []\n");
        foreach ([null, '', " \n\t "] as $reset) {
            $this->postJson("$config/save", [$key => $custom])->assertOk();
            $this->getJson("$config/fetch")->assertOk()->assertJsonPath("data.subscribe_template_meta.$name.source", 'custom')
                ->assertJsonPath('data.subscribe_template.'.$key, $custom);
            $this->assertNotSame($original, $download());
            $this->postJson("$config/save", [$key => $reset])->assertOk();
            $this->getJson("$config/fetch")->assertOk()->assertJsonPath("data.subscribe_template_meta.$name.source", 'default')
                ->assertJsonPath('data.subscribe_template.'.$key, $default);
            $this->assertNull(SubscribeTemplate::whereName($name)->value('content'));
            $this->assertSame($original, $download());
            $this->assertSame("mixed-port: 45000\nproxy-groups: []\n", SubscribeTemplate::whereName($other)->value('content'));
        }
    }
}

