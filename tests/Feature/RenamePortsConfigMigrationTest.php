<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature;

use App\Facades\LibrenmsConfig;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use LibreNMS\Ports\PortFilter;
use LibreNMS\Tests\DBTestCase;

final class RenamePortsConfigMigrationTest extends DBTestCase
{
    use DatabaseTransactions;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('config')->delete();
        $this->tempDir = sys_get_temp_dir() . '/librenms_ports_migration_test_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testOnlyBadIfCustomizedKeepsDefaultRegexes(): void
    {
        $this->insertConfig('bad_if', ['custom-if']);

        $this->runMigration();

        $this->assertConfigMissing('bad_if');
        $this->assertConfigSame('ports.exclude.ifDescr', ['custom-if', '/^ng[0-9]+$/', '/^sl[0-9]/']);
    }

    public function testOnlyBadIfRegexpCustomizedKeepsDefaultSubstrings(): void
    {
        $this->insertConfig('bad_if_regexp', ['#^lo[0-9]+$#']);

        $this->runMigration();

        $this->assertConfigMissing('bad_if_regexp');

        $migrated = $this->readConfig('ports.exclude.ifDescr');
        $this->assertContains('voip-null', $migrated);
        $this->assertContains('irtual', $migrated);
        $this->assertContains('/^lo[0-9]+$/', $migrated);
        $this->assertNotContains('/^ng[0-9]+$/', $migrated);
    }

    public function testMergedIfDescrEscapesRegexLookalikesAndRewritesDelimiters(): void
    {
        $this->insertConfig('bad_if', ['plain', '/literal/', '/eth0/a']);
        $this->insertConfig('bad_if_regexp', ['~^eth0/0~', '{^vlan[0-9]/1$}i', '#a\\\\/b#']);
        $this->insertConfig('bad_ifname_regexp', ['!^cpu/0!']);
        $this->insertConfig('bad_ifalias_regexp', ['%internal/mgmt%']);

        $this->runMigration();

        $this->assertConfigSame('ports.exclude.ifDescr', [
            'plain',
            '/\/literal\//',
            '/\/eth0\/a/',
            '/^eth0\/0/',
            '/^vlan[0-9]\/1$/i',
            '/a\\\\\/b/',
        ]);
        $this->assertConfigSame('ports.exclude.ifName', ['/^cpu\/0/']);
        $this->assertConfigSame('ports.exclude.ifAlias', ['/internal\/mgmt/']);

        LibrenmsConfig::reloadDefaults();
        LibrenmsConfig::set('ports.exclude.ifDescr', $this->readConfig('ports.exclude.ifDescr'));
        LibrenmsConfig::set('ports.exclude.ifName', $this->readConfig('ports.exclude.ifName'));
        LibrenmsConfig::set('ports.exclude.ifAlias', $this->readConfig('ports.exclude.ifAlias'));

        $filter = new PortFilter('generic');
        $this->assertFalse($filter->accepts(['ifDescr' => 'x/literal/y']));
        $this->assertTrue($filter->accepts(['ifDescr' => 'xliteraly']));
        $this->assertFalse($filter->accepts(['ifDescr' => 'x/eth0/ay']));
        $this->assertFalse($filter->accepts(['ifDescr' => 'eth0/0.10']));
        $this->assertFalse($filter->accepts(['ifDescr' => 'VLAN5/1']));
        $this->assertFalse($filter->accepts(['ifDescr' => 'a\\/b']));
        $this->assertFalse($filter->accepts(['ifDescr' => 'eth0', 'ifName' => 'cpu/0']));
        $this->assertFalse($filter->accepts(['ifDescr' => 'eth0', 'ifAlias' => 'Internal/Mgmt']));
    }

    public function testEmptyIfDescrInversionAndUnchangedDefaultsWriteNothing(): void
    {
        $defaultBadIf = [
            'voip-null', 'virtual-', 'unrouted', 'eobc', 'lp0', '-atm', 'faith0',
            'container', 'async', 'plip', '-physical', 'container', 'unrouted',
            'bluetooth', 'isatap', 'ras', 'qos', 'span rp', 'span sp', 'sslvpn',
            'pppoe-', 'irtual',
        ];

        $this->insertConfig('bad_if', $defaultBadIf);
        $this->insertConfig('empty_ifdescr', false);
        $this->insertConfig('default_port_group', 0);
        $this->insertConfig('ignore_unmapable_port', false);
        $this->insertConfig('polling.selected_ports', false);
        $this->insertConfig('rrdtool_tune', 'false');

        $this->runMigration();

        $this->assertSame(0, DB::table('config')->count());

        // Non-default empty_ifdescr = true inverts to false
        $this->insertConfig('empty_ifdescr', true);

        $this->runMigration();

        $this->assertConfigMissing('empty_ifdescr');
        $this->assertConfigSame('ports.exclude.empty_ifDescr', false);
    }

