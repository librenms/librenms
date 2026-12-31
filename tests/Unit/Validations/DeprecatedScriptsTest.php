<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit\Validations;

use LibreNMS\Tests\TestCase;
use LibreNMS\ValidationResult;
use LibreNMS\Validations\Configuration\CheckDeprecatedScripts;

final class DeprecatedScriptsTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'librenms-cron-');
    }

    protected function tearDown(): void
    {
        unlink($this->file);

        parent::tearDown();
    }

    public function testDisabledWithoutDeprecatedScripts(): void
    {
        file_put_contents($this->file, implode(PHP_EOL, [
            '# */5 * * * * librenms /opt/librenms/poller.php -h all',
            ';ExecStart=/opt/librenms/poller.php -h all',
            '*/5 * * * * librenms /opt/librenms/cronic /opt/librenms/poller-wrapper.py 16',
            '33 */6 * * * librenms /opt/librenms/cronic /opt/librenms/discovery-wrapper.py 1',
        ]));

        $this->assertFalse(new CheckDeprecatedScripts([$this->file, '/nonexistent/cron'])->enabled());
    }

    public function testWarnsWithTheEntries(): void
    {
        file_put_contents($this->file, implode(PHP_EOL, [
            '*/5 * * * * librenms /opt/librenms/poller-wrapper.py 16',
            '33 */6 * * * librenms /opt/librenms/discovery.php -h new',
            '0 * * * * root /opt/librenms/scripts/gen_smokeping.php > /etc/smokeping/librenms-targets',
        ]));

        $check = new CheckDeprecatedScripts([$this->file]);
        $this->assertTrue($check->enabled());

        $result = $check->validate();
        $this->assertSame(ValidationResult::WARNING, $result->getStatus());
        $this->assertSame([
            "$this->file:2: 33 */6 * * * librenms /opt/librenms/discovery.php -h new",
            "$this->file:3: 0 * * * * root /opt/librenms/scripts/gen_smokeping.php > /etc/smokeping/librenms-targets",
        ], $result->getList());
        $this->assertSame([
            'Replace discovery.php -h <devices> with lnms device:discover <devices>',
            'Replace gen_smokeping.php with lnms smokeping:generate --targets --no-header --no-dns --single-process --compat',
        ], $result->getFix());
    }
}
