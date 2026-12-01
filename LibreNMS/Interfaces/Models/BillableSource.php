<?php

/**
 * BillableSource.php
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
 */

namespace LibreNMS\Interfaces\Models;

use App\Models\Device;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;

interface BillableSource
{
    /**
     * Returns the name of this source type that the bill pages show, such as "Port".
     */
    public static function billingTypeName(): string;

    /**
     * Returns the type of the ajax select that the bill forms use to pick a source.
     * The select is served at ajax/select/{type}.
     */
    public static function billingSelectType(): string;

    /**
     * Returns the key that lists these sources in the bills API.
     */
    public static function billingApiKey(): string;

    /**
     * Returns the columns of these sources that the bills API returns.
     *
     * @return list<string>
     */
    public static function billingApiFields(): array;

    /**
     * Returns whether the source carries traffic now, for example because it is operationally up.
     */
    public function isBillingActive(): bool;

    /**
     * @return MorphToMany<\App\Models\Bill, covariant \Illuminate\Database\Eloquent\Model, \App\Models\BillCounter>
     */
    public function bills(): MorphToMany;

    /**
     * @return BelongsTo<Device, covariant \Illuminate\Database\Eloquent\Model>
     */
    public function device(): BelongsTo;

    /**
     * Reads the cumulative inbound and outbound octet counters from the device.
     * Returns null if either counter cannot be read, so billing never accounts a failed read as traffic.
     *
     * @return array{0: int, 1: int}|null
     */
    public function fetchBillingCounters(): ?array;

    /**
     * Returns the link speed in bits per second, which billing uses to reject impossible counter jumps.
     * Returns null for no limit.
     */
    public function getBillingSpeed(): ?int;

    /**
     * Returns a human-readable name of the source, without the device.
     */
    public function getBillingLabel(): string;

    /**
     * Returns an HTML link to the source, with a graph popup, for the bill pages.
     */
    public function getBillingLink(): string;

    /**
     * Returns the RRD that holds the traffic of this source for the bill graphs, or null if it has none.
     * The multiplier converts the stored values to bits.
     *
     * @return array{filename: string, ds_in: string, ds_out: string, multiplier: int}|null
     */
    public function getBillingRrd(): ?array;
}