    public function testExistingPortsRowsAreNotOverwritten(): void
    {
        $this->insertConfig('ports.exclude.ifDescr', ['already-migrated']);
        $this->insertConfig('bad_if', ['legacy-value']);

        $this->runMigration();

        $this->assertConfigMissing('bad_if');
        $this->assertConfigSame('ports.exclude.ifDescr', ['already-migrated']);
    }

    public function testScalarMapAndListSettingsMigrateAndDeleteOldRows(): void
    {
        $this->insertConfig('ignore_unmapable_port', true);
        $this->insertConfig('default_port_group', 4);
        $this->insertConfig('port_descr_parser', 'includes/custom-parser.inc.php');
        $this->insertConfig('rewrite_if', ['cpu' => 'Mgmt']);
        $this->insertConfig('rewrite_if_regexp', ['/^eth/' => 'LAN']);
        $this->insertConfig('polling.selected_ports', true);
        $this->insertConfig('rrdtool_tune', 'true');
        $this->insertConfig('bad_iftype', ['tunnel', '/weird/']);
        $this->insertConfig('bad_ifoperstatus', ['down']);
        $this->insertConfig('good_if', ['FastEthernet', '/keep/']);

        $this->runMigration();

        $this->assertConfigSame('ports.exclude.unmappable', true);
        $this->assertConfigSame('ports.default_group', 4);
        $this->assertConfigSame('ports.description_parser', 'includes/custom-parser.inc.php');
        $this->assertConfigSame('ports.label.rewrite', ['cpu' => 'Mgmt']);
        $this->assertConfigSame('ports.label.rewrite_regexp', ['/^eth/' => 'LAN']);
        $this->assertConfigSame('ports.selected_polling', true);
        $this->assertConfigSame('ports.rrd_tune', true);
        $this->assertConfigSame('ports.exclude.ifType', ['tunnel', '/\/weird\//']);
        $this->assertConfigSame('ports.exclude.ifOperStatus', ['down']);
        $this->assertConfigSame('ports.include.ifDescr', ['FastEthernet', '/\/keep\//']);

        foreach (['ignore_unmapable_port', 'default_port_group', 'port_descr_parser', 'rewrite_if', 'rewrite_if_regexp', 'polling.selected_ports', 'rrdtool_tune', 'bad_iftype', 'bad_ifoperstatus', 'good_if'] as $old) {
            $this->assertConfigMissing($old);
        }
    }

    public function testOsRowsPreserveYamlDefaultsAndExplicitOverrides(): void
    {
        $this->insertConfig('os.edgeos.bad_if', ['eth99']);
        $this->insertConfig('os.ibos.bad_if_regexp', ['#^vlan[0-9]+#']);
        $this->insertConfig('os.fortigate.empty_ifdescr', false);
        $this->insertConfig('os.axos.empty_ifdescr', true); // matches axos default (false)
        $this->insertConfig('os.linux.empty_ifdescr', false); // linux has no default empty_ifDescr
        $this->insertConfig('os.linux.good_if', []); // cancels global include
        $this->insertConfig('os.ios.bad_ifXEntry', ['cisco2901']);
        $this->insertConfig('os.ios.polling.selected_ports', true);
        $this->insertConfig('os.ios.ifname', true);
        $this->insertConfig('os.fortigate.ifname', false);
        $this->insertConfig('os.axos.ifname', true); // matches axos default (ifName)
        $this->insertConfig('os.linux.ifname', false);
        $this->insertConfig('os.linux.ifalias', true);
        $this->insertConfig('os.freebsd.ifindex', true);
        $this->insertConfig('os.ios.rfc1628_compat', true); // out of scope, must stay untouched

        $this->runMigration();

        $this->assertConfigSame('os.edgeos.ports.exclude.ifDescr', [
            'eth99',
            '/^npi[0-9]/',
            '/^loop[0-9]/',
            '/^gre[0-9]/',
            '/^gretap[0-9]/',
        ]);
        $this->assertConfigSame('os.ibos.ports.exclude.ifDescr', [
            'downstream0',
            'Lo0',
            'Null0',
            'system0',
            '/^vlan[0-9]+/',
        ]);
        $this->assertConfigSame('os.fortigate.ports.exclude.empty_ifDescr', true);
        $this->assertConfigMissing('os.axos.ports.exclude.empty_ifDescr');
        $this->assertConfigSame('os.linux.ports.exclude.empty_ifDescr', true);
        $this->assertConfigSame('os.linux.ports.include.ifDescr', []);
        $this->assertConfigSame('os.ios.ports.ifXTable.broken_hardware', ['cisco2901']);
        $this->assertConfigSame('os.ios.ports.selected_polling', true);
        $this->assertConfigSame('os.ios.ports.label.source', 'ifName');
        $this->assertConfigSame('os.fortigate.ports.label.source', 'ifDescr');
        $this->assertConfigMissing('os.axos.ports.label.source');
        $this->assertConfigSame('os.linux.ports.label.source', 'ifAlias');
        $this->assertConfigSame('os.freebsd.ports.label.source', ['ifDescr', 'ifIndex']);
        $this->assertConfigSame('os.ios.rfc1628_compat', true);

        foreach ([
            'os.edgeos.bad_if',
            'os.ibos.bad_if_regexp',
            'os.fortigate.empty_ifdescr',
            'os.axos.empty_ifdescr',
            'os.linux.empty_ifdescr',
            'os.linux.good_if',
            'os.ios.bad_ifXEntry',
            'os.ios.polling.selected_ports',
            'os.ios.ifname',
            'os.fortigate.ifname',
            'os.axos.ifname',
            'os.linux.ifname',
            'os.linux.ifalias',
            'os.freebsd.ifindex',
        ] as $old) {
            $this->assertConfigMissing($old);
        }
    }

