<?php

declare(strict_types=1);

/**
 * RunAlertRulesAction.php
 *
 * Check alert rules for status changes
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
 * @link       http://librenms.org
 *
 * @copyright  2021 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Actions\Alerts;

use App\Models\Device;
use Illuminate\Support\Facades\Log;
use LibreNMS\Alert\AlertRules;

readonly class RunAlertRulesAction
{
    private AlertRules $rules;

    public function __construct(private Device $device, ?AlertRules $rules = null)
    {
        $this->rules = $rules ?? new AlertRules($device);
    }

    public function execute(): void
    {
        // TODO inline logic
        include_once base_path('includes/common.php');
        include_once base_path('includes/dbFacile.php');

        Log::debug("Running alert rules for {$this->device->hostname} ({$this->device->device_id})");

        $this->rules->run();
    }
}
