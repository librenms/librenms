<?php

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use Illuminate\Support\Facades\Process;

class MaintenanceCleanupRrd extends LnmsCommand
{
    /**
     * The name of the console command.
     *
     * @var string
     */
    protected $name = 'maintenance:cleanup-rrd';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $days = filter_var(LibrenmsConfig::get('rrd_purge'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($days === false) {
            $this->warn(__('commands.maintenance:cleanup-rrd.disabled'));

            return self::SUCCESS;
        }

        $rrd_dir = (string) LibrenmsConfig::get('rrd_dir');
        if (! is_dir($rrd_dir)) {
            $this->error(__('commands.maintenance:cleanup-rrd.invalid_dir', ['dir' => $rrd_dir]));

            return self::FAILURE;
        }

        $process = Process::run([
            'find', $rrd_dir, '-name', '.gitignore', '-prune', '-o',
            '-type', 'f', '-mtime', '+' . $days, '-print',
            '-exec', 'rm', '-f', '{}', '+',
        ]);

        if (! $process->successful()) {
            $this->error(__('commands.maintenance:cleanup-rrd.find_failed', ['error' => trim($process->errorOutput())]));

            return self::FAILURE;
        }

        $purged = trim($process->output());
        if ($purged !== '') {
            $this->line(__('commands.maintenance:cleanup-rrd.purged', ['days' => $days]));
            $this->line($purged);
        }

        return self::SUCCESS;
    }
}
