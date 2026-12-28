<?php

/**
 * PortDescriptionQuery.php
 *
 * Ports with a description matching the network search, including ports no host was seen on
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers\Search;

use App\Models\Port;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use LibreNMS\Enum\IfOperStatus;
use LibreNMS\Util\SearchTerm;

readonly class PortDescriptionQuery
{
    /**
     * @param  list<SearchTerm>  $terms
     * @param  array<string, array<string, mixed>>  $filters
     */
    public function __construct(private array $terms, private array $filters, private User $user)
    {
    }

    /**
     * Discovery and polling fill ifAlias from ifDescr when a device has no descriptions, so this one column covers every device
     *
     * @return Builder<Port>|null null when this search is not about port descriptions
     */
    public function build(): ?Builder
    {
        if (! HostListQuery::isSourceIn($this->filters, 'port') || isset($this->filters['vlan'])) {
            return null;
        }

        // an empty search lists hosts, only list ports when they were asked for
        if ($this->terms === [] && ! isset($this->filters['ifAlias']) && ! isset($this->filters['source'])) {
            return null;
        }

        return Port::hasAccess($this->user)->isNotDeleted()
            ->applyFilters($this->portFilters())
            ->when($this->terms !== [], fn (Builder $query) => $query->where(function (Builder $any): void {
                foreach ($this->terms as $term) {
                    $any->orWhereLike('ports.ifAlias', $term->like());
                }
            }))
            ->with('device')
            ->orderBy('ports.ifAlias')
            ->orderBy('ports.port_id'); // pages and export chunks must agree on the order
    }

    /**
     * Up, Down or Shutdown like the ports page filter, empty when unknown
     */
    public static function status(Port $port): string
    {
        if ($port->ifAdminStatus === IfOperStatus::Down) {
            return __('Shutdown');
        }

        if ($port->ifOperStatus === null) {
            return '';
        }

        return $port->ifOperStatus === IfOperStatus::Up ? __('Up') : __('Down');
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function portFilters(): array
    {
        return array_intersect_key($this->filters, array_flip(HostListQuery::PORT_FILTERS));
    }
}
