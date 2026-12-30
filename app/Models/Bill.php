<?php

/**
 * Bill.php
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

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LibreNMS\Billing;
use LibreNMS\Util\Number;

class Bill extends BaseModel
{
    use HasFactory;

    public $timestamps = false;
    protected $primaryKey = 'bill_id';

    protected $fillable = [
        'bill_name',
        'bill_type',
        'bill_cdr',
        'bill_day',
        'bill_quota',
        'bill_custid',
        'bill_ref',
        'bill_notes',
        'dir_95th',
        'rate_95th_in',
        'rate_95th_out',
        'rate_95th',
        'total_data',
        'total_data_in',
        'total_data_out',
        'rate_average_in',
        'rate_average_out',
        'rate_average',
        'bill_last_calc',
        'bill_autoadded',
    ];

    protected static function boot(): void
    {
        parent::boot();

        static::deleting(function (Bill $bill): void {
            $bill->history()->delete();
            $bill->data()->delete();
            $bill->portCounters()->delete();
            $bill->billPorts()->delete();
            $bill->billPerms()->delete();
        });
    }

    // ---- Helper Functions ----

    public function isCdr(): bool
    {
        return strtolower((string) $this->bill_type) === 'cdr';
    }

    /**
     * The committed rate (bps) for CDR bills or the quota (bytes) for quota bills.
     */
    public function allowed(): float
    {
        return (float) ($this->isCdr() ? $this->bill_cdr : $this->bill_quota);
    }

    /**
     * The 95th percentile rate (bps) for CDR bills or the total transferred (bytes) for quota bills.
     */
    public function used(): float
    {
        return (float) ($this->isCdr() ? $this->rate_95th : $this->total_data);
    }

    /**
     * Format a value in the units appropriate for this bill type.
     */
    public function formatUsage(int|float|string|null $value): string
    {
        return $this->isCdr()
            ? Number::formatSi($value, 2, 0, 'bps')
            : Billing::formatBytes($value);
    }

    /**
     * @return array{from: Carbon, to: Carbon}
     */
    public function billingPeriod(bool $previous = false): array
    {
        $dates = Billing::getDates($this->bill_day);
        $offset = $previous ? 2 : 0;

        return [
            'from' => Carbon::createFromFormat('YmdHis', $dates[$offset]),
            'to' => Carbon::createFromFormat('YmdHis', $dates[$offset + 1]),
        ];
    }

    // ---- Query Scopes ----

    protected function scopeHasAccess(Builder $query, User $user): Builder
    {
        return $this->hasBillAccess($query, $user);
    }

    // ---- Define Relationships ----

    /**
     * @return HasMany<BillData, $this>
     */
    public function data(): HasMany
    {
        return $this->hasMany(BillData::class, 'bill_id', 'bill_id');
    }

    /**
     * @return HasMany<BillHistory, $this>
     */
    public function history(): HasMany
    {
        return $this->hasMany(BillHistory::class, 'bill_id', 'bill_id');
    }

    /**
     * @return HasMany<BillPortCounter, $this>
     */
    public function portCounters(): HasMany
    {
        return $this->hasMany(BillPortCounter::class, 'bill_id', 'bill_id');
    }

    /**
     * @return HasMany<BillPort, $this>
     */
    public function billPorts(): HasMany
    {
        return $this->hasMany(BillPort::class, 'bill_id', 'bill_id');
    }

    /**
     * @return HasMany<BillPerm, $this>
     */
    public function billPerms(): HasMany
    {
        return $this->hasMany(BillPerm::class, 'bill_id', 'bill_id');
    }

    /**
     * @return BelongsToMany<Port, $this>
     */
    public function ports(): BelongsToMany
    {
        return $this->belongsToMany(Port::class, 'bill_ports', 'bill_id', 'port_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'bill_perms', 'bill_id', 'user_id');
    }
}
