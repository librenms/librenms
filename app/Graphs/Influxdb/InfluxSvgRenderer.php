<?php

namespace App\Graphs\Influxdb;

use App\Data\Graphing\DataSeries;
use App\Data\Graphing\GraphDataSeries;
use App\Data\Graphing\GraphImage;
use App\Data\Graphing\GraphOptions;
use App\Data\Graphing\GraphParameters;
use App\Data\Graphing\SeriesReaderInterface;
use App\Data\Graphing\SeriesSum;
use App\Data\TimeSeries\SeriesData;
use App\Facades\LibrenmsConfig;
use App\Graphs\Rrd\GraphTheme;
use LibreNMS\Enum\ImageFormat;
use LibreNMS\Exceptions\GraphException;
use LibreNMS\Exceptions\NoGraphData;

/**
 * Draws an image of the series of a graph read from InfluxDB V2.
 * The series keep the colors and labels of the theme the rrdtool graphs use.
 * The chart is drawn as SVG, which the pages embed as they do any other graph image.
 */
class InfluxSvgRenderer
{
    private const int TITLE_HEIGHT = 18;
    private const int LEGEND_ROW_HEIGHT = 16;
    private const int MAX_LEGEND_ROWS = 5;
    private const int AXIS_LINES = 4;

    public function __construct(private readonly GraphParameters $params)
    {
    }

    /**
     * @param  array<string, DataSeries|SeriesSum>  $series
     *
     * @throws GraphException
     */
    public function render(string $title, array $series, GraphOptions $options, SeriesReaderInterface $reader): GraphImage
    {
        $data = $reader->read($series, $this->params->from, $this->params->to, $this->params->width);

        if ($data->series === []) {
            throw new NoGraphData(__('graph.errors.no_data'));
        }

        $theme = new GraphTheme($this->params->isDark(), $options->palette);
        $invert = ! LibrenmsConfig::get('webui.graph_stacked');
        $chart = GraphDataSeries::fromReadings($series, $data, $theme, $invert, $this->params->to - $this->params->from);

        return new GraphImage(ImageFormat::Svg, $title, $this->svg($title, $data, $chart, $options));
    }

    /**
     * @param  list<GraphDataSeries>  $chart
     */
    private function svg(string $title, SeriesData $data, array $chart, GraphOptions $options): string
    {
        $dark = $this->params->isDark();
        $width = $this->params->width;
        $show_title = $this->params->visible('title') && $title !== '';

        $plot_height = max(40, $this->params->height - $show_title * self::TITLE_HEIGHT - self::MAX_LEGEND_ROWS * self::LEGEND_ROW_HEIGHT);
        $rows = max(1, (int) ceil(min(self::MAX_LEGEND_ROWS, count($chart)) / 2));
        $height = $show_title * self::TITLE_HEIGHT + $plot_height + $rows * self::LEGEND_ROW_HEIGHT + 4;

        [$min, $max] = $this->bounds($chart, $options);
        $range = max(1e-9, $max - $min);

        $font_color = $dark ? '#d0d0d0' : '#555555';
        $grid_color = $dark ? '#383838' : '#e0e0e0';
        $background = $dark ? '#292b2e' : '#ffffff';

        $left = 6;
        $right = $width - 6;
        $top = $show_title * self::TITLE_HEIGHT + 6;
        $bottom = $top + $plot_height - 6;

        $x = fn (int $index) => $left + ($right - $left) * $index / max(1, count($data->timestamps) - 1);
        $y = fn (float $value) => $bottom - ($bottom - $top) * ($value - $min) / $range;

        $out = [sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" width="%d" height="%d" viewBox="0 0 %d %d" role="img" aria-label="%s">',
            $width,
            $height,
            $width,
            $height,
            htmlspecialchars($title, ENT_QUOTES),
        )];
        $out[] = sprintf('<rect width="%d" height="%d" fill="%s"/>', $width, $height, $background);

        if ($show_title) {
            $out[] = sprintf(
                '<text x="50%%" y="13" text-anchor="middle" font-family="sans-serif" font-size="12" fill="%s">%s</text>',
                $font_color,
                htmlspecialchars($title, ENT_QUOTES),
            );
        }

