---
name: add-polling-method
description: "Add or change a LibreNMS polling method: a connection to a device, such as SNMP, ICMP, IPMI, the unix agent or an HTTP API. Use when adding a polling method, secret type or data source; when a module should get data from a non-SNMP source; or when deciding whether a proposal should be a polling method at all."
---

# Adding a Polling Method

Read `doc/Developing/Polling-Methods.md` first. Its rules apply, this skill adds the steps.

## Step 1: Decide

Check the proposal against "Is it a polling method?" in the guide. If it is more data over an existing protocol, a
variation of one, or a setting of an existing method, stop and use the alternative the guide names. Tell the user
why.

A new method is a new feature: the user should link a discussion with the maintainers.

## Step 2: Copy the closest method

Read the closest existing method end to end and follow its shape:

| New method is like | Read |
| --- | --- |
| An HTTP API with a token | `ProxmoxApiPollingMethod`, `ProxmoxApiConfig`, `ProxmoxApiDataSource`, `app/ApiClients/ProxmoxApi.php` |
| A command line tool | `IpmiPollingMethod`, `IpmiConfig`, `IpmiDataSource`, `LibreNMS/Data/Source/Ipmitool.php` |
| A socket that returns everything at once | `UnixAgentPollingMethod`, `UnixAgentDataSource` |

Add, in this order:

1. The `PollingMethodType` case and its arm in `PollingMethodRegistry::get()`.
2. The secret type, only when the method needs credentials no existing type holds.
3. The config, definition and method.
4. The client, taking only the config.
5. The data source, implementing the module interfaces it provides data for.
6. The labels in `lang/en/poller.php`.

## Step 3: Stay in scope

Only these change: the new classes, the two enums, the registry, `lang/en/poller.php`, tests and, for modules that
use one method's data (Mempools, Packages), the method's place in their `pollingMethods()` preference list.

If the work needs anything else, such as a module change, a new module interface, a change to another method or a
migration, stop and tell the user it belongs in a separate pull request first. Do not work around a missing
interface inside the new method or a module.

Never:

- list the new method in a module that uses every method's data (Sensors, Vminfo): those find data sources by interface
- catch the client's exception in a module: throw `DataSourceUnavailable` (or a subclass) from the data source
- add `poller_type` special cases to `Sensor`: give sensors a stable `sensor_index`
- look up `$device->pollingMethod()` or save settings from the client

## Step 4: Test

- `probe()` success and failure, with recorded responses from a real device (`Http::fake()`, `Process::fake()`).
- The data source, from recorded responses: discovery, polling, and `DataSourceUnavailable` when the device does not
  answer.
- Add the method to `tests/Unit/Polling/DataSourceTest.php` and `tests/Unit/Polling/PollingMethodRegistryTest.php`.

Then run `./lnms dev:check` and `composer test:types-new`.
