<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Validations;

use Illuminate\Support\Facades\File;
use LibreNMS\Tests\TestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Configuration\CheckDeprecatedOsDefinitions;

final class DeprecatedOsDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/librenms-os-defs-' . bin2hex(random_bytes(4));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);

        parent::tearDown();
    }

    public function testDisabledWithCleanOsDefinitions(): void
    {
        file_put_contents("$this->dir/clean.yaml", <<<'YAML'
os: clean
text: Clean OS
# bad_if:
#     - commented-out
ports:
    exclude:
        empty_ifDescr: false
        ifDescr:
            - lo0
YAML);

        $this->assertFalse(new CheckDeprecatedOsDefinitions($this->dir)->enabled());
        $this->assertFalse(new CheckDeprecatedOsDefinitions()->enabled());
    }

    public function testFailsWhenLocalYamlUsesRemovedPortSettings(): void
    {
        file_put_contents("$this->dir/local-a.yaml", <<<'YAML'
os: local-a
text: Local A
empty_ifdescr: true
"bad_if":
    - dummy
ifXmcbc: true
YAML);
        file_put_contents("$this->dir/local-b.yaml", <<<'YAML'
os: local-b
text: Local B
bad_ifXEntry:
    - Model-1
polling:
    selected_ports: true
ifname: true
YAML);

        $check = new CheckDeprecatedOsDefinitions($this->dir);
        $this->assertTrue($check->enabled());

        $result = $check->validate();
        $this->assertSame(ValidationResult::FAILURE, $result->getStatus());
        $this->assertSame([
            "$this->dir/local-a.yaml (bad_if, empty_ifdescr, ifXmcbc)",
            "$this->dir/local-b.yaml (bad_ifXEntry, polling.selected_ports, ifname)",
        ], $result->getList());
        $this->assertSame([
            'Update these OS definition files to use the ports.* settings (https://docs.librenms.org/Developing/os/Settings/#ignoring-interfaces):',
            '  Replace bad_if with ports.exclude.ifDescr',
            '  Replace empty_ifdescr with ports.exclude.empty_ifDescr (inverted)',
            '  Remove ifXmcbc (no longer used)',
            '  Replace bad_ifXEntry with ports.ifXTable.broken_hardware',
            '  Replace polling.selected_ports with ports.selected_polling',
            '  Replace ifname with ports.label.source',
        ], $result->getFix());
    }
}