    public function testConfigPhpAppendsAndOverridesMigrateOnceToDatabase(): void
    {
        $this->writeConfigPhp(<<<'PHP'
<?php
$config['bad_if'][] = 'custom-append';
$config['bad_if'][] = '/slash-literal/';
$config['bad_ifname_regexp'] = ['#^cpu/0#'];
$config['empty_ifdescr'] = true;
$config['polling']['selected_ports'] = true;
$config['default_port_group'] = 7;
$config['rewrite_if']['eth'] = 'LAN';
$config['os']['edgeos']['bad_if'][] = 'eth99';
$config['os']['ios']['bad_ifXEntry'][] = 'cisco2901';
$config['os']['ciscosb']['bad_ifXEntry'] = ['only-this-model'];
$config['os']['fortigate']['empty_ifdescr'] = false;
$config['os']['axos']['empty_ifdescr'] = true; // matches axos default -> writes nothing
$config['os']['ios']['polling']['selected_ports'] = true;
PHP);

        $this->runMigration();

        $ifDescr = $this->readConfig('ports.exclude.ifDescr');
        $this->assertContains('voip-null', $ifDescr);
        $this->assertContains('custom-append', $ifDescr);
        $this->assertContains('/\/slash\-literal\//', $ifDescr);
        $this->assertContains('/^ng[0-9]+$/', $ifDescr);
        $this->assertContains('/^sl[0-9]/', $ifDescr);

        $this->assertConfigSame('ports.exclude.ifName', ['/^cpu\/0/']);
        $this->assertConfigSame('ports.exclude.empty_ifDescr', false);
        $this->assertConfigSame('ports.selected_polling', true);
        $this->assertConfigSame('ports.default_group', 7);
        $this->assertConfigSame('ports.label.rewrite', ['eth' => 'LAN']);
        $this->assertConfigSame('os.edgeos.ports.exclude.ifDescr', [
            'eth99',
            '/^npi[0-9]/',
            '/^loop[0-9]/',
            '/^gre[0-9]/',
            '/^gretap[0-9]/',
        ]);
        $this->assertConfigSame('os.ios.ports.ifXTable.broken_hardware', ['cisco1941', 'cisco886Va', 'cisco2811', 'cisco2901']);
        $this->assertConfigSame('os.ciscosb.ports.ifXTable.broken_hardware', ['only-this-model']);
        $this->assertConfigSame('os.fortigate.ports.exclude.empty_ifDescr', true);
        $this->assertConfigMissing('os.axos.ports.exclude.empty_ifDescr');
        $this->assertConfigSame('os.ios.ports.selected_polling', true);
        $this->assertConfigMissing('ports.exclude.ifType');
    }

    public function testConfigPhpOverridesDatabaseAndSupportsReplacingOrRemovingDefaults(): void
    {
        $this->insertConfig('bad_if', ['from-db']);
        $this->writeConfigPhp(<<<'PHP'
<?php
$config['bad_if'][] = 'from-config-php';
$config['bad_iftype'] = array_values(array_diff($config['bad_iftype'], ['mpls']));
PHP);

        $this->runMigration();

        $this->assertConfigMissing('bad_if');
        $this->assertConfigSame('ports.exclude.ifDescr', ['from-db', 'from-config-php', '/^ng[0-9]+$/', '/^sl[0-9]/']);

        $ifType = $this->readConfig('ports.exclude.ifType');
        $this->assertContains('voiceEncap', $ifType);
        $this->assertNotContains('mpls', $ifType);
    }

