<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Models;

use App\Models\Sensor;
use LibreNMS\Enum\Severity;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class HasThresholdsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function relativeClasses(): array
    {
        return [
            'voltage' => ['voltage'],
            'fanspeed' => ['fanspeed'],
            'airflow' => ['airflow'],
            'snr' => ['snr'],
            'frequency' => ['frequency'],
            'pressure' => ['pressure'],
            'cooling' => ['cooling'],
        ];
    }

    #[DataProvider('relativeClasses')]
    public function testSensorDiscoveredAtZeroDoesNotAlertOnceItReads(string $class): void
    {
        $sensor = new Sensor(['sensor_class' => $class, 'sensor_current' => 0]);
        $sensor->guessLimits(true, true);

        $this->assertNull($sensor->sensor_limit);
        $this->assertNull($sensor->sensor_limit_low);
        $this->assertSame(Severity::Ok, $sensor->currentStatus());

        $sensor->sensor_current = 100;
        $this->assertSame(Severity::Ok, $sensor->currentStatus());
    }

    #[DataProvider('relativeClasses')]
    public function testLimitsAreStillGuessedFromNonZeroReading(string $class): void
    {
        $sensor = new Sensor(['sensor_class' => $class, 'sensor_current' => 100]);
        $sensor->guessLimits(true, true);

        $this->assertGreaterThan(100, $sensor->sensor_limit);
        $this->assertLessThan(100, $sensor->sensor_limit_low);
        $this->assertSame(Severity::Ok, $sensor->currentStatus());
    }

    public function testTemperatureLimitsAreStillGuessedAtZero(): void
    {
        $sensor = new Sensor(['sensor_class' => 'temperature', 'sensor_current' => 0]);
        $sensor->guessLimits(true, true);

        $this->assertEquals(20, $sensor->sensor_limit);
        $this->assertEquals(-10, $sensor->sensor_limit_low);
    }
}
