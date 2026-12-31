<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Validations;

use LibreNMS\Alert\Transport\Mail;
use LibreNMS\Tests\Mocks\CapturingAlertTransport;
use LibreNMS\Tests\Mocks\CapturingLegacyAlertTransport;
use LibreNMS\Tests\TestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Configuration\CheckLegacyTransports;

final class LegacyTransportsTest extends TestCase
{
    public function testDisabledForTheShippedTransports(): void
    {
        $this->assertFalse(new CheckLegacyTransports()->enabled());
    }

    public function testWarnsWithTheLegacyTransports(): void
    {
        $check = new CheckLegacyTransports([Mail::class, CapturingLegacyAlertTransport::class, CapturingAlertTransport::class]);
        $this->assertTrue($check->enabled());

        $result = $check->validate();
        $this->assertSame(ValidationResult::WARNING, $result->getStatus());
        $this->assertSame([CapturingLegacyAlertTransport::class], $result->getList());
    }
}
