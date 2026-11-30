## Versioning

The versioning of an API is difficult. We examined many options.

We put the version into the API endpoint itself: `/api/v0`. The API is
new and still in active development. We therefore start at v0 to show
this development state.

## Tokens

Endpoints require authentication using an API access token. You can create and manage tokens
in the LibreNMS web interface by navigating to **Settings (gear icon) → API Settings → API Access** (or `/api-access/`).

To create a token:

- Click **Create API access token**.
- Enter an optional description.
- Select a token expiration (e.g. Never, 7 days, 30 days, 90 days, 1 year, or a custom number of days).
- Choose the **allowed HTTP methods** and, optionally, the **allowed resources** (see below).
- Click **Create**.
- Copy the generated API token immediately. For security, tokens are stored as SHA-256 hashes and will only be displayed once upon creation or reset.

API tokens are generated in the format `{id}|{secret}` (for example: `1|abc123...`).

### Restricting a token's permissions

By default a new token is allowed every HTTP method and every resource, exactly like before this
feature existed. You can restrict a token at creation time:

- **HTTP methods** — Select only `GET` to create a read-only token. Any request using a method the
  token was not granted is rejected with `HTTP 403 Forbidden`, regardless of what the request
  tries to do.
- **Resources** — Optionally restrict the token to specific resource groups (Devices, Ports,
  Alerts, Bills, Locations, Inventory, Routing / BGP, VLANs, VRFs, Logs, System / Pollers). Leave
  every resource unchecked to allow all of them. A handful of endpoints that do not belong to any
  resource (`/api/v0/ping`, `/api/v0/system`) are always reachable, since they expose no
  LibreNMS data.

A token's permissions can never exceed what its owner's account is already allowed to do: the
effective permissions of a request are always the **intersection** of the user's own RBAC
permissions and the token's own restrictions. An administrator who creates a read-only token gets
a token that can only read, even though the administrator account itself can write. A
`global-read` user's token can never write, no matter which HTTP methods are selected on it. This
is enforced on every request, server-side, and is independent of anything the browser sends.

Resetting a token (generating a new secret for the same token) keeps its existing HTTP
method/resource restrictions; it does not reset them to full access.

### Upgrading from an earlier LibreNMS version

Every API token that existed before this feature was added keeps working exactly as before: such
tokens are internally marked as full access (every HTTP method, every resource) and nothing about
their behavior changes after upgrading. The same applies to tokens created with
`php artisan api-token:create` or any other code path that does not explicitly restrict a token.

### Limitations

- A token's resource restriction only covers endpoints that are already gated by a LibreNMS
  permission in the API routes. Restricting a token's resources denies it access to any endpoint
  whose resource has not been added to `config/api_token_resources.php` yet (fail closed), rather
  than silently allowing it.
- A token's method/resource restrictions can currently only be set when the token is created (or
  preserved across a reset); there is no API/UI to edit them on an existing token afterwards. To
  change a token's restrictions, create a new one.

## Authentication

API requests are authenticated via HTTP headers.

All API endpoints accept the standard `Authorization: Bearer` header:

- `Authorization: Bearer YOURAPITOKENHERE`

For backwards compatibility, **API v0** (`/api/v0`) also supports:

- `X-Auth-Token: YOURAPITOKENHERE`

## Endpoints

This documentation describes each endpoint and gives examples. The API
also lets you move through it without knowledge of the API routes.

To do this, first call `/api/v0`:

```curl
curl -H 'Authorization: Bearer YOURAPITOKENHERE' https://librenms.org/api/v0
```

Output:

```json
{
 "list_bgp": "https://librenms.org/api/v0/bgp",
  ...
 "edit_rule": "https://librenms.org/api/v0/rules"
}
```

## Input

There are three input methods for the API. A call can use two or three
of them together.

- Parameters in the API route. For example, the details of a device
  need the hostname in the route: `/api/v0/devices/:hostname`.
- Parameters in the query string. For example, this call lists all
  devices on your install but shows only the down devices:
  `/api/v0/devices?type=down`
- Data in JSON. This method adds and updates information. For example,
  it adds a new device:

```curl
curl -X POST -d '{"hostname":"localhost.localdomain","version":"v1","community":"public"}' -H 'Authorization: Bearer YOURAPITOKENHERE' https://librenms.org/api/v0/devices
```

## Output

The API has two output types:

- JSON: most API responses give JSON, as in the example above.
- PNG: this type applies to a request for an image, such as a graph of
  a switch port.

## Endpoint Categories

- [Devices](Devices.md)
- [DeviceGroups](DeviceGroups.md)
- [Ports](Ports.md)
- [Port_Groups](Port_Groups.md)
- [PortGroups](PortGroups.md)
- [PortSecurity](PortSecurity.md)
- [Alerts](Alerts.md)
- [Routing](Routing.md)
- [Switching](Switching.md)
- [Inventory](Inventory.md)
- [Bills](Bills.md)
- [ARP](ARP.md)
- [Services](Services.md)
- [Logs](Logs.md)
- [System](System.md)
- [Pollers](Pollers.md)
- [Locations](Locations.md)
