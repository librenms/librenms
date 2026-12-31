<?php

namespace LibreNMS\Data\Store;

use App\Data\TimeSeries\LegacyMetric;
use App\Data\TimeSeries\MetricIdentity;
use App\Facades\LibrenmsConfig;

/**
 * The names metrics are stored under.
 * Metrics are identified by clean names, datastores keep the names they always used
 * until datastore.canonical_metrics says the stored data was moved to the clean names.
 */
class MetricNames
{
    private const array SENSOR_TAGS = ['class' => 'sensor_class', 'type' => 'sensor_type', 'descr' => 'sensor_descr', 'index' => 'sensor_index'];

    public function isCanonical(): bool
    {
        return (bool) LibrenmsConfig::get('datastore.canonical_metrics', false);
    }

    /**
     * The tags a canonical metric is written with: its identity, plus its labels when datastore.descriptive_labels is on.
     * Labels make series easier to use in a tsdb (grafana), at the cost of cardinality.
     *
     * @return array<string, scalar>
     */
    public function tagsOf(MetricIdentity $metric): array
    {
        if (! LibrenmsConfig::get('datastore.descriptive_labels', true)) {
            return $metric->tags;
        }

        return $metric->tags + array_filter($metric->labels, fn (int|float|string|bool|null $label): bool => $label !== null);
    }

    /**
     * The names the metric is stored under instead of its identity, null when it is stored as identified
     */
    public function storedAs(MetricIdentity $metric): ?LegacyMetric
    {
        return $this->isCanonical() ? null : $this->legacyOf($metric);
    }

    /**
     * The names the metric had before its identity was cleaned up, null when it was always stored as identified
     */
    public function legacyOf(MetricIdentity $metric): ?LegacyMetric
    {
        return match ($metric->measurement) {
            'port' => new LegacyMetric('ports', rrdName: ['port', 'id{id}']),
            'port_poe' => new LegacyMetric('poe', rrdName: ['port', 'id{id}', 'poe']),
            'processor' => new LegacyMetric('processors', ['type' => 'processor_type', 'index' => 'processor_index'], ['processor', '{type}', '{index}']),
            'mempool' => new LegacyMetric('mempool', ['type' => 'mempool_type', 'class' => 'mempool_class', 'index' => 'mempool_index'], ['mempool', '{type}', '{class}', '{index}']),
            // ipmi sensors were a measurement of their own, except in rrd files
            'sensor' => new LegacyMetric(($metric->tags['type'] ?? null) === 'ipmi' ? 'ipmi' : 'sensor', self::SENSOR_TAGS, ['sensor', ...array_map(fn (string $tag): string => '{' . $tag . '}', array_keys($metric->tagsInGroup()))]),
            'ping' => new LegacyMetric('icmp-perf'),
            'atm_vp' => new LegacyMetric('atm-vp', ['ifIndex' => 'ifIndex', 'vp' => 'vp_id'], ['vp', '{ifIndex}', '{vp}']),
            'poller' => new LegacyMetric('poller-perf'),
            'poller_module' => new LegacyMetric('poller-perf', ['module' => 'module'], ['poller-perf', '{module}']),
            'ucd_diskio' => new LegacyMetric('ucd_diskio', ['descr' => 'descr'], ['ucd_diskio', '{descr}']),
            'vpn_tunnel' => new LegacyMetric('ipsectunnel', ['index' => 'address'], ['ipsectunnel', '{index}'], 'cipSec'),
            'loadbalancer', 'loadbalancer_currconns', 'loadbalancer_l7' => $this->legacyLoadbalancerOf($metric),
            default => null,
        };
    }

    private function legacyLoadbalancerOf(MetricIdentity $metric): ?LegacyMetric
    {
        $os = (string) ($metric->labels['os'] ?? '');
        $type = (string) ($metric->tags['type'] ?? '');
        $index = (string) ($metric->tags['index'] ?? '');
        $name = (string) ($metric->labels['name'] ?? '');
        $tags = ['type' => 'type', 'index' => 'hash', 'name' => 'label'];

        if ($os === 'f5') {
            $legacyType = match ($type) {
                'virtual_server' => 'f5-ltm-vs',
                'pool' => 'f5-ltm-pool',
                'pool_member' => 'f5-ltm-poolmember',
                'bandwidth_controller' => 'f5-ltm-bwc',
                'wide_ip' => 'f5-gtm-wide',
                'gslb_pool' => 'f5-gtm-pool',
                default => null,
            };
            if ($legacyType === null) {
                return null;
            }

            $label = $type === 'pool_member'
                ? (string) (($metric->labels['pool'] ?: $name) ?: '')
                : $name;

            if ($metric->measurement === 'loadbalancer_currconns') {
                return in_array($type, ['virtual_server', 'pool_member'], true)
                    ? new LegacyMetric($legacyType, $tags, [$legacyType, $label, $index, 'currconns'], rrdFields: ['curconns' => 'currconns'])
                    : null;
            }

            return $metric->measurement === 'loadbalancer'
                ? new LegacyMetric($legacyType, $tags, [$legacyType, $label, $index])
                : null;
        }

        if ($os === 'acos') {
            $legacyType = match ($type) {
                'virtual_server' => 'acos-slb-vs',
                'virtual_service' => 'acos-slb-vport',
                'pool' => 'acos-slb-pool',
                'pool_member' => 'acos-slb-member',
                'real_server' => 'acos-slb-server',
                default => null,
            };
            if ($legacyType === null) {
                return null;
            }

            $label = $type === 'pool_member'
                ? $name . ':' . ($metric->labels['port'] ?? '')
                : $name;

            if ($metric->measurement === 'loadbalancer_l7') {
                return $type === 'pool_member'
                    ? null
                    : new LegacyMetric("$legacyType-l7", $tags, [$legacyType, 'l7', $label, $index]);
            }

            return new LegacyMetric($legacyType, $tags, [$legacyType, $label, $index]);
        }

        return null;
    }
}
