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

use Illuminate\Http\Client\ConnectionException;
use LibreNMS\Alert\Transport;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Util\Http;

class Kudosity extends Transport
{
    private const string API_URL = 'https://api.transmitmessage.com/v2/sms';

    /**
     * Send the alert as one SMS per recipient. POST /v2/sms takes a single
     * recipient, so every recipient is tried and failures are reported together.
     * The SMS carries the alert title, like the Clickatell, SignalWire and
     * SMSEagle transports, and falls back to the body when the title is empty.
     *
     * @param  array<string, mixed>  $alert_data
     */
    public function deliverAlert(array $alert_data): bool
    {
        $recipients = [];
        foreach (preg_split('/[,;\r\n]+/', (string) $this->config['kudosity-recipients']) ?: [] as $entry) {
            if (trim($entry) === '') {
                continue;
            }

            $number = (string) preg_replace('/^00/', '', (string) preg_replace('/\D/', '', $entry));
            if (strlen($number) < 7 || strlen($number) > 15) {
                throw new AlertTransportDeliveryException($alert_data, 0, "Invalid recipient number: $entry", $alert_data['msg']);
            }

            $recipients[$number] = $number;
        }

        if ($recipients === []) {
            throw new AlertTransportDeliveryException($alert_data, 0, 'No recipient number configured', $alert_data['msg']);
        }

        $title = trim((string) ($alert_data['title'] ?? ''));
        $message = $title !== '' ? $title : (string) $alert_data['msg'];

        $errors = [];
        $status = 0;
        $data = [];

        foreach ($recipients as $recipient) {
            $data = [
                'recipient' => $recipient,
                'sender' => trim((string) $this->config['kudosity-sender']),
                'message' => $message,
            ];

            try {
                $res = Http::client()
                    ->withHeaders(['x-api-key' => $this->config['kudosity-api-key']])
                    ->acceptJson()
                    ->post(self::API_URL, $data);
            } catch (ConnectionException $connectionException) {
                $errors[] = "$recipient: connection failed: " . $connectionException->getMessage();

                continue;
            }

            if (! $res->successful()) {
                $status = $res->status();
                $error = $res->json('status');
                $errors[] = "$recipient: HTTP $status " . (is_string($error) ? $error : $res->body());
            }
        }

        if ($errors !== []) {
            throw new AlertTransportDeliveryException($alert_data, $status, implode('; ', $errors), $message, $data);
        }

        return true;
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
                    'title' => 'Recipients',
                    'name' => 'kudosity-recipients',
                    'descr' => 'Mobile numbers in international format, one per line or comma separated',
                    'type' => 'textarea',
                ],
            ],
            'validation' => [
                'kudosity-api-key' => 'required|string',
                'kudosity-sender' => 'required|string',
                'kudosity-recipients' => 'required|string',
            ],
        ];
    }
}
