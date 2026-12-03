<?php

/**
 * Prometheus.php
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

use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;
use App\Polling\Measure\Measurement;
use Illuminate\Http\Client\ConnectionException;
use LibreNMS\Util\Http;
use Log;

class Prometheus extends BaseDatastore
{
    private $client;
    private $base_uri;

    private $enabled;
    private $prefix;

    public function __construct()
    {
        parent::__construct();

        $url = LibrenmsConfig::get('prometheus.url');
        $job = LibrenmsConfig::get('prometheus.job', 'librenms');
        $this->base_uri = "$url/metrics/job/$job/instance/";

        $this->client = Http::client()->baseUrl($this->base_uri);

        $user = LibrenmsConfig::get('prometheus.user', '');
        $passwd = LibrenmsConfig::get('prometheus.password', '');
        if ($user && $passwd) {
            $this->client = $this->client->withBasicAuth($user, $passwd);
        }

        // sanitized with each field, a name only needs a leading _ when the whole of it starts with a digit
        $this->prefix = LibrenmsConfig::get('prometheus.prefix', '');
        if ($this->prefix) {
            $this->prefix = $this->prefix . '_';
        }

        $this->enabled = self::isEnabled();
    }

    public function getName(): string
    {
        return 'Prometheus';
    }

    public static function isEnabled(): bool
    {
        return LibrenmsConfig::get('prometheus.enable', false);
    }

    /**
     * @inheritDoc
     */
    public function write(string $measurement, array $fields, array $tags = [], array $meta = []): void
    {
        $stat = Measurement::start('put');
        // skip if needed
        if (! $this->enabled) {
            return;
        }

        $promtags = '/measurement/' . $measurement;

        // keyed by name, a field whose name sanitizes to one already sent would make the push fail, the last one is kept
        $values = [];
        foreach ($fields as $k => $v) {
            if ($v !== null) {
                $name = $this->name($this->prefix . $k);
                if (isset($values[$name])) {
                    Log::debug("Prometheus: field $k is sent as $name, which another field of $measurement is also sent as");
                }
                $values[$name] = "$name $v\n";
            }
        }
        $vals = implode('', $values);

        $device = $this->getDevice($meta);
        if (LibrenmsConfig::get('prometheus.attach_sysname', false)) {
            $tags['sysName'] = $device->sysName;
        }

        // keyed by label, a tag whose name sanitizes to one already sent would make the push fail, the last one is kept
        $labels = [];
        foreach ($tags as $t => $v) {
            if ($v !== null) {
                // label names starting with __ are reserved by prometheus
                $label = preg_replace('/^_{2,}/', '_', $this->name((string) $t, label: true));
                if (isset($labels[$label])) {
                    Log::debug("Prometheus: tag $t is sent as $label, which another tag of $measurement is also sent as");
                }
                $labels[$label] = $this->labelPath($label, (string) $v);
            }
        }
        $promtags .= implode('', $labels);

        // the instance is what the series belongs to
        $metric = $meta['metric'] ?? null;
        $instance = $metric instanceof MetricIdentity ? $metric->group() : $device->hostname;
        $promurl = $instance . $promtags;
        $promurl = str_replace(' ', '-', $promurl); // Prometheus doesn't handle tags with spaces in url

        Log::debug("Prometheus put $promurl: ", [
            'measurement' => $measurement,
            'tags' => $tags,
            'fields' => $fields,
            'vals' => $vals,
        ]);

        try {
            $result = $this->client->withBody($vals, 'text/plain')->post($promurl);

            $this->recordStatistic($stat->end());

            if (! $result->successful()) {
                Log::error('Prometheus Error: ' . $result->body());
            }
        } catch (ConnectionException) {
            \Illuminate\Support\Facades\Log::error("%RFailed to connect to Prometheus server $this->base_uri, temporarily disabling.%n", ['color' => true]);
            $this->enabled = false;
        }
    }

    /**
     * A name prometheus accepts for a metric or a label: characters it does not allow become _,
     * a name starting with a digit gets a leading _. Metric names may hold colons, labels may not.
     * copy-on-write-faults is sent as copy_on_write_faults, 5min as _5min, foo:bar as foo:bar or the label foo_bar.
     */
    private function name(string $name, bool $label = false): string
    {
        $name = preg_replace($label ? '/[^a-zA-Z0-9_]/' : '/[^a-zA-Z0-9_:]/', '_', $name);

        return preg_match('/^[0-9]/', $name) ? "_$name" : $name;
    }

    /**
     * A label in the pushgateway url, values that would not survive in a url path (/, #, ?, %) are url safe base64 encoded
     */
    private function labelPath(string $label, string $value): string
    {
        if ($value !== '' && preg_match('/^[\w.~ -]+$/', $value)) {
            return "/$label/$value";
        }

        // an empty value is encoded as a lone padding character
        return "/$label@base64/" . ($value === '' ? '=' : strtr(base64_encode($value), '+/', '-_'));
    }
}
