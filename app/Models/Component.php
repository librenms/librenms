<?php

/**
 * Component.php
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

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $status
 * @property string|null $error
 * @property string|null $label
 * @property string|null $type
 */
class Component extends DeviceRelatedModel
{
    use HasFactory;

    public $timestamps = false;
    protected $table = 'component';
    protected $fillable = ['device_id', 'type', 'label', 'status', 'disabled', 'ignore', 'error'];

    // ---- Accessors/Mutators ----

    public function setStatusAttribute($status): void
    {
        $this->attributes['status'] = (int) $status;
    }

    public function setDisabledAttribute($disabled): void
    {
        $this->attributes['disabled'] = (int) $disabled;
    }

    public function setIgnoreAttribute($ignore): void
    {
        $this->attributes['ignore'] = (int) $ignore;
    }

    protected function error(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => is_null($value) ? null : substr($value, 0, 255),
        );
    }

    protected function label(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => is_null($value) ? null : substr($value, 0, 255),
        );
    }

    protected function type(): Attribute
    {
        return Attribute::make(
            set: fn (?string $value): ?string => is_null($value) ? null : substr($value, 0, 50),
        );
    }

    // ---- Define Relationships ----
    /**
     * @return HasMany<ComponentStatusLog, $this>
     */
    public function logs(): HasMany
    {
        return $this->hasMany(ComponentStatusLog::class, 'component_id', 'id');
    }

    /**
     * @return HasMany<ComponentPref, $this>
     */
    public function prefs(): HasMany
    {
        return $this->hasMany(ComponentPref::class, 'component', 'id');
    }

    public function getPref(string $attribute, ?string $default = null): ?string
    {
        $pref = $this->prefs->firstWhere('attribute', $attribute);

        return $pref !== null ? (string) $pref->value : $default;
    }

    public function setPref(string $attribute, mixed $value): void
    {
        if (! $this->relationLoaded('prefs')) {
            $this->setRelation('prefs', new EloquentCollection);
        }

        $existing = $this->prefs->firstWhere('attribute', $attribute);
        if ($existing !== null) {
            $existing->value = $value;

            return;
        }

        $this->prefs->push(new ComponentPref([
            'attribute' => $attribute,
            'value' => $value,
        ]));
    }

    /**
     * @param  array<string, mixed>  $prefs
     */
    public function setPrefs(array $prefs): void
    {
        $collection = new EloquentCollection;
        foreach ($prefs as $attribute => $value) {
            $collection->push(new ComponentPref([
                'attribute' => $attribute,
                'value' => $value,
            ]));
        }

        $this->setRelation('prefs', $collection);
    }
}
