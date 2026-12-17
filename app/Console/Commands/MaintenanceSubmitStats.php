<?php

namespace App\Console\Commands;

use App\Console\LnmsCommand;
use Illuminate\Http\Client\ConnectionException;
use LibreNMS\Util\Stats;

class MaintenanceSubmitStats extends LnmsCommand
{
    protected $name = 'maintenance:submit-stats';

    public function handle(): int
    {
        try {
            Stats::submit();
        } catch (ConnectionException $connectionException) {
            $this->error(__('commands.maintenance:submit-stats.failed', ['error' => $connectionException->getMessage()]));

            return 1;
        }

        return 0;
    }
}
