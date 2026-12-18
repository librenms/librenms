<?php

namespace LibreNMS\Polling\Method\Methods;

use App\Facades\LibrenmsConfig;
use App\Models\Device;
use App\Models\DevicePollingMethod;
use App\Models\Secret;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryOptions;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\SecretType;
use LibreNMS\Modules\Core;
use LibreNMS\Polling\Method\Config\PollingMethodConfig;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Method\Definitions\SnmpDefinition;
use LibreNMS\Polling\Method\ProbeResult;
use LibreNMS\Polling\Secrets\Data\SnmpCommunitySecretData;
use LibreNMS\Polling\Secrets\Data\SnmpV3SecretData;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use SnmpQuery;

/**
 * @extends PollingMethod<SnmpConfig>
 */
final class SnmpPollingMethod extends PollingMethod
{
    public function __construct(
        private readonly ?SnmpBackendInterface $backend = null,
    ) {
    }

    public function definition(): SnmpDefinition
    {
        return new SnmpDefinition;
    }

    public function defaultAffectsAvailability(): bool
    {
        return true;
    }

    /**
     * @return array{version: string, transport: string, port: int, timeout: int|float, retries: int, max_repeaters: int, max_oid: int, bulk: bool, context: ?string, port_association_mode: string}
     */
    public function defaults(?Device $device = null): array
    {
        $os = $device?->os ?: 'generic';

        return [
            'version' => 'v2c',
            'transport' => LibrenmsConfig::get('snmp.transports.0', 'udp'),
            'port' => (int) LibrenmsConfig::get('snmp.port', 161),
            'timeout' => (float) LibrenmsConfig::get('snmp.timeout', 1),
            'retries' => (int) LibrenmsConfig::get('snmp.retries', 5),
            'max_repeaters' => max(0, (int) LibrenmsConfig::getOsSetting($os, 'snmp.max_repeaters', LibrenmsConfig::get('snmp.max_repeaters', 0))),
            'max_oid' => max(1, (int) LibrenmsConfig::getOsSetting($os, 'snmp_max_oid', LibrenmsConfig::get('snmp.max_oid', 10))),
            'bulk' => filter_var(LibrenmsConfig::getOsSetting($os, 'snmp_bulk', LibrenmsConfig::get('snmp_bulk', true)), FILTER_VALIDATE_BOOLEAN),
            'context' => null,
            'port_association_mode' => LibrenmsConfig::get('default_port_association_mode', 'ifIndex'),
        ];
    }

    public function config(Device $device, ?DevicePollingMethod $deviceMethod = null): SnmpConfig
    {
        $secret = $this->secretData($deviceMethod?->secret);
        assert(! $secret instanceof \LibreNMS\Polling\Secrets\Data\SecretData || $secret instanceof SnmpCommunitySecretData || $secret instanceof SnmpV3SecretData);

        return SnmpConfig::make(($deviceMethod->settings ?? []) + $this->defaults($device), $secret);
    }

    /**
     * The SNMP version of the method, without decrypting the secret.
     */
    public function version(?DevicePollingMethod $deviceMethod): string
    {
        return SnmpConfig::version($deviceMethod?->secret?->secret_type, $deviceMethod?->settings['version'] ?? null);
    }

    /**
     * The transport for the device, without decrypting the secret.
     */
    public function transport(Device $device): string
    {
        return $device->pollingMethod(PollingMethodType::Snmp)?->settings['transport'] ?? $this->defaults($device)['transport'];
    }

    /**
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function probe(Device $device, PollingMethodConfig $config): ProbeResult
    {
        assert($config instanceof SnmpConfig);

        $backend = $this->backend ?? resolve(SnmpBackendInterface::class);

        // Carry the device's SNMP context: agents that require one (e.g. Toshiba
        // e-STUDIO "MFP") silently drop requests without it, so the probe timed out.
        $options = SnmpQueryOptions::quickPrint();
        $options->context = (string) $config->context;

        $response = $backend->get(
            $device->pollerTarget(),
            ['SNMPv2-MIB::sysObjectID.0'],
            $config,
            $options
        );

        $success = $response->getExitCode() === 0
            || $response->getExitCode() === 2
            || $response->isValid();

        $error = $success ? null : ($response->getErrorMessage() ?: ($response->stderr ?: null));

        return new ProbeResult($success, ['response' => $response], $error);
    }

    /**
     * A community for v1 and v2c, or a v3 secret.
     *
     * @return SecretType[]
     */
    public function secretTypes(): array
    {
        return [SecretType::SnmpCommunity, SecretType::SnmpV3];
    }

    /**
     * Its secret, or without one the default credentials, most preferred first. Empty when none of them exist.
     * For a new device each community is then tried again as v1 unless the version is set, some devices only speak v1.
     * The retries come after every other candidate, like the legacy default SNMP versions v2c, v3, v1.
     *
     * @return list<DevicePollingMethod>
     */
    public function candidates(Device $device, DevicePollingMethod $deviceMethod): array
    {
        $secrets = $deviceMethod->secret !== null ? [$deviceMethod->secret] : $this->defaultSecrets($deviceMethod);
        $candidates = array_map(fn (Secret $secret): DevicePollingMethod => $this->withSecret($deviceMethod, $secret), $secrets);

        if ($device->exists || ! empty($deviceMethod->settings['version'])) {
            return $candidates;
        }

        foreach ($secrets as $secret) {
            if ($secret->secret_type === SecretType::SnmpCommunity) {
                $candidates[] = $this->withSecret($deviceMethod, $secret, [...$deviceMethod->settings ?? [], 'version' => 'v1']);
            }
        }

        return $candidates;
    }

    /**
     * The default credentials in the configured order, of the secret type the device is added with or of any SNMP type.
     *
     * @return list<Secret>
     */
    private function defaultSecrets(DevicePollingMethod $deviceMethod): array
    {
        /** @var array<int, int> $ids */
        $ids = (array) LibrenmsConfig::get('snmp.default_credentials', []);

        return Secret::whereIn('secret_type', $deviceMethod->defaultSecretType instanceof SecretType ? [$deviceMethod->defaultSecretType] : $this->secretTypes())
            ->whereIn('id', $ids)
            ->get()
            ->sortBy(fn (Secret $secret): int|false => array_search($secret->id, $ids))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>|null  $settings  null keeps the settings of the method
     */
    private function withSecret(DevicePollingMethod $deviceMethod, Secret $secret, ?array $settings = null): DevicePollingMethod
    {
        $candidate = $deviceMethod->replicate();
        $candidate->settings = $settings ?? $candidate->settings;
        $candidate->secret_id = $secret->id;
        $candidate->setRelation('secret', $secret);

        return $candidate;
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

        return ProbeResult::failure($result->stats(), $result->errorMessage(), [$this->noReplyReason($deviceMethod, $deviceMethod->secret)]);
    }

    private function noReplyReason(DevicePollingMethod $deviceMethod, Secret $secret): string
    {
        return trans('exceptions.host_unreachable.no_reply_secret', [
            'version' => $this->version($deviceMethod),
            'secret' => $secret->description,
        ]);
    }

    public function enrichDeviceMetadata(Device $device): void
    {
        $sysName = SnmpQuery::device($device)->get('SNMPv2-MIB::sysName.0')->value();
        if (! empty($sysName)) {
            $device->sysName = (string) $sysName;
        }

        $device->os = Core::detectOS($device);
    }
}
