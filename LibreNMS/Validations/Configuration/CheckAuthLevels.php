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
        $levels = $this->levels();
        $database = array_filter($levels, fn (array $level): bool => ! $this->inConfigPhp($level['old']));
        $configPhp = array_filter($levels, fn (array $level): bool => $this->inConfigPhp($level['old']));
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
        return $this->levels() !== [] || $this->usesLevelAttribute();
    }

    /**
     * Add the roles. The old settings stay, but roles have priority over them.
     */
    public function fix(): bool
    {
        $levels = $this->levels();

        // roles in the database would hide later changes to the levels in config.php
        if (array_any($levels, fn (array $level): bool => $this->inConfigPhp($level['old']))) {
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
        $strategy = LibrenmsConfig::get('sso.group_strategy');
        $levels = [];

        if (in_array($strategy, ['static', 'map']) && ! LibrenmsConfig::get('sso.static_roles')) {
            $levels = $this->level('sso.static_level', 'sso.static_roles', LibrenmsConfig::get('sso.static_level'));
        }

        if ($strategy === 'map' && ! LibrenmsConfig::get('sso.group_role_map')) {
            foreach (LibrenmsConfig::get('sso.group_level_map') ?? [] as $group => $level) {
                if (is_int($level)) {
                    array_push($levels, ...$this->level('sso.group_level_map', 'sso.group_role_map', $level, (string) $group));
                }
            }
        }

        return $levels;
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
     * @return array<string, array<mixed>> setting => value with roles
     */
    private function newSettings(array $levels): array
    {
        $settings = [];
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

    private function inConfigPhp(string $setting): bool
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

        return Arr::has($this->configPhp, $setting);
    }

    private function trans(string $key): string
    {
        return trans("validation.validations.configuration.CheckAuthLevels.$key");
    }
}
