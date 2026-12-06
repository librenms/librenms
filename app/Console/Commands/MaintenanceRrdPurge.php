<?php

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use Illuminate\Support\Facades\Cache;

class MaintenanceRrdPurge extends LnmsCommand
{
    protected $name = 'maintenance:rrd-purge';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $rrd_purge = LibrenmsConfig::get('rrd_purge');

        if (! is_numeric($rrd_purge) || $rrd_purge <= 0) {
            $this->warn(__('commands.maintenance:rrd-purge.disabled'));

            return 0;
        }

        $lock = Cache::lock('rrd_purge', 86000);
        if (! $lock->get()) {
            $this->warn(__('commands.maintenance:rrd-purge.already_running'));

            return 0;
        }

        try {
            $rrd_dir = LibrenmsConfig::get('rrd_dir');
            $cmd = "find $rrd_dir -name .gitignore -prune -o -type f -mtime +$rrd_purge -print -exec rm -f {} +";
            $purge = shell_exec($cmd);
            if (! empty($purge)) {
                $this->line(__('commands.maintenance:rrd-purge.purged', ['days' => $rrd_purge]));
                $this->line($purge);
            }
        } finally {
            $lock->release();
        }

        return 0;
    }
}
