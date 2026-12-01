<?php

namespace App\Console\Commands;

use App\Actions\Device\LegacyDeviceCreator;
use App\Console\LnmsCommand;
use App\Facades\LibrenmsConfig;
use App\Models\PollerGroup;
use App\Models\Secret;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use LibreNMS\Enum\PortAssociationMode;
use LibreNMS\Exceptions\HostExistsException;
use LibreNMS\Exceptions\HostnameExistsException;
use LibreNMS\Exceptions\HostUnreachableException;
use LibreNMS\Exceptions\MissingSecretException;
use LibreNMS\Polling\Method\Config\SnmpConfig;
use LibreNMS\Polling\Secrets\Definitions\SnmpV3SecretDefinition;
use Symfony\Component\Console\Exception\MissingInputException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

class DeviceAdd extends LnmsCommand
{
    /**
     * The name of the console command.
     *
     * @var string
     */
    protected $name = 'device:add';

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();

        $this->optionValues = [
            'transport' => ['udp', 'udp6', 'tcp', 'tcp6'],
            'port-association-mode' => PortAssociationMode::getModes(...),
            'auth-protocol' => \LibreNMS\SNMPCapabilities::supportedAuthAlgorithms(...),
            'privacy-protocol' => \LibreNMS\SNMPCapabilities::supportedCryptoAlgorithms(...),
        ];

        // SNMP settings have no defaults here, only values that are given are stored for the device
        $this->optionDefaults = [
            'poller-group' => fn () => LibrenmsConfig::get('default_poller_group'),
        ];

