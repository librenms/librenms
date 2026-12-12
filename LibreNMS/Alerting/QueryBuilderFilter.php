<?php

/**
 * QueryBuilderFilter.php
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Alerting;

use App\Facades\LibrenmsConfig;
use Illuminate\Support\Str;
use LibreNMS\DB\Schema;

class QueryBuilderFilter implements \JsonSerializable
{
    /**
     * Fields that support the CIDR operators (in_cidr, not_in_cidr)
     *
     * @var list<string>
     */
    public const CIDR_FIELDS = ['devices.ip'];

    private static array $table_blacklist = [
        'alert_device_map',
        'alert_faults',
        'alert_location_map',
        'alert_log',
        'alerts',
        'custom_map_backgrounds',
        'dashboards',
        'device_graphs',
        'device_group_device',
        'devices_group_perms',
        'notifications',
        'notifications_attribs',
        'secrets',
        'session',
        'sessions',
        'users',
        'users_prefs',
        'users_widgets',
    ];

    private array $filter = [];
    private ?Schema $schema = null;

    /**
     * QueryBuilderFilter constructor.
     *
     * @param  string  $context  alert|group
     */
    public function __construct(private readonly string $context = 'alert')
    {
        $this->schema = new Schema();

        if ($this->context === 'alert') {
            $this->generateMacroFilter('alert.macros.rule');
        } elseif ($this->context === 'group') {
            $this->generateMacroFilter('alert.macros.group');
        }

        $this->generateTableFilter();
    }

    private function generateMacroFilter(string $config_location): void
    {
        $macros = LibrenmsConfig::get($config_location, []);
        krsort($macros);

        foreach ($macros as $key => $value) {
            $field = 'macros.' . $key;

            if (preg_match('/^past_\d+m$/', (string) $key)) {
                continue; // don't include the time based macros, they don't work like that
            }

            if (Str::endsWith($key, '_perc') || Str::endsWith($key, '_delta') || Str::startsWith($key, 'packet_loss_')) {
                $this->filter[$field] = [
                    'id' => $field,
                    'type' => 'integer',
                ];
            } else {
                $this->filter[$field] = [
                    'id' => $field,
                    'type' => 'integer',
                    'input' => 'radio',
                    'values' => ['1' => 'Yes', '0' => 'No'],
                    'operators' => ['equal'],
                ];
            }
        }
    }

    private function generateTableFilter(): void
    {
        $db_schema = $this->schema->getSchema();
        $valid_tables = array_diff(array_keys($this->schema->getAllRelationshipPaths()), self::$table_blacklist);

        foreach ((array) $db_schema as $table => $data) {
            $columns = array_column($data['Columns'], 'Type', 'Field');

            // only allow tables with a direct association to device_id
            if (! in_array($table, $valid_tables)) {
                continue;
            }

            foreach ($columns as $column => $column_type) {
                // ignore device id columns, except in the devices table
                if ($column == 'device_id' && $table != 'devices') {
                    continue;
                }

                $type = $this->getColumnType($column_type);

                // ignore unsupported types (such as binary and blob)
                if (is_null($type)) {
                    continue;
                }

                $field = "$table.$column";

                if (Str::endsWith($column, ['_perc', '_current', '_usage', '_perc_warn'])) {
                    $this->filter[$field] = [
                        'id' => $field,
                        'type' => 'string',
                    ];
                } elseif ($type === 'enum') {// format enums as radios
                    $values = explode(',', substr((string) $column_type, 4));
                    $values = array_map(fn ($val): string => trim($val, "()' "), $values);

                    $this->filter[$field] = [
                        'id' => $field,
                        'type' => 'integer',
                        'input' => 'radio',
                        'values' => $values,
                        'operators' => ['equal'],
                    ];
                } else {
                    $this->filter[$field] = [
                        'id' => $field,
                        'type' => $type,
                    ];
                }
            }
        }

        if ($this->context === 'group') {
            // CIDR fields are stored binary and skipped above, but they can be matched against networks
            foreach (self::CIDR_FIELDS as $cidr_field) {
                $this->filter[$cidr_field] = [
                    'id' => $cidr_field,
                    'type' => 'string',
                    'operators' => ['in_cidr', 'not_in_cidr', 'is_null', 'is_not_null'],
                ];
            }
        }
    }

    private function getColumnType($type): ?string
    {
        if (Str::startsWith($type, ['varchar', 'text', 'double', 'float'])) {
            return 'string';
        }
        if (Str::startsWith($type, ['int', 'tinyint', 'smallint', 'mediumint', 'bigint'])) {
            //TODO implement field selection and change back to integer
            return 'string';
        }
        if (Str::startsWith($type, ['timestamp', 'datetime'])) {
            return 'datetime';
        }
        if (Str::startsWith($type, 'enum')) {
            return 'enum';
        }

        // binary, blob
        return null;
    }

    /**
     * Specify data which should be serialized to JSON
     *
     * @link https://php.net/manual/en/jsonserializable.jsonserialize.php
     *
     * @return array data which can be serialized by <b>json_encode</b>,
     *               which is a value of any type other than a resource.
     *
     * @since 5.4.0
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize(): array
    {
        $filter = $this->filter;
        asort($filter);

        return array_values($filter);
    }

    /**
     * Get the filter for a specific item
     *
     * @param  string  $id
     * @return array|null
     */
    public function getFilter($id)
    {
        if (array_key_exists($id, $this->filter)) {
            return $this->filter[$id];
        }

        return null;
    }
}
