<?php

/**
 * CheckDeprecatedSettings.php
 *
 * Find deprecated settings that are in use, support for them will be removed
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

use App\Facades\LibrenmsConfig;
use App\Models\Config;
use Illuminate\Support\Arr;
use LibreNMS\DB\Eloquent;
use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;

class CheckDeprecatedSettings implements Validation
{
    /** @var array<string, string> deprecated setting => the setting that replaces it */
    public const array RENAMED = [
        'rrdgraph_real_95th' => 'rrdgraph_real_percentile',
        'fping_options.millisec' => 'fping_options.interval',
        'discovery_modules.cisco-vrf' => 'discovery_modules.vrf',
        'discovery_modules.toner' => 'discovery_modules.printer-supplies',
        'poller_modules.toner' => 'poller_modules.printer-supplies',
        'discovery_modules.cisco-sla' => 'discovery_modules.slas',
        'poller_modules.cisco-sla' => 'poller_modules.slas',
        'discovery_modules.cisco-mac-accounting' => 'discovery_modules.mac-accounting',
        'poller_modules.cisco-mac-accounting' => 'poller_modules.mac-accounting',
        'poller_modules.ipSystemStats' => 'poller_modules.ip-system-stats',
        'oxidized.group' => 'oxidized.maps.group',
    ];

    /** @var string[] settings replaced by device_display_default, which was set from them */
    public const array DEVICE_DISPLAY = [
        'force_hostname_to_sysname',
        'force_ip_to_sysname',
    ];

    /** @var string[] settings of the old alerting system, replaced by alert transports */
    public const array OLD_ALERTING = [
        'alerts.email.enable',
        'alerts.email.default',
        'alerts.email.default_only',
    ];

    /** @var array{items: string[], fixes: string[]}|null */
    private ?array $found = null;
    /** @var array<string, mixed>|null settings from config.php */
    private ?array $configPhp = null;

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        $found = $this->find();

        return ValidationResult::warn($this->trans('warn'))
            ->setFix($found['fixes'])
            ->setList($this->trans('list'), $found['items']);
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

        foreach (self::RENAMED as $old => $new) {
            if (LibrenmsConfig::has($old)) {
                $items[] = $old;
                $fixes[] = $this->trans('step_rename', ['old' => $old, 'new' => $new]);
                array_push($fixes, ...$this->indent($this->renameHints($old, $new)));
            }
        }

        foreach (self::DEVICE_DISPLAY as $setting) {
            if (LibrenmsConfig::has($setting)) {
                $items[] = $setting;
                $fixes[] = $this->trans('step_device_display', ['setting' => $setting]);
                array_push($fixes, ...$this->indent($this->removeHints($setting)));
            }
        }

        if (LibrenmsConfig::get('alert.transports.mail') === true) {
            $items[] = 'alert.transports.mail';
            $fixes[] = $this->trans('step_mail');
            $fixes[] = '  ' . $this->trans('step_mail_recipients');
            array_push($fixes, ...$this->indent($this->removeHints('alert.transports.mail')));
        }

        foreach (self::OLD_ALERTING as $setting) {
            if (! empty(LibrenmsConfig::get($setting))) {
                $items[] = $setting;
                $fixes[] = $this->trans('step_old_alerting', ['setting' => $setting]);
                array_push($fixes, ...$this->indent($this->removeHints($setting)));
            }
        }

        return $this->found = ['items' => $items, 'fixes' => $fixes];
    }

    /**
     * @return string[]
     */
    private function renameHints(string $old, string $new): array
    {
        $hints = ["lnms config:set $new " . escapeshellarg((string) json_encode($this->replacementValue($old), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];

        // config.php overrides the database
        if (Arr::has($this->configPhp(), $new)) {
            $hints[] = $this->trans('remove_config_php', ['setting' => $this->configPhpKey($new)]);
        }

        return [...$hints, ...$this->removeHints($old)];
    }

    private function replacementValue(string $old): mixed
    {
        $value = LibrenmsConfig::get($old);

        if ($old !== 'oxidized.group' || ! is_array($value)) {
            return $value;
        }

        // the old format used sysname and group, which oxidized.maps does not accept
        $maps = [];
        foreach ($value as $field => $entries) {
            $maps[$field === 'sysname' ? 'sysName' : $field] = array_map(
                fn (array $entry): array => isset($entry['group']) ? [...Arr::except($entry, 'group'), 'value' => $entry['value'] ?? $entry['group']] : $entry,
                $entries,
            );
        }

        return $maps;
    }

    /**
     * The setting may be in the database, config.php or both, config.php overrides the database
     *
     * @return string[]
     */
    private function removeHints(string $setting): array
    {
        $hints = [];

        if ($this->inDatabase($setting)) {
            $hints[] = "lnms config:set $setting";
        }

        if (empty($hints) || Arr::has($this->configPhp(), $setting)) {
            $hints[] = $this->trans('remove_config_php', ['setting' => $this->configPhpKey($setting)]);
        }

        return $hints;
    }

    /**
     * @param  string[]  $hints
     * @return string[]
     */
    private function indent(array $hints): array
    {
        return array_map(fn (string $hint): string => "  $hint", $hints);
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function trans(string $key, array $replace = []): string
    {
        return trans("validation.validations.configuration.CheckDeprecatedSettings.$key", $replace);
    }

    private function inDatabase(string $setting): bool
    {
        return Eloquent::isConnected() && Config::query()->where('config_name', $setting)->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function configPhp(): array
    {
        if ($this->configPhp === null) {
            $config = [];
            $file = base_path('config.php');
            if (is_file($file)) {
                @include $file;
            }
            $this->configPhp = $config;
        }

        return $this->configPhp;
    }

    private function configPhpKey(string $setting): string
    {
        return '$config' . implode('', array_map(fn (string $part): string => "['$part']", explode('.', $setting)));
    }
}
