<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Validations;

use App\Models\AlertTransport;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use LibreNMS\Tests\DBTestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Configuration\CheckDeprecatedTransports;

final class DeprecatedTransportsTest extends DBTestCase
{
    use DatabaseTransactions;

    public function testDisabledWithoutDeprecatedTransports(): void
    {
        AlertTransport::factory()->create(['transport_type' => 'kayako']);
        AlertTransport::factory()->create(['transport_type' => 'linemessagingapi']);

        $this->assertFalse(new CheckDeprecatedTransports()->enabled());
    }

    public function testWarnsWithTheDeprecatedTransports(): void
    {
        AlertTransport::factory()->create(['transport_type' => 'mail']);
        AlertTransport::factory()->create(['transport_name' => 'Ops room', 'transport_type' => 'hipchat']);
        AlertTransport::factory()->create(['transport_name' => 'NOC line', 'transport_type' => 'linenotify']);
        AlertTransport::factory()->create(['transport_name' => 'On call line', 'transport_type' => 'linenotify']);

        $check = new CheckDeprecatedTransports();
        $this->assertTrue($check->enabled());

        $result = $check->validate();
        $this->assertSame(ValidationResult::WARNING, $result->getStatus());
        $this->assertSame(['NOC line (LINE Notify)', 'On call line (LINE Notify)', 'Ops room (HipChat)'], $result->getList());

        $fix = $result->getFix();
        $this->assertIsArray($fix);
        $this->assertCount(3, $fix); // the fix for each transport type is listed once
        $this->assertStringContainsString('LINE Messaging API', (string) $fix[1]);
        $this->assertStringStartsWith('HipChat: ', $fix[2]);
    }
}
