# TeamPager

LibreNMS can page whoever is on call in TeamPager. A LibreNMS alert opens a
page; when the alert recovers, the page resolves itself and escalation stops.

## Configuration

In TeamPager, open Organization > Integrations and copy the webhook URL and
the webhook secret. To page a specific schedule, use the URL shown for that
schedule (it ends with `?scheduleId=…`).

| Config | Example |
| --- | --- |
| Webhook URL | `https://hooks.teampager.io/webhooks/{org-id}` |
| Webhook Secret | `tpwh_…` |

## Behaviour

| LibreNMS | TeamPager |
| --- | --- |
| Alert title | Page title |
| Alert message | Page details |
| Alert, worse, better, changed | Opens the page (repeats do not page again) |
| Recovered | Resolves the page |
| Acknowledged | Nothing is sent; acknowledge the page in TeamPager |

Each LibreNMS alert (one rule on one device) maps to one page, so repeated
notifications do not open a second page while the first is unresolved.

More information: <https://www.teampager.io>
