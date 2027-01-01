<?php

/**
 * app/Models/AlertTemplate.php
 *
 * Model for access to alert_templates table data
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
 * @copyright  2018 Neil Lathwood
 * @author     Neil Lathwood <gh+n@laf.io>
 */

namespace App\Models;

use App\Models\Traits\Filterable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

class AlertTemplate extends BaseModel
{
    use Filterable;
    use HasFactory;

    public $timestamps = false;
    protected $fillable = ['name', 'template', 'title', 'title_rec'];

    /**
     * The v1 API search filter: name.
     */
    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(['name'], $query, $value, $config);
    }

    // ---- Query scopes ----

    /**
     * Templates are not tied to devices, the view permission sees every template, see applyAccessRule().
     *
     * @param  Builder<AlertTemplate>  $query
     * @return Builder<AlertTemplate>
     */
    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->applyAccessRule($query, $user, fn (Builder $query): Builder => $query);
    }

    // ---- Define Relationships ----

    /**
     * @return BelongsToMany<AlertRule, $this>
     */
    public function alertRules(): BelongsToMany
    {
        return $this->belongsToMany(AlertRule::class, 'alert_template_map', 'alert_templates_id', 'alert_rule_id');
    }

    /**
     * @return HasMany<AlertTemplateMap, $this>
     */
    public function map(): HasMany
    {
        return $this->hasMany(AlertTemplateMap::class, 'alert_templates_id', 'id');
    }

    /**
     * @return HasManyThrough<AlertRule, AlertTemplateMap, $this>
     */
    public function alert_rules(): HasManyThrough
    {
        return $this->hasManyThrough(AlertRule::class, AlertTemplateMap::class, 'alert_templates_id', 'id', 'id', 'alert_rule_id')
                    ->select(['id' => 'alert_rules.id', 'name' => 'alert_rules.name'])
                    ->orderBy('alert_rules.name');
    }
}
