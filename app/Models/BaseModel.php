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
     * Helper function to determine if user has access based on device permissions
     * The viewAll permission on Device or on this model grants access to all rows.
     */
    protected function hasDeviceAccess(Builder $query, User $user, ?string $table = null): Builder
    {
        $gate = Gate::forUser($user);
        if ($gate->allows('viewAll', Device::class) || $gate->allows('viewAll', static::class)) {
            return $query;
        }

        $table ??= $this->getTable();

        return $query->whereIntegerInRaw("$table.device_id", \Permissions::devicesForUser($user));
    }

    /**
     * Helper function to determine if user has access based on port permissions
     * The viewAll permission on Port or on this model grants access to all rows.
     */
    protected function hasPortAccess(Builder $query, User $user, ?string $table = null): Builder
    {
        $gate = Gate::forUser($user);
        if ($gate->allows('viewAll', Port::class) || $gate->allows('viewAll', static::class)) {
            return $query;
        }

        $table ??= $this->getTable();

        return $query->where(fn ($query) => $query->whereIntegerInRaw("$table.port_id", \Permissions::portsForUser($user))
            ->orWhereIntegerInRaw("$table.device_id", \Permissions::devicesForUser($user)));
    }

    /**
     * Helper function to determine if user has access based on bill permissions
     */
    protected function hasBillAccess(Builder $query, User $user, ?string $table = null): Builder
    {
        if (Gate::forUser($user)->allows('viewAll', Bill::class)) {
            return $query;
        }

        $table ??= $this->getTable();

        return $query->whereIntegerInRaw("$table.bill_id", \Permissions::billsForUser($user));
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
