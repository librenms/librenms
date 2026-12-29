<?php

namespace App\Http\Controllers\Table;

use App\Facades\LibrenmsConfig;
use App\Models\Ipv6Address;
use App\Models\Ipv6Nd;
use App\Models\Port;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LibreNMS\Util\IPv6;
use LibreNMS\Util\Mac;
use LibreNMS\Util\Url;

/**
 * @extends TableController<Ipv6Nd>
 */
class Ipv6NdTableController extends TableController
{
    /** @var array<string, Port|null> */
    private array $remotePorts = [];

    /** @return array<string, string> */
    protected function rules(): array
    {
        return [
            'device_id' => 'required|integer',
            'port_id' => 'nullable|integer',
            'rowCount' => 'integer|min:1|max:250',
            'sort' => 'array',
        ];
    }

    protected function baseQuery(Request $request): Builder
    {
        $this->authorize('viewAny', Port::class);

        return Ipv6Nd::hasAccess($request->user())
            ->select('ipv6_nd.*')
            ->leftJoin('ports', 'ipv6_nd.port_id', '=', 'ports.port_id')
            ->with('port.device');
    }

    /** @return array<string, string> */
    protected function filterFields(Request $request): array
    {
        return [
            'ipv6_nd.device_id' => 'device_id',
            'ipv6_nd.port_id' => 'port_id',
        ];
    }

    /** @return array<string, string> */
    protected function sortFields(Request $request): array
    {
        return [
            'interface' => 'ports.ifDescr',
            'mac_address' => 'ipv6_nd.mac_address',
            'ipv6_address' => 'ipv6_nd.ipv6_address',
        ];
    }

    /**
     * @param  Builder<Ipv6Nd>  $query
     * @return Builder<Ipv6Nd>
     */
    protected function sort(Request $request, Builder $query): Builder
    {
        return parent::sort($request, $query)->orderBy('ipv6_nd.id');
    }

    /**
     * @param  Builder<Ipv6Nd>  $query
     * @param  list<string>  $fields
     * @return Builder<Ipv6Nd>
     */
    protected function search(?string $search, Builder $query, array $fields): Builder
    {
        if ($search !== null && $search !== '') {
            $mac = str_replace([':', ' ', '-', '.', '0x'], '', $search);

            $query->where(function (Builder $query) use ($search, $mac): void {
                $query->whereLike('ipv6_nd.ipv6_address', '%' . $search . '%')
                    ->orWhere(DB::raw('INET6_NTOA(INET6_ATON(ipv6_nd.ipv6_address))'), 'like', '%' . $search . '%');

                if ($mac !== '') {
                    $query->orWhereLike('ipv6_nd.mac_address', '%' . $mac . '%');
                }
            });
        }

        return $query;
    }

    /** @param LengthAwarePaginator<int, Ipv6Nd> $paginator */
    protected function formatResponse($paginator): JsonResponse
    {
        $addresses = collect($paginator->items())
            ->map(fn (Ipv6Nd $entry) => IPv6::parse($entry->ipv6_address, true))
            ->filter(fn ($address): bool => $address instanceof IPv6)
            ->map->uncompressed()
            ->unique();

        $this->remotePorts = Ipv6Address::hasAccess(request()->user())
            ->whereIn('ipv6_address', $addresses)
            ->where('context_name', '')
            ->selectRaw('ipv6_address, MIN(port_id) as port_id')
            ->groupBy('ipv6_address')
            ->with('port.device.location', 'port.device.pollingMethods')
            ->get()
            ->mapWithKeys(fn (Ipv6Address $address): array => [strtolower($address->ipv6_address) => $address->port])
            ->all();

        return parent::formatResponse($paginator);
    }

    /** @param Ipv6Nd $model */
    public function formatItem(Model $model): array
    {
        $address = IPv6::parse($model->ipv6_address, true);
        $remotePort = $this->remotePorts[$address?->uncompressed()] ?? null;
        $mac = Mac::parse($model->mac_address);

        return [
            'interface' => Url::portLink($model->port),
            'mac_address' => e($mac->readable()),
            'mac_oui' => LibrenmsConfig::get('mac_oui.enabled') ? e($mac->vendor()) : '',
            'ipv6_address' => e($address?->compressed() ?: $model->ipv6_address),
            'remote_device' => Url::deviceLink($remotePort?->device),
            'remote_interface' => Url::portLink($remotePort),
        ];
    }
}
