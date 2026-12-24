<?php

/**
 * InfluxDB.php
 *
 * -Description-
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2020 Tony Murray
 * @copyright  2014 Neil Lathwood <https://github.com/laf/ http://www.lathwood.co.uk/fa>
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Data\Store;

use App\Facades\LibrenmsConfig;
use App\Polling\Measure\Measurement;
use InfluxDB\Client;
use InfluxDB\Database;
use InfluxDB\Driver\UDP;
use Log;

class InfluxDB extends BaseDatastore
{
    private array $batchPoints = []; // Store points before writing
    private $batchSize = 0; // Number of points to write at once
    private $measurements = []; // List of measurements to write
    private readonly ?string $precision;

    public function __construct(private readonly Database $connection)
    {
        parent::__construct();
        $this->batchSize = LibrenmsConfig::get('influxdb.batch_size', 0);
        $this->measurements = LibrenmsConfig::get('influxdb.measurements', []);
        $this->precision = match (LibrenmsConfig::get('influxdb.precision')) {
            'server' => null,
            'n' => Database::PRECISION_NANOSECONDS,
            default => Database::PRECISION_SECONDS,
        };
    }

    public function terminate(): void
    {
        // Ensure any remaining points are written before the script ends
        $this->flushBatch();
    }

    public function getName(): string
    {
        return 'InfluxDB';
    }

    public static function isEnabled(): bool
    {
        return LibrenmsConfig::get('influxdb.enable', false);
    }

    /**
     * @inheritDoc
     */
    public function write(string $measurement, array $fields, array $tags = [], array $meta = []): void
    {
        // Check if this measurement is enabled
        if (! empty($this->measurements) && ! in_array($measurement, $this->measurements)) {
            return;
        }

        $stat = Measurement::start('write');
        $tmp_fields = [];
        $tmp_tags = [];
        foreach ($this->seriesTags($tags, $meta) as $k => $v) {
            if ($v === null || $v === '') {
                $v = '_blank_';
            }
            $tmp_tags[$k] = $v;
        }
        foreach ($fields as $k => $v) {
            if ($k == 'time') {
                $k = 'rtime';
            }

            if (($value = $this->forceType($v)) !== null) {
                $tmp_fields[$k] = $value;
            }
        }

        if (empty($tmp_fields)) {
            Log::warning('All fields empty, skipping update', ['orig_fields' => $fields]);

            return;
        }

        if (LibrenmsConfig::get('influxdb.debug', false) === true) {
            Log::debug('InfluxDB data: ', [
                'measurement' => $measurement,
                'tags' => $tmp_tags,
                'fields' => $tmp_fields,
            ]);
        }

        try {
            $timestamp = match ($this->precision) {
                null => null,
                Database::PRECISION_NANOSECONDS => now()->format('Uu') . '000',
                default => now()->getTimestamp(),
            };

            $this->batchPoints[] = new \InfluxDB\Point(
                $measurement,
                null, // the measurement value
                $tmp_tags,
                $tmp_fields, // optional additional fields,
                $timestamp
            );

            // Flush batch if size limit is reached
            if (count($this->batchPoints) >= $this->batchSize) {
                $this->flushBatch();
            }
            $this->recordStatistic($stat->end());
        } catch (\InfluxDB\Exception $exception) {
            Log::error('InfluxDB exception: ' . $exception->getMessage());
            Log::debug($exception->getTraceAsString());
        }
    }

    /**
     * Flush the batch to InfluxDB
     */
    public function flushBatch(): void
    {
        if ($this->batchPoints === []) {
            // No points to write, nothing to do
            return;
        }
        if (LibrenmsConfig::get('influxdb.debug', false) === true) {
            Log::debug('Flushing InfluxDB batch of ' . count($this->batchPoints) . ' points');
        }
        try {
            $this->connection->writePoints($this->batchPoints, $this->precision ?? Database::PRECISION_NANOSECONDS);
        } catch (\InfluxDB\Exception $exception) {
            Log::error('InfluxDB batch write failed: ' . $exception->getMessage());
        }
        $this->batchPoints = []; // Clear the batch after writing
    }

    /**
     * Create a new client and select the database
     *
     * @return Database
     */
    public static function createFromConfig()
    {
        $host = LibrenmsConfig::get('influxdb.host', 'localhost');
        $transport = LibrenmsConfig::get('influxdb.transport', 'http');
        $port = LibrenmsConfig::get('influxdb.port', 8086);
        $db = LibrenmsConfig::get('influxdb.db', 'librenms');
        $username = LibrenmsConfig::get('influxdb.username', '');
        $password = LibrenmsConfig::get('influxdb.password', '');
        $timeout = LibrenmsConfig::get('influxdb.timeout', 0);
        $verify_ssl = LibrenmsConfig::get('influxdb.verifySSL', false);

        $client = new Client($host, $port, $username, $password, $transport == 'https', $verify_ssl, $timeout, $timeout);

        if ($transport == 'udp') {
            $client->setDriver(new UDP($host, $port));
        }

        // Suppress InfluxDB\Database::create(): Implicitly marking parameter $retentionPolicy as nullable is deprecated
        return @$client->selectDB($db);
    }

    /**
     * It is not trivial to detect if something is a float or an integer, and
     * therefore may cause breakages on inserts.
     * Just setting every number to a float gets around this, but may introduce
     * inefficiencies.
     */
    private function forceType(int|float|string|bool|null $data): float|string|null
    {
        if (is_numeric($data)) {
            return floatval($data);
        }

        if (is_bool($data)) {
            return (float) $data;
        }

        return $data === 'U' || $data === '' ? null : $data;
    }
}
