<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Graphs;

use App\Data\Graphing\GraphImage;
use App\Data\Graphing\GraphParameters;
use App\Graphs\AbstractGraph;
use LibreNMS\Enum\ImageFormat;
use LibreNMS\Exceptions\GraphException;
use LibreNMS\Exceptions\NoGraphData;
use LibreNMS\Tests\TestCase;
use RuntimeException;

final class AbstractGraphTest extends TestCase
{
    public function test_errors_from_drawing_become_graph_errors(): void
    {
        $graph = $this->graph(fn (): never => throw new RuntimeException('jpgraph failed'));

        try {
            $graph->render();
            $this->fail('Expected a graph exception');
        } catch (GraphException $graphException) {
            $this->assertSame('Graph Error', $graphException->getMessage());
            $this->assertInstanceOf(RuntimeException::class, $graphException->getPrevious());
        }
    }

    public function test_graph_errors_are_kept(): void
    {
        $this->expectException(NoGraphData::class);

        $this->graph(fn (): never => throw new NoGraphData)->render();
    }

    public function test_image_is_named_after_the_user_title(): void
    {
        $this->assertSame('Core uplink', $this->graph(params: ['graph_title' => 'Core uplink'])->render()->title);
        $this->assertSame('Drawn', $this->graph()->render()->title);
    }

    public function test_drawing_errors_preserve_the_enabled_title(): void
    {
        $error = new NoGraphData;
        $graph = $this->graph(fn (): never => throw $error, ['title' => 'yes']);

        try {
            $graph->render();
            $this->fail('Expected a graph exception');
        } catch (NoGraphData $noGraphData) {
            $this->assertSame($error, $noGraphData);
            $this->assertSame('Device::Test', $noGraphData->graphTitle);
        }
    }

    public function test_unauthorized_graphs_do_not_resolve_the_title(): void
    {
        $graph = $this->graph(params: ['title' => 'yes'], isAuthorized: fn (): bool => false);

        try {
            $graph->render();
            $this->fail('Expected a graph exception');
        } catch (GraphException $graphException) {
            $this->assertNull($graphException->graphTitle);
        }
    }

    public function test_authorization_is_checked_once(): void
    {
        $checks = 0;
        $graph = $this->graph(isAuthorized: function () use (&$checks): bool {
            $checks++;

            return true;
        });

        $graph->authorize();
        $graph->render();

        $this->assertSame(1, $checks);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function graph(?\Closure $draw = null, array $params = [], ?\Closure $isAuthorized = null): AbstractGraph
    {
        $draw ??= fn (): GraphImage => new GraphImage(ImageFormat::Png, 'Drawn', 'image-data');
        $isAuthorized ??= fn (): bool => true;

        return new class(new GraphParameters(['type' => 'device_test', ...$params]), $draw, $isAuthorized) extends AbstractGraph
        {
            public function __construct(GraphParameters $params, private readonly \Closure $drawer, private readonly \Closure $authorizer)
            {
                parent::__construct($params);
            }

            protected function isAuthorized(): bool
            {
                return ($this->authorizer)();
            }

            protected function draw(): GraphImage
            {
                return ($this->drawer)();
            }
        };
    }
}
