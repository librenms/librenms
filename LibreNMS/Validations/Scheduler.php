<?php

/**
 * Scheduler.php
 *
 * -Description-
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
 */

namespace LibreNMS\Validations;

use Exception;
use Illuminate\Support\Facades\Cache;
use LibreNMS\Util\Binaries;
use LibreNMS\ValidationResult;
use LibreNMS\Validator;

class Scheduler extends BaseValidation
{
    public function __construct(
        private readonly string $systemd_dir = '/etc/systemd/system',
    ) {
    }

    /**
     * Validate this module.
     * To return ValidationResults, call ok, warn, fail, or result methods on the $validator
     */
    public function validate(Validator $validator): void
    {
        try {
            $scheduler_working = Cache::has('scheduler_working');
        } catch (Exception $exception) {
            $validator->fail(trans('validation.validations.poller.CheckLocking.fail', ['message' => $exception->getMessage()]));

            return;
        }

        if (! $scheduler_working) {
            $commands = $this->generateCommands($validator);
            $validator->result(ValidationResult::fail(trans('validation.validations.scheduler.not_running'))->setFix($commands));

            return;
        }

        if (Cache::get('scheduler_legacy_timer')) {
            $base_dir = rtrim($validator->getBaseDir(), '/');
            $validator->result(
                ValidationResult::warn(trans('validation.validations.scheduler.legacy_timer'))
                    ->setFix($this->generateSystemdCommands($base_dir, remove_legacy_timer: true))
            );
        }
    }

    /**
     * @return list<string>
     */
    private function generateCommands(Validator $validator): array
    {
        $base_dir = rtrim($validator->getBaseDir(), '/');

        if (resolve(Binaries::class)->find('systemctl') !== null) {
            return $this->generateSystemdCommands($base_dir, remove_legacy_timer: $this->hasLegacyTimerFile());
        }

        // non-systemd use cron
        if ($base_dir === '/opt/librenms') {
            return ['sudo cp /opt/librenms/dist/librenms-scheduler.cron /etc/cron.d/'];
        }

        // non-standard install dir
        return ["sudo sh -c 'sed \"s#/opt/librenms#$base_dir#\" $base_dir/dist/librenms-scheduler.cron > /etc/cron.d/librenms-scheduler.cron'"];
    }

    /**
     * @return list<string>
     */
    private function generateSystemdCommands(string $base_dir, bool $remove_legacy_timer): array
    {
        $commands = [];

        if ($remove_legacy_timer) {
            $commands[] = 'sudo systemctl disable --now librenms-scheduler.timer || true';
            $commands[] = 'sudo rm -f /etc/systemd/system/librenms-scheduler.timer';
        }

        if ($base_dir === '/opt/librenms') {
            $commands[] = 'sudo cp /opt/librenms/dist/librenms-scheduler.service /etc/systemd/system/';
        } else {
            $commands[] = "sudo sh -c 'sed \"s#/opt/librenms#$base_dir#\" $base_dir/dist/librenms-scheduler.service > /etc/systemd/system/librenms-scheduler.service'";
        }

        $commands[] = 'sudo systemctl daemon-reload';

        if ($remove_legacy_timer) {
            $commands[] = 'sudo systemctl enable librenms-scheduler.service';
            $commands[] = 'sudo systemctl restart librenms-scheduler.service';
        } else {
            $commands[] = 'sudo systemctl enable --now librenms-scheduler.service';
        }

        return $commands;
    }

    private function hasLegacyTimerFile(): bool
    {
        $timer = $this->systemd_dir . '/librenms-scheduler.timer';

        return @is_file($timer) || @is_link($timer);
    }
}
