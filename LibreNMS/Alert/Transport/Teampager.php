<?php

/**
 * LibreNMS TeamPager alerting transport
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
 * @copyright   2026 TeamPager
 * @license     GPL
 */

namespace LibreNMS\Alert\Transport;

use LibreNMS\Alert\AlertData;
use LibreNMS\Alert\Transport;
use LibreNMS\Enum\AlertState;
use LibreNMS\Exceptions\AlertTransportDeliveryException;
use LibreNMS\Interfaces\Alert\AlertTransport;
use LibreNMS\Util\Http;

class Teampager extends Transport implements AlertTransport
{
    protected string $name = 'TeamPager';

    public function deliver(AlertData $alert_data): bool
    {
        // TeamPager has no acknowledgement from the source; the page is acknowledged in TeamPager
        if ($alert_data->state == AlertState::ACKNOWLEDGED) {
            return true;
        }

        $data = [
            'summary' => $alert_data->title,
            'message' => $alert_data->msg,
            'dedupKey' => 'librenms-' . $alert_data->alert_id,
            'status' => $alert_data->state == AlertState::RECOVERED ? 'resolved' : 'firing',
        ];

        $res = Http::client()
            ->withHeaders(['X-Webhook-Key' => $this->config['teampager-secret']])
            ->acceptJson()
            ->post($this->config['teampager-url'], $data);

        if ($res->successful()) {
            return true;
        }

        $error = $res->json('error');

        throw new AlertTransportDeliveryException(
            $alert_data,
            $res->status(),
            is_string($error) ? $error : $res->body(),
            $alert_data->msg,
            $data
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function configTemplate(): array
    {
        return [
            'config' => [
                [
                    'title' => 'Webhook URL',
                    'name' => 'teampager-url',
                    'descr' => 'Webhook URL from TeamPager, Organization > Integrations',
                    'type' => 'text',
                ],
                [
                    'title' => 'Webhook Secret',
                    'name' => 'teampager-secret',
                    'descr' => 'TeamPager webhook secret',
                    'type' => 'password',
                ],
            ],
            'validation' => [
                'teampager-url' => 'required|url',
                'teampager-secret' => 'required|string',
            ],
        ];
    }
}
