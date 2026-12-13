# Kudosity

LibreNMS can send alerts as SMS through the Kudosity messaging API.

## Configuration

Create a Kudosity alert transport in LibreNMS and provide the following values:

| Config | Example |
| --- | --- |
| API Key | `your-api-key` |
| Sender | `61400000000` |
| Recipients | `61400000001`<br>`61400000002` |

The API key is under Settings > API Settings in the Kudosity app. Use the V2
API key.

The sender must be a virtual number or sender ID on your Kudosity account that
can send to the recipients' country.

Enter recipients in international format, one per line or separated by
commas. Spaces and a leading `+` or `00` are removed. Each recipient gets a
separate SMS containing the alert title (for example `Alert for device
core-router-01 - Devices up/down`), or the template body if the title is
empty. If a number is invalid, or the API rejects any message, the transport
reports a failure.

API documentation: <https://developers.kudosity.com>
