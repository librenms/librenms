<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Fields\Field;
use App\Models\IsisAdjacency;
use Illuminate\Http\Request;

/**
 * @mixin IsisAdjacency
 */
class IsisAdjacencyResource extends JsonApiResource
{
    public static string $model = IsisAdjacency::class;

    public function toType(Request $request): string
    {
        return 'isis-adjacencies';
    }

    /**
     * @return list<Field>
     */
    public function fields(): array
    {
        return [
            Field::attribute('ifIndex', 'ifIndex')->sortable()->filterable(),
            Field::attribute('circuitAdministrativeStatus', 'isisCircAdminState'),
            Field::attribute('level1Metric', 'isisCircLevelMetricL1'),
            Field::attribute('level1WideMetric', 'isisCircLevelWideMetricL1'),
            Field::attribute('level2Metric', 'isisCircLevelMetricL2'),
            Field::attribute('level2WideMetric', 'isisCircLevelWideMetricL2'),
            Field::attribute('state', 'isisISAdjState')->sortable()->filterable(),
            Field::attribute('neighborSystemType', 'isisISAdjNeighSysType'),
            Field::attribute('neighborSystemId', 'isisISAdjNeighSysID')->sortable()->filterable(),
            Field::computed('neighborPriority', fn (): ?int => is_numeric($this->isisISAdjNeighPriority) ? (int) $this->isisISAdjNeighPriority : null),
            Field::attribute('lastUpTime', 'isisISAdjLastUpTime'),
            Field::attribute('neighborAreaAddress', 'isisISAdjAreaAddress'),
            Field::attribute('neighborIpAddressType', 'isisISAdjIPAddrType'),
            Field::attribute('neighborIpAddress', 'isisISAdjIPAddrAddress')->sortable()->filterable(),
        ];
    }

    /**
     * @return list<Relationship>
     */
    public static function relationships(): array
    {
        return [
            Relationship::toOne('device', DeviceResource::class)->required(),
            Relationship::toOne('port', PortResource::class),
        ];
    }
}
