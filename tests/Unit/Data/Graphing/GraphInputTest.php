<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Data\Graphing;

use App\Data\Graphing\GraphInput;
use LibreNMS\Tests\TestCase;

final class GraphInputTest extends TestCase
{
    public function test_it_parses_strict_types(): void
    {
        $vars = new GraphInput(['id' => '12', 'list' => '1,2', 'arr' => [1], 'f' => '0.5', 'yes' => 'yes', 'off' => 'off', 'bad' => 'maybe', 'n' => 5]);

        $this->assertSame(12, $vars->int('id'));
        $this->assertNull($vars->int('list'));
        $this->assertNull($vars->int('arr'));
        $this->assertNull($vars->int('missing'));
        $this->assertEqualsWithDelta(0.5, $vars->float('f'), PHP_FLOAT_EPSILON);
        $this->assertTrue($vars->bool('yes'));
        $this->assertFalse($vars->bool('off'));
        $this->assertNull($vars->bool('bad'));
        $this->assertSame('5', $vars->string('n'));
        $this->assertNull($vars->string('arr'));
    }
}
