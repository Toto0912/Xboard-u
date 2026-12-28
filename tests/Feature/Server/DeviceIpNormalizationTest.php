<?php

namespace Tests\Feature\Server;

use App\Models\User;
use App\Services\DeviceStateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Redis;
use Tests\TestCase;

class DeviceIpNormalizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake();
        $this->assertSame(14, (int) config('database.redis.default.database'));
        Redis::flushdb();
    }

    private function user(int $id): User
    {
        return User::forceCreate([
            'id' => $id, 'email' => "ip-{$id}@example.test", 'password' => 'test-hash',
            'uuid' => sprintf('00000000-0000-4000-8000-%012d', $id),
            'token' => sprintf('%032d', $id), 'online_count' => 0,
        ]);
    }

    public function test_device_ips_are_canonicalized_and_invalid_values_are_dropped(): void
    {
        $user = $this->user(1);
        $service = app(DeviceStateService::class);

        $service->replaceNodeDevices(10, [1 => [
            '2001:DB8:0:0::1',
            '[2001:db8::1]:443',
            '192.0.2.1:1234',
            '192.0.2.1',
            'not-an-ip',
            '999.1.1.1',
            '192.0.2.300:443',
        ]]);

        $this->assertSame(2, $service->getDeviceCount(1));
        $this->assertEqualsCanonicalizing(['2001:db8::1', '192.0.2.1'], $service->getUsersDevices([1])[1]);
        $this->assertSame(2, (int) $user->fresh()->online_count);
    }

    public function test_invalid_only_snapshot_does_not_mark_the_device_online(): void
    {
        $user = $this->user(1);
        $service = app(DeviceStateService::class);
        $service->replaceNodeDevices(10, [1 => ['garbage', '[not-ipv6]:443']]);

        $this->assertSame(0, $service->getDeviceCount(1));
        $this->assertSame(0, (int) $user->fresh()->online_count);
    }
}
