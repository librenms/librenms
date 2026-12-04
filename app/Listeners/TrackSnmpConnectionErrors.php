<?php

namespace App\Listeners;

use App\Events\SnmpQueryExecuted;
use LibreNMS\Exceptions\SnmpConnectionException;

/**
 * Tracks SNMP queries the device did not answer, for code that cannot check its own queries,
 * such as the legacy snmp functions, which return no data when the device does not answer.
 */
class TrackSnmpConnectionErrors
{
    private static int $count = 0;
    private static string $lastError = '';

    public function handle(SnmpQueryExecuted $event): void
    {
        if ($event->response->hasConnectionError()) {
            self::$count++;
            self::$lastError = trim($event->response->stderr);
        }
    }

    /**
     * Run the code, throw when the device did not answer one of its SNMP queries
     *
     * @template T
     *
     * @param  callable(): T  $code
     * @return T
     *
     * @throws SnmpConnectionException
     */
    public static function throwIfAnyFailed(callable $code): mixed
    {
        $count = self::$count;
        $result = $code();

        if (self::$count > $count) {
            throw new SnmpConnectionException(self::$lastError);
        }

        return $result;
    }
}
