# Polling Methods

A polling method is a way for LibreNMS to reach a device: SNMP, ICMP, IPMI,
the unix agent, the Proxmox API. Each device has its own methods, each with its
own settings and credentials (secrets), and each can be enabled, checked and
counted toward the device's availability.

Modules do not talk to a method directly. A method has a data source that
implements module interfaces, such as `SensorsDiscovery`, and modules use the
data sources of the device's available methods.

AI agents also have the `.agents/skills/add-polling-method` skill.

A new polling method is a new feature: [ask first](Code-Guidelines.md#ask-first).

## Is it a polling method?

A polling method is one connection to the device: what the user configures
(address, port, credentials) and what can fail on its own. What varies on top
of one connection, such as SNMP MIBs, is data, not a method.

A new method fits when all of these are true:

1. **It needs its own connection**: settings and credentials that no existing
   method holds.
2. **It can be checked**: one quick request tells whether it works right now,
   so it can count toward availability.
3. **It is a standard protocol, or the device's only way to be monitored**: a
   vendor protocol is a method only for devices without a standard one.

It is not a polling method when it is:

| Proposal | Use instead |
| --- | --- |
| More data over a protocol LibreNMS already uses (new MIB, OIDs, vendor tables) | [OS support](Support-New-OS.md): YAML discovery or the OS class |
| A vendor or model variation of an existing protocol | The OS class of that vendor |
| A new setting or credential kind of an existing method | A field of the method's definition, or a new secret type (as SNMPv3 is) |
| The same protocol at another address | Add that address as its own device |
| A new section of an existing method's output, such as a unix agent section | The existing method's data source, or an [application](Application-Notes.md) |
| Something that runs on the poller without asking the device (DNS, CVE lookups) | A module or a scheduled job |
| Data the device pushes (syslog, SNMP traps, flows) | Its receiver |
| A plugin check of a service on the device | [Services](../Extensions/Services.md) |

## Parts of a polling method

| Part | Location |
| --- | --- |
| Type | A case of `LibreNMS\Enum\PollingMethodType`, its value in kebab-case |
| Method | `LibreNMS/Polling/Method/Methods/<Name>PollingMethod.php`, an arm in `PollingMethodRegistry::get()` |
| Config | `LibreNMS/Polling/Method/Config/<Name>Config.php`, the typed settings and secret |
| Definition | `LibreNMS/Polling/Method/Definitions/<Name>Definition.php`, the form fields of the settings |
| Data source | `LibreNMS/Polling/Method/DataSources/<Name>DataSource.php`, implements module interfaces |
| Client | `LibreNMS/Data/Source/` or `app/ApiClients/`, speaks the protocol |
| Secret type (optional) | A case of `LibreNMS\Enum\SecretType` with its `Secrets/Data` and `Secrets/Definitions` classes |
| Labels | `lang/en/poller.php`: `methods`, `method_settings` and, with a secret, `secret_types` |

### The method

`PollingMethod` turns the stored settings into a config and checks it.

- `defaults()` gives the value of each setting that is not set, `config()`
  builds the config from the stored settings, the defaults and the secret.
- `probe()` checks the method. It is called at most once per poll or discovery,
  so it may fetch the data the modules need, and the data source reads it from
  the result. It returns a failure for an unreachable device instead of
  throwing, and avoids side effects on the device.
- `candidates()` lists the ways to try the method while a device is added.
  Override it for default credentials or settings to retry, as SNMP does.
- `dataSourceClass()` and `dataSource()` declare and build the data source,
  after a successful check.

### The data source

The data source is where the method meets the modules. It implements the
module interfaces in `LibreNMS/Interfaces/Discovery` and
`LibreNMS/Interfaces/Polling`. Modules that use the data of every method,
such as Sensors, find data sources by interface. Modules that use the data of
one method, such as Mempools, list their methods in order of preference in
`pollingMethods()`, and the new method is added to that list.

- Return unsaved models, the module saves them.
- Throw `DataSourceUnavailable` when the device did not answer or the data is
  incomplete. The module keeps the existing data instead of deleting it.
- Sensors need a stable `sensor_index`, the module tells sensors apart by it.
- Keep protocol code in the client and data shaping in the data source.

### The client

The client speaks the protocol and takes only the config. It does not look up
the device's polling methods or save settings. A setting found while
connecting is stored by the method's `probe()`.

## Pull request scope

A pull request that adds a polling method only adds the parts above, the
labels and the tests. Open a separate pull request first for anything else:

- a module that needs a new interface, or a change to how a module combines
  the data of several methods (beyond adding the method to a preference list)
- changes to existing polling methods, their types or their stored settings
- web UI beyond the method's settings form
- OS detection for the devices the method supports

## Tests

- Unit tests for `probe()` and for the data source, with recorded responses
  from a real device: `Http::fake()` for HTTP APIs, `Process::fake()` for
  command line tools, a recorded output like `tests/unix-agent` for others.
- Add the method to `tests/Unit/Polling/DataSourceTest.php` and
  `tests/Unit/Polling/PollingMethodRegistryTest.php`.
- A feature test of the module with the method, see
  `tests/Traits/FakesPollingMethods.php`.
