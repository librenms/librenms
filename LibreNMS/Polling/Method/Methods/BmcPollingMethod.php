<?php

namespace LibreNMS\Polling\Method\Methods;

use App\Models\Device;
use App\Models\DevicePollingMethod;
use LibreNMS\Data\Source\BmcSnmp;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Enum\SnmpOidOutput;
use LibreNMS\Modules\Core;
use LibreNMS\Polling\Method\Config\BmcConfig;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\DataSources\BmcDataSource;
use LibreNMS\Polling\Method\Definitions\BmcDefinition;
use LibreNMS\Polling\Method\ProbeResult;
use LibreNMS\Polling\Secrets\Data\SnmpCommunitySecretData;
use LibreNMS\Polling\Secrets\Data\SnmpV3SecretData;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

/**
 * The BMC or iDRAC, queried at its own address with the SNMP settings of the host.
 *
 * @extends PollingMethod<BmcConfig>
 */
final class BmcPollingMethod extends PollingMethod
{
    public function __construct(
        private readonly ?SnmpBackendInterface $backend = null,
    ) {
    }

    public function definition(): BmcDefinition
    {
        return new BmcDefinition;
    }

    public function defaultAffectsAvailability(): bool
    {
        return false;
    }

    /**
     * The address of the BMC or iDRAC: falls back to the IPMI host or the device's hostname.
     *
     * @return array{hostname: string}
     */
    public function defaults(?Device $device = null): array
    {
        $ipmiHost = $device?->pollingMethod(PollingMethodType::BmcIpmi)?->settings['hostname'] ?? null;

        return [
            'hostname' => (string) ($ipmiHost ?: ($device->hostname ?? '')),
        ];
    }

    public function config(Device $device, ?DevicePollingMethod $deviceMethod = null): BmcConfig
    {
        $settings = ($deviceMethod->settings ?? []) + $this->defaults($device);

        // the SNMP settings and port of the host, only the credential may differ
        $snmpMethod = $device->pollingMethod(PollingMethodType::Snmp);
        $snmpSettings = ($snmpMethod->settings ?? []) + resolve(SnmpPollingMethod::class)->defaults($device);
        $secret = $this->secretData($deviceMethod?->secret) ?? $this->secretData($snmpMethod?->secret);
        assert($secret === null || $secret instanceof SnmpCommunitySecretData || $secret instanceof SnmpV3SecretData);
        $base = SnmpConfig::make($snmpSettings, $secret);

        return new BmcConfig(
            hostname: $settings['hostname'],
            version: $base->version,
            community: $base->community,
            authname: $base->authname,
            authpass: $base->authpass,
            authlevel: $base->authlevel,
            authalgo: $base->authalgo,
            cryptopass: $base->cryptopass,
            cryptoalgo: $base->cryptoalgo,
            transport: $base->transport,
            port: $base->port,
            context: $base->context,
            timeout: $base->timeout,
            retries: $base->retries,
            maxRepeaters: $base->maxRepeaters,
            maxOid: $base->maxOid,
            bulk: $base->bulk,
            portAssociationMode: $base->portAssociationMode,
        );
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function probe(Device $device, PollingMethodConfig $config): ProbeResult
    {
        assert($config instanceof BmcConfig);

        $backend = $this->backend ?? resolve(SnmpBackendInterface::class);

        $options = SnmpQueryOptions::quickPrint();
        $sysDescr = $backend->get($config->hostname, ['SNMPv2-MIB::sysDescr.0'], $config, $options);

        $success = $sysDescr->getExitCode() === 0
            || $sysDescr->getExitCode() === 2
            || $sysDescr->isValid();

        if (! $success) {
            return ProbeResult::failure(errorMessage: $sysDescr->getErrorMessage() ?: ($sysDescr->stderr ?: null));
        }

        $bmc = BmcSnmp::device($device, $config);
        $bmc->sysDescr = (string) $sysDescr->value();

        // the usual detection matches sysObjectID numerically
        $oidOptions = SnmpQueryOptions::quickPrint();
        $oidOptions->oidFormat = SnmpOidOutput::Numeric;
        $bmc->sysObjectID = (string) $backend->get($config->hostname, ['SNMPv2-MIB::sysObjectID.0'], $config, $oidOptions)->value();

        return ProbeResult::success([
            'bmc_os' => Core::detectOS($bmc, false),
            'sysDescr' => (string) $bmc->sysDescr,
            'sysObjectID' => (string) $bmc->sysObjectID,
        ]);
    }

    /**
     * A community for v1 and v2c, or a v3 secret.
     */
    public function secretTypes(): array
    {
        return [SecretType::SnmpCommunity, SecretType::SnmpV3];
    }

    public function dataSourceClass(): string
    {
        return BmcDataSource::class;
    }

    public function dataSource(Device $device, PollingMethodConfig $config, ProbeResult $result): BmcDataSource
    {
        assert($config instanceof BmcConfig);

        return new BmcDataSource($device, $config, $result);
    }

    /**
     * A failure names the SNMP version and the credential that did not reply.
     */
    public function discover(Device $device, DevicePollingMethod $deviceMethod): ProbeResult
    {
        $result = $this->probe($device, $this->config($device, $deviceMethod));

        if ($result->isSuccess() || $deviceMethod->secret === null) {
            return $result;
        }

        $config = $this->config($device, $deviceMethod);

        return ProbeResult::failure($result->stats(), $result->errorMessage(), [trans('exceptions.host_unreachable.no_reply_secret', [
            'version' => $config->version,
            'secret' => $deviceMethod->secret->description,
        ])]);
    }
}
