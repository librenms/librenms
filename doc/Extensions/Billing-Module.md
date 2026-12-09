# Billing Module

The billing module creates a bill with a quota and a set of ports. It
then tracks the use of these ports. It shows the use and the overage in
the bill.
Accounting works by total transferred data and by 95th percentile.

To enable and use the billing module, do these steps:

!!! setting "system/billing"
    ```bash
    lnms config:set enable_billing true
    ```

=== "Cron"
    Edit `/etc/cron.d/librenms` and add this line:
    ```bash
    */5 * * * * librenms /opt/librenms/poll-billing.php >> /dev/null 2>&1
    01  * * * * librenms /opt/librenms/billing-calculate.php >> /dev/null 2>&1
    ```

=== "Dispatcher Service"
    Go to Settings -> Poller -> Settings
    Then select `Billing Enabled` for each poller.

## How usage is collected

Billing does not query devices. Each billing run accounts the traffic
counters that the pollers stored at their last poll. For ports, these are
`ifInOctets` and `ifOutOctets` from the ports poller module. For SAPs, these
are the SAP counters from the MPLS poller module. The device of each billed
source must have that poller module enabled. When a source was not polled
since the previous billing run, it adds nothing to that run. Billing accounts
its traffic after the next poll.

## Adding a bill

To create a new bill, from the LibreNMS menu select Ports -> Traffic Bills and
select `+ Create Bill`.

Enter the details in the form. Choose the source type to bill, such as a
port or a Nokia SAP, then select the source.

To add more sources later, open the bill, select `Edit` and use the
`Add Source` form. One bill can mix source types, and billing sums their
usage.

## Billing Nokia SAPs

On Nokia SR OS devices, also called TiMOS, the customer handoff of a service
is a SAP. SAP stands for Service Access Point, which is a port plus an
encapsulation. A SAP is not an interface in the ifTable, so it cannot be
billed as a port. Instead a bill can be based on individual SAPs. Billing
accounts the traffic counters that the MPLS poller module already collects
for the SAP graphs.

Select `Nokia SAP` as the source in the `Add Traffic Bill` dialog or the
`Add Source` form. LibreNMS only knows the SAPs of a device when the MPLS
discovery and poller modules are enabled on it.

## 95th Percentile Calculation

For 95th percentile billing, LibreNMS uses the higher of the input
calculation and the output calculation by default.

To use the total of the input and the output for the 95th percentile,
set 95th Calculation to "Aggregate". This setting applies to one bill.

!!! setting "system/billing"
    ```bash
    lnms config:set billing.95th_default_agg true
    ```

This configuration setting is cosmetic. It only changes the default
option of a new bill.