<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;
use LibreNMS\Enum\PoeStatus;
use LibreNMS\Interfaces\Models\Keyable;

class PortPoe extends PortRelatedModel implements Keyable
{
    /** @use HasFactory<\Database\Factories\PortPoeFactory> */
    use HasFactory;

    protected $table = 'ports_poe';
    protected $primaryKey = 'port_id';
    public $incrementing = false;
    public $timestamps = false;

    /** The columns polling updates */
    public const READINGS = ['consumption', 'available', 'allocated', 'peak', 'class', 'enabled', 'status'];

    protected $fillable = [
        'port_id',
        'poe_index',
        'consumption',
        'available',
        'allocated',
        'peak',
        'class',
        'enabled',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'consumption' => 'float',
            'available' => 'float',
            'allocated' => 'float',
            'peak' => 'float',
            'class' => 'integer',
            'enabled' => 'boolean',
            'status' => PoeStatus::class,
        ];
    }

    public function getCompositeKey(): int
    {
        return $this->port_id;
    }

    public function hasPowerReadings(): bool
    {
        return $this->consumption !== null || $this->available !== null || $this->allocated !== null || $this->peak !== null;
    }

    public function hasReadings(): bool
    {
        return $this->hasPowerReadings() || $this->status !== null || $this->enabled !== null;
    }

    /** @return Builder<Port> */
    public static function visiblePorts(Device $device, User $user): Builder
    {
        return Port::where('device_id', $device->device_id)
            ->isValid()
            ->hasAccess($user)
            ->whereHas('poe');
    }

    /**
     * @param  Collection<int, PortPoe>  $readings
     * @return array{portCount: int, enabledCount: int, disabledCount: int, unknownCount: int, totalDraw: int|float|null, reportingDraw: int}
     */
    public static function summarize(Collection $readings): array
    {
        $states = $readings->countBy(fn (PortPoe $reading): string => match ($reading->enabled) {
            true => 'enabled',
            false => 'disabled',
            null => 'unknown',
        });
        $reportingDraw = $readings->whereNotNull('consumption');

        return [
            'portCount' => $readings->count(),
            'enabledCount' => $states->get('enabled', 0),
            'disabledCount' => $states->get('disabled', 0),
            'unknownCount' => $states->get('unknown', 0),
            'totalDraw' => $reportingDraw->isEmpty() ? null : $reportingDraw->sum('consumption'),
            'reportingDraw' => $reportingDraw->count(),
        ];
    }
}
