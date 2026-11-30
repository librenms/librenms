<?php

/**
 * EnforceApiTokenAbilities.php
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

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use LibreNMS\Util\ApiTokenPermissions;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts API requests authenticated with a Sanctum personal access token
 * to the HTTP methods and resources the token was granted at creation time.
 *
 * This is purely an additional restriction layered in front of the existing
 * Policy-based RBAC (the `can:` middleware already applied to API routes):
 * it never grants access the user's own permissions would not already
 * allow, it can only narrow it further. It runs as regular middleware, not
 * a Gate check, so it is not affected by the `Gate::before()` admin /
 * global-read shortcuts -- an admin's restricted token stays restricted.
 *
 * Requests authenticated by session (no Sanctum token, e.g. first-party
 * cookie auth) are not affected.
 */
class EnforceApiTokenAbilities
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        if (! $token instanceof PersonalAccessToken) {
            return $next($request);
        }

        $abilities = (array) ($token->abilities ?? []);

        if (in_array('*', $abilities, true)) {
            return $next($request);
        }

        if (! $token->can($request->method())) {
            abort(403, __('This API token is not permitted to use the :method method.', ['method' => $request->method()]));
        }

        $allowedResources = ApiTokenPermissions::resourcesFromAbilities($abilities);

        if ($allowedResources === []) {
            return $next($request);
        }

        $resourceKey = ApiTokenPermissions::resourceKeyForRoute($request->route());

        if ($resourceKey !== null && ! in_array($resourceKey, $allowedResources, true)) {
            abort(403, __('This API token is not permitted to access this resource.'));
        }

        return $next($request);
    }
}
