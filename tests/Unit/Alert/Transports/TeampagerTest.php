<?php

declare(strict_types=1);

/**
 * TeampagerTest.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 TeamPager
 */

namespace LibreNMS\Tests\Unit\Alert\Transports;

use App\Models\AlertTransport;
use App\Models\Device;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\Transport;
use LibreNMS\Enum\AlertState;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Tests\TestCase;

final class TeampagerTest extends TestCase
{
    private const string URL = 'https://hooks.teampager.io/webhooks/test-org?scheduleId=test-board';

    public function testAlertDelivery(): void
    {
        Http::fake([
            'hooks.teampager.io/*' => Http::response(['accepted' => true, 'deliveryId' => 'test-delivery'], 202),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        $this->transport()->deliverAlert(AlertData::testData($mock_device));

        Http::assertSent(fn (Request $request): bool => $request->url() === self::URL
            && $request->method() === 'POST'
            && $request->header('X-Webhook-Key') === ['test-secret']
            && $request->data() === [
                'summary' => 'Testing transport from LibreNMS',
                'message' => 'This is a test alert',
                'dedupKey' => 'librenms-000',
                'status' => 'firing',
            ]);
    }

    public function testRecoveredDelivery(): void
    {
        Http::fake([
            'hooks.teampager.io/*' => Http::response(['accepted' => true, 'action' => 'resolve'], 202),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();
        $alert_data = AlertData::testData($mock_device);
        $alert_data['state'] = AlertState::RECOVERED;

        $this->transport()->deliverAlert($alert_data);

        Http::assertSent(fn (Request $request): bool => $request->data()['status'] === 'resolved'
            && $request->data()['dedupKey'] === 'librenms-000');
    }

    public function testAcknowledgedIsNotSent(): void
    {
        Http::fake();

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();
        $alert_data = AlertData::testData($mock_device);
        $alert_data['state'] = AlertState::ACKNOWLEDGED;

        $this->assertTrue($this->transport()->deliverAlert($alert_data));

        Http::assertNothingSent();
    }

    public function testWrongSecret(): void
    {
        Http::fake([
            'hooks.teampager.io/*' => Http::response(['error' => 'unauthorized'], 401),
        ]);

        $this->expectException(AlertTransportDeliveryException::class);
        $this->expectExceptionMessage('unauthorized');

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        $this->transport()->deliverAlert(AlertData::testData($mock_device));
    }

    private function transport(): Transport\Teampager
    {
        return new Transport\Teampager(new AlertTransport([
            'transport_config' => [
                'teampager-url' => self::URL,
                'teampager-secret' => 'test-secret',
            ],
        ]));
    }
}
