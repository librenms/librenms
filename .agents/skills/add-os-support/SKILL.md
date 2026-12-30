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
                oid: ACME-SYSTEM-MIB::acmeCpuTable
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
                oid: ACME-SYSTEM-MIB::acmeCpuUtil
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

#### Table-Based Sensors
```yaml
modules:
    sensors:
        temperature:
            data:
                -
                    oid: ACME-SYSTEM-MIB::acmeTempTable
                    value: ACME-SYSTEM-MIB::acmeTempValue
                    num_oid: '.1.3.6.1.4.1.99999.3.1.1.2.{{ $index }}'
                    descr: '{{ ACME-SYSTEM-MIB::acmeTempDescr }}'
                    high_limit: ACME-SYSTEM-MIB::acmeTempHighLimit
                    warn_limit: ACME-SYSTEM-MIB::acmeTempWarnLimit
```

#### Scalar Sensors
Omit `oid` and set `value` to the scalar OID (with its instance suffix, or a numeric OID where `num_oid` may be omitted). Scalar sensors are fetched in batched `get` requests instead of being walked.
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

### 5. Sensor Indexing and Collision Rules

The composite key for a sensor in the database is:
`$poller_type-$sensor_class-$device_id-$sensor_type-$sensor_index`

When two tables in the same sensor class produce the same row indexes (for example, inlet and outlet temperatures), prefix one:

```yaml
index: 'inlet.{{ $index }}'
```

### 6. State Sensors

If neither the MIB nor vendor documentation defines the states, infer them from sample data only when it shows enough distinct values to be confident; otherwise leave the sensor out.

```yaml
modules:
    sensors:
        state:
            data:
                -
                    oid: ACME-SYSTEM-MIB::acmePsuTable
                    value: ACME-SYSTEM-MIB::acmePsuStatus
                    num_oid: '.1.3.6.1.4.1.99999.4.1.1.2.{{ $index }}'
                    descr: 'PSU {{ $index }}'
                    state_name: acmePsuStatus
                    states:
                        - { value: 1, descr: 'normal', generic: 0 }
                        - { value: 2, descr: 'warning', generic: 1 }
                        - { value: 3, descr: 'faulty', generic: 2 }
```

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

Supported `op` values:
`=`, `!=`, `==`, `!==`, `<`, `<=`, `>`, `>=`, `starts`, `not_starts`, `ends`, `not_ends`, `contains`, `not_contains`, `regex`, `not_regex`, `in_array`, `not_in_array`, `exists`.

### 8. When YAML Is Not Enough

Add a method with the `#[DiscoversSensors]` attribute to `LibreNMS/OS/<Os>.php`. Call `throwIfConnectionError()` on the queries that decide which sensors exist, so a timeout does not delete them. See "Advanced health discovery" in `doc/Developing/os/Health-Information.md`.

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

### 2. Generate Test Data JSON (`tests/data/<os>_<model>.json`)

Use the exact name of the snmprec file, without the extension:
```bash
./lnms dev:generate-test-data <os>_<model>
```
> **Note**: The argument is a file name prefix that matches existing JSON fixtures. To create a new fixture, you must give the exact snmprec file name. Otherwise the tool finds no fixtures and exits with an error.

### 3. Review the JSON

Tests only prove that the JSON matches the code, not that it is right:
- Check each new or changed value against the MIB units and what is realistic. A 450 °C reading needs a `divisor`.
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
