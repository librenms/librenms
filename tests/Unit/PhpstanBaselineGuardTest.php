<?php

namespace LibreNMS\Tests\Unit;

use LibreNMS\Tests\TestCase;
use Symfony\Component\Process\Process;

final class PhpstanBaselineGuardTest extends TestCase
{
    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);

        parent::tearDown();
    }

    public function testUnchangedBaselinePasses(): void
    {
        $baseline = $this->baseline(['a.php' => 2]);

        $this->assertSame(0, $this->guard($baseline, $baseline)->getExitCode());
    }

    public function testMovedEntriesPass(): void
    {
        $old = $this->baseline(['a.php' => 2, 'b.php' => 1]);
        $new = $this->baseline(['c.php' => 3]);

        $this->assertSame(0, $this->guard($old, $new)->getExitCode());
    }

    public function testRemovedEntriesPass(): void
    {
        $old = $this->baseline(['a.php' => 2]);
        $new = $this->baseline(['a.php' => 1]);

        $this->assertSame(0, $this->guard($old, $new)->getExitCode());
    }

    public function testGrowthFails(): void
    {
        $old = $this->baseline(['a.php' => 2]);
        $new = $this->baseline(['a.php' => 2, 'b.php' => 1]);

        $process = $this->guard($old, $new);

        $this->assertSame(1, $process->getExitCode());
        $this->assertStringContainsString('Baseline grew (2 -> 3)', $process->getOutput());
    }

    public function testNewMessageFails(): void
    {
        $old = $this->baseline(['a.php' => 1]);
        $new = $this->baseline(['a.php' => 1], 'Call to deprecated function snmp_get\(\)');

        $this->assertSame(1, $this->guard($old, $new)->getExitCode());
    }

    private function guard(string $old, string $new): Process
    {
        $process = new Process([PHP_BINARY, base_path('scripts/phpstan-baseline-guard.php'), $old, $new]);
        $process->run();

        return $process;
    }

    /**
     * @param  array<string, int>  $counts  path => count of the message
     */
    private function baseline(array $counts, string $message = 'Call to deprecated function dbFetchRows\(\)'): string
    {
        $content = "parameters:\n\tignoreErrors:\n";
        foreach ($counts as $path => $count) {
            $content .= $this->entry($message, $path, $count);
        }

        $file = $this->tempFile();
        file_put_contents($file, $content);

        return $file;
    }

    private function entry(string $message, string $path, int $count): string
    {
        return "\t\t-\n\t\t\tmessage: '''\n\t\t\t\t#^$message$#\n\t\t\t'''\n\t\t\tidentifier: function.deprecated\n\t\t\tcount: $count\n\t\t\tpath: $path\n\n";
    }

    private function tempFile(): string
    {
        return $this->files[] = tempnam(sys_get_temp_dir(), 'baseline');
    }
}
