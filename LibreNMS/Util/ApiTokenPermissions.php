<?php

/**
 * ApiTokenPermissions.php
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2026 LibreNMS
 */

namespace LibreNMS\Util;

use Illuminate\Routing\Route;

/**
 * Translates the "methods" / "resources" choices from the API token creation
 * form into Sanctum token abilities, and back, and resolves which resource
 * group an API route belongs to by reading its existing `can:` middleware
 * (the same Policy-based authorization already used for RBAC) instead of
 * matching on the URL.
 */
class ApiTokenPermissions
{
    public const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    private const string RESOURCE_PREFIX = 'resource:';

    /**
     * @return array<int, array{key: string, label: string}>
     */
    public static function resourceOptions(): array
    {
        $options = [];
        foreach (config('api_token_resources', []) as $key => $definition) {
            $options[] = ['key' => $key, 'label' => $definition['label'] ?? $key];
        }

        return $options;
    }

    /**
     * Build the Sanctum ability list from the token creation/edit form input.
     * Full access (all methods, no resource restriction) collapses to the
     * conventional wildcard ability so such tokens behave exactly like
     * every token created before this feature existed.
     *
     * @param  string[]  $methods
     * @param  string[]  $resources
     * @return string[]
     */
    public static function abilitiesFromSelection(array $methods, array $resources): array
    {
        $methods = array_values(array_intersect(self::METHODS, $methods));
        $resources = array_values(array_intersect(array_keys(config('api_token_resources', [])), $resources));

        if ($resources === [] && array_values(array_diff(self::METHODS, $methods)) === []) {
            return ['*'];
        }

        return array_merge(
            $methods,
            array_map(fn (string $resource) => self::RESOURCE_PREFIX . $resource, $resources)
        );
    }

    /**
     * @param  string[]  $abilities
     * @return string[]
     */
    public static function methodsFromAbilities(array $abilities): array
    {
        if (in_array('*', $abilities, true)) {
            return self::METHODS;
        }

        return array_values(array_intersect(self::METHODS, $abilities));
    }

    /**
     * @param  string[]  $abilities
     * @return string[]
     */
    public static function resourcesFromAbilities(array $abilities): array
    {
        if (in_array('*', $abilities, true)) {
            return [];
        }

        return array_values(array_map(
            fn (string $ability) => substr($ability, strlen(self::RESOURCE_PREFIX)),
            array_filter($abilities, fn (string $ability) => str_starts_with($ability, self::RESOURCE_PREFIX))
        ));
    }

    /**
     * Human-readable summary of a token's effective permissions, for display
     * in the API token list.
     *
     * @param  string[]  $abilities
     */
    public static function describe(array $abilities): string
    {
        if (in_array('*', $abilities, true)) {
            return __('Full access');
        }

        $methods = self::methodsFromAbilities($abilities);
        $resources = self::resourcesFromAbilities($abilities);

        $methodsLabel = $methods === ['GET'] ? __('Read-only') : ($methods === [] ? __('No methods allowed') : implode(', ', $methods));

        if ($resources === []) {
            return $methodsLabel;
        }

        $resourceLabels = array_map(
            fn (string $key) => (string) config("api_token_resources.{$key}.label", $key),
            $resources
        );

        return $methodsLabel . ' — ' . implode(', ', $resourceLabels);
    }

    /**
     * Resolve the resource group of the route the request matched, by
     * reading the Model/gate already declared on its `can:` middleware.
     *
     * Returns null when the route is not gated by a Policy at all (e.g.
     * ping/system), meaning resource-scoped tokens are not restricted from
     * it. Returns the raw, unmapped identifier (never equal to a configured
     * resource key) when the route is gated but its target has not been
     * added to config('api_token_resources'), which denies resource-scoped
     * tokens by default until the mapping is updated.
     */
    public static function resourceKeyForRoute(?Route $route): ?string
    {
        if ($route === null) {
            return null;
        }

        $identifier = null;
        foreach ($route->gatherMiddleware() as $middleware) {
            if (! str_starts_with($middleware, 'can:')) {
                continue;
            }

            [$ability, $model] = array_pad(explode(',', substr($middleware, 4), 2), 2, null);
            $identifier = $model ?? $ability;
            break;
        }

        if ($identifier === null) {
            return null;
        }

        foreach (config('api_token_resources', []) as $key => $definition) {
            if (in_array($identifier, $definition['gates'] ?? [], true)) {
                return $key;
            }
        }

        return $identifier;
    }
}
