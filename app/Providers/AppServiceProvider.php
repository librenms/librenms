<?php

namespace App\Providers;

use App\ApiClients\BingApi;
use App\ApiClients\GoogleMapsApi;
use App\ApiClients\MapquestApi;
use App\ApiClients\NominatimApi;
use App\Discovery\Sensor as DiscoverySensor;
use App\Facades\LibrenmsConfig;
use App\Horizon\Supervisors;
use App\Http\Controllers\Api\V1\RelationshipController;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Location;
use App\Models\Port;
use App\Models\Sensor;
use App\Models\User;
use App\Policies\RolePolicy;
use Illuminate\Console\Application as ConsoleApplication;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Laravel\Horizon\Console\HorizonCommand;
use Laravel\Horizon\Events\MasterSupervisorLooped;
use Laravel\Horizon\Horizon;
use Laravel\Horizon\MasterSupervisor;
use Laravel\Sanctum\Sanctum;
use LibreNMS\Cache\Device as DeviceCache;
use LibreNMS\Cache\PermissionsCache;
use LibreNMS\Cache\Port as PortCache;
use LibreNMS\Data\Source\Snmp\NetSnmp;
use LibreNMS\Data\Source\Snmp\PhpSnmp;
use LibreNMS\Data\Source\Snmp\SnmpBackendInterface;
use LibreNMS\Data\Source\Snmp\SnmpQueryBuilder;
use LibreNMS\Data\Source\Snmp\SnmpQueryInterface;
use LibreNMS\Data\Source\Snmp\SnmpTranslatorInterface;
use LibreNMS\Enum\SensorType;
use LibreNMS\Interfaces\Geocoder;
use LibreNMS\RRD\Backend\PhpRrd;
use LibreNMS\RRD\Backend\RrdBackendInterface;
use LibreNMS\RRD\Backend\Rrdtool;
use LibreNMS\Util\Binaries;
use LibreNMS\Util\Git;
use LibreNMS\Util\IP;
use LibreNMS\Util\Validate;
use LibreNMS\Util\Version;
use Spatie\Permission\Models\Role;
use Validator;

class AppServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/';

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->registerGeocoder();

        $this->app->scoped('permissions', fn (): PermissionsCache => new PermissionsCache());
        $this->app->scoped('device-cache', fn (): DeviceCache => new DeviceCache());
        $this->app->scoped('port-cache', fn (): PortCache => new PortCache());
        $this->app->scoped(Binaries::class);
        $this->app->scoped('sensor-discovery', fn (Application $app): DiscoverySensor => new DiscoverySensor($app->make('device-cache')->getPrimary()));

        $this->app->singleton('git', fn (): Git => new Git());
        $this->app->singleton(Supervisors::class);

        $this->app->bind(Device::class, function (Application $app) {
            /** @var DeviceCache $cache */
            $cache = $app->make('device-cache');

            return $cache->hasPrimary() ? $cache->getPrimary() : new Device;
        });

        $this->app->bind(SnmpBackendInterface::class, function (Application $app) {
            if (LibrenmsConfig::get('snmp.backend') === 'phpsnmp') {
                return $app->make(PhpSnmp::class);
            }

            return $app->make(NetSnmp::class);
        });
        $this->app->bind(SnmpTranslatorInterface::class, NetSnmp::class);
        $this->app->bind(SnmpQueryInterface::class, SnmpQueryBuilder::class);

        $this->app->singleton(RrdBackendInterface::class, function (Application $app): PhpRrd|Rrdtool {
            $rrdcached = LibrenmsConfig::get('rrdcached') ?: null;

            return LibrenmsConfig::get('rrd.backend') === 'php-rrd' ? new PhpRrd($rrdcached) : new Rrdtool($rrdcached, version: (string) LibrenmsConfig::get('rrdtool_version', '1.7.0'));
        });

        $this->callAfterResolving(GateContract::class, function (GateContract $gate): void {
            $gate->before(function (User $user, string $ability): ?bool {
                if ($ability === 'demo') {
                    return $user->hasRole('demo');
                }

                if ($user->hasRole('admin')) {
                    return true;
                }

                if ($user->hasRole('global-read') && preg_match('/^(\S+\.)?view(All|Any)?$/', $ability)) {
                    return true;
                }

                return null;
            });
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->bootCustomBladeDirectives();
        $this->bootCustomValidators();
        $this->configureMorphAliases();
        Version::registerAboutCommand();

        Password::defaults(function () {
            $validation = Password::min(LibrenmsConfig::get('password.min_length', 8));

            if (LibrenmsConfig::get('password.uncompromised', true)) {
                $validation->uncompromised();
            }

            return $validation;
        });

        $this->bootAuth();
        $this->bootHorizon();
        $this->bootRouteMacros();
    }

    private function bootRouteMacros(): void
    {
        /*
         * A read-only v1 JSON:API resource: index, show and the related link of each of the
         * resource's relationships, such as arp-entries/{arpEntry}/port named arp-entries.port.
         * The RelationshipController serves the related links.
         *
         * @param  class-string<\App\Http\Resources\Api\V1\JsonApiResource>  $resource
         */
        Route::macro('jsonApiResource', function (string $name, string $controller, string $resource): void {
            /** @var \Illuminate\Routing\Router $this */
            $parameter = Str::camel(Str::singular($name));

            $this->apiResource($name, $controller)->only(['index', 'show'])->parameters([$name => $parameter]);

            foreach ($resource::relationships() as $relationship) {
                $this->get("$name/{{$parameter}}/" . Str::kebab($relationship->name), RelationshipController::class)
                    ->name("$name.$relationship->name")
                    ->defaults('resource', $resource)
                    ->defaults('relationship', $relationship->name);
            }
        });
    }

    /**
     * Horizon runs the queue workers with their supervisors from the node's settings.
     * Status and statistics do not depend on it, see QueueServiceProvider.
     */
    private function bootHorizon(): void
    {
        if (! class_exists(Horizon::class)) {
            return;
        }

        Horizon::auth(fn ($request): bool => Supervisors::supported() && Gate::check('worker.horizon', [$request->user()]));
        ConsoleApplication::starting(fn (ConsoleApplication $artisan): ?\Symfony\Component\Console\Command\Command => $artisan->addCommand($this->app->make(HorizonCommand::class)->setAliases(['worker'])));
        MasterSupervisor::$nameResolver = fn (): string => Supervisors::masterBasename();
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            if ($event->command === 'horizon') {
                $this->app->make(Supervisors::class)->start();
            }
        });
        Event::listen(MasterSupervisorLooped::class, fn (MasterSupervisorLooped $event) => $this->app->make(Supervisors::class)->looped($event->master));
    }

    private function bootCustomBladeDirectives(): void
    {
        Blade::if('config', fn ($key, $value = true): bool => LibrenmsConfig::get($key) == $value);
        Blade::if('notconfig', fn ($key): bool => ! LibrenmsConfig::get($key));
        Blade::if('admin', fn (): bool => auth()->check() && auth()->user()->hasRole('admin')); // TODO remove

        // Graphing
        Blade::directive('signedGraphUrl', fn ($vars): string => "<?php echo \LibreNMS\Util\Url::forExternalGraph($vars); ?>");

        Blade::directive('signedGraphTag', fn ($vars): string => "<?php echo '<img class=\"librenms-graph\" src=\"' . \LibreNMS\Util\Url::forExternalGraph($vars) . '\" />'; ?>");

        Blade::directive('graphImage', fn ($expression): string => "<?php echo \LibreNMS\Util\Graph::getImageData($expression); ?>");
    }

    private function configureMorphAliases(): void
    {
        $sensor_types = [];
        foreach (SensorType::values() as $sensor_type) {
            $sensor_types[$sensor_type] = Sensor::class;
        }
        Relation::morphMap(array_merge([
            'interface' => Port::class,
            'sensor' => Sensor::class,
            'device' => Device::class,
            'device_group' => DeviceGroup::class,
            'location' => Location::class,
            'bgppeer' => \App\Models\BgpPeer::class,
            'service' => \App\Models\Service::class,
            'mempool' => \App\Models\Mempool::class,
            'processor' => \App\Models\Processor::class,
            'storage' => \App\Models\Storage::class,
            'application' => \App\Models\Application::class,
            'accesspoint' => \App\Models\AccessPoint::class,
            'bill' => \App\Models\Bill::class,
        ], $sensor_types));
    }

    private function registerGeocoder(): void
    {
        $this->app->alias(Geocoder::class, 'geocoder');
        $this->app->bind(Geocoder::class, function ($app) {
            $engine = LibrenmsConfig::get('geoloc.engine');

            switch ($engine) {
                case 'mapquest':
                    Log::debug('MapQuest geocode engine');

                    return $app->make(MapquestApi::class);
                case 'bing':
                    Log::debug('Bing geocode engine');

                    return $app->make(BingApi::class);
                case 'openstreetmap':
                    Log::debug('OpenStreetMap geocode engine');

                    return $app->make(NominatimApi::class);
                default:
                case 'google':
                    Log::debug('Google Maps geocode engine');

                    return $app->make(GoogleMapsApi::class);
            }
        });
    }

    private function bootCustomValidators(): void
    {
        Validator::extend('alpha_space', fn ($attribute, $value): int|false => preg_match('/^[\w\s]+$/u', (string) $value));

        Validator::extend('ip_or_hostname', function ($attribute, $value, $parameters, $validator) {
            // allow prefixes too
            if (str_contains($value, '/') && preg_match('#^(.+)/\d{1,3}$#', $value, $matches)) {
                return IP::isValid($matches[1]);
            }

            return IP::isValid($value) || Validate::hostname($value);
        });

        Validator::extend('is_regex', fn ($attribute, $value): bool => @preg_match($value, '') !== false);

        Validator::extend('zero_or_exists', function ($attribute, $value, $parameters, $validator) {
            if ($value === 0 || $value === '0') {
                return true;
            }

            $validator = Validator::make([$attribute => $value], [$attribute => 'exists:' . implode(',', $parameters)]);

            return $validator->passes();
        }, trans('validation.exists'));

        Validator::extend('url_or_xml', function ($attribute, $value): bool {
            if (! is_string($value)) {
                return false;
            }

            if (filter_var($value, FILTER_VALIDATE_URL) !== false) {
                return true;
            }

            libxml_use_internal_errors(true);
            $xml = simplexml_load_string($value);
            if ($xml !== false) {
                return true;
            }

            return false;
        });

        Validator::extend('array_keys_not_empty', function ($attribute, $value): bool {
            if (! is_array($value)) {
                return false;
            }

            return array_all($value, fn ($_, $key): bool => ! (is_string($key) && strlen(trim($key)) === 0));
        });

        Validator::extend('date_or_relative', function ($attribute, $value, $parameters, $validator) {
            if (is_string($value) && preg_match('/^\d{9,13}$/', $value)) {
                return true;
            }

            if (is_string($value) && preg_match('/^[+-]?\d+(mo|[smhdwy])$/', $value)) {
                return true;
            }

            return $validator->validateDate($attribute, $value);
        });
    }

    public function bootAuth(): void
    {
        Gate::policy(Role::class, RolePolicy::class);

        Auth::provider('legacy', fn ($app, array $config): LegacyUserProvider => new LegacyUserProvider());

        Sanctum::getAccessTokenFromRequestUsing(function (Request $request) {
            if ($request->is('api/v0*')) {
                return $request->header('X-Auth-Token')
                    ?? $request->bearerToken()
                    ?? $request->query('api_token')
                    ?? $request->input('api_token')
                    ?? $request->getPassword();
            }

            return $request->bearerToken();
        });

        Sanctum::authenticateAccessTokensUsing(function ($accessToken, $isValid): bool {
            if (! $isValid) {
                return false;
            }

            return (bool) ($accessToken->tokenable->enabled ?? false);
        });

        Gate::define('admin', fn (User $user): bool => $user->hasRole('admin'));
        Gate::define('global-read', fn (User $user): bool => $user->hasAnyRole('admin', 'global-read'));
        Gate::define('demo', fn (User $user): bool => $user->hasRole('demo'));
    }
}
