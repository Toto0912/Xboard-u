<?php

namespace Tests\Feature\Server;

use App\Models\ServerMachine;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class MachineAuthThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_machine_auth_failures_are_throttled_and_success_resets_the_counter(): void
    {
        Cache::flush();
        $machine = ServerMachine::create([
            'name' => 'throttle', 'token' => str_repeat('t', 32), 'is_active' => true,
        ]);
        $url = '/api/v2/server/machine/nodes';

        for ($i = 0; $i < 20; $i++) {
            $this->postJson($url, ['machine_id' => $machine->id, 'token' => 'wrong-token'])->assertStatus(403);
        }
        $this->postJson($url, ['machine_id' => $machine->id, 'token' => $machine->token])->assertStatus(429);

        Cache::flush();
        $this->postJson($url, ['machine_id' => $machine->id, 'token' => 'wrong-token'])->assertStatus(403);
        $this->postJson($url, ['machine_id' => $machine->id, 'token' => $machine->token])->assertOk();
        for ($i = 0; $i < 19; $i++) {
            $this->postJson($url, ['machine_id' => $machine->id, 'token' => 'wrong-token'])->assertStatus(403);
        }
        $this->postJson($url, ['machine_id' => $machine->id, 'token' => $machine->token])->assertOk();
    }
}
