<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use App\Models\EntPhysical;
use Illuminate\Support\Collection;
use LibreNMS\OS\Junos;
use LibreNMS\Tests\TestCase;

final class JunosEntityPhysicalTest extends TestCase
{
    public function testOpticsAreMovedToThePicOfTheirLocation(): void
    {
        $entities = new Collection([
            $this->entity(22, 'container', 1, 'FPC: MPC7E 3D MRATE-12xQSFPP-XGE-XLGE-CGE @ 1/*/*'),
            $this->entity(23, 'container', 1, 'FPC: MPC 3D 16x 10GE @ 2/*/*'),
            $this->entity(67, 'module', 22, 'PIC: MRATE-6xQSFPP-XGE-XLGE-CGE @ 1/0/*'),
            $this->entity(71, 'module', 23, 'PIC: 4x 10GE(LAN) SFP+ @ 2/0/*'),
            $this->entity(889, 'port', 71, 'QSFP-100GBASE-LR4 @ 1/0/2'), // PIC of another FPC
            $this->entity(890, 'port', 75, 'QSFP-100GBASE-LR4 @ 1/0/3'), // does not exist
            $this->entity(1271, 'port', 71, 'SFP+-10G-SR @ 2/0/0'),
            $this->entity(1300, 'port', 71, 'SFP+-10G-SR @ 3/0/0'), // no PIC with this location
        ]);

        $this->assertEquals([
            22 => 1,
            23 => 1,
            67 => 22,
            71 => 23,
            889 => 67,
            890 => 67,
            1271 => 71,
            1300 => 71,
        ], Junos::repairPortParents($entities)->pluck('entPhysicalContainedIn', 'entPhysicalIndex')->all());
    }

    private function entity(int $index, string $class, int $parent, string $descr): EntPhysical
    {
        return new EntPhysical([
            'entPhysicalIndex' => $index,
            'entPhysicalClass' => $class,
            'entPhysicalContainedIn' => $parent,
            'entPhysicalDescr' => $descr,
        ]);
    }
}
