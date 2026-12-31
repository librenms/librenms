<?php

namespace LibreNMS\Validations\Configuration;

use App\Facades\LibrenmsConfig;
use App\Models\Config;
use Illuminate\Support\Arr;
use LibreNMS\DB\Eloquent;
use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;
use Throwable;

class CheckRemovedSettings implements Validation
{
    /** @var array<string, string> migrated global setting => replacement setting */
    public const array REMOVED = [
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

    /** @var array<string, string> migrated per-OS setting => replacement setting */
    public const array OS_REMOVED = [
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

    /** @var array{items: list<string>, fixes: list<string>}|null */
    private ?array $found = null;

    /** @var array<string, mixed>|null */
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
        return $this->find()['items'] !== [];
    }

    /**
     * @return array{items: list<string>, fixes: list<string>}
     */
    private function find(): array
    {
        if ($this->found !== null) {
            return $this->found;
        }

        $items = [];
        $fixes = [];

        foreach (self::REMOVED as $old => $new) {
            if (LibrenmsConfig::has($old)) {
                $items[] = $old;
                $fixes[] = $this->trans('step', ['old' => $old, 'new' => $new]);
                array_push($fixes, ...$this->removeHints($old));
            }
        }

        foreach ((array) LibrenmsConfig::get('os', []) as $os => $osConfig) {
            if (! is_array($osConfig)) {
                continue;
            }
            foreach (self::OS_REMOVED as $old => $new) {
                $setting = "os.$os.$old";
                if (Arr::has($osConfig, $old) && (Arr::has($this->configPhp(), $setting) || $this->inDatabase($setting))) {
                    $items[] = $setting;
                    $fixes[] = $this->trans('step', ['old' => $setting, 'new' => "os.$os.$new"]);
                    array_push($fixes, ...$this->removeHints($setting));
                }
            }
        }

        return $this->found = ['items' => $items, 'fixes' => $fixes];
    }

    /**
     * @return list<string>
     */
    private function removeHints(string $setting): array
    {
        $hints = [];

        if ($this->inDatabase($setting)) {
            $hints[] = "  lnms config:set $setting";
        }

        if ($hints === [] || Arr::has($this->configPhp(), $setting)) {
            $hints[] = '  ' . $this->trans('remove_config_php', ['setting' => $this->configPhpKey($setting)]);
        }

        return $hints;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function trans(string $key, array $replace = []): string
    {
        return trans("validation.validations.configuration.CheckRemovedSettings.$key", $replace);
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
