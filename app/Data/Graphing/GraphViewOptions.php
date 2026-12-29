<?php

namespace App\Data\Graphing;

/**
 * How graphs drawn in the browser are drawn. The preferences are the viewer's taste and saved for all of their graphs,
 * the rest is how one graph is being looked at and kept in its address only.
 */
readonly class GraphViewOptions
{
    public const array STACKING = ['graph', 'stack', 'combined', 'unstacked'];
    public const array LINE_STYLES = ['stepped', 'linear', 'smooth'];
    public const array SCALES = ['graph', 'fit', 'log'];
    public const array COLUMNS = ['now', 'min', 'max', 'avg', 'p95'];
    public const array DEFAULT_COLUMNS = ['now', 'min', 'max', 'avg'];
    public const int MIN_HEIGHT = 120;
    public const int MAX_HEIGHT = 2000;
    public const float MIN_WIDTH = 0.2;
    /** of one graph, shared in its address and never saved */
    public const array ADDRESS = ['split_axis', 'stacking', 'scale'];
    /** saved for all the graphs of a user */
    public const array PREFERENCES = ['range', 'line_style', 'columns', 'hidden_percentiles', 'width', 'height'];

    /**
     * @param  bool  $range  shade between the min and max of each line
     * @param  bool  $split_axis  draw opposing series below zero, else above zero
     * @param  string  $stacking  graph: as the graph defines, stack: by direction, combined: both sides together, unstacked: none
     * @param  string  $scale  graph: as the graph defines, fit: to the data, log: logarithmic
     * @param  list<string>  $columns  legend columns
     * @param  list<float>  $hidden_percentiles  legend columns of the percentiles of graphs the viewer hid, the others are shown
     * @param  ?float  $width  of the space for the graph, null to fill it
     * @param  ?int  $height  in pixels, null to follow the width
     * @param  string  $line_style  how adjacent samples are connected
     */
    public function __construct(
        public bool $range = true,
        public bool $split_axis = true,
        public string $stacking = 'graph',
        public string $scale = 'graph',
        public array $columns = self::DEFAULT_COLUMNS,
        public array $hidden_percentiles = [],
        public ?float $width = null,
        public ?int $height = null,
        public string $line_style = 'stepped',
    ) {
    }

    /**
     * The saved preferences, unknown or missing values are the defaults. What only the address holds is the default.
     */
    public static function fromPreference(mixed $value): self
    {
        if (! is_array($value)) {
            return new self;
        }

        $columns = is_array($value['columns'] ?? null)
            ? array_values(array_intersect(self::COLUMNS, $value['columns']))
            : self::DEFAULT_COLUMNS;
        $height = is_numeric($value['height'] ?? null) ? (int) $value['height'] : null;
        $width = is_numeric($value['width'] ?? null) ? (float) $value['width'] : null;
        $sized = $height !== null && $height >= self::MIN_HEIGHT && $height <= self::MAX_HEIGHT;

        return new self(
            range: is_bool($value['range'] ?? null) ? $value['range'] : true,
            line_style: in_array($value['line_style'] ?? null, self::LINE_STYLES, true) ? $value['line_style'] : 'stepped',
            columns: $columns,
            hidden_percentiles: self::percentiles($value['hidden_percentiles'] ?? null),
            width: $sized && $width !== null ? max(self::MIN_WIDTH, min($width, 1.0)) : null,
            height: $sized ? $height : null,
        );
    }

    /**
     * The percentiles of a stored list, those that are not percentiles are left out
     *
     * @return list<float>
     */
    private static function percentiles(mixed $value): array
    {
        $percentiles = array_filter(is_array($value) ? $value : [], fn ($percentile): bool => is_numeric($percentile) && $percentile >= 0 && $percentile <= 100);

        return array_values(array_unique(array_map(floatval(...), $percentiles)));
    }

    /**
     * How the address shows this graph, so a shared address looks the same to everyone. What it leaves out is the default.
     *
     * @param  array<string, mixed>  $query
     */
    public function withAddress(array $query, bool $defaultSplitAxis = true): self
    {
        $splitAxisParam = $query['split_axis'] ?? null;
        $splitAxis = $splitAxisParam === null
            ? $defaultSplitAxis
            : ! in_array((string) $splitAxisParam, ['0', 'no', 'false'], true);
        $stacking = in_array($query['stacking'] ?? null, self::STACKING, true) ? $query['stacking'] : 'graph';
        if ($splitAxis && $stacking === 'combined') {
            $stacking = 'stack';
        }

        return new self(
            range: $this->range,
            split_axis: $splitAxis,
            stacking: $stacking,
            scale: in_array($query['scale'] ?? null, self::SCALES, true) ? $query['scale'] : 'graph',
            columns: $this->columns,
            hidden_percentiles: $this->hidden_percentiles,
            width: $this->width,
            height: $this->height,
            line_style: $this->line_style,
        );
    }

    /**
     * @return array<string, mixed> the options of one graph as they are when its address has none
     */
    public static function addressDefaults(bool $splitAxis = true): array
    {
        return array_intersect_key(get_object_vars(new self(split_axis: $splitAxis)), array_flip(self::ADDRESS));
    }

    /**
     * @return array<string, mixed> the preferences of a user who saved none
     */
    public static function preferenceDefaults(): array
    {
        return array_intersect_key(get_object_vars(new self), array_flip(self::PREFERENCES));
    }

    /**
     * Validation rules for the stored preference, its value is under the prefix.
     *
     * @return array<string, string>
     */
    public static function rules(string $prefix): array
    {
        return [
            "$prefix.range" => 'sometimes|boolean',
            "$prefix.line_style" => 'sometimes|in:' . implode(',', self::LINE_STYLES),
            "$prefix.columns" => 'sometimes|array',
            "$prefix.columns.*" => 'in:' . implode(',', self::COLUMNS),
            "$prefix.hidden_percentiles" => 'sometimes|array',
            "$prefix.hidden_percentiles.*" => 'numeric|between:0,100',
            "$prefix.width" => 'nullable|numeric|between:' . self::MIN_WIDTH . ',1',
            "$prefix.height" => 'nullable|integer|between:' . self::MIN_HEIGHT . ',' . self::MAX_HEIGHT,
        ];
    }
}
