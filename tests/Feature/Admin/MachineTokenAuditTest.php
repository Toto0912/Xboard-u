<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\ServerMachine;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class MachineTokenAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_machine_token_reveal_and_install_command_are_audited_without_the_secret(): void
    {
        $admin = User::create([
            'uuid' => '6f97c2f1-5e30-4d6d-a830-0b1e7a3c1f90', 'token' => str_repeat('b', 32),
            'email' => 'admin@example.test', 'password' => bcrypt('test-password'), 'is_admin' => true,
        ]);
        Sanctum::actingAs($admin);
        admin_setting(['app_url' => 'https://panel.example.test']);
        $machine = ServerMachine::create(['name' => 'audited', 'token' => 'secret-machine-token-value', 'is_active' => true]);
        $path = '/api/v2/' . hash('crc32b', config('app.key')) . '/server/machine';

        $this->getJson($path . '/fetch')->assertOk()->assertJsonMissingPath('data.0.token');

        $this->getJson($path . '/getToken?id=' . $machine->id)
            ->assertOk()->assertJsonPath('data.token', 'secret-machine-token-value');
        $this->getJson($path . '/installCommand?id=' . $machine->id)->assertOk();

        $logs = AdminAuditLog::orderBy('id')->get();
        $this->assertCount(2, $logs);
        $this->assertSame('server_machine.get_token', $logs[0]->action);
        $this->assertSame('server_machine.install_command', $logs[1]->action);
        foreach ($logs as $log) {
            $this->assertSame($admin->id, (int) $log->admin_id);
            $this->assertSame($machine->id, json_decode($log->request_data, true)['id']);
            $this->assertStringNotContainsString('secret-machine-token-value', $log->toJson());
        }
    }
}
