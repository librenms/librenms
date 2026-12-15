<?php

declare(strict_types=1);

/**
 * KudosityTest.php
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
 * @copyright  2026 Kudosity
 */

namespace LibreNMS\Tests\Unit\Alert\Transports;

use App\Models\AlertTransport;
use App\Models\Device;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\Transport;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Tests\TestCase;

final class KudosityTest extends TestCase
{
    public function testAlertDelivery(): void
    {
        Http::fake([
            'api.transmitmessage.com/*' => Http::response(['id' => 'test-message-id'], 201),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        $this->transport('61400000001')->deliverAlert(AlertData::testData($mock_device));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://api.transmitmessage.com/v2/sms'
            && $request->method() === 'POST'
            && $request->header('x-api-key') === ['test-api-key']
            && $request->data() === [
                'recipient' => '61400000001',
                'sender' => '61400000000',
                'message' => 'Testing transport from LibreNMS',
            ]);
    }

    public function testRecipientsAreNormalised(): void
    {
        Http::fake([
            'api.transmitmessage.com/*' => Http::response(['id' => 'test-message-id'], 201),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        $this->transport("+61 400 000 001\r\n0061400000002, 61400000001")->deliverAlert(AlertData::testData($mock_device));

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request['recipient'] === '61400000001');
        Http::assertSent(fn (Request $request): bool => $request['recipient'] === '61400000002');
    }

    public function testInvalidRecipient(): void
    {
        Http::fake();

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        try {
            $this->transport("61400000001\nnot-a-number")->deliverAlert(AlertData::testData($mock_device));
            $this->fail('Expected AlertTransportDeliveryException');
        } catch (AlertTransportDeliveryException $alertTransportDeliveryException) {
            $this->assertStringContainsString('not-a-number', $alertTransportDeliveryException->getMessage());
        }

        Http::assertNothingSent();
    }

    public function testApiErrorDelivery(): void
    {
        Http::fake([
            'api.transmitmessage.com/*' => Http::response(['status' => 'Unauthorized'], 401),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        $this->expectException(AlertTransportDeliveryException::class);
        $this->expectExceptionCode(401);
        $this->expectExceptionMessageIsOrContains('Unauthorized');

        $this->transport('61400000001')->deliverAlert(AlertData::testData($mock_device));
    }

    public function testPartialFailureStillSendsToEveryRecipient(): void
    {
        Http::fake([
            'api.transmitmessage.com/*' => Http::sequence()
                ->push(['status' => 'Invalid recipient'], 400)
                ->push(['id' => 'test-message-id'], 201),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        try {
            $this->transport("61400000001\n61400000002")->deliverAlert(AlertData::testData($mock_device));
            $this->fail('Expected AlertTransportDeliveryException');
        } catch (AlertTransportDeliveryException $alertTransportDeliveryException) {
            $this->assertStringContainsString('61400000001: HTTP 400 Invalid recipient', $alertTransportDeliveryException->getMessage());
            $this->assertStringNotContainsString('61400000002', $alertTransportDeliveryException->getMessage());
        }

        Http::assertSentCount(2);
    }

    public function testConnectionFailureStillSendsToEveryRecipient(): void
    {
        Http::fake([
            'api.transmitmessage.com/*' => Http::sequence()
                ->pushFailedConnection('Connection timed out')
                ->push(['id' => 'test-message-id'], 201),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();

        try {
            $this->transport("61400000001\n61400000002")->deliverAlert(AlertData::testData($mock_device));
            $this->fail('Expected AlertTransportDeliveryException');
        } catch (AlertTransportDeliveryException $alertTransportDeliveryException) {
            $this->assertStringContainsString('61400000001: connection failed', $alertTransportDeliveryException->getMessage());
            $this->assertStringNotContainsString('61400000002', $alertTransportDeliveryException->getMessage());
        }

        Http::assertSent(fn (Request $request): bool => $request['recipient'] === '61400000002');
    }

    public function testFallsBackToMessageWhenTitleIsEmpty(): void
    {
        Http::fake([
            'api.transmitmessage.com/*' => Http::response(['id' => 'test-message-id'], 201),
        ]);

        /** @var Device $mock_device */
        $mock_device = Device::factory()->make();
        $alert_data = AlertData::testData($mock_device);
        $alert_data['title'] = '';

        $this->transport('61400000001')->deliverAlert($alert_data);

        Http::assertSent(fn (Request $request): bool => $request['message'] === 'This is a test alert');
    }

    private function transport(string $recipients): Transport\Kudosity
    {
        return new Transport\Kudosity(new AlertTransport([
            'transport_config' => [
                'kudosity-api-key' => 'test-api-key',
                'kudosity-sender' => '61400000000',
                'kudosity-recipients' => $recipients,
            ],
        ]));
    }
}