        $this->addArgument('device spec', InputArgument::REQUIRED);
        $this->addOption('v1', '1', InputOption::VALUE_NONE);
        $this->addOption('v2c', '2', InputOption::VALUE_NONE);
        $this->addOption('v3', '3', InputOption::VALUE_NONE);
        $this->addOption('secret', null, InputOption::VALUE_OPTIONAL);
        $this->addOption('community', 'c', InputOption::VALUE_REQUIRED);
        $this->addOption('port', 'r', InputOption::VALUE_REQUIRED);
        $this->addOption('transport', 't', InputOption::VALUE_REQUIRED);
        $this->addOption('display-name', 'd', InputOption::VALUE_REQUIRED);
        $this->addOption('security-name', 'u', InputOption::VALUE_REQUIRED);
        $this->addOption('auth-password', 'A', InputOption::VALUE_REQUIRED);
        $this->addOption('auth-protocol', 'a', InputOption::VALUE_REQUIRED, __('commands.device:add.options.auth-protocol', ['default' => SnmpV3SecretDefinition::DEFAULT_AUTHALGO]));
        $this->addOption('privacy-password', 'X', InputOption::VALUE_REQUIRED);
        $this->addOption('privacy-protocol', 'x', InputOption::VALUE_REQUIRED, __('commands.device:add.options.privacy-protocol', ['default' => SnmpV3SecretDefinition::DEFAULT_CRYPTOALGO]));
        $this->addOption('force', 'f', InputOption::VALUE_NONE);
        $this->addOption('ping-fallback', 'b', InputOption::VALUE_NONE);
        $this->addOption('poller-group', 'g', InputOption::VALUE_REQUIRED);
        $this->addOption('port-association-mode', 'p', InputOption::VALUE_REQUIRED);
        $this->addOption('ping-only', 'P', InputOption::VALUE_NONE);
        $this->addOption('os', 'o', InputOption::VALUE_REQUIRED);
        $this->addOption('hardware', 'w', InputOption::VALUE_REQUIRED);
        $this->addOption('sysName', 's', InputOption::VALUE_REQUIRED);
    }

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle(): int
    {
        $this->validate([
            'port' => 'nullable|numeric|between:1,65535',
            'transport' => ['nullable', Rule::in($this->optionValues['transport'])],
            'port-association-mode' => ['nullable', Rule::in(PortAssociationMode::getModes())],
            'auth-protocol' => ['nullable', Rule::in(\LibreNMS\SNMPCapabilities::supportedAuthAlgorithms())],
            'privacy-protocol' => ['nullable', Rule::in(\LibreNMS\SNMPCapabilities::supportedCryptoAlgorithms())],
            'poller-group' => ['numeric', Rule::in(PollerGroup::pluck('id')->prepend(0))],
        ]);

        $version = $this->option('v3') ? 'v3' : ($this->option('v2c') ? 'v2c' : ($this->option('v1') ? 'v1' : null));

        try {
            $creator = new LegacyDeviceCreator(
                hostname: (string) $this->argument('device spec'),
                display_template: $this->option('display-name'),
                poller_group: (int) $this->option('poller-group'),
                sysName: $this->option('sysName'),
                hardware: $this->option('hardware'),
                os: $this->option('os'),
                ping_only: (bool) $this->option('ping-only'),
                snmpver: $version,
                community: $this->option('community'),
                port: $this->option('port') ? (int) $this->option('port') : null,
                transport: $this->option('transport'),
                port_association_mode: $this->option('port-association-mode'),
                authname: $this->option('security-name'),
                authpass: $this->option('auth-password'),
                authalgo: $this->option('auth-protocol'),
                cryptopass: $this->option('privacy-password'),
                cryptoalgo: $this->option('privacy-protocol'),
                force: (bool) $this->option('force'),
                ping_fallback: (bool) $this->option('ping-fallback'),
                snmp_secret_id: $this->selectedSecretId($version),
            );

            $device = $creator->getDevice();
            $result = $creator->execute();

            if (! $result) {
                $this->error(trans('commands.device:add.messages.save_failed', ['hostname' => $device->hostname]));

                return 4;
            }

            $this->info(trans('commands.device:add.messages.added', ['hostname' => $device->hostname, 'device_id' => $device->device_id]));

            return 0;
        } catch (HostUnreachableException $e) {
            // host unreachable errors
            $this->error($e->getMessage() . PHP_EOL . implode(PHP_EOL, $e->getReasons()));
            $this->line(trans('commands.device:add.messages.try_force'));

            return 2;
        } catch (HostExistsException $e) {
            // host exists errors
            $this->error($e->getMessage());

            if (! $e instanceof HostnameExistsException) {
                $this->line(trans('commands.device:add.messages.try_force'));
            }

            return 3;
        } catch (MissingSecretException|MissingInputException|ModelNotFoundException|ValidationException $e) {
            $this->error($e->getMessage());

            return 1;
        } catch (Exception $e) {
            // other errors?
            $this->error("Error: $e");

            return 1;
        }
    }

    private function selectedSecretId(?string $version): ?int
    {
        if (! $this->input->hasParameterOption('--secret', true)) {
            return null;
        }

        if ($this->option('ping-only')) {
            throw ValidationException::withMessages(['secret' => __('commands.device:add.validation-errors.secret_ping_only')]);
        }

        $credentials = ['community', 'security-name', 'auth-password', 'auth-protocol', 'privacy-password', 'privacy-protocol'];
        if (collect($this->options())->only($credentials)->contains(fn ($value) => $value !== null)) {
            throw ValidationException::withMessages(['secret' => __('commands.device:add.validation-errors.secret_credentials')]);
        }

        $id = $this->option('secret');
        if ($id !== null) {
            $id = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw ValidationException::withMessages(['secret' => __('commands.device:add.validation-errors.secret_id')]);
            }

            return $id;
        }

        if (! $this->input->isInteractive()) {
            throw ValidationException::withMessages(['secret' => __('commands.device:add.validation-errors.secret_non_interactive')]);
        }

        $types = $version === null ? array_values(SnmpConfig::SECRET_TYPE_BY_VERSION) : [SnmpConfig::SECRET_TYPE_BY_VERSION[$version]];
        $choices = Secret::whereIn('secret_type', $types)
            ->orderBy('description')
            ->get(['id', 'description', 'secret_type'])
            ->mapWithKeys(fn (Secret $secret) => [$secret->id => $secret->description . ' (' . $secret->secret_type->label() . ')'])
            ->all();

        if ($choices === []) {
            throw ValidationException::withMessages(['secret' => __('commands.device:add.validation-errors.secret_no_choices')]);
        }

        $selection = $this->choice(__('commands.device:add.messages.select_secret'), $choices);

        return (int) array_search($selection, $choices, true);
    }
}
