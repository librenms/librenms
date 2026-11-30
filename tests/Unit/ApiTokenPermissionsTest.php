<?php

namespace LibreNMS\Tests\Unit;

use LibreNMS\Tests\TestCase;
use LibreNMS\Util\ApiTokenPermissions;

final class ApiTokenPermissionsTest extends TestCase
{
    public function testFullSelectionCollapsesToWildcard(): void
    {
        $this->assertSame(['*'], ApiTokenPermissions::abilitiesFromSelection(ApiTokenPermissions::METHODS, []));
    }

    public function testReadOnlySelectionProducesGetOnly(): void
    {
        $this->assertSame(['GET'], ApiTokenPermissions::abilitiesFromSelection(['GET'], []));
    }

    public function testResourceSelectionIsPrefixed(): void
    {
        $abilities = ApiTokenPermissions::abilitiesFromSelection(['GET'], ['devices', 'ports']);

        $this->assertSame(['GET', 'resource:devices', 'resource:ports'], $abilities);
    }

    public function testUnknownMethodsAndResourcesAreDropped(): void
    {
        $abilities = ApiTokenPermissions::abilitiesFromSelection(['GET', 'TRACE'], ['devices', 'not-a-real-resource']);

        $this->assertSame(['GET', 'resource:devices'], $abilities);
    }

    public function testMethodsAndResourcesRoundTripFromAbilities(): void
    {
        $abilities = ['GET', 'POST', 'resource:devices', 'resource:alerts'];

        $this->assertSame(['GET', 'POST'], ApiTokenPermissions::methodsFromAbilities($abilities));
        $this->assertSame(['devices', 'alerts'], ApiTokenPermissions::resourcesFromAbilities($abilities));
    }

    public function testWildcardReportsAllMethodsAndNoResourceRestriction(): void
    {
        $this->assertSame(ApiTokenPermissions::METHODS, ApiTokenPermissions::methodsFromAbilities(['*']));
        $this->assertSame([], ApiTokenPermissions::resourcesFromAbilities(['*']));
    }

    public function testDescribeWildcard(): void
    {
        $this->assertSame('Full access', ApiTokenPermissions::describe(['*']));
    }

    public function testDescribeReadOnly(): void
    {
        $this->assertSame('Read-only', ApiTokenPermissions::describe(['GET']));
    }

    public function testDescribeReadOnlyScopedToResources(): void
    {
        $this->assertSame('Read-only — Devices, Ports', ApiTokenPermissions::describe(['GET', 'resource:devices', 'resource:ports']));
    }

    public function testDescribeNoMethodsAllowed(): void
    {
        $this->assertSame('No methods allowed — Devices', ApiTokenPermissions::describe(['resource:devices']));
    }

    public function testResourceOptionsMatchConfig(): void
    {
        $options = ApiTokenPermissions::resourceOptions();

        $this->assertNotEmpty($options);
        $this->assertContains(['key' => 'devices', 'label' => 'Devices'], $options);
    }

    public function testResourceKeyForNullRouteIsNull(): void
    {
        $this->assertNull(ApiTokenPermissions::resourceKeyForRoute(null));
    }
}