        // grid lines with their values on the right edge
        for ($i = 0; $i <= self::AXIS_LINES; $i++) {
            $value = $min + $range * $i / self::AXIS_LINES;
            $line_y = round($y($value)) + 0.5;
            $out[] = sprintf('<line x1="%d" y1="%.1f" x2="%d" y2="%.1f" stroke="%s"/>', $left, $line_y, $right, $line_y, $grid_color);
            $out[] = sprintf(
                '<text x="%d" y="%.1f" text-anchor="end" font-family="sans-serif" font-size="9" fill="%s">%s</text>',
                $right,
                max($top + 7, $line_y - 2),
                $font_color,
                htmlspecialchars(self::format($value, $options->base ?? 1000), ENT_QUOTES),
            );
        }

        // one polyline per series, broken where a value is missing
        foreach ($chart as $series) {
            if ($series->legendOnly) {
                continue;
            }

            $points = [];
            $line = [];
            foreach ($data->timestamps as $index => $time) {
                $value = $series->avg[$index] ?? null;
                if ($value === null) {
                    if (count($line) > 1) {
                        $points[] = implode(' ', $line);
                    }
                    $line = [];
                    continue;
                }
                $line[] = sprintf('%.1f,%.1f', $x($index), $y($value));
            }
            if (count($line) > 1) {
                $points[] = implode(' ', $line);
            }

            foreach ($points as $line_points) {
                $out[] = sprintf(
                    '<polyline fill="none" stroke="%s" stroke-width="1.5" points="%s"/>',
                    $series->color ?? '#888888',
                    $line_points,
                );
            }
        }

        // legend of the series below the plot, two per row
        $legend_top = $top + $plot_height - 6;
        $column_width = intdiv($width, 2);
        foreach ($chart as $index => $series) {
            $row = intdiv($index, 2);
            if ($row >= $rows) {
                break;
            }
            $legend_x = ($index % 2) * $column_width + 6;
            $legend_y = $legend_top + 8 + $row * self::LEGEND_ROW_HEIGHT;
            $last = null;
            foreach ($series->avg as $value) {
                if ($value !== null) {
                    $last = $value;
                }
            }
            $text = $series->label;
            if ($last !== null) {
                $text .= ' ' . self::format($last, $options->base ?? 1000) . ($series->unit !== '' ? $series->unit : '');
            }

            $out[] = sprintf('<rect x="%d" y="%d" width="10" height="3" fill="%s"/>', $legend_x, $legend_y - 3, $series->color ?? '#888888');
            $out[] = sprintf(
                '<text x="%d" y="%d" font-family="sans-serif" font-size="10" fill="%s">%s</text>',
                $legend_x + 14,
                $legend_y,
                $font_color,
                htmlspecialchars($text, ENT_QUOTES),
            );
        }

        $out[] = '</svg>';

        return implode('', $out);
    }

    /**
     * The value bounds of the graph: the requested limits over the data range
     *
     * @param  list<GraphDataSeries>  $chart
     * @return array{0: float, 1: float}
     */
    private function bounds(array $chart, GraphOptions $options): array
    {
        $min = $options->scaleMin ?? $this->params->scale_min;
        $max = $options->scaleMax ?? $this->params->scale_max;

        foreach ($chart as $series) {
            foreach ([$series->avg, $series->min, $series->max] as $values) {
                foreach (($values ?? []) as $value) {
                    if ($value === null) {
                        continue;
                    }
                    $min = $min === null ? $value : min($min, $value);
                    $max = $max === null ? $value : max($max, $value);
                }
            }
        }

        if ($min === null || $max === null) {
            return [0, 1];
        }

        if ($min == $max) {
            $max = $min + 1;
        }

        return [(float) $min, (float) $max];
    }

    /**
     * A value with an SI prefix, as rrdtool labels the axis
     */
    private static function format(float $value, int $base): string
    {
        $steps = $base === 1024 ? [1024 ** 4 => 'T', 1024 ** 3 => 'G', 1024 ** 2 => 'M', 1024 => 'k'] : [1e12 => 'T', 1e9 => 'G', 1e6 => 'M', 1e3 => 'k'];

        foreach ($steps as $factor => $suffix) {
            if (abs($value) >= $factor) {
                return rtrim(rtrim(sprintf('%.2f', $value / $factor), '0'), '.') . $suffix;
            }
        }

        return rtrim(rtrim(sprintf('%.2f', $value), '0'), '.');
    }
}