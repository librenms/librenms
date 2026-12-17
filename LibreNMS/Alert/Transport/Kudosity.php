<?php

/**
 * LibreNMS Kudosity alerting transport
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
 * @link        https://www.librenms.org
 *
 * @copyright   2026 Kudosity
 * @license     GPL
 */

namespace LibreNMS\Alert\Transport;

use LibreNMS\Alert\Transport;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Util\Http;

class Kudosity extends Transport
{
    private const string API_URL = 'https://api.transmitmessage.com/v2/sms';

    /**
     * Send the alert as one SMS to the configured mobile number. The SMS
     * carries the alert title, like the Clickatell, SignalWire and SMSEagle
     * transports, and falls back to the body when the title is empty.
     *
     * @param  array<string, mixed>  $alert_data
     */
    public function deliverAlert(array $alert_data): bool
    {
        $entry = trim((string) $this->config['kudosity-to']);
        $recipient = (string) preg_replace('/^(\+|00)/', '', (string) preg_replace('/[\s().-]/', '', $entry));
        if (preg_match('/^\d{7,15}$/', $recipient) !== 1) {
            throw new AlertTransportDeliveryException($alert_data, 0, "Invalid mobile number: $entry", $alert_data['msg']);
        }

        $title = trim((string) ($alert_data['title'] ?? ''));
        $message = $title !== '' ? $title : (string) $alert_data['msg'];

        $data = [
            'recipient' => $recipient,
            'sender' => trim((string) $this->config['kudosity-sender']),
            'message' => $message,
        ];

        $res = Http::client()
            ->withHeaders(['x-api-key' => $this->config['kudosity-api-key']])
            ->acceptJson()
            ->post(self::API_URL, $data);

        if ($res->successful()) {
            return true;
        }

        $error = $res->json('status');

        throw new AlertTransportDeliveryException($alert_data, $res->status(), is_string($error) ? $error : $res->body(), $message, $data);
    }

    /**
     * @return array<string, mixed>
     */
    public static function configTemplate(): array
    {
        return [
            'config' => [
                [
                    'title' => 'API Key',
                    'name' => 'kudosity-api-key',
                    'descr' => 'Kudosity V2 API key',
                    'type' => 'password',
                ],
                [
                    'title' => 'Sender',
                    'name' => 'kudosity-sender',
                    'descr' => 'Virtual number or sender ID on your Kudosity account',
                    'type' => 'text',
                ],
                [
                    'title' => 'Mobile Number',
                    'name' => 'kudosity-to',
                    'descr' => 'Mobile number to SMS, in international format',
                    'type' => 'text',
                ],
            ],
            'validation' => [
                'kudosity-api-key' => 'required|string',
                'kudosity-sender' => 'required|string',
                'kudosity-to' => 'required|string',
            ],
        ];
    }
}
