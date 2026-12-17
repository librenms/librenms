<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Validations;

use App\Facades\LibrenmsConfig;
use LibreNMS\Tests\TestCase;
use LibreNMS\Validations\Programs;
use LibreNMS\Validator;
use Mockery;

final class MtuPingTest extends TestCase
{
    public function testFailsWhenMtuTestIsEnabledWithoutPing(): void
    {
        config(['librenms.binaries.ping' => '/nonexistent/ping']);
        LibrenmsConfig::set('mtu_options.bytes', 1500);

        $validator = Mockery::mock(Validator::class);
        $validator->shouldReceive('fail')->once()->withArgs(fn (string $message, string $fix): bool => str_contains($fix, 'PING_PATH=/path/to/ping'));

        (new Programs)->checkMtuPing($validator);
    }

    public function testPingIsNotNeededWhenMtuTestIsDisabled(): void
    {
        config(['librenms.binaries.ping' => '/nonexistent/ping']);
        LibrenmsConfig::set('mtu_options.bytes', null);

        $validator = Mockery::mock(Validator::class);
        $validator->shouldNotReceive('fail');

        (new Programs)->checkMtuPing($validator);
    }
}
