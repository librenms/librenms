---
name: add-os-support
description: "Add or improve network device OS support in LibreNMS. Use this skill whenever adding support for a new operating system, device, vendor, or hardware model; writing OS detection (sysObjectID, sysDescr) or OS discovery definitions; adding health sensors (temperature, fan speed, voltage, current, power, state), mempools, processors, or wireless metrics; adding vendor MIBs; or generating and verifying OS test fixtures (.snmprec files and dev:generate-test-data JSON)."
---

# Adding or Updating Device OS Support in LibreNMS

Read `doc/Developing/Support-New-OS.md` first: its workflows and core rules apply. This skill adds examples and command details.

## Step 1: Add Vendor MIBs

The module name is on the `<MODULE-NAME> DEFINITIONS ::= BEGIN` line. Standard RFC MIBs such as `IF-MIB`, `ENTITY-MIB` and `HOST-RESOURCES-MIB` are already included.

---

## Step 2: Define OS Detection

Create `resources/definitions/os_detection/<os>.yaml`.

### Detection Example

```yaml
os: acme
text: 'Acme OS'
type: network
over:
    - { graph: device_bits, text: 'Device Traffic' }
    - { graph: device_processor, text: 'CPU Usage' }
    - { graph: device_mempool, text: 'Memory Usage' }
discovery:
    - sysObjectID:
        - .1.3.6.1.4.1.99999.1.
```

### Detection Logic

- Root items in `discovery:` use logical OR.
- Keys inside an item (`sysObjectID`, `sysDescr`) use logical AND.
- Values under a key use logical OR.
- `sysObjectID` tests if the device sysObjectID starts with the string.
- `sysDescr` tests if the device sysDescr contains the string.
- Use `sysDescr_except` or `sysObjectID_except` to reject specific matches.
- When the vendor has no product prefix, list explicit sysObjectIDs, or add `sysObjectID_except` to an existing OS that matches a broader prefix.
- `snmpget:` is a last resort, for when `sysObjectID` and `sysDescr` are identical across operating systems.

### Valid Device Types

`network`, `wireless`, `power`, `appliance`, `server`, `storage`, `firewall`, `environment`, `loadbalancer`, `management`, `collaboration`, `printer`, `workstation`.

---

## Step 3: Define OS Discovery

Create `resources/definitions/os_discovery/<os>.yaml`.

### 1. OS Metadata (Hardware, Version, Serial)

```yaml
modules:
    os:
        hardware: ACME-SYSTEM-MIB::acmeHardwareModel.0
        version: ACME-SYSTEM-MIB::acmeSoftwareVersion.0
        serial: ACME-SYSTEM-MIB::acmeSerialNumber.0
```

You can also use regex on `sysDescr`:
```yaml
modules:
    os:
        sysDescr_regex: '/Acme OS (?<version>\S+), Hardware: (?<hardware>[\w-]+), S\/N: (?<serial>\S+)/'
```

### 2. Processors

```yaml
modules:
    processors:
        data:
            -
                table: ACME-SYSTEM-MIB::acmeCpuTable
                value: ACME-SYSTEM-MIB::acmeCpuUtilization
                num_oid: '.1.3.6.1.4.1.99999.2.1.1.2.{{ $index }}'
                descr: 'CPU {{ $index }}'
```

For scalar processors:
```yaml
modules:
    processors:
        data:
            -
                table: ACME-SYSTEM-MIB::acmeCpuUtil
                num_oid: '.1.3.6.1.4.1.99999.2.1.{{ $index }}'
                descr: 'Processor'
```

### 3. Mempools

Provide at least two of these keys: `total`, `used`, `free`, `percent_used`.

```yaml
modules:
    mempools:
        data:
            -
                total: ACME-SYSTEM-MIB::acmeMemoryTotal.0
                used: ACME-SYSTEM-MIB::acmeMemoryUsed.0
                precision: 1024
                descr: 'Main Memory'
```

### 4. Health Sensors

Sensor classes are the cases in `LibreNMS/Enum/SensorType.php`. Common ones:
`temperature`, `fanspeed`, `voltage`, `current`, `power`, `state`, `humidity`, `frequency`, `dbm`.

Use the first form that works:
1. YAML with a table.
2. YAML with scalars.
3. PHP, only for what YAML cannot do. See "When YAML Is Not Enough".

Many similar YAML items are better than a PHP loop that builds OIDs or MIB names.

#### Table-Based Sensors
```yaml
modules:
    sensors:
        temperature:
            data:
                -
                    table: ACME-SYSTEM-MIB::acmeTempTable
                    value: ACME-SYSTEM-MIB::acmeTempValue
                    num_oid: '.1.3.6.1.4.1.99999.3.1.1.2.{{ $index }}'
                    descr: '{{ ACME-SYSTEM-MIB::acmeTempDescr }}'
                    high_limit: ACME-SYSTEM-MIB::acmeTempHighLimit
                    warn_limit: ACME-SYSTEM-MIB::acmeTempWarnLimit
```

