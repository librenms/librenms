<?php

use App\Console\Commands\MaintenanceCachePeeringdb;
use App\Console\Commands\MaintenanceCleanupNetworks;
use App\Console\Commands\MaintenanceCleanupSyslog;
use App\Console\Commands\MaintenanceCleanupVpnTunnels;
use App\Console\Commands\MaintenanceDiscoverSslCertificates;
use App\Console\Commands\MaintenanceFetchOuis;
use App\Console\Commands\MaintenanceFetchRSS;
use App\Console\Commands\MaintenanceNvdCveScan;
use App\Console\Commands\MaintenanceRefreshSslCertificates;
use App\Console\Commands\MaintenanceSubmitStats;
use App\Facades\LibrenmsConfig;
use App\Horizon\Supervisors;
use App\Jobs\DispatchPollingWork;
use App\Models\Eventlog;
use App\Queue\WorkerNode;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schedule;
use LibreNMS\Enum\Severity;
use LibreNMS\Util\Time;
use Symfony\Component\Process\Process;

/*
|--------------------------------------------------------------------------
| Console Routes
|--------------------------------------------------------------------------
|
| This file is where you may define all of your Closure based console
| commands. Each Closure is bound to a command instance allowing a
| simple approach to interacting with each command's IO methods.
|
*/

Artisan::command('update', function (): void {
    new Process([base_path('daily.sh')])->setTimeout(null)->setIdleTimeout(null)->setTty(true)->run();
})->purpose(__('Update LibreNMS and run maintenance routines'));

// mark schedule working
Schedule::call(function (): void {
    Cache::put('scheduler_working', now()->timestamp, now()->addMinutes(6));

    // old oneshot unit ran under systemd with output to null; systemd-cron sets JOURNAL_STREAM and the new unit sets LIBRENMS_SCHEDULER
    $legacy_timer = getenv('INVOCATION_ID') !== false
        && getenv('JOURNAL_STREAM') === false
        && getenv('LIBRENMS_SCHEDULER') === false;

    if ($legacy_timer) {
        Cache::put('scheduler_legacy_timer', true, now()->addMinutes(6));
    } else {
        Cache::forget('scheduler_legacy_timer');
    }
})->name('schedule operational check')->everyMinute();

// only register when in use: any sub-minute event keeps schedule:run looping for the whole minute
if (WorkerNode::inUse()) {
    Schedule::when(WorkerNode::inUse(...))
        ->everyTenSeconds() // DispatchPollingWork::INTERVAL
        ->onOneServer()
        ->job(new DispatchPollingWork);
}

// metrics for the horizon dashboard
Schedule::command('horizon:snapshot')
    ->everyFiveMinutes()
    ->onOneServer()
    ->when(Supervisors::supported(...));

// schedule maintenance, should be after all others
$maintenance_log_file = LibrenmsConfig::get('log_dir') . '/maintenance.log';

Schedule::command(MaintenanceFetchOuis::class)
    ->weeklyOn(0, Time::pseudoRandomBetween('01:00', '01:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:fetch-ouis failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceCleanupNetworks::class)
    ->weeklyOn(0, Time::pseudoRandomBetween('02:00', '02:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:cleanup-networks failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceFetchRSS::class)
    ->dailyAt(Time::pseudoRandomBetween('03:00', '03:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:fetch-rss failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceNvdCveScan::class)
    ->dailyAt(Time::pseudoRandomBetween('04:00', '04:59'))
    ->onOneServer()
    ->when(fn (): bool => LibrenmsConfig::get('nvd.enabled') === true)
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:nvd-cve-scan failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceCleanupSyslog::class)
    ->hourlyAt(17)
    ->onOneServer()
    ->withoutOverlapping()
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:cleanup-syslog failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceCleanupVpnTunnels::class)
    ->dailyAt(Time::pseudoRandomBetween('02:00', '02:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:cleanup-vpn-tunnels failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceDiscoverSslCertificates::class)
    ->dailyAt(Time::pseudoRandomBetween('04:00', '04:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->when(fn () => LibrenmsConfig::get('ssl_certificates.auto_discover', false))
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:discover-ssl-certificates failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceRefreshSslCertificates::class)
    ->dailyAt(Time::pseudoRandomBetween('05:00', '05:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:refresh-ssl-certificates failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

Schedule::command(MaintenanceCachePeeringdb::class)
    ->dailyAt(Time::pseudoRandomBetween('06:00', '06:59'))
    ->onOneServer()
    ->withoutOverlapping()
    ->appendOutputTo($maintenance_log_file)
    ->when(fn () => LibrenmsConfig::get('peeringdb.enabled'))
    ->onFailure(fn () => Eventlog::log('The scheduled command maintenance:cache-peeringdb failed to run. Check the maintenance.log for details.', null, 'maintenance', Severity::Error));

// spread over the whole day so instances do not all hit the stats server at once
Schedule::command(MaintenanceSubmitStats::class)
    ->dailyAt(Time::pseudoRandomBetween('00:00', '23:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file)
    ->when(fn () => LibrenmsConfig::get('reporting.usage'));

Schedule::command('queue:prune-failed', ['--hours' => 72])
    ->dailyAt(Time::pseudoRandomBetween('07:00', '07:59'))
    ->onOneServer()
    ->appendOutputTo($maintenance_log_file);
