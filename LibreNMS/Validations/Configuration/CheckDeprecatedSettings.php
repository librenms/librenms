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
use Throwable;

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

    /** @var array<string, string> legacy port settings already migrated to ports.* in the database */
    public const array LEGACY_PORTS = [
        'bad_if' => 'ports.exclude.ifDescr',
        'bad_if_regexp' => 'ports.exclude.ifDescr',
        'bad_ifname_regexp' => 'ports.exclude.ifName',
        'bad_ifalias_regexp' => 'ports.exclude.ifAlias',
        'bad_iftype' => 'ports.exclude.ifType',
        'bad_ifoperstatus' => 'ports.exclude.ifOperStatus',
        'good_if' => 'ports.include.ifDescr',
        'empty_ifdescr' => 'ports.exclude.empty_ifDescr',
        'ignore_unmapable_port' => 'ports.exclude.unmappable',
        'default_port_group' => 'ports.default_group',
        'port_descr_parser' => 'ports.description_parser',
        'rewrite_if' => 'ports.label.rewrite',
        'rewrite_if_regexp' => 'ports.label.rewrite_regexp',
        'polling.selected_ports' => 'ports.selected_polling',
        'rrdtool_tune' => 'ports.rrd_tune',
    ];

    /** @var array<string, string> legacy per-OS port settings already migrated to os.<os>.ports.* */
    public const array LEGACY_OS_PORTS = [
        'bad_if' => 'ports.exclude.ifDescr',
        'bad_if_regexp' => 'ports.exclude.ifDescr',
        'bad_ifname_regexp' => 'ports.exclude.ifName',
        'bad_ifalias_regexp' => 'ports.exclude.ifAlias',
        'bad_iftype' => 'ports.exclude.ifType',
        'bad_ifoperstatus' => 'ports.exclude.ifOperStatus',
        'good_if' => 'ports.include.ifDescr',
        'empty_ifdescr' => 'ports.exclude.empty_ifDescr',
        'ignore_unmapable_port' => 'ports.exclude.unmappable',
        'bad_ifXEntry' => 'ports.ifXTable.broken_hardware',
        'polling.selected_ports' => 'ports.selected_polling',
        'ifname' => 'ports.label.source',
        'ifalias' => 'ports.label.source',
        'ifindex' => 'ports.label.source',
    ];

    /** @var string[] settings of the old alerting system, replaced by alert transports */
    public const array OLD_ALERTING = [
        'alert.transports.mail',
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

        foreach (self::LEGACY_PORTS as $old => $new) {
            if (LibrenmsConfig::has($old)) {
                $items[] = $old;
                $fixes[] = $this->trans('step_ports', ['old' => $old, 'new' => $new]);
                array_push($fixes, ...$this->indent($this->removeHints($old)));
            }
        }

        foreach ((array) LibrenmsConfig::get('os', []) as $os => $osConfig) {
            if (! is_array($osConfig)) {
                continue;
            }
            foreach (self::LEGACY_OS_PORTS as $old => $new) {
                $setting = "os.$os.$old";
                if (Arr::has($osConfig, $old) && (Arr::has($this->configPhp(), $setting) || $this->inDatabase($setting))) {
                    $items[] = $setting;
                    $fixes[] = $this->trans('step_ports', ['old' => $setting, 'new' => "os.$os.$new"]);
                    array_push($fixes, ...$this->indent($this->removeHints($setting)));
                }
            }
        }

        $oldAlerting = array_values(array_filter(self::OLD_ALERTING, fn (string $setting): bool => ! empty(LibrenmsConfig::get($setting))));
        if (! empty($oldAlerting)) {
            array_push($items, ...$oldAlerting);
            array_push($fixes, ...$this->oldAlertingHints($oldAlerting));
        }

        return $this->found = ['items' => $items, 'fixes' => $fixes];
    }

    /**
     * @return string[]
     */
    private function renameHints(string $old, string $new): array
    {
        $hints = ["lnms config:set $new " . escapeshellarg((string) json_encode($this->replacementValue($old), JSON_UNESCAPED_SLASHES))];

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

        if ($hints === [] || Arr::has($this->configPhp(), $setting)) {
            $hints[] = $this->trans('remove_config_php', ['setting' => $this->configPhpKey($setting)]);
        }

        return $hints;
    }

    /**
     * @param  string[]  $settings
     * @return string[]
     */
    private function oldAlertingHints(array $settings): array
    {
        $removeHints = array_merge(...array_map($this->removeHints(...), $settings));
        // without alert.transports.mail, the old alerting does not send any emails
        $contactTypes = LibrenmsConfig::get('alert.transports.mail') === true ? $this->contactTypes() : [];

        if (empty($contactTypes)) {
            return [
                $this->trans('mail_unused'),
                ...$this->indent($removeHints),
            ];
        }

        return [
            $this->trans('mail'),
            '  1. ' . $this->trans('mail_transports'),
            ...$this->indent($this->indent($contactTypes)),
            '  2. ' . $this->trans('mail_operations'),
            '  3. ' . $this->trans('mail_remove'),
            ...$this->indent($this->indent($removeHints)),
        ];
    }

    /**
     * The Mail alert transport contact types with the same recipients as AlertUtil::getContacts()
     *
     * @return string[]
     */
    private function contactTypes(): array
    {
        $contactTypes = [];
        $defaultOnly = LibrenmsConfig::get('alert.default_only') === true || LibrenmsConfig::get('alerts.email.default_only') === true;
        $defaultMail = LibrenmsConfig::get('alert.default_mail');

        if ($defaultMail && ($defaultOnly || LibrenmsConfig::get('alert.default_copy') || LibrenmsConfig::get('alert.default_if_none'))) {
            $contactTypes[] = "Specified Email: $defaultMail";
        }

        if ($defaultOnly) {
            return $contactTypes;
        }

        if (LibrenmsConfig::get('alert.syscontact')) {
            $contactTypes[] = 'Device sysContact';
        }

        if (LibrenmsConfig::get('alert.users')) {
            $contactTypes[] = 'Owner(s)';
        }

        if (LibrenmsConfig::get('alert.globals') || LibrenmsConfig::get('alert.admins')) {
            $contactTypes[] = 'Role: Admin';
        }

        if (LibrenmsConfig::get('alert.globals')) {
            $contactTypes[] = 'Role: Global Read';
        }

        return $contactTypes;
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
            $file = LibrenmsConfig::get('install_dir', base_path()) . '/config.php';
            if (is_file($file)) {
                try {
                    @include $file;
                } catch (Throwable) {
                }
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
