<?php

namespace LibreNMS\Validations\Configuration;

use Illuminate\Support\Arr;
use LibreNMS\Interfaces\Validation;
use LibreNMS\ValidationResult;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

class CheckDeprecatedOsDefinitions implements Validation
{
    /** @var array<string, ?string> removed OS YAML key => replacement key (null if removed with no replacement) */
    public const array REMOVED_KEYS = [
        'bad_if' => 'ports.exclude.ifDescr',
        'bad_if_regexp' => 'ports.exclude.ifDescr',
        'bad_ifname_regexp' => 'ports.exclude.ifName',
        'bad_ifalias_regexp' => 'ports.exclude.ifAlias',
        'bad_iftype' => 'ports.exclude.ifType',
        'bad_ifoperstatus' => 'ports.exclude.ifOperStatus',
        'good_if' => 'ports.include.ifDescr',
        'empty_ifdescr' => 'ports.exclude.empty_ifDescr (inverted)',
        'ignore_unmapable_port' => 'ports.exclude.unmappable',
        'bad_ifXEntry' => 'ports.ifXTable.broken_hardware',
        'polling.selected_ports' => 'ports.selected_polling',
        'ifname' => 'ports.label.source',
        'ifalias' => 'ports.label.source',
        'ifindex' => 'ports.label.source',
        'ifXmcbc' => null,
    ];

    private readonly string $directory;

    /** @var array<string, list<string>>|null file path => offending keys */
    private ?array $found = null;

    public function __construct(?string $directory = null)
    {
        $this->directory = $directory ?? resource_path('definitions/os_detection');
    }

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        $found = $this->find();
        $items = [];
        $keys = [];

        foreach ($found as $file => $fileKeys) {
            $items[] = "$file (" . implode(', ', $fileKeys) . ')';
            array_push($keys, ...$fileKeys);
        }

        $fixes = [$this->trans('fix')];
        foreach (array_unique($keys) as $key) {
            $replacement = self::REMOVED_KEYS[$key] ?? null;
            $fixes[] = $replacement !== null
                ? '  ' . $this->trans('replace', ['old' => $key, 'new' => $replacement])
                : '  ' . $this->trans('remove', ['old' => $key]);
        }

        return ValidationResult::fail($this->trans('fail'))
            ->setFix($fixes)
            ->setList($this->trans('list'), $items);
    }

    /**
     * @inheritDoc
     */
    public function enabled(): bool
    {
        return $this->find() !== [];
    }

    /**
     * @return array<string, list<string>>
     */
    private function find(): array
    {
        if ($this->found !== null) {
            return $this->found;
        }

        $prefilter = $this->prefilterPattern();
        $found = [];
        foreach (glob("$this->directory/*.yaml") ?: [] as $file) {
            $contents = file_get_contents($file);
            if ($contents === false || ! preg_match($prefilter, $contents)) {
                continue;
            }

            try {
                $data = Yaml::parse($contents);
            } catch (ParseException) {
                continue;
            }

            if (! is_array($data)) {
                continue;
            }

            $keys = array_values(array_filter(
                array_keys(self::REMOVED_KEYS),
                fn (string $key): bool => Arr::has($data, $key),
            ));

            if ($keys !== []) {
                $found[$file] = $keys;
            }
        }

        return $this->found = $found;
    }

    private function prefilterPattern(): string
    {
        $topLevelKeys = array_unique(array_map(
            fn (string $key): string => explode('.', $key, 2)[0],
            array_keys(self::REMOVED_KEYS),
        ));

        return '/^[\'"]?(?:' . implode('|', array_map(fn (string $key): string => preg_quote($key, '/'), $topLevelKeys)) . ')[\'"]?\s*:/m';
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function trans(string $key, array $replace = []): string
    {
        return trans("validation.validations.configuration.CheckDeprecatedOsDefinitions.$key", $replace);
    }
}
