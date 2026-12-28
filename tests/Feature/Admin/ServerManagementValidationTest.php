<?php

namespace Tests\Feature\Admin;

use App\Models\Server;
use App\Models\ServerGroup;
use App\Models\ServerMachine;
use App\Models\ServerRoute;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServerManagementValidationTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = User::withoutEvents(fn () => User::forceCreate([
            'email' => 'server-admin@example.test', 'password' => 'fixture',
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'token' => str_repeat('s', 32), 'is_admin' => true,
        ]));
        Sanctum::actingAs($admin);
        $this->base = '/api/v2/'.hash('crc32b', config('app.key'));
    }

    private function node(array $fields = []): Server
    {
        return Server::withoutEvents(fn () => Server::forceCreate($fields + [
            'name' => 'node', 'type' => 'vless', 'host' => '127.0.0.1', 'port' => 443,
            'server_port' => 443, 'group_ids' => [1], 'rate' => 1, 'show' => true, 'enabled' => true,
        ]));
    }

    public function test_group_and_route_updates_reject_missing_records(): void
    {
        $group = ServerGroup::forceCreate(['name' => 'Existing group']);
        $this->postJson($this->base.'/server/group/save', ['id' => 999999, 'name' => 'Missing'])
            ->assertStatus(400);
        $this->assertDatabaseMissing('v2_server_group', ['name' => 'Missing']);
        $this->postJson($this->base.'/server/group/save', ['id' => $group->id, 'name' => 'Renamed'])->assertOk();
        $this->assertSame('Renamed', $group->fresh()->name);

        $this->postJson($this->base.'/server/route/save', [
            'id' => 999999, 'remarks' => 'edit', 'match' => ['example.test'], 'action' => 'block',
        ])->assertStatus(404);
        $this->assertSame(0, ServerRoute::count());
    }

    public function test_route_referenced_by_node_cannot_be_deleted(): void
    {
        $route = ServerRoute::create(['remarks' => 'rule', 'match' => ['example.test'], 'action' => 'block']);
        $node = $this->node(['name' => 'referencing', 'route_ids' => [(string) $route->id]]);
        $this->postJson($this->base.'/server/route/drop', ['id' => $route->id])->assertStatus(400);
        $this->assertNotNull($route->fresh());

        $node->update(['route_ids' => []]);
        $this->postJson($this->base.'/server/route/drop', ['id' => $route->id])->assertOk();
        $this->assertNull($route->fresh());
    }

    public function test_node_machine_id_must_exist_across_write_endpoints(): void
    {
        $node = $this->node(['name' => 'machine target']);
        $machine = ServerMachine::forceCreate(['name' => 'QA', 'token' => str_repeat('m', 32)]);
        $form = [
            'id' => $node->id, 'type' => 'vless', 'host' => '127.0.0.1', 'port' => 443,
            'server_port' => 443, 'name' => 'machine target', 'rate' => 1,
            'protocol_settings' => ['tls' => 0, 'network' => 'tcp'],
        ];

        $this->postJson($this->base.'/server/manage/save', $form + ['machine_id' => 999999])->assertStatus(422);
        $this->assertNull($node->fresh()->machine_id);
        $this->postJson($this->base.'/server/manage/update', ['id' => $node->id, 'machine_id' => 999999])
            ->assertStatus(422);
        $this->assertNull($node->fresh()->machine_id);
        $this->postJson($this->base.'/server/manage/batchUpdate', ['ids' => [$node->id], 'machine_id' => 999999])
            ->assertStatus(422);
        $this->assertNull($node->fresh()->machine_id);

        $this->postJson($this->base.'/server/manage/save', $form + ['machine_id' => $machine->id])->assertOk();
        $this->assertSame($machine->id, $node->fresh()->machine_id);
        $this->postJson($this->base.'/server/manage/update', ['id' => $node->id, 'machine_id' => null])->assertOk();
        $this->assertNull($node->fresh()->machine_id);
        $this->postJson($this->base.'/server/manage/batchUpdate', ['ids' => [$node->id], 'machine_id' => $machine->id])
            ->assertOk();
        $this->assertSame($machine->id, $node->fresh()->machine_id);
    }

    public function test_node_parent_rejects_self_missing_and_cycles(): void
    {
        $a = $this->node(['name' => 'A']);
        $b = $this->node(['name' => 'B', 'parent_id' => $a->id]);
        $form = [
            'id' => $a->id, 'type' => 'vless', 'host' => '127.0.0.1', 'port' => 443,
            'server_port' => 443, 'name' => 'A', 'rate' => 1,
            'protocol_settings' => ['tls' => 0, 'network' => 'tcp'],
        ];

        $this->postJson($this->base.'/server/manage/save', $form + ['parent_id' => $a->id])->assertStatus(422);
        $this->postJson($this->base.'/server/manage/save', $form + ['parent_id' => 999999])->assertStatus(422);
        $this->postJson($this->base.'/server/manage/save', $form + ['parent_id' => $b->id])->assertStatus(422);
        $this->assertNull($a->fresh()->parent_id);

        $c = $this->node(['name' => 'C']);
        $this->postJson($this->base.'/server/manage/save', array_replace($form, ['id' => $c->id, 'name' => 'C'])
            + ['parent_id' => $b->id])->assertOk();
        $this->assertSame($b->id, $c->fresh()->parent_id);
    }

    public function test_batch_node_traffic_reset_enforces_upper_bound_and_is_audited(): void
    {
        $first = $this->node(['name' => 'reset-a', 'u' => 100, 'd' => 200]);
        $second = $this->node(['name' => 'reset-b', 'u' => 300, 'd' => 400]);

        $this->postJson($this->base.'/server/manage/batchResetTraffic', [
            'ids' => range(1, 201),
        ])->assertStatus(422);
        $this->assertSame(100, (int) $first->fresh()->u);
        $this->assertSame(300, (int) $second->fresh()->u);

        $this->postJson($this->base.'/server/manage/batchResetTraffic', [
            'ids' => [$first->id, $second->id],
        ])->assertOk();
        $this->assertSame(0, (int) $first->fresh()->u);
        $this->assertSame(0, (int) $first->fresh()->d);
        $this->assertSame(0, (int) $second->fresh()->u);
        $this->assertSame(0, (int) $second->fresh()->d);

        $log = \App\Models\AdminAuditLog::where('action', 'server_manage.batchResetTraffic')->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('ids', $log->request_data);
    }
}
