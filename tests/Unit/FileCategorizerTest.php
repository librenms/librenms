<?php

declare(strict_types=1);

/**
 * FileCategorizerTest.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2020 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use Illuminate\Support\Arr;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\FileCategorizer;

final class FileCategorizerTest extends TestCase
{
    public function testEmptyFiles(): void
    {
        $cat = new FileCategorizer();
        $this->assertEquals($this->getCategorySkeleton(), $cat->categorize());
    }

    public function testIgnoredFiles(): void
    {
        $this->assertCategorized([], [
            'docs/Nothing.md',
            'none',
            'includes/something.yaml',
            'html/test.css',
            'falsepythonpy',
            'falsephp',
            'falsebash',
            'resource',
            'vendor/misc/composer.lock',
            '/mibs/3com',
        ]);
    }

    public function testPhpFiles(): void
    {
        $this->assertCategorized([
            'php' => [
                'includes/polling/sensors.inc.php',
                'misc/test.php',
                'app/Http/Kernel.php',
                'LibreNMS/Modules/Mpls.php',
            ],
        ]);
    }

    public function testDocsFiles(): void
    {
        $this->assertCategorized([
            'docs' => [
                'doc/CNAME',
                'doc/Developing/Creating-Release.md',
                'mkdocs.yml',
            ],
        ]);
    }

    public function testPython(): void
    {
        $this->assertCategorized([
            'python' => [
                'python.py',
                'LibreNMS/__init__.py',
            ],
        ]);
    }

    public function testBash(): void
    {
        $this->assertCategorized([
            'bash' => [
                'daily.sh',
                'scripts/deploy-docs.sh',
            ],
        ]);
    }

    public function testSvg(): void
    {
        $this->assertCategorized([
            'svg' => [
                'html/images/os/zte.svg',
                'html/images/logos/zyxel.svg',
                'html/svg/403.svg',
            ],
        ]);
    }

    public function testResources(): void
    {
        $this->assertCategorized([
            'resources' => [
                'resources/js/app.js',
                'resources/js/components/alpine/settings.js',
                'resources/views/layouts/librenmsv1.blade.php',
            ],
            'php' => [
                'resources/views/layouts/librenmsv1.blade.php',
            ],
        ]);
    }

    public function testOsFiles(): void
    {
        $this->assertCategorized([
            'os' => ['ftd', '3com', 'adva_fsp150', 'saf-integra-b'],
            'os-files' => [
                'tests/data/ftd.json',
                'tests/data/3com_4200.json',
                'tests/data/adva_fsp150_ge114pro.json',
                'tests/data/saf-integra-b.json',
            ],
        ]);

        $this->assertCategorized([
            'os' => ['ciscowap', 'xos', 'ciscosb', 'linux'],
            'os-files' => [
                'tests/snmpsim/ciscowap.snmprec',
                'tests/snmpsim/xos_x480.snmprec',
                'tests/snmpsim/ciscosb_esw540_8p.snmprec',
                'tests/snmpsim/linux_fbsd-nfs-client-v1.snmprec',
            ],
        ]);

        $this->assertCategorized([
            'os' => ['arris-c4', 'ios'],
            'os-files' => [
                'includes/discovery/sensors/temperature/arris-c4.inc.php',
                'includes/polling/entity-physical/ios.inc.php',
            ],
            'php' => [
                'includes/discovery/sensors/temperature/arris-c4.inc.php',
                'includes/polling/entity-physical/ios.inc.php',
            ],
        ]);

        $this->assertCategorized([
            'os' => ['3com', 'arris-dsr4410md', 'adva_fsp3kr7', 'xirrus_aos'],
            'os-files' => [
                'LibreNMS/OS/ThreeCom.php',
                'LibreNMS/OS/ArrisDsr4410md.php',
                'LibreNMS/OS/AdvaFsp3kr7.php',
                'LibreNMS/OS/XirrusAos.php',
            ],
            'php' => [
                'LibreNMS/OS/ThreeCom.php',
                'LibreNMS/OS/ArrisDsr4410md.php',
                'LibreNMS/OS/AdvaFsp3kr7.php',
                'LibreNMS/OS/XirrusAos.php',
            ],
        ]);

        $this->assertCategorized([
            'os' => ['dlink', 'eltex-olt'],
            'os-files' => [
                'resources/definitions/os_detection/dlink.yaml',
                'resources/definitions/os_discovery/eltex-olt.yaml',
            ],
        ]);
    }

    public function testFullChecks(): void
    {
        $this->assertCategorized(['full-checks' => ['composer.lock']]);
        $this->assertCategorized(['full-checks' => ['.github/workflows/test.yml']], ['other', '.github/workflows/test.yml']);

        $this->assertCategorized([
            'os' => ['3com', 'calix', 'ptp650', 'dd-wrt', 'arista_eos'],
            'os-files' => [
                'tests/data/3com.json',
                'tests/snmpsim/calix.snmprec',
                'LibreNMS/OS/Ptp650.php',
                'resources/definitions/os_detection/dd-wrt.yaml',
                'resources/definitions/os_discovery/arista_eos.yaml',
            ],
            'php' => [
                'LibreNMS/OS/Ptp650.php',
            ],
            'full-checks' => [true],
        ], [
            'tests/data/3com.json',
            'tests/snmpsim/calix.snmprec',
            'LibreNMS/OS/Ptp650.php',
            'resources/definitions/os_detection/dd-wrt.yaml',
            'resources/definitions/os_discovery/arista_eos.yaml',
        ]);
    }

    private function assertCategorized(array $expected, $input = null, $message = ''): void
    {
        $files = $input ?? array_unique(Arr::flatten(Arr::except($expected, ['os']))); // os is a virtual category
        $expected = array_merge($this->getCategorySkeleton(), $expected);

        $this->assertEquals($expected, new FileCategorizer($files)->categorize(), $message);
    }

    public function testSharedDiscoveryFragments(): void
    {
        $discoveryDir = sys_get_temp_dir() . '/librenms-file-categorizer-' . uniqid('', true);
        mkdir("$discoveryDir/shared/cisco", 0777, true);

        try {
            file_put_contents("$discoveryDir/os-one.yaml", "include:\n    - power-ethernet-mib\n    - cisco/hsrp\n");
            file_put_contents("$discoveryDir/os-two.yaml", "'include': [power-ethernet-mib]\n");
            file_put_contents("$discoveryDir/os-three.yaml", "include:\n    - wide-fragment\n");
            file_put_contents("$discoveryDir/os-four.yaml", "include:\n    - wide-fragment\n");
            file_put_contents("$discoveryDir/os-five.yaml", "include:\n    - wide-fragment\n");
            file_put_contents("$discoveryDir/os-six.yaml", "include:\n    - wide-fragment\n");
            file_put_contents("$discoveryDir/os-seven.yaml", "include:\n    - wide-fragment\n");

            $shared = 'resources/definitions/os_discovery/shared/power-ethernet-mib.yaml';
            $result = new FileCategorizer([$shared], $discoveryDir)->categorize();
            $this->assertSame(['os-one', 'os-two'], $result['os']);
            $this->assertSame([$shared], $result['os-files']);
            $this->assertSame([], $result['full-checks']);

            $nested = 'resources/definitions/os_discovery/shared/cisco/hsrp.yaml';
            $nestedResult = new FileCategorizer([$nested], $discoveryDir)->categorize();
            $this->assertSame(['os-one'], $nestedResult['os']);
            $this->assertSame([$nested], $nestedResult['os-files']);
            $this->assertSame([], $nestedResult['full-checks']);

            $wide = 'resources/definitions/os_discovery/shared/wide-fragment.yaml';
            $wideResult = new FileCategorizer([$wide], $discoveryDir)->categorize();
            $this->assertSame(['os-five', 'os-four', 'os-seven', 'os-six', 'os-three'], $wideResult['os']);
            $this->assertSame([true], $wideResult['full-checks']);

            $unused = 'resources/definitions/os_discovery/shared/unused.yaml';
            $unusedResult = new FileCategorizer([$unused], $discoveryDir)->categorize();
            $this->assertSame([], $unusedResult['os']);
            $this->assertSame([], $unusedResult['os-files']);
            $this->assertSame([$unused], $unusedResult['full-checks']);
        } finally {
            array_map(unlink(...), glob("$discoveryDir/*.yaml") ?: []);
            rmdir("$discoveryDir/shared/cisco");
            rmdir("$discoveryDir/shared");
            rmdir($discoveryDir);
        }
    }

    /**
     * @return array<string, array{}>
     */
    private function getCategorySkeleton(): array
    {
        return [
            'php' => [],
            'docs' => [],
            'python' => [],
            'bash' => [],
            'svg' => [],
            'resources' => [],
            'full-checks' => [],
            'os-files' => [],
            'os' => [],
        ];
    }
}
