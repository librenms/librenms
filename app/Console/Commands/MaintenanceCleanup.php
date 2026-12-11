<?php

namespace App\Console\Commands;

use App\Console\LnmsCommand;

class MaintenanceCleanup extends LnmsCommand
{
    /**
     * The name of the console command.
     *
     * @var string
     */
    protected $name = 'maintenance:cleanup';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $failed = 0;
        $commands = [
            'maintenance:cleanup-database',
            'maintenance:cleanup-networks',
            'maintenance:cleanup-rrd',
            'maintenance:cleanup-syslog',
        ];

        foreach ($commands as $command) {
            if ($this->call($command) !== self::SUCCESS) {
                $failed++;
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
