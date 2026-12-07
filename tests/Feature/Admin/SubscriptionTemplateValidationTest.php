<?php

namespace Tests\Feature\Admin;

use App\Models\SubscribeTemplate;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class SubscriptionTemplateValidationTest extends TestCase
{
    use RefreshDatabase;

    private string $api;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = '/api/v2/' . hash('crc32b', config('app.key')) . '/config';
        $this->admin = User::create([
            'uuid' => '488cb83e-e7f0-4c56-a939-dcb20f87422a',
            'token' => str_repeat('a', 32),
            'email' => 'admin-tpl@example.test',
            'password' => 'unused',
            'group_id' => 1,
            'u' => 0,
            'd' => 0,
            'transfer_enable' => 10000,
            'expired_at' => null,
            'is_admin' => true,
        ]);
        Sanctum::actingAs($this->admin);
    }

    public function test_valid_custom_templates_are_accepted_for_all_seven_clients(): void
    {
        $valid = [
            'subscribe_template_singbox' => json_encode([
                'outbounds' => [
                    ['type' => 'selector', 'tag' => 'Proxy', 'outbounds' => []],
                    ['type' => 'direct', 'tag' => 'direct'],
                ],
                'x_custom_ext' => ['enabled' => true],
            ], JSON_PRETTY_PRINT),
            'subscribe_template_clash' => "proxies: []\nproxy-groups:\n  - name: \"\$app_name\"\n    type: select\n    proxies: [DIRECT]\n",
            'subscribe_template_clashmeta' => "proxies: []\nproxy-groups:\n  - name: Proxy\n    type: select\n    use: [provider1]\n",
            'subscribe_template_stash' => "proxy-groups:\n  - name: Proxy\n    type: select\n    proxies: [DIRECT]\nrules:\n  - MATCH,Proxy\n",
            'subscribe_template_surge' => "[General]\nloglevel = notify\n[Proxy]\nstatic = direct\n[Proxy Group]\nProxy = select, static, policy-path=https://other.test/p.txt\n[Rule]\nFINAL,Proxy\n",
            'subscribe_template_surfboard' => "#!MANAGED-CONFIG https://other.test/sub interval=43200\n[General]\nloglevel = notify\n[Rule]\nFINAL,DIRECT\n",
            'subscribe_template_loon' => file_get_contents(resource_path('rules/default.loon.conf')),
        ];

        $this->postJson("{$this->api}/save", $valid)->assertOk();
    }

    public function test_invalid_templates_return_422_and_mixed_batch_save_leaves_state_unchanged(): void
    {
        admin_setting(['app_name' => 'KeepName']);
        $goodClash = "proxies: []\nproxy-groups:\n  - name: Good\n    type: select\n    proxies: [DIRECT]\nrules:\n  - MATCH,Good\n";
        $this->postJson("{$this->api}/save", ['subscribe_template_clash' => $goodClash])->assertOk();

        $invalidCases = [
            'subscribe_template_singbox' => ['{"outbounds": {}}', null],
            'subscribe_template_clash' => ["proxy-groups:\n  - name: Proxy\n    type: [unclosed\n", 'line'],
            'subscribe_template_clashmeta' => ["- just-a-list", null],
            'subscribe_template_stash' => ["proxies: []\nproxy-groups: not-a-list\n", null],
            'subscribe_template_surge' => ["[General]\nbad-line-without-equals\n[Rule]\nFINAL,DIRECT\n", 'line 2'],
            'subscribe_template_surfboard' => ["[General\nloglevel = notify\n", 'line 1'],
            'subscribe_template_loon' => ["[General]\n[Rule]\nFINAL,DIRECT\n", 'missing'],
        ];

        foreach ($invalidCases as $field => [$badContent, $expectedSnippet]) {
            $res = $this->postJson("{$this->api}/save", [
                'app_name' => 'ShouldNotChange',
                'subscribe_template_clash' => "proxies: []\nproxy-groups:\n  - name: Updated\n    type: select\n    proxies: [DIRECT]\n",
                $field => $badContent,
            ])->assertUnprocessable()->assertJsonValidationErrors($field);

            if ($expectedSnippet !== null) {
                $this->assertStringContainsString($expectedSnippet, strtolower($res->json("errors.{$field}.0")));
            }
            $this->assertSame('KeepName', admin_setting('app_name'));
            $this->assertSame($goodClash, SubscribeTemplate::whereName('clash')->value('content'));
            $this->assertStringContainsString('Good', $this->get('/s/' . $this->admin->token . '?flag=clash')->assertOk()->getContent());
        }
    }

    public function test_surfboard_accepts_slash_comments_while_surge_and_malformed_sections_fail(): void
    {
        $surfboardWithComments = implode("\n", [
            '// Personal rules',
            '# Hash comment before section',
            '; Semicolon comment before section',
            '  // Indented slash comment before section',
            '#!MANAGED-CONFIG $subs_link interval=43200 strict=true',
            '[General]',
            '// Comment inside [General]',
            '  // Indented comment inside [General]',
            'loglevel = notify',
            '[Proxy]',
            '// Fake = ss, 1.1.1.1, 443',
            '$proxies',
            '[Proxy Group]',
            '  // Indented comment inside [Proxy Group]',
            'Proxy = select, DIRECT, $proxy_group',
            '[Rule]',
            '// Comment inside [Rule]',
            '  // Indented rule comment',
            'RULE-SET,https://cdn.jsdelivr.net/gh/Loyalsoldier/surge-rules@release/cncidr.txt,DIRECT,update-interval=86400',
            'FINAL,Proxy',
        ]);

        $this->postJson("{$this->api}/save", [
            'subscribe_template_surfboard' => $surfboardWithComments,
        ])->assertOk();

        // Surge must still reject // full-line comments
        $this->postJson("{$this->api}/save", [
            'subscribe_template_surge' => "// Personal rules\n[General]\nloglevel = notify\n[Rule]\nFINAL,DIRECT\n",
        ])->assertUnprocessable()->assertJsonValidationErrors('subscribe_template_surge');

        // Truly malformed Surfboard section header must still return 422
        $this->postJson("{$this->api}/save", [
            'subscribe_template_surfboard' => "// Personal rules\n[General\nloglevel = notify\n[Rule]\nFINAL,DIRECT\n",
        ])->assertUnprocessable()->assertJsonValidationErrors('subscribe_template_surfboard');
    }

    public function test_clash_family_yaml_merge_anchors_validate_and_render(): void
    {
        $anchoredYaml = <<<'YAML'
x-base: &defaults
  type: select
  proxies:
    - DIRECT

proxies: []
proxy-groups:
  - <<: *defaults
    name: Main
  - <<: *defaults
    name: Override
    type: url-test
    url: http://www.gstatic.com/generate_204
    interval: 300
rules:
  - MATCH,Main
YAML;

        foreach (['clash', 'clashmeta', 'stash'] as $client) {
            $field = "subscribe_template_{$client}";
            $this->postJson("{$this->api}/save", [$field => $anchoredYaml])->assertOk();

            $sub = $this->get("/s/{$this->admin->token}?flag={$client}")->assertOk()->getContent();
            $parsed = Yaml::parse($sub);
            $this->assertSame('Main', $parsed['proxy-groups'][0]['name']);
            $this->assertSame('select', $parsed['proxy-groups'][0]['type']);
            $this->assertSame(['DIRECT'], $parsed['proxy-groups'][0]['proxies']);
            $this->assertSame('Override', $parsed['proxy-groups'][1]['name']);
            $this->assertSame('url-test', $parsed['proxy-groups'][1]['type']);
            $this->assertSame(['DIRECT'], $parsed['proxy-groups'][1]['proxies']);

            // Truly missing type even after anchor merge -> 422
            $missingType = <<<'YAML'
x-base: &defaults
  proxies: [DIRECT]

proxy-groups:
  - <<: *defaults
    name: Main
YAML;
            $this->postJson("{$this->api}/save", [$field => $missingType])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);

            // Undefined anchor -> 422
            $undefinedAnchor = <<<'YAML'
proxy-groups:
  - <<: *missing
    name: Main
YAML;
            $this->postJson("{$this->api}/save", [$field => $undefinedAnchor])
                ->assertUnprocessable()
                ->assertJsonValidationErrors($field);
        }
    }
}
