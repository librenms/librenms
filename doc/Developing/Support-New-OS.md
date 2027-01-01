# Adding or Updating Device OS Support

This guide explains how to add support for a new operating system or update existing OS support in LibreNMS.

AI agents also have the `.agents/skills/add-os-support` skill, with examples and command details.

---

## Quick Navigation

Select your task below to jump to the relevant section:

| Task | Primary File Location | Guide Link |
| --- | --- | --- |
| **Add a New OS** | End-to-end steps | [Workflow 1: Add a New OS](#workflow-1-add-a-new-os) |
| **Update an Existing OS** | Add sensors, CPUs, or models | [Workflow 2: Update an Existing OS](#workflow-2-update-an-existing-os) |
| **Device Detection** | `resources/definitions/os_detection/<os>.yaml` | [Initial Detection](os/Initial-Detection.md) |
| **Hardware & Metadata** | `resources/definitions/os_discovery/<os>.yaml` | [OS Discovery](os/Initial-Detection.md#os-discovery) |
| **Processors & Memory** | `resources/definitions/os_discovery/<os>.yaml` | [Memory & CPU](os/Mem-CPU-Information.md) |
| **Health Sensors** | `resources/definitions/os_discovery/<os>.yaml` | [Health Sensors](os/Health-Information.md) |
| **Wireless Metrics** | `LibreNMS/OS/<Os>.php` | [Wireless Sensors](os/Wireless-Sensors.md) |
| **Vendor MIBs** | `mibs/<vendor>/` | [Adding MIBs](os/Initial-Detection.md#mibs) |
| **Icons & Logos** | `html/images/os/` & `html/images/logos/` | [Icons and Logos](os/Initial-Detection.md#icon-and-logo) |
| **Testing & Fixtures** | `tests/snmpsim/` & `tests/data/` | [Unit Tests](os/Test-Units.md) |

---

## Workflows

### Workflow 1: Add a New OS

Use this workflow when LibreNMS does not yet support the target operating system:

1. **Vendor MIBs**:
   - Add any missing vendor MIBs (see [Vendor MIBs](#vendor-mibs) and [Adding MIBs](os/Initial-Detection.md#mibs)).
2. **OS Detection**:
   - Create `resources/definitions/os_detection/<os>.yaml`.
   - Match the device using `sysObjectID` (prefix match) and `sysDescr` (substring match).
   - See [Initial Detection](os/Initial-Detection.md).
3. **OS Discovery**:
   - Create `resources/definitions/os_discovery/<os>.yaml`.
   - Define system metadata (`version`, `hardware`, `serial`).
   - Add [CPU and Memory](os/Mem-CPU-Information.md) monitoring.
   - Add [Health Sensors](os/Health-Information.md) (temperature, fan, voltage, state, power).
4. **Icons**:
   - Add a square icon to `html/images/os/<os>.svg`. A PNG icon must be at least 32x32 px.
   - Optionally add a wide logo to `html/images/logos/<os>.svg`.
   - Prefer vector (SVG) over bitmap (PNG).
   - See [Icons and Logos](os/Initial-Detection.md#icon-and-logo).
5. **Test Fixtures (Mandatory)**:
   - Capture a real SNMP recording: `./lnms dev:collect-snmprec <device> -M <model>`.
   - Generate expected test data JSON: `./lnms dev:generate-test-data <os>_<model>`.
   - Verify tests pass: `./lnms dev:check unit -o <os>`.
   - See [Unit Tests](os/Test-Units.md).

### Workflow 2: Update an Existing OS

Use this workflow to add sensors, processors, mempools, or support for a new hardware model to an existing OS:

1. **Inspect Existing Definitions**:
   - Review `resources/definitions/os_discovery/<os>.yaml` for current configurations.
2. **Add or Update Definitions**:
   - Add new sensors, processors, or memory pools in YAML, and any missing vendor MIBs.
3. **Update Test Fixtures**:
   - To update existing module test data: `./lnms dev:generate-test-data <os> -m <module>`. The argument is a fixture name prefix; see [Unit Tests](os/Test-Units.md).
   - To add a new hardware model: run `./lnms dev:collect-snmprec <device> -M <model>` and `./lnms dev:generate-test-data <os>_<model>`.
4. **Verify**:
   - Run module verification: `./lnms dev:check unit -o <os> --os-modules-only`.
   - See [Unit Tests](os/Test-Units.md).

---

## Core Rules & Conventions

### Naming & Scope
- **OS Name**: Use only lowercase letters, digits, and hyphens (`/^[a-z0-9\-]+$/`). Name the OS after the firmware or OS the device runs (for example, `ftos`, `routeros`), not the vendor alone, a marketing name or a single hardware model.
- **OS Scope**: If multiple devices share the same MIBs, they belong to the same OS. Do not create a separate OS for each hardware model. Discovery handles model differences.

### Detection & Discovery
- **YAML Discovery**: Always use YAML discovery (`resources/definitions/os_discovery/<os>.yaml`). Only use PHP when YAML cannot do the task.
- **No Legacy Code**: Do not add to `includes/**/*.inc.php`. The only exception is a one-line call into the OS class for ports.
- **OS Detection**: Match with `sysObjectID` (the most specific product prefix, not the whole enterprise) or `sysDescr`. Avoid `snmpget` in detection because it slows discovery for all devices.
- **Defaults for `icon` and `mib_dir`**: Both default to the OS name (`html/images/os/<os>.svg`, `mibs/<os>`). Only set them when they differ.
- **Do Not Disable Modules**: Do not set `discovery_modules` or `poller_modules` to `false` in the OS definition. Discovery probes for supported features.

### OIDs & Sensors
- **Textual OIDs**: Use textual OIDs (for example, `ENTITY-MIB::entPhysicalName`). The sensors module supports a numeric OID only in `value:` of a scalar sensor.
- **Tables**: `table:` is the table (for example, `ENTITY-SENSOR-MIB::entPhySensorTable`, not `*Entry`), and `value:` is the column (`ENTITY-SENSOR-MIB::entPhySensorValue`). Prefer walking a table over many scalars.
- **Scalars**: For a scalar sensor, omit `table:` and put the OID with its `.0` instance in `value:`. For a processor, put the OID in `table:` without `.0` and omit `value:`.
- **`num_oid:`**: Ends in `.{{ $index }}` (or `{{ $noindex }}`). For a scalar sensor, it is the full OID with `.0`.
- **Avoid `options:`**: Define settings explicitly on each sensor entry in `data:`.
- **Sensor Indexing**: Omit `index:` unless auto-generated indexes collide; scalars all have index `0`, so several scalars in one class need distinct indexes. Alternative definitions of the same sensor (selected with `skip_values`) keep identical indexes.
- **Keep History**: Changing the index or type of an existing sensor, processor, mempool or storage loses its history. Avoid it, or say so in the pull request so it gets the `Breaking-Change` label. Correcting wrong data does not need the label.
- **Sentinels and units**: If the MIB documents a "not present" or "not available" value (for example, `2147483647` or `-1`), add `skip_values` for it. Do not skip transient values, such as 0 RPM on a failed fan. Scale readings with `divisor:` or `multiplier:`, not `user_func:`.
- **State sensors**: Take states from the MIB or vendor documentation. `generic` is only 0 (OK), 1 (warning), 2 (critical) or 3 (unknown). Map failures to 2 and "not present" to 3. Each `state_name` has one `states` list per file.
- **Right meaning**: Store a value only in a field that means the same thing. The speeds a port supports are not its current speed.
- **Right sensor type**: Radio signal, SNR, CQI and RSSI are [wireless sensors](os/Wireless-Sensors.md). Optical transceiver readings belong to the transceivers module (or `group: transceiver`). Traffic counters are not sensors.

### Vendor MIBs
- **Check Thoroughly First**: Check `mibs/`, vendor websites, support portals, firmware packages, or MIB repositories.
- **Verbatim Inclusion**: Include vendor MIBs verbatim as provided by the vendor. Do not modify them.
- **Missing MIBs**: If no MIB exists but the vendor documents its SNMP objects, you can write a standard SMIv2 MIB from that documentation.
- **Placement**: Save in `mibs/<vendor>/`, named exactly as the module definition line, without a file extension. Only add MIBs the OS uses, and no standard RFC MIBs.

### Testing & Verification
- **Real Device Data Only**: Every OS has fixtures named after a model (`tests/snmpsim/<os>_<model>.snmprec` and `tests/data/<os>_<model>.json`, for example `ios_2960x`). Capture `snmprec` files from a real device or convert real `snmpwalk` output; never fabricate them. Use one device per file, and include the data your change reads.
- **New Models**: Add a new snmprec variant instead of changing an existing one. Do not change fixtures of other OSes.
- **Sanitization**: `dev:collect-snmprec` masks only sysName, sysContact and sysLocation. Check every other OID for private names, IPs, passwords and community strings, and replace them without breaking SNMP data types or OID structures. Do this before the first commit: git history keeps what you remove later.
- **Fixture Generation**: Rebase your branch on current master, then generate JSON with `./lnms dev:generate-test-data`; never edit it by hand.
- **Run Tests**: `./lnms dev:check unit -o <os>` must pass.

---

## Detailed Topic Guides

For detailed options, syntax, and examples, refer to the individual guides:

- **[Initial Detection](os/Initial-Detection.md)**: Device detection matching, MIB directories, and icon guidelines.
- **[Health & Sensor Information](os/Health-Information.md)**: Temperature, fan, voltage, power, and state sensors (table and scalar).
- **[Memory & CPU Information](os/Mem-CPU-Information.md)**: YAML processor and mempool definitions.
- **[Wireless Sensors](os/Wireless-Sensors.md)**: Wireless interfaces and client metrics.
- **[Custom Graphs](os/Custom-Graphs.md)**: Custom graphing and device metrics.
- **[Unit Tests](os/Test-Units.md)**: SNMP simulation, recording, fixture generation, and test execution.
- **[Optional OS Settings](os/Settings.md)**: Interface filtering, bad ifXEntry handling, and config overrides.

---

## Interactive Helper Script

An interactive script can create basic definitions from an existing device:

```bash
./scripts/new-os.php -h 101 -o test-os -t network -v cisco
```

This script is in pre-beta. It adds basic sensors, but it does not add state sensors. Report problems on [Discord](https://discord.com/invite/librenms).
