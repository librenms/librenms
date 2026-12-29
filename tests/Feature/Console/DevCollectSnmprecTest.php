<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Console;

use App\Console\Commands\DevCollectSnmprec;
use App\Console\DynamicInputOption;
use App\Events\SnmpQueryExecuted;
use App\Models\Device;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Data\Source\Snmp\SnmpResponse;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Tests\TestCase;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;

final class DevCollectSnmprecTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * -OQ output has no types: only the empty sysName of the first response can be converted
     */
    public function testUntypedValuesAreUnparsed(): void
    {
        $command = $this->app->make(DevCollectSnmprec::class);
        $hasUnparsedValues = new \ReflectionMethod($command, 'hasUnparsedValues');

        $this->assertTrue($hasUnparsedValues->invoke($command, new SnmpResponse([
            '.1.3.6.1.2.1.1.2.0' => '.1.3.6.1.4.1.8691.10.1240',
            '.1.3.6.1.2.1.1.1.0' => 'E1240',
            '.1.3.6.1.2.1.1.5.0' => '',
        ])));

        $this->assertFalse($hasUnparsedValues->invoke($command, new SnmpResponse([
            '.1.3.6.1.2.1.1.1.0' => 'STRING: E1240',
            '.1.3.6.1.2.1.1.4.0' => 'No Such Object available on this agent at this OID',
        ])));
    }

    /**
     * @param  array<int, array<int, string>>  $expected
     */
    #[DataProvider('requeries')]
    public function testUntypedResponsesAreRequeried(SnmpResponse $requery, array $expected): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('device', 'context', 'mibDir')->andReturnSelf();
        $query->shouldReceive('options')->once()->with(Mockery::contains('-OUneb'))->andReturnSelf();
        $query->shouldReceive('get')->once()->with('SNMPv2-MIB::system')->andReturn($requery);
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $response = new SnmpResponse(['.1.3.6.1.2.1.1.1.0' => 'E1240', '.1.3.6.1.2.1.1.5.0' => '']);
        $config = new \ReflectionClass(SnmpConfig::class)->newInstanceWithoutConstructor();
        $event = new SnmpQueryExecuted('192.0.2.1', 'snmpget', ['SNMPv2-MIB::system'], 0.1, $response, new SnmpQueryOptions, $config, 'test');

        $command = $this->app->make(DevCollectSnmprec::class);
        $captureResponse = new \ReflectionMethod($command, 'captureResponse');

        $this->assertSame($expected, iterator_to_array($captureResponse->invoke($command, new Device, $event), false));
    }

    public function testLinesReadBeforeAFailedRequeryAreKept(): void
    {
        $query = Mockery::mock(SnmpQueryBuilder::class);
        $query->shouldReceive('device', 'options', 'context', 'mibDir')->andReturnSelf();
        $query->shouldReceive('get')->with('SNMPv2-MIB::sysDescr.0')->andReturn(new SnmpResponse(['.1.3.6.1.2.1.1.1.0' => 'STRING: E1240']));
        $query->shouldReceive('get')->with('SNMPv2-MIB::sysName.0')->andThrow(new \RuntimeException('timed out'));
        $this->app->instance(SnmpQueryBuilder::class, $query);

        $response = new SnmpResponse(['.1.3.6.1.2.1.1.1.0' => 'E1240', '.1.3.6.1.2.1.1.5.0' => '']);
        $config = new \ReflectionClass(SnmpConfig::class)->newInstanceWithoutConstructor();
        $event = new SnmpQueryExecuted('192.0.2.1', 'snmpget', ['SNMPv2-MIB::sysDescr.0', 'SNMPv2-MIB::sysName.0'], 0.1, $response, new SnmpQueryOptions, $config, 'test');

        $command = $this->app->make(DevCollectSnmprec::class);
        $lines = [];
        try {
            foreach (new \ReflectionMethod($command, 'captureResponse')->invoke($command, new Device, $event) as $parsed) {
                $lines[] = $parsed;
            }
            $this->fail('The exception of the re-query was lost');
        } catch (\RuntimeException) {
            $this->assertSame([['1.3.6.1.2.1.1.5.0|4|'], ['1.3.6.1.2.1.1.1.0|4|E1240']], $lines);
        }

        $this->assertFalse(new \ReflectionProperty($command, 'isRequerying')->getValue($command));
    }

    /**
     * @return array<string, array{SnmpResponse, array<int, array<int, string>>}>
     */
    public static function requeries(): array
    {
        return [
            'typed values come last, so they win when saving' => [
                new SnmpResponse(['.1.3.6.1.2.1.1.1.0' => 'STRING: E1240', '.1.3.6.1.2.1.1.5.0' => 'STRING: moxa']),
                [['1.3.6.1.2.1.1.5.0|4|'], ['1.3.6.1.2.1.1.1.0|4|E1240', '1.3.6.1.2.1.1.5.0|4|moxa']],
            ],
            'the first response stays when the re-query fails' => [
                new SnmpResponse([], 'Timeout: No Response from 192.0.2.1', 1),
                [['1.3.6.1.2.1.1.5.0|4|']],
            ],
        ];
    }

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
