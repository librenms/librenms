<?php

/**
 * CheckDeprecatedTransports.php
 *
 * Find alert transports for services that no longer exist, support for them will be removed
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
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Validations\Configuration;

use App\Models\AlertTransport;
use Illuminate\Database\Eloquent\Collection;
use LibreNMS\DB\Eloquent;
use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;

class CheckDeprecatedTransports implements Validation
{
    /** @var array<string, string> deprecated transport type => why it is deprecated and what to use instead */
    public const array TRANSPORTS = [
        'hipchat' => 'HipChat was shut down by Atlassian in 2019. Use a transport for the chat service that replaced it, such as Slack, Microsoft Teams, Mattermost or Matrix.',
        'linenotify' => 'LINE Notify was shut down by LINE on March 31, 2025. Use the LINE Messaging API transport instead.',
    ];

    /** @var Collection<int, AlertTransport>|null */
    private ?Collection $transports = null;

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        $transports = $this->transports();

        $fixes = $transports->map(fn (AlertTransport $transport): string => $transport->instance()->name() . ': ' . self::TRANSPORTS[$transport->transport_type])
            ->unique()
            ->prepend(trans('validation.validations.configuration.CheckDeprecatedTransports.fix'))
            ->values()
            ->all();

        return ValidationResult::warn(trans('validation.validations.configuration.CheckDeprecatedTransports.warn'))
            ->setFix($fixes)
            ->setList(trans('validation.validations.configuration.CheckDeprecatedTransports.list'), $transports->map(fn (AlertTransport $transport): string => $transport->transport_name . ' (' . $transport->instance()->name() . ')')->all());
    }

    /**
     * @inheritDoc
     */
    public function enabled(): bool
    {
        return Eloquent::isConnected() && $this->transports()->isNotEmpty();
    }

    /**
     * @return Collection<int, AlertTransport>
     */
    private function transports(): Collection
    {
        return $this->transports ??= AlertTransport::query()
            ->whereIn('transport_type', array_keys(self::TRANSPORTS))
            ->orderBy('transport_name')
            ->get();
    }
}
