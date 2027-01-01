<?php

namespace App\View\Components;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\Port;
use Illuminate\View\Component;
use Illuminate\View\View;

class GraphRow extends Component
{
    public bool $responsive;
    public ?int $rowWidth;
    /** @var array<string, int> */
    public array $graphColumns;

    /**
     * Create a new component instance.
     *
     * @param  int|string  $columns  Either a number or 'responsive' aka auto columns
     */
    public function __construct(
        public string $type = '',
        public ?string $title = null,
        public string $loading = 'eager',
        public string $aspect = 'normal',
        public int|string $columns = 2,
        public ?array $graphs = null,
        public int $absoluteSize = 0,
        public int|Device|null $device = null,
        public int|Port|null $port = null,
    ) {
        $this->graphs ??= self::defaultPeriods();
        $this->responsive = $columns == 'responsive';
        $this->rowWidth = $this->calculateRowWidth((int) $columns);
        $this->graphColumns = $this->responsive ? ['sm' => 2, 'lg' => 4] : [];
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View
    {
        return view('components.graph-row');
    }

    /** @return list<array{from: int}> */
    private static function defaultPeriods(): array
    {
        if (session('widescreen')) {
            $periods = LibrenmsConfig::get('graphs.mini.widescreen', []);
        } else {
            $periods = LibrenmsConfig::get('graphs.mini.normal', []);
        }

        $graphs = [];
        foreach ($periods as $period => $text) {
            $graphs[] = ['from' => LibrenmsConfig::get("time.$period")];
        }

        return $graphs;
    }

    private function calculateRowWidth(int $columns): ?int
    {
        if ($this->responsive) {
            return null;
        }

        $max = max(array_column($this->graphs, 'width') + [0]);

        if (! $max) {
            $max = $this->aspect === 'wide' ? Graph::DEFAULT_WIDE_WIDTH : Graph::DEFAULT_NORMAL_WIDTH;
        }

        // width * columns, unless there is less graphs than columns
        return $max * min($columns, count($this->graphs));
    }
}