    public function testLegacyDottedChildRowsOverlayDefaultsAndConfigPhpUnset(): void
    {
        $this->insertConfig('bad_if.3', 'legacy-slot');
        $this->insertConfig('rewrite_if.cpu', 'Mgmt');
        $this->insertConfig('rewrite_if_regexp./^eth/', 'LAN');
        $this->insertConfig('os.ibos.bad_if.0', 'custom-first');

        $this->runMigration();

        $ifDescr = $this->readConfig('ports.exclude.ifDescr');
        $this->assertContains('voip-null', $ifDescr);
        $this->assertContains('legacy-slot', $ifDescr);
        $this->assertNotContains('eobc', $ifDescr);
        $this->assertContains('irtual', $ifDescr);
        $this->assertContains('/^ng[0-9]+$/', $ifDescr);

        $this->assertConfigSame('ports.label.rewrite', ['cpu' => 'Mgmt']);
        $this->assertConfigSame('ports.label.rewrite_regexp', ['/^cpu interface/' => 'Mgmt', '/^eth/' => 'LAN']);
        $this->assertConfigSame('os.ibos.ports.exclude.ifDescr', ['custom-first', 'Lo0', 'Null0', 'system0']);
        foreach (['bad_if.3', 'rewrite_if.cpu', 'rewrite_if_regexp./^eth/', 'os.ibos.bad_if.0'] as $old) {
            $this->assertConfigMissing($old);
        }

        // unset($config['bad_if']) clears default substrings while keeping default regexes
        DB::table('config')->delete();
        $this->writeConfigPhp("<?php\nunset(\$config['bad_if']);\n");

        $this->runMigration();

        $this->assertConfigSame('ports.exclude.ifDescr', ['/^ng[0-9]+$/', '/^sl[0-9]/']);
    }

    public function testConfigPhpOsDefaultReadsDiffsAndUnsets(): void
    {
        $this->writeConfigPhp(<<<'PHP'
<?php
$config['os']['ios']['bad_ifXEntry'] = array_diff($config['os']['ios']['bad_ifXEntry'], ['cisco1941']);
$config['os']['ibos']['bad_if'] = array_merge($config['os']['ibos']['bad_if'] ?? [], ['custom-if']);
unset($config['os']['ciscosb']['bad_ifXEntry'][0]);
if (isset($config['os']['axos']['empty_ifdescr'])) {
    // read-only check must not write a DB row
}
PHP);

        $this->runMigration();

        $this->assertConfigSame('os.ios.ports.ifXTable.broken_hardware', ['cisco886Va', 'cisco2811']);
        $this->assertConfigSame('os.ibos.ports.exclude.ifDescr', ['downstream0', 'Lo0', 'Null0', 'system0', 'custom-if']);
        $ciscosb = $this->readConfig('os.ciscosb.ports.ifXTable.broken_hardware');
        $this->assertNotContains('SF300-24', $ciscosb);
        $this->assertContains('SF300-24P', $ciscosb);
        $this->assertConfigMissing('os.axos.ports.exclude.empty_ifDescr');

        // unset($config['os']['ios']['bad_ifXEntry']) clears OS defaults to []; unset on scalar flag disables it
        DB::table('config')->delete();
        $this->writeConfigPhp("<?php\nunset(\$config['os']['ios']['bad_ifXEntry'], \$config['os']['fortigate']['ifname']);\n");

        $this->runMigration();

        $this->assertConfigSame('os.ios.ports.ifXTable.broken_hardware', []);
        $this->assertConfigSame('os.fortigate.ports.label.source', 'ifDescr');
    }

    private function writeConfigPhp(string $php): void
    {
        file_put_contents("$this->tempDir/config.php", $php);
    }

    private function insertConfig(string $name, mixed $value): void
    {
        DB::table('config')->updateOrInsert(
            ['config_name' => $name],
            ['config_value' => json_encode($value, JSON_UNESCAPED_SLASHES)],
        );
    }

    private function readConfig(string $name): mixed
    {
        $raw = DB::table('config')->where('config_name', $name)->value('config_value');
        $this->assertNotNull($raw, "Expected config row '$name' to exist");

        return json_decode((string) $raw, true);
    }

    private function assertConfigSame(string $name, mixed $expected): void
    {
        $this->assertSame($expected, $this->readConfig($name));
    }

    private function assertConfigMissing(string $name): void
    {
        $this->assertFalse(
            DB::table('config')->where('config_name', $name)->exists(),
            "Expected config row '$name' not to exist",
        );
    }

    private function runMigration(): void
    {
        $migration = require base_path('database/migrations/2026_12_17_115245_rename_ports_config.php');
        $migration->configPhpPath = "$this->tempDir/config.php";
        $migration->up();
    }
}
