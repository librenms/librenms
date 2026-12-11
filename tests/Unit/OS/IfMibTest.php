<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\OS;

use LibreNMS\OS\Traits\IfMib;
use LibreNMS\Tests\TestCase;
use ReflectionClass;
use ReflectionMethod;

final class IfMibTest extends TestCase
{
    public function testOnlyThePortExtensionPointsArePublicOrProtected(): void
    {
        $trait = new ReflectionClass(IfMib::class);
        $methods = [];

        foreach ($trait->getMethods(ReflectionMethod::IS_PUBLIC | ReflectionMethod::IS_PROTECTED) as $method) {
            $methods[$method->getName()] = $method->isPublic() ? 'public' : 'protected';
        }
        ksort($methods);

        $this->assertSame([
            'discoverPortRows' => 'protected',
            'discoverPorts' => 'public',
            'pollPortRows' => 'protected',
            'pollPorts' => 'public',
            'transformPortRows' => 'protected',
        ], $methods);
    }
}
