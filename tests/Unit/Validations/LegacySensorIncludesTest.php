<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Validations;

use Illuminate\Support\Facades\File;
use LibreNMS\Tests\TestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Poller\CheckLegacySensorIncludes;

final class LegacySensorIncludesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/librenms-sensor-includes-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function testDisabledForShippedCodebase(): void
    {
        $message = 'Legacy PHP sensor includes are no longer accepted. Use YAML sensor discovery or the OS class instead: https://docs.librenms.org/Developing/os/Health-Information/';

        $this->assertDirectoryDoesNotExist(base_path('includes/discovery/sensors'), $message);
        $this->assertDirectoryDoesNotExist(base_path('includes/polling/sensors'), $message);
        $this->assertFalse(new CheckLegacySensorIncludes()->enabled(), $message);
    }

    public function testDisabledWithoutIncludes(): void
    {
        $this->assertFalse(new CheckLegacySensorIncludes([$this->dir])->enabled());

        File::ensureDirectoryExists("$this->dir/temperature");
        file_put_contents("$this->dir/temperature/README", '');
        $this->assertFalse(new CheckLegacySensorIncludes([$this->dir])->enabled());
    }

    public function testWarnsWithDiscoveryAndPollingIncludes(): void
    {
        $discoveryDir = "$this->dir/discovery";
        $pollingDir = "$this->dir/polling";
        File::ensureDirectoryExists("$discoveryDir/temperature");
        File::ensureDirectoryExists("$discoveryDir/pre-cache");
        File::ensureDirectoryExists("$pollingDir/state");
        file_put_contents("$discoveryDir/temperature/myos.inc.php", '<?php');
        file_put_contents("$discoveryDir/pre-cache/myos.inc.php", '<?php');
        file_put_contents("$pollingDir/state/myos.inc.php", '<?php');

        $check = new CheckLegacySensorIncludes([$discoveryDir, $pollingDir]);
        $this->assertTrue($check->enabled());

        $result = $check->validate();
        $this->assertSame(ValidationResult::WARNING, $result->getStatus());
        $this->assertSame([
            "$discoveryDir/pre-cache/myos.inc.php",
            "$discoveryDir/temperature/myos.inc.php",
            "$pollingDir/state/myos.inc.php",
        ], $result->getList());
        $this->assertStringContainsString('https://docs.librenms.org/Developing/os/Health-Information/', (string) $result->getFix());
    }
}