- Walk the whole table. Do not pick fixed rows, other models can have more or other rows.
- When one table holds several kinds of sensors, add one item for each class and filter on the type column with `skip_values`.
- Use the same table in `table:` of every item that reads it. LibreNMS then walks it once.
- A table needs a MIB. If the MIB is not in `mibs/`, find it and add it.
- When models have the same table in different MIBs, add one item for each MIB.

#### Scalar Sensors
Omit `table` and set `value` to the scalar OID (with its instance suffix, or a numeric OID where `num_oid` may be omitted). Scalar sensors are fetched in batched `get` requests instead of being walked.
```yaml
modules:
    sensors:
        temperature:
            data:
                -
                    value: ACME-SYSTEM-MIB::acmeChassisTemp.0
                    num_oid: '.1.3.6.1.4.1.99999.3.2.0'
                    descr: 'Chassis Temperature'
```

Use a numeric OID in `value` only when no MIB exists. Several scalars in one class need distinct indexes.

#### Values and Limits
- LibreNMS skips sensors that the device does not return. Only check the model when the same OID means something else on another model.
- LibreNMS takes the number from text such as `35.0 C`, and skips values without a number.
- Limits from an OID are scaled like the value. Check in the MIB which column is the high limit and which is the low limit, and which is the warning and which is critical.
- When a column gives the unit of the value, add one item for each unit, with the same index and opposite `skip_values`. Convert with `user_func`, for example `fahrenheit_to_celsius`.
- Do not use `snmp_flags`. Write the MIB name in every OID.

### 5. Sensor Indexing and Collision Rules

The composite key for a sensor in the database is:
`$poller_type-$sensor_class-$device_id-$sensor_type-$sensor_index`

When two tables in the same sensor class produce the same row indexes (for example, inlet and outlet temperatures), prefix one:

```yaml
index: 'inlet.{{ $index }}'
```

Use an index that stays the same when hardware is added or removed. The table index does, a row counter does not.

`sensor_type` is a fixed name. Omit it for a new sensor. Never build it from device data, such as a model name.

### 6. State Sensors

If neither the MIB nor vendor documentation defines the states, infer them from sample data only when it shows enough distinct values to be confident; otherwise leave the sensor out.

```yaml
modules:
    sensors:
        state:
            data:
                -
                    table: ACME-SYSTEM-MIB::acmePsuTable
                    value: ACME-SYSTEM-MIB::acmePsuStatus
                    num_oid: '.1.3.6.1.4.1.99999.4.1.1.2.{{ $index }}'
                    descr: 'PSU {{ $index }}'
                    state_name: acmePsuStatus
                    states:
                        - { value: 1, descr: 'normal', generic: 0 }
                        - { value: 2, descr: 'warning', generic: 1 }
                        - { value: 3, descr: 'faulty', generic: 2 }
```

- Copy the values from the MIB, and check that no value is missing or in the wrong order.
- When several items have the same states, write them once with a YAML anchor (`states: &acme_states`) and reuse them (`states: *acme_states`).
- For a generic input contact, both open and closed are OK (0). Only the user knows which one is an alarm.
- Do not set limits on a state sensor.

### 7. Filter Rows with `skip_values`

Use `skip_values` to ignore unpopulated sensors or select model-specific definitions:

```yaml
skip_values:
    -
        oid: ACME-SYSTEM-MIB::acmeTempStatus
        op: '!='
        value: 1
    -
        device: hardware
        op: 'starts'
        value: 'Model-X'
```

A sensor is skipped when one rule matches. A missing value is equal to 0 in a numeric comparison. Use `exists` when a missing value needs its own rule.

Supported `op` values:
`=`, `!=`, `==`, `!==`, `<`, `<=`, `>`, `>=`, `starts`, `not_starts`, `ends`, `not_ends`, `contains`, `not_contains`, `regex`, `not_regex`, `in_array`, `not_in_array`, `exists`.

### 8. When YAML Is Not Enough

Typical reasons for PHP:
- The value is calculated from more than one OID. `user_func` only gets the value of one OID.
- One OID holds several values.
- The name or the limits are in a row of another table that is not found by the index.

Put only these sensors in PHP and keep the rest in YAML. Add a method with the `#[DiscoversSensors]` attribute to `LibreNMS/OS/<Os>.php`:

```php
/**
 * In PHP because the name is in the ENTITY-MIB row that a column points to.
 *
 * @return Collection<int, Sensor>
 */
#[DiscoversSensors('line-cards', SensorType::State)]
protected function discoverLineCardSensors(): Collection
{
    $sensors = new Collection;
    $names = SnmpQuery::walk('ENTITY-MIB::entPhysicalName')->pluck();

    foreach (SnmpQuery::walk('ACME-SYSTEM-MIB::acmeCardTable')->throwIfConnectionError()->valuesByIndex() as $index => $row) {
        if (! isset($row['ACME-SYSTEM-MIB::acmeCardStatus'])) {
            continue;
        }

        $sensors->push(new Sensor([
            'sensor_class' => SensorType::State->value,
            'sensor_oid' => ".1.3.6.1.4.1.99999.5.1.1.3.$index",
            'sensor_index' => $index,
            'sensor_type' => 'acmeCardStatus',
            'sensor_descr' => $names[$row['ACME-SYSTEM-MIB::acmeCardPhysicalIndex'] ?? ''] ?? "Card $index",
            'sensor_current' => $row['ACME-SYSTEM-MIB::acmeCardStatus'],
        ])->withStates([
            StateTranslation::define('up', 1, Severity::Ok),
            StateTranslation::define('down', 2, Severity::Error),
        ]));
    }

    return $sensors;
}
```

