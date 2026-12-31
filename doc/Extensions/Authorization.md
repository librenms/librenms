# Authorization

Users get their permissions from **roles**. A role is a set of permissions, such as `sensor.view` or
`device.update`. Permissions cannot be given to a user directly, only through a role.

On top of that, you can **assign** devices, ports and bills to a user. Many permissions only show the
items on what the user can access.

## Roles

| Role | What the user can do |
|---|---|
| `admin` | Everything. Assign it only to trusted administrators. |
| `global-read` | View everything, change nothing. |
| `user` | View everything on the devices, ports and bills assigned to them. |

You can also create your own roles with any set of permissions under
**Settings (cog icon) -> Manage Users -> Roles**.

![Roles Management Screen](../img/webui-roles-management.png)

## Viewing

Most areas have two view permissions. Using routing as the example:

| The role has | The user sees |
|---|---|
| `routing.viewAll` | all routing data |
| `routing.view` | routing data on the devices and ports they can access |
| neither | no routing data |

**Which devices, ports and bills a user can access:**

*   **Devices:** assigned to the user, directly or through an assigned static device group, or all of them
    with `device.viewAll`.
*   **Ports:** assigned to the user, on a device they can access, or all of them with `port.viewAll`.
    Access to a port does not give access to its device.
*   **Bills:** assigned to the user, or all of them with `bill.viewAll`.

Data without its own permission, such as device statistics or processes, follows device and port access.

### Examples

| The role has | Assigned to the user | Sees routing data on |
|---|---|---|
| `routing.view` | Router-01 | Router-01 |
| `routing.view` | port Gi0/1 of Switch-02 | port Gi0/1 only |
| `routing.view`, `device.viewAll` | nothing | every device |
| `routing.viewAll` | nothing | every device |
| `device.viewAll` | Router-01 | nothing, the role has no routing permission |

### Items linked to devices

Locations, groups, maps and similar items are never assigned themselves. With their `view` permission:

*   **Locations, device groups, port groups and IP networks** show when the user can access any of their
    devices or ports, or when they are empty.
*   **Custom maps and neighbour links** show only when the user can access all of their devices, because
    they display them.
*   **Alert rules** show when mapped to a device, group or location the user can access. Rules without a
    mapping apply to every device, so they need access to every device.
*   **SSL certificates** that are not on a device always show.

Areas that are not linked to devices, such as alert templates, pollers or users, have only a `view`
permission, and it shows all of them.

## Changing

The `update` and `delete` permissions only work on items the user can see. With `sensor.viewAll` and
`sensor.update` a user can change every sensor. With `sensor.view` and `sensor.update` they can change
the sensors on the devices they can access. Selecting `update` or `delete` on the role page also selects
`view`.

## Where to manage it

| Task | Web UI path |
|---|---|
| Create or edit roles | **Settings (cog icon) -> Manage Users -> Roles** |
| Give a user a role | **Settings (cog icon) -> Manage Users -> Edit (pencil icon)** |
| Assign devices, ports, bills and device groups | **Settings (cog icon) -> Manage Users -> Manage Access (tasks icon)** |

![Edit User Permissions](../img/webui-user-edit-permissions.png)

From the command line, `./lnms user:add` creates a user with a role.

## Examples

**NOC operator: sees all devices and alerts, changes nothing.**
Create a role with `device.viewAll`, `port.viewAll`, `alert.viewAll` and `eventlog.viewAll`. No
assignments are needed.

**Customer: sees only their own devices and ports.**
Give them the built-in `user` role. In **Manage Access**, assign their devices and any ports they use on
shared devices, such as an uplink port. They see their devices and those ports, and nothing else.

**Billing manager: sees all bills.**
Create a role with `bill.viewAll` and `bill.update`. To limit them to some bills, use `bill.view`
instead of `bill.viewAll` and assign the bills in **Manage Access**.
