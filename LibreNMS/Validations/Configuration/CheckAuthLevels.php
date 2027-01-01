<?php

namespace LibreNMS\Validations\Configuration;

use App\Facades\LibrenmsConfig;
use Illuminate\Support\Arr;
use LibreNMS\Enum\LegacyAuthLevel;
use LibreNMS\Interfaces\Validation;
use LibreNMS\Interfaces\ValidationFixer;
use LibreNMS\Util\DynamicConfig;
use LibreNMS\Util\Notifications;
use LibreNMS\ValidationResult;
use Throwable;

/**
 * Find auth settings with a level (1, 5, 10) that still sets the role of users
 *
 * @phpstan-type Level array{old: string, new: string, group: ?string, role: string}
 */
class CheckAuthLevels implements Validation, ValidationFixer
{
    /** @var array<string, mixed>|null settings from config.php */
    private ?array $configPhp = null;

    /**
     * @inheritDoc
     */
    public function validate(): ValidationResult
    {
        $unknownLevels = $this->unknownSsoLevels();
        if ($unknownLevels !== []) {
            return ValidationResult::warn($this->trans('warn_unknown_level'))
                ->setList($this->trans('list'), $unknownLevels);
        }

        $levels = $this->levels();
        $database = array_filter($levels, fn (array $level): bool => ! $this->inConfigPhp($level['old'], $level['new']));
        $configPhp = array_filter($levels, fn (array $level): bool => $this->inConfigPhp($level['old'], $level['new']));
        $settings = array_column($levels, 'old');
        $fixes = [];

        foreach ($this->newSettings($database) as $setting => $value) {
            // groups with an unknown level have no roles, which does not pass the checks
            $options = app(DynamicConfig::class)->get($setting)->checkValue($value) ? '' : '--ignore-checks ';
            $fixes[] = "lnms config:set $options$setting " . escapeshellarg((string) json_encode($value, JSON_UNESCAPED_SLASHES));
        }

        if ($configPhp !== []) {
            $fixes[] = $this->trans('fix_config_php');
            foreach ($configPhp as $level) {
                $fixes[] = '  ' . $this->configPhpLine($level);
            }
        }

        if ($this->usesLevelAttribute()) {
            $settings[] = 'sso.level_attr';
            $fixes[] = $this->trans('fix_attribute');
        }

        return ValidationResult::warn($this->trans('warn'))
            ->setFix($fixes)
            ->setList($this->trans('list'), array_values(array_unique($settings)))
            ->setFixer(self::class, $database !== [] && $configPhp === []);
    }

    /**
     * @inheritDoc
     */
    public function enabled(): bool
    {
        return $this->levels() !== [] || $this->unknownSsoLevels() !== [] || $this->usesLevelAttribute();
    }

    /**
     * Add the roles. The old settings stay, but roles have priority over them.
     */
    public function fix(): bool
    {
        if ($this->unknownSsoLevels() !== []) {
            return false;
        }

        $levels = $this->levels();

        // roles in the database would hide later changes to the levels in config.php
        if (array_any($levels, fn (array $level): bool => $this->inConfigPhp($level['old'], $level['new']))) {
            return false;
        }

        return array_all($this->newSettings($levels), fn ($value, $setting) => LibrenmsConfig::persist($setting, $value));
    }

    /**
     * Notify admins, most do not run validate
     */
    public static function notify(): void
    {
        $check = new self;
        $title = 'Switch user levels to roles'; // not translated, it identifies the notification for all users

        if ($check->enabled()) {
            Notifications::create(
                $title,
                'Your authentication settings use legacy level numbers to set user roles. They still work, but support for them will be removed in the future. '
                . 'Go to Validate Config in the settings menu for the replacement settings. Users keep the same access.',
                'validate',
                1,
            );
        } else {
            Notifications::remove($title);
        }
    }

    /**
     * Only settings used by the current auth mechanism
     *
     * @return list<Level>
     */
    private function levels(): array
    {
        return match (LibrenmsConfig::get('auth_mechanism')) {
            'ldap', 'ldap-authorization' => $this->groupLevels('auth_ldap_groups'),
            'active_directory', 'ad-authorization' => $this->groupLevels('auth_ad_groups'),
            'radius' => $this->radiusLevels(),
            'sso' => $this->ssoLevels(),
            default => [],
        };
    }

    /**
     * @return list<Level>
     */
    private function groupLevels(string $setting): array
    {
        $levels = [];
        foreach (LibrenmsConfig::get($setting) ?? [] as $group => $data) {
            if (isset($data['level']) && ! is_array($data['roles'] ?? null)) {
                array_push($levels, ...$this->level($setting, $setting, $data['level'], (string) $group));
            }
        }

        return $levels;
    }

