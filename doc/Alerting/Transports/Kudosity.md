# Kudosity

LibreNMS can send alerts as SMS through the Kudosity messaging API.

## Configuration

Create a Kudosity alert transport in LibreNMS and provide the following values:

| Config | Example |
| --- | --- |
| API Key | `your-api-key` |
| Sender | `61400000000` |
| Mobile Number | `61400000001` |

The API key is under Settings > API Settings in the Kudosity app. Use the V2
API key.

The sender must be a virtual number or sender ID on your Kudosity account that
can send to the mobile number's country.

Enter the mobile number in international format. Spaces and a leading `+` or
`00` are removed. To alert more than one person, create one transport per
mobile number.

The SMS contains the alert title (for example `Alert for device
core-router-01 - Devices up/down`), or the template body if the title is
empty. If the number is invalid, or the API rejects the message, the transport
reports a failure.

API documentation: <https://developers.kudosity.com>
