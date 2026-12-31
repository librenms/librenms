<?php

/**
 * CheckDeprecatedScripts.php
 *
 * Find cron jobs and systemd units that run deprecated scripts, the scripts will be removed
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

use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;

class CheckDeprecatedScripts implements Validation
{
    /** @var array<string, array{string, string}> deprecated script => [its usage, the command that replaces it] */
    public const array SCRIPTS = [
        'poller.php' => ['poller.php -h <devices>', 'lnms device:poll <devices>'],
        'discovery.php' => ['discovery.php -h <devices>', 'lnms device:discover <devices>'],
        'delhost.php' => ['delhost.php <device>', 'lnms device:remove <device>'],
        'renamehost.php' => ['renamehost.php <device> <new hostname>', 'lnms device:rename <device> <new hostname>'],
        'snmp-scan.py' => ['snmp-scan.py', 'lnms scan:network'],
        'gen_smokeping.php' => ['gen_smokeping.php', 'lnms smokeping:generate --targets --no-header --no-dns --single-process --compat'],
        'github-apply' => ['github-apply', 'lnms patch:apply'],
        'github-remove' => ['github-remove', 'lnms patch:remove'],
    ];

    /** @var string[] */
    private readonly array $files;
    /** @var array{items: string[], fixes: string[]}|null */
    private ?array $found = null;

    /**
     * @param  string[]|null  $files  files to search, defaults to the cron and systemd files
     */
    public function __construct(?array $files = null)
    {
        $this->files = $files ?? [
            '/etc/crontab',
            ...(glob('/etc/cron.d/*') ?: []),
            ...(glob('/var/spool/cron/*') ?: []),
            ...(glob('/var/spool/cron/crontabs/*') ?: []),
            ...(glob('/etc/systemd/system/*.service') ?: []),
        ];
    }

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        $found = $this->find();

        return ValidationResult::warn(trans('validation.validations.configuration.CheckDeprecatedScripts.warn'))
            ->setFix($found['fixes'])
            ->setList(trans('validation.validations.configuration.CheckDeprecatedScripts.list'), $found['items']);
    }

    /**
     * @inheritDoc
     */
    public function enabled(): bool
    {
        return ! empty($this->find()['items']);
    }

    /**
     * @return array{items: string[], fixes: string[]}
     */
    private function find(): array
    {
        if ($this->found !== null) {
            return $this->found;
        }

        $items = [];
        $fixes = [];

        foreach ($this->files as $file) {
            if (! is_file($file) || ! is_readable($file)) {
                continue;
            }

            foreach (file($file, FILE_IGNORE_NEW_LINES) ?: [] as $number => $line) {
                if (preg_match('/^\s*([#;]|$)/', $line)) {
                    continue;
                }

                foreach (self::SCRIPTS as $script => [$usage, $command]) {
                    if (preg_match('/(?<![\w.-])' . preg_quote($script, '/') . '(?![\w.-])/', $line)) {
                        $items[] = "$file:" . ($number + 1) . ': ' . trim($line);
                        $fixes[$script] = trans('validation.validations.configuration.CheckDeprecatedScripts.fix', ['script' => $usage, 'command' => $command]);
                    }
                }
            }
        }

        return $this->found = ['items' => $items, 'fixes' => array_values($fixes)];
    }
}