    /**
     * @return list<Level>
     */
    private function radiusLevels(): array
    {
        $level = LibrenmsConfig::get('radius.default_level');

        // level 1 is the default, it gives the same role as no setting
        if (LibrenmsConfig::get('radius.default_roles') || $level == 1) {
            return [];
        }

        return $this->level('radius.default_level', 'radius.default_roles', $level);
    }

    /**
     * @return list<Level>
     */
    private function ssoLevels(): array
    {
        $levels = [];

        if ($this->usesSsoLevelMap()) {
            foreach (LibrenmsConfig::get('sso.group_level_map') as $group => $level) {
                if (is_int($level)) {
                    array_push($levels, ...$this->level('sso.group_level_map', 'sso.group_role_map', $level, (string) $group));
                }
            }
        }

        // static roles have no effect while the level map is in use
        if (in_array(LibrenmsConfig::get('sso.group_strategy'), ['static', 'map'])
            && (LibrenmsConfig::get('sso.static_roles') === null || $this->usesSsoLevelMap())) {
            array_push($levels, ...$this->level('sso.static_level', 'sso.static_roles', LibrenmsConfig::get('sso.static_level')));
        }

        return $levels;
    }

    private function usesSsoLevelMap(): bool
    {
        return LibrenmsConfig::get('sso.group_strategy') === 'map'
            && LibrenmsConfig::get('sso.group_role_map') === null
            && is_array(LibrenmsConfig::get('sso.group_level_map'))
            && LibrenmsConfig::get('sso.group_level_map') !== [];
    }

    /**
     * Only the highest level counts in the level map, so an unknown level can take away the role of another group.
     * Roles are added together and can not do that.
     *
     * @return list<string>
     */
    private function unknownSsoLevels(): array
    {
        if (LibrenmsConfig::get('auth_mechanism') !== 'sso' || ! $this->usesSsoLevelMap()) {
            return [];
        }

        $levels = ['sso.static_level' => (int) LibrenmsConfig::get('sso.static_level')];
        foreach (LibrenmsConfig::get('sso.group_level_map') as $group => $level) {
            $levels["sso.group_level_map: $group"] = is_int($level) ? $level : 0;
        }
        $unknown = array_filter($levels, fn (int $level): bool => $level > 0 && ! in_array($level, [1, 5, 10]));

        return array_map(fn (string $setting, int $level): string => "$setting = $level", array_keys($unknown), $unknown);
    }

    /**
     * @return list<Level> empty if the level does not give a role
     */
    private function level(string $old, string $new, mixed $level, ?string $group = null): array
    {
        $role = LegacyAuthLevel::tryFrom((int) $level)?->getName();

        return $role === null ? [] : [['old' => $old, 'new' => $new, 'group' => $group, 'role' => $role]];
    }

    /**
     * The identity provider sends the level, so it can not be converted here
     */
    private function usesLevelAttribute(): bool
    {
        return LibrenmsConfig::get('auth_mechanism') === 'sso'
            && LibrenmsConfig::get('sso.group_strategy') === 'attribute'
            && LibrenmsConfig::get('sso.level_attr')
            && ! LibrenmsConfig::get('sso.roles_attr');
    }

    /**
     * @param  array<Level>  $levels
     * @return array<string, list<string>|array<string, array{roles?: list<string>, level?: int}>> setting => list of roles or group => data
     */
    private function newSettings(array $levels): array
    {
        $settings = [];

        // Set both, empty settings also replace the levels.
        // The map is first, the static level still applies if only the map was saved.
        if ($levels !== [] && $this->usesSsoLevelMap()) {
            foreach (['sso.group_level_map' => 'sso.group_role_map', 'sso.static_level' => 'sso.static_roles'] as $old => $new) {
                if (! $this->inConfigPhp($old, $new)) {
                    $settings[$new] = [];
                }
            }
        }

        foreach ($levels as $level) {
            if ($level['group'] === null) {
                $settings[$level['new']] = [$level['role']];
                continue;
            }

            $settings[$level['new']] ??= LibrenmsConfig::get($level['new']) ?? [];
            $settings[$level['new']][$level['group']]['roles'] = [$level['role']];
        }

        return $settings;
    }

    /**
     * @param  Level  $level
     */
    private function configPhpLine(array $level): string
    {
        $path = explode('.', $level['new']);
        if ($level['group'] !== null) {
            array_push($path, $level['group'], 'roles');
        }

        return '$config' . implode('', array_map(fn (string $part): string => '[' . var_export($part, true) . ']', $path)) . " = ['{$level['role']}'];";
    }

    private function inConfigPhp(string ...$settings): bool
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

        return Arr::hasAny($this->configPhp, $settings);
    }

    private function trans(string $key): string
    {
        return trans("validation.validations.configuration.CheckAuthLevels.$key");
    }
}
