<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Console;

use App\Console\Commands\DevCollectSnmprec;
use App\Console\DynamicInputOption;
use App\Models\Device;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Tests\TestCase;

final class DevCollectSnmprecTest extends TestCase
{
    use DatabaseTransactions;

    public function testHelpOutput(): void
    {
        $this->artisan('dev:collect-snmprec', ['--help' => true])
            ->assertExitCode(0);
    }

    public function testDeviceRequiredWithoutInteraction(): void
    {
        $this->artisan('dev:collect-snmprec', ['--model' => 'test', '--no-interaction' => true])
            ->expectsOutput('Specify the device, for example lnms dev:collect-snmprec 42.')
            ->assertExitCode(1);
    }

    public function testAsksForDevice(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);

        $this->artisan('dev:collect-snmprec', ['--model' => 'test'])
            ->expectsQuestion('Which device do you want to collect data from?', (string) $device->device_id)
            ->expectsOutput('The device is detected as generic. Add detection for its OS first, then collect the test data. To get a full walk to work from, use --full --output=<file>.')
            ->assertExitCode(1);
    }

    public function testMissingDevice(): void
    {
        $this->artisan('dev:collect-snmprec', ['device' => 'non_existent_device_99999', '--model' => 'test'])
            ->expectsOutput("Device 'non_existent_device_99999' not found.")
            ->assertExitCode(1);
    }

    public function testMissingModelOption(): void
    {
        $device = Device::factory()->create();

        $this->artisan('dev:collect-snmprec', ['device' => (string) $device->device_id, '--no-interaction' => true])
            ->expectsOutput('Specify the device model, for example -M wrt54g.')
            ->assertExitCode(1);
    }

    public function testInvalidModelWithUnderscore(): void
    {
        $device = Device::factory()->create();

        $this->artisan('dev:collect-snmprec', ['device' => (string) $device->device_id, '--model' => 'invalid_model'])
            ->expectsOutput('Model name can only contain letters, numbers, dots (.), plus (+), and dashes (-).')
            ->assertExitCode(1);
    }

    public function testInvalidModelCharacters(): void
    {
        $this->artisan('dev:collect-snmprec', ['device' => 'unused', '--model' => '../foo'])
            ->expectsOutput('Model name can only contain letters, numbers, dots (.), plus (+), and dashes (-).')
            ->assertExitCode(1);
    }

    public function testInvalidModule(): void
    {
        $this->artisan('dev:collect-snmprec', ['device' => 'unused', '--model' => 'test', '--modules' => 'nope'])
            ->expectsOutput('Invalid module name: nope')
            ->assertExitCode(1);
    }

    public function testGenericDeviceIsRejected(): void
    {
        $device = Device::factory()->create(['os' => 'generic']);

        $this->artisan('dev:collect-snmprec', ['device' => (string) $device->device_id, '--model' => 'wrt54g'])
            ->expectsOutput('The device is detected as generic. Add detection for its OS first, then collect the test data. To get a full walk to work from, use --full --output=<file>.')
            ->assertExitCode(1);
    }

    public function testFullWalkRequiresOutput(): void
    {
        $this->artisan('dev:collect-snmprec', ['device' => 'unused', '--full' => true])
            ->expectsOutput('--full requires --output, because a full walk is not saved as a test fixture.')
            ->assertExitCode(1);
    }

    public function testFullWalkRejectsModules(): void
    {
        $this->artisan('dev:collect-snmprec', [
            'device' => 'unused',
            '--model' => 'test',
            '--full' => true,
            '--modules' => 'ports',
        ])->expectsOutput('--full and --modules cannot be used together because a full walk does not run modules.')
            ->assertExitCode(1);
    }

    public function testWrappedHexStringsAreJoined(): void
    {
        $command = $this->app->make(DevCollectSnmprec::class);
        $convert = new \ReflectionMethod($command, 'convertSnmpToSnmprec');

        // net-snmp wraps a Hex-STRING every 16 bytes
        $this->assertSame([
            '1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.8.0|4x|630104000000011101040000021F410104000025803101040000000132FF',
            '1.3.6.1.2.1.1.5.0|4|printer',
        ], $convert->invoke($command, new SnmpResponse([
            '.1.3.6.1.4.1.2435.2.3.9.4.2.1.5.5.8.0' => "Hex-STRING: 63 01 04 00 00 00 01 11 01 04 00 00 02 1F 41 01 \n04 00 00 25 80 31 01 04 00 00 00 01 32 FF ",
            '.1.3.6.1.2.1.1.5.0' => 'STRING: "printer"',
        ])));
    }

    public function testStringsPrintedInHex(): void
    {
        $command = $this->app->make(DevCollectSnmprec::class);
        $convert = new \ReflectionMethod($command, 'convertSnmpToSnmprec');
        $hex = fn (string $text): string => strtoupper(bin2hex($text));

        // with -Ox every string is a Hex-STRING: plain text is saved as text, anything else stays hex
        $this->assertSame([
            '1.3.6.1.4.1.2435.2.4.3.99.3.1.2.1.2.1|4x|' . $hex("IN TRAY [2 TABLES]\r\n"),
            '1.3.6.1.2.1.1.1.0|4x|' . $hex("first\n.1.3.6.1.2.1.1.9.0 = INTEGER: 7\nlast"),
            '1.3.6.1.2.1.1.4.0|4|say "hi" \\ there',
            '1.3.6.1.2.1.1.5.0|4|  printer',
            '1.3.6.1.2.1.1.6.0|4x|' . $hex('trailing '),
            '1.3.6.1.2.1.1.7.0|4x|' . $hex("tab\there"),
            '1.3.6.1.2.1.1.8.0|4x|' . $hex('Tóner'),
            '1.3.6.1.2.1.1.9.0|4|',
        ], $convert->invoke($command, new SnmpResponse([
            '.1.3.6.1.4.1.2435.2.4.3.99.3.1.2.1.2.1' => "Hex-STRING: 49 4E 20 54 52 41 59 20 5B 32 20 54 41 42 4C 45 \n53 5D 0D 0A ",
            '.1.3.6.1.2.1.1.1.0' => "Hex-STRING: 66 69 72 73 74 0A 2E 31 2E 33 2E 36 2E 31 2E 32 \n2E 31 2E 31 2E 39 2E 30 20 3D 20 49 4E 54 45 47 \n45 52 3A 20 37 0A 6C 61 73 74 ",
            '.1.3.6.1.2.1.1.4.0' => 'Hex-STRING: 73 61 79 20 22 68 69 22 20 5C 20 74 68 65 72 65 ',
            '.1.3.6.1.2.1.1.5.0' => 'Hex-STRING: 20 20 70 72 69 6E 74 65 72 ',
            '.1.3.6.1.2.1.1.6.0' => 'Hex-STRING: 74 72 61 69 6C 69 6E 67 20 ',
            '.1.3.6.1.2.1.1.7.0' => 'Hex-STRING: 74 61 62 09 68 65 72 65 ',
            '.1.3.6.1.2.1.1.8.0' => 'Hex-STRING: 54 C3 B3 6E 65 72 ',
            '.1.3.6.1.2.1.1.9.0' => '""',
        ])));

        // a string printed as text over several lines gives nothing, so the response is re-queried in hex
        $this->assertSame([], $convert->invoke($command, new SnmpResponse([
            '.1.3.6.1.2.1.1.1.0' => "STRING: \"first\nsecond\"",
            '.1.3.6.1.2.1.1.5.0' => 'STRING: "printer"',
        ])));

        // with a display hint there are no quotes: a line break at the end of the string leaves an empty line
        $this->assertSame([], $convert->invoke($command, new SnmpResponse([
            '.1.3.6.1.2.1.1.1.0' => "STRING: IN TRAY [2 TABLES]\r\n",
            '.1.3.6.1.2.1.1.5.0' => 'STRING: printer',
        ])));
        $this->assertSame([], $convert->invoke($command, new SnmpResponse([
            '.1.3.6.1.2.1.1.5.0' => 'STRING: printer',
            '.1.3.6.1.2.1.1.1.0' => "STRING: IN TRAY [2 TABLES]\r\n",
        ])));
    }

    public function testCompletion(): void
    {
        $device = Device::factory()->create([
            'hostname' => 'router.example.com',
        ]);

        $cmd = new DevCollectSnmprec;

        $completionsByHost = $cmd->completeArgument('device', 'router.');
        $this->assertContains('router.example.com', $completionsByHost);

        $completionsById = $cmd->completeArgument('device', (string) $device->device_id);
        $this->assertContains('router.example.com', $completionsById);

        $modulesOption = $cmd->getDefinition()->getOption('modules');
        $this->assertInstanceOf(DynamicInputOption::class, $modulesOption);
        $moduleCompletions = $cmd->completeOptionValue($modulesOption, 'ports,sen');
        $this->assertContains('ports,sensors', $moduleCompletions);

        $modelOption = $cmd->getDefinition()->getOption('model');
        $this->assertInstanceOf(DynamicInputOption::class, $modelOption);
        $modelCompletions = $cmd->completeOptionValue($modelOption, 'wi');
        $this->assertContains('wifi', $modelCompletions);
    }
}