- Call `throwIfConnectionError()` on the queries that decide which sensors exist, so a timeout does not delete them.
- Write every numeric OID and MIB name in full, so a search finds them. Do not build them from variables.
- Write one plain `new Sensor([...])` for each sensor. Do not loop over an array of definitions.
- Define the states at the sensor.
- For other classes than state, set all four limits (`sensor_limit_low`, `sensor_limit_low_warn`, `sensor_limit_warn`, `sensor_limit`), with `null` when there is none. Also set `user_func` to `null` when only some of the sensors use it. Otherwise an old value stays in the database.
- Do not add variables or private methods that are used once.
- Use `SnmpQuery::cache()` only when the same query runs again in the same discovery or poll.
- Read a bit string as hex. The default output can turn it into text and lose bits.
- If the poller cannot read the value from `sensor_oid`, override `pollSensors()`. Select only your own sensors in it, other sources can have sensors of the same class.

See "Advanced health discovery" in `doc/Developing/os/Health-Information.md`.

### 9. Change Existing Sensors

- Discover and poll the recordings before and after the change, and compare every sensor.
- Keep the class, type and index, they hold the history. In YAML, `sensor_type` and `index` can keep old values.
- Change them when the old ones are wrong, for example an index that counts rows or a type that holds a device name. Then the pull request needs the `Breaking-Change` label.
- Do not copy old checks, limits or fixed row numbers without a reason. Check them against the MIB.
- Do not change shared discovery code for one OS.
- List every change that users can notice in the pull request. Name the alerts that can start to fire, and the wrong limits that stay until the user resets them.

---

## Step 4: Create Test Data

### 1. SNMP Recording (`tests/snmpsim/<os>_<model>.snmprec`)

Methods to acquire `.snmprec` data:
1. Capture from a device added to LibreNMS (`<device>` is the device ID, IP, or hostname), after the OS detection and discovery definitions are in place and the device has been rediscovered. By default this collects only the OIDs that discovery and polling use:
   ```bash
   ./lnms dev:collect-snmprec <device> -M <model>
   ```
   The command rejects a device that is still detected as generic. It always replaces the snmprec file and never merges with earlier data, so `--modules=<module>,<module>` leaves only the OIDs of those modules in the file. To walk the whole device into another file instead, use `--full --output=<file>`.
2. Convert `snmpwalk` output from the actual device:
   Convert walk output into `<numeric_oid>|<type_code>|<value>` format using snmpsim tools or scripts.

The recording must include every OID that discovery and polling query.

If you have no real recording, you can write one from the MIB to test your code. Do not commit it, or test data made from it. Say in the pull request that you only tested with made-up data.

### 2. Generate Test Data JSON (`tests/data/<os>_<model>.json`)

Use the exact name of the snmprec file, without the extension:
```bash
./lnms dev:generate-test-data <os>_<model>
```
> **Note**: The argument is a file name prefix that matches existing JSON fixtures. To create a new fixture, you must give the exact snmprec file name. Otherwise the tool finds no fixtures and exits with an error.

### 3. Review the JSON

Tests only prove that the JSON matches the code, not that it is right:
- Check each new or changed value against the MIB units and what is realistic. A 450 °C reading needs a `divisor`.
- Compare the polled values with the discovered values. A difference is often a bug in the polling.
- For an existing OS, run `git diff tests/data` and look for changed indexes or types. They lose history.

---

## Step 5: Verify Tests

Run the test suite for the OS:
```bash
./lnms dev:check unit -o <os>
```

This command runs:
1. `OSDiscoveryTest`: Verifies OS name validity and detection against `.snmprec`.
2. `OSModulesTest`: Simulates the device with snmpsim and verifies discovered data against the JSON fixture.

You can also run specific unit tests:
```bash
./lnms test --filter=OSDiscoveryTest
./lnms test --filter=OSModulesTest
```

If you make changes to YAML discovery files during testing, clear the cache:
```bash
./lnms config:clear
```

Validate the discovery YAML against the schema:
```bash
php vendor/bin/phpunit --filter testDiscoveryDefinitionSchema tests/Unit/YamlSchemaTest.php
```
Use `--filter testOSDefinitionSchema` for detection YAML.

If you added or changed MIBs, test the whole vendor directory, as CI does:
```bash
vendor/bin/phpunit --group mibs --filter '/testMib.*"<vendor>["\/]/' tests/Unit/MibTest.php
```

If a sensor discovers on the real device but is missing from the generated test data, check whether its OID is the last entry in the `.snmprec`. snmpsim answers a bulk walk of the final OID with end-of-MIB, which some modules do not handle.
