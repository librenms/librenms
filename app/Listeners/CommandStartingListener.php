<?php

/**
 * CommandStartingListener.php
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
 *
 * @copyright  2025 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Listeners;

use App\Exceptions\RunningAsIncorrectUserException;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Log;
use LibreNMS\Util\Debug;
use LibreNMS\Util\SystemUser;
use Symfony\Component\Console\Output\OutputInterface;

class CommandStartingListener
{
    /**
     * @var string[]
     */
    private array $skip_user_check = [
        'list:bash-completion',
    ];

    /**
     * queue workers print their own job status, job logs go to the log file unless -v is given
     *
     * @var string[]
     */
    private array $skip_stdout_log = [
        'queue:work',
        'queue:listen',
        'scan', // draws a live view, it shows logs with -v
        'scan:network',
        'horizon',
        'horizon:supervisor',
        'horizon:work',
    ];

    /**
     * @throws RunningAsIncorrectUserException
     */
    public function handle(CommandStarting $event): void
    {
        $this->configureOutput($event);
        $this->checkRunningUser($event);
    }

    private function configureOutput(CommandStarting $event): void
    {
        $verbosity = $event->output->getVerbosity();

        if ($verbosity === OutputInterface::VERBOSITY_QUIET) {
            Debug::setCliQuietOutput();

            return;
        }

        if (! in_array($event->command, $this->skip_stdout_log) || $verbosity >= OutputInterface::VERBOSITY_VERBOSE) {
            $this->ensureChannelWithStdout();
        }

        if ($verbosity >= OutputInterface::VERBOSITY_VERY_VERBOSE) {
            Debug::set();
            if ($verbosity >= OutputInterface::VERBOSITY_DEBUG) {
                Debug::setVerbose();
            }
        }
    }

    private function checkRunningUser(CommandStarting $event): void
    {
        // Check that we don't run this as the wrong user and break the install
        if (in_array($event->command, $this->skip_user_check)) {
            return;
        }

        if (! function_exists('posix_getpwuid') || ! function_exists('posix_geteuid')) {
            return;
        }

        $executable = basename((string) ($_SERVER['argv'][0] ?? $_SERVER['SCRIPT_FILENAME'] ?? 'this'));

        if (SystemUser::isRoot()) {
            throw new RunningAsIncorrectUserException("Error: $executable must not run as root.");
        }

        $librenms_user = config('librenms.user');
        if ($librenms_user !== SystemUser::name()) {
            throw new RunningAsIncorrectUserException("Error: $executable must be run as the user $librenms_user.");
        }
    }

    private function ensureChannelWithStdout(): void
    {
        $defaultChannel = config('logging.default');
        $channelConfig = config("logging.channels.$defaultChannel");

        $channels = $channelConfig['channels'] ?? [$defaultChannel];

        if (in_array('stdout', $channels, true)) {
            return; // Already has stdout
        }

        $channels[] = 'stdout';
        config(["logging.channels.{$defaultChannel}_with_stdout" => [
            'driver' => 'stack',
            'channels' => $channels,
            'ignore_exceptions' => $channelConfig['ignore_exceptions'] ?? false,
        ]]);
        Log::setDefaultDriver("{$defaultChannel}_with_stdout");
    }
}
