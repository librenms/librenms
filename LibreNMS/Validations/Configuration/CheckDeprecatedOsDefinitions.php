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

    private const string PREFILTER_PATTERN = '/^(?:bad_if|bad_if_regexp|bad_ifname_regexp|bad_ifalias_regexp|bad_iftype|bad_ifoperstatus|good_if|empty_ifdescr|ignore_unmapable_port|bad_ifXEntry|ifXmcbc|polling|ifname|ifalias|ifindex):/m';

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

        $fixes = [trans('validation.validations.configuration.CheckDeprecatedOsDefinitions.fix')];
        foreach (array_unique($keys) as $key) {
            $replacement = self::REMOVED_KEYS[$key] ?? null;
            $fixes[] = $replacement !== null
                ? '  ' . trans('validation.validations.configuration.CheckDeprecatedOsDefinitions.replace', ['old' => $key, 'new' => $replacement])
                : '  ' . trans('validation.validations.configuration.CheckDeprecatedOsDefinitions.remove', ['old' => $key]);
        }

        return ValidationResult::fail(trans('validation.validations.configuration.CheckDeprecatedOsDefinitions.fail'))
            ->setFix($fixes)
            ->setList(trans('validation.validations.configuration.CheckDeprecatedOsDefinitions.list'), $items);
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

        $found = [];
        foreach (glob("$this->directory/*.yaml") ?: [] as $file) {
            $contents = file_get_contents($file);
            if ($contents === false || ! preg_match(self::PREFILTER_PATTERN, $contents)) {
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
}
