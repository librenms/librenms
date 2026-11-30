<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Collection;

class PortPoe extends PortRelatedModel
{
    /** @use HasFactory<\Database\Factories\PortPoeFactory> */
    use HasFactory;

    public const array POWER_COLUMNS = [
        'consumption_mw' => 'port.poe.draw',
        'available_mw' => 'port.poe.available',
        'allocated_mw' => 'port.poe.allocated',
        'peak_mw' => 'port.poe.peak',
    ];

    protected $table = 'ports_poe';
    protected $primaryKey = 'port_id';
    public $incrementing = false;
    public $timestamps = false;
    protected $fillable = [
        'port_id',
        'consumption_mw',
        'available_mw',
        'allocated_mw',
        'peak_mw',
        'enabled',
        'status',
        'sampled_at',
    ];

    protected function casts(): array
    {
        return [
            'consumption_mw' => 'float',
            'available_mw' => 'float',
            'allocated_mw' => 'float',
            'peak_mw' => 'float',
            'enabled' => 'boolean',
            'sampled_at' => 'datetime',
        ];
    }

    public function statusLabel(): ?string
    {
        return $this->status === null ? null : __("port.poe.states.{$this->status}");
    }

    public function enabledState(): ?bool
    {
        return $this->enabled ?? match ($this->status) {
            'disabled' => false,
            'on', 'starting', 'waiting_for_load', '24v', '48v', '24vh', '48vh' => true,
            default => $this->consumption_mw > 0 ? true : null,
        };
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
        $states = $readings->countBy(fn (PortPoe $reading): string => match ($reading->enabledState()) {
            true => 'enabled',
            false => 'disabled',
            null => 'unknown',
        });
        $reportingDraw = $readings->whereNotNull('consumption_mw');

        return [
            'portCount' => $readings->count(),
            'enabledCount' => $states->get('enabled', 0),
            'disabledCount' => $states->get('disabled', 0),
            'unknownCount' => $states->get('unknown', 0),
            'totalDraw' => $reportingDraw->isEmpty() ? null : $reportingDraw->sum('consumption_mw'),
            'reportingDraw' => $reportingDraw->count(),
        ];
    }
}
