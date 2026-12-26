<?php

/**
 * BaseModel.php
 *
 * -Description-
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Models;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

abstract class BaseModel extends Model
{
    /**
     * Check if query is already joined with a table
     *
     * @param  Builder  $query
     * @param  string  $table
     * @return bool
     */
    public static function isJoined($query, $table)
    {
        $joins = $query->getQuery()->joins;
        if ($joins == null) {
            return false;
        }
        foreach ($joins as $join) {
            if ($join->table == $table) {
                return true;
            }
        }

        return false;
    }

    /**
     * The item access rule: the viewAll permission on this model sees every row, without its view permission
     * the user sees none, otherwise $reachable limits the rows to the devices, ports or bills the user can reach.
     * Models without a policy have no permission of their own and only follow $reachable.
     *
     * @param  Closure(Builder): Builder  $reachable
     */
    protected function applyAccessRule(Builder $query, User $user, Closure $reachable): Builder
    {
        $gate = Gate::forUser($user);
        if ($gate->allows('viewAll', static::class)) {
            return $query;
        }

        if (Gate::getPolicyFor(static::class) !== null && ! $gate->allows('view', static::class)) {
            return $query->whereRaw('0 = 1');
        }

        return $reachable($query);
    }

    /**
     * Rows on the devices the user can reach, see applyAccessRule().
     */
    protected function hasDeviceAccess(Builder $query, User $user, ?string $table = null): Builder
    {
        $table ??= $this->getTable();

        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => static::whereDeviceReachable($query, $user, "$table.device_id"));
    }

    /**
     * Rows on the ports the user can reach, or on their devices, see applyAccessRule().
     */
    protected function hasPortAccess(Builder $query, User $user, ?string $table = null): Builder
    {
        $table ??= $this->getTable();

        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => static::wherePortReachable($query, $user, "$table.port_id", "$table.device_id"));
    }

    /**
     * Rows on the bills the user can reach: granted bills, or every bill with bill.viewAll, see applyAccessRule().
     */
    protected function hasBillAccess(Builder $query, User $user, ?string $table = null): Builder
    {
        $table ??= $this->getTable();

        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => Gate::forUser($user)->allows('viewAll', Bill::class)
            ? $query
            : $query->whereIntegerInRaw("$table.bill_id", \Permissions::billsForUser($user)));
    }

    /**
     * Limit $deviceColumn to the devices the user can reach: granted devices, or every device with device.viewAll.
     */
    protected static function whereDeviceReachable(Builder $query, User $user, string $deviceColumn): Builder
    {
        if (\Permissions::canAccessAllDevices($user)) {
            return $query;
        }

        return $query->whereIntegerInRaw($deviceColumn, \Permissions::devicesForUser($user));
    }

    /**
     * Limit to the ports the user can reach: granted ports, ports on reachable devices, or every port with
     * port.viewAll or device.viewAll.
     */
    protected static function wherePortReachable(Builder $query, User $user, string $portColumn, string $deviceColumn): Builder
    {
        if (\Permissions::canAccessAllPorts($user)) {
            return $query;
        }

        return $query->where(fn (Builder $query): Builder => $query->whereIntegerInRaw($portColumn, \Permissions::portsForUser($user))
            ->orWhereIntegerInRaw($deviceColumn, \Permissions::devicesForUser($user)));
    }

    public static function definedRelations(): array
    {
        $reflector = new \ReflectionClass(static::class);

        return collect($reflector->getMethods())
            ->filter(
                fn ($method): bool => ! empty($method->getReturnType()) &&
                    str_contains(
                        $method->getReturnType(),
                        'Illuminate\Database\Eloquent\Relations'
                    )
            )
            ->pluck('name')
            ->all();
    }
}
