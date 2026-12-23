<?php

namespace App\Models;

use App\Facades\DeviceCache;
use App\Facades\LibrenmsConfig;
use App\Models\Traits\Filterable;
use App\Observers\DeviceObserver;
use App\View\SimpleTemplate;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use LibreNMS\Cache\DeviceMaintenanceCache;
use LibreNMS\Enum\DeviceStatus;
use LibreNMS\Enum\MaintenanceStatus;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Exceptions\InvalidIpException;
use LibreNMS\Polling\Method\PollingMethodAccessor;
use LibreNMS\Polling\Method\PollingMethodRegistry;
use LibreNMS\Polling\ModuleStatus;
use LibreNMS\Util\IP;
use LibreNMS\Util\Rewrite;
use LibreNMS\Util\Time;
use LibreNMS\Util\Url;

/**
 * @property-read int|null $ports_count
 * @property-read int|null $sensors_count
 * @property-read int|null $wirelessSensors_count
 *
 * @method static \Database\Factories\DeviceFactory factory(...$parameters)
 */
#[ObservedBy([DeviceObserver::class])]
class Device extends BaseModel
{
    use HasFactory;
    use Filterable;

    public $timestamps = false;
    protected $primaryKey = 'device_id';
    protected $fillable = [
        'disable_notify',
        'disabled',
        'features',
        'hardware',
        'hostname',
        'display_template',
        'icon',
        'ignore',
        'ignore_status',
        'ip',
        'location_id',
        'notes',
        'os',
        'override_sysLocation',
        'overwrite_ip',
        'poller_group',
        'purpose',
        'serial',
        'status',
        'status_reason',
        'sysDescr',
        'sysName',
        'sysObjectID',
        'snmpEngineID',
        'type',
        'version',
        'uptime',
    ];

    protected array $filterable = [
        'device_id',
        'hostname',
        'sysName',
        'display',
        'hardware',
        'os',
        'location_id',
        'version',
        'features',
        'type',
        'status',
        'disabled',
        'ignore',
        'disable_notify',
        'poller_group',
        'groups.id',
        'serviceTemplates.id',
        'secrets.secret_id',
        'cves.cve_id',
        'search',
        'state',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'inserted' => 'datetime',
            'last_discovered' => 'datetime',
            'last_polled' => 'datetime',
            'status' => 'boolean',
            'mtu_status' => 'boolean',
            'ignore' => 'boolean',
            'ignore_status' => 'boolean',
            'disabled' => 'boolean',
            'disable_notify' => 'boolean',
            'override_sysLocation' => 'boolean',
        ];
    }

    // ---- Helper Functions ----

    public static function findByHostname(string $hostname): ?self
    {
        return static::where('hostname', $hostname)->first();
    }

    public function pollerTarget(): string
    {
        return ($this->overwrite_ip ?: $this->hostname) ?: '';
    }

    /**
     * Polling method configs and status for this device.
     */
    public function polling(): PollingMethodAccessor
    {
        return new PollingMethodAccessor($this, app(PollingMethodRegistry::class));
    }

    /**
     * Find the device with this address, preferring a device that owns it over one that has it on a port.
     */
    public static function findByIp(?string $ip): ?self
    {
        if ($ip === null) {
            return null;
        }

        try {
            $ip = IP::parse($ip);
            $device_id = static::hasIp($ip)->orderByIpOwner($ip)->value('device_id');
            $device = DeviceCache::get($device_id);

            return $device->exists ? $device : null;
        } catch (InvalidIpException) {
            return null;
        }
    }

    public function pollingMethod(PollingMethodType $method): ?DevicePollingMethod
    {
        if ($method === PollingMethodType::Unknown) {
            return null; // any number of unknown types, none of them is used
        }

        if (! $this->relationLoaded('pollingMethods')) {
            if (! $this->exists) {
                return null;
            }
            $this->load('pollingMethods');
        }

        return $this->pollingMethods->firstWhere('method_type', $method);
    }

    /**
     * SNMP contexts to walk for per VRF data: the default context, plus the contexts of
     * non-default VRFs that answered at the last discovery and were not disabled by the user.
     *
     * @return string[]
     */
    public function getVrfContexts(): array
    {
        return $this->vrfs
            ->filter(fn (Vrf $vrf): bool => $vrf->isContextWalked())
            ->pluck('context_name')
            ->prepend('')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Contexts of VRFs that are not walked right now, because they stopped answering or were disabled.
     * Modules keep the rows of these contexts until the VRF or its context is removed.
     *
     * @return string[]
     */
    public function getSkippedVrfContexts(): array
    {
        return $this->vrfs
            ->filter(fn (Vrf $vrf): bool => $vrf->context_name !== null && ! $vrf->isDefault() && ! $vrf->isContextWalked())
            ->pluck('context_name')
            ->diff($this->getVrfContexts())
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Find the VRF of rows walked from an SNMP context.
     * Some tables store the VRF name as the context, so names are matched as well.
     */
    public function vrfIdForContext(?string $context): ?int
    {
        if ($context === null || $context === '') {
            return null; // default context
        }

        return $this->vrfs->firstWhere('context_name', $context)->vrf_id
            ?? $this->vrfs->firstWhere('vrf_name', $context)?->vrf_id;
    }

    /**
     * @deprecated use display field directly.
     */
    public function displayName(): string
    {
        return $this->display ?: '';
    }

    /**
     * Returns the device name if not already displayed
     */
    public function name(): string
    {
        $display = $this->display;

        if (! Str::contains($display, $this->hostname)) {
            return (string) $this->hostname;
        }
        if (! Str::contains($display, $this->sysName)) {
            return (string) $this->sysName;
        }

        return '';
    }

    public function regenerateDisplayName(): void
    {
        $hostname_is_ip = IP::isValid($this->hostname);

        $display = SimpleTemplate::parse($this->display_template ?: LibrenmsConfig::get('device_display_default',
            '{{ $hostname }}'), [
                'hostname' => $this->hostname,
                'sysName' => $this->sysName ?: $this->hostname,
                'sysName_fallback' => $hostname_is_ip ? $this->sysName : $this->hostname,
                'ip' => $this->overwrite_ip ?: ($hostname_is_ip ? $this->hostname : $this->ip),
            ]);

        $this->display = substr($display, 0, 128);
    }

    public function isUnderMaintenance(): bool
    {
        return $this->getMaintenanceStatus() !== MaintenanceStatus::None;
    }

    /**
     * Without a rule only schedules that apply to all rules are considered,
     * with a rule schedules limited to that rule are considered as well.
     */
    public function getMaintenanceStatus(?int $ruleId = null): MaintenanceStatus
    {
        if (! $this->device_id) {
            return MaintenanceStatus::None;
        }

        return app(DeviceMaintenanceCache::class)->statusFor($this->device_id, $ruleId);
    }

    public function getDeviceStatus(): DeviceStatus
    {
        if ($this->disabled) {
            return DeviceStatus::Disabled;
        }

        if ($this->ignore) {
            return $this->status ? DeviceStatus::IgnoredUp : DeviceStatus::IgnoredDown;
        }

        if ($this->status) {
            return DeviceStatus::Up;
        }

        return $this->last_polled ? DeviceStatus::Down : DeviceStatus::NeverPolled;
    }

    /**
     * Get the shortened display name of this device.
     * Length is always overridden by shorthost_target_length.
     *
     * @param  int  $length  length to shorten to, will not break up words so may be longer
     */
    public function shortDisplayName(int $length = 12): string
    {
        $name = $this->display;

        // IP addresses should not be shortened
        if (IP::isValid($name)) {
            return $name;
        }

        $length = LibrenmsConfig::get('shorthost_target_length', $length);
        if ($length < strlen($name)) {
            $take = max(substr_count($name, '.', 0, $length), 1);

            return implode('.', array_slice(explode('.', $name), 0, $take));
        }

        return $name;
    }

    /**
     * Get the current DeviceOutage if there is one (if device is down)
     */
    public function getCurrentOutage(): ?DeviceOutage
    {
        if ($this->relationLoaded('outages')) {
            return $this->outages->whereNull('up_again')->sortBy('going_down', descending: true)->first();
        }

        return $this->outages()->whereNull('up_again')->orderBy('going_down', 'desc')->first();
    }

    /**
     * Get the time this device went down
     */
    public function downSince(): Carbon
    {
        $deviceOutage = $this->getCurrentOutage();

        if ($deviceOutage instanceof DeviceOutage) {
            return Carbon::createFromTimestamp((int) $deviceOutage->going_down);
        }

        return $this->last_polled ?? Carbon::now();
    }

    public function formatDownUptime($short = false): string
    {
        $time = ($this->status == 1) ? $this->uptime : (int) $this->last_polled?->diffInSeconds(null, true);

        return Time::formatInterval($time, $short);
    }

    public function logo(): string
    {
        $base_name = pathinfo($this->icon, PATHINFO_FILENAME);
        $options = [
            "images/logos/$base_name.svg",
            "images/logos/$base_name.png",
            "images/os/$base_name.svg",
            "images/os/$base_name.png",
        ];

        foreach ($options as $file) {
            if (is_file(public_path() . "/$file")) {
                return asset($file);
            }
        }

        return asset('images/os/generic.svg');
    }

    /**
     * Update the max_depth field based on parents, then update children if it changed
     * Performs SQL query, so make sure all parents are saved first
     *
     * @param  int|null  $exclude  exclude a device_id from being considered as parent
     * @param  int[]  $visited  device_ids already updated on this path, to stop on dependency loops
     */
    public function updateMaxDepth($exclude = null, array $visited = []): void
    {
        // optimize for memory instead of time
        $query = $this->parents()->getQuery();
        if (! is_null($exclude)) {
            $query->where('device_id', '!=', $exclude);
        }

        $count = $query->count();
        if ($count === 0) {
            if ($this->children()->count() === 0) {
                $this->max_depth = 0; // no children or parents
            } else {
                $this->max_depth = 1; // has children
            }
        } else {
            $parents_max_depth = $query->max('max_depth');
            $this->max_depth = $parents_max_depth + 1;
        }

        $changed = $this->isDirty('max_depth');
        $this->save();

        if ($changed) {
            $visited[] = $this->device_id;
            $this->children()
                ->whereNotIn('devices.device_id', $visited)
                ->get()
                ->each(fn (Device $child) => $child->updateMaxDepth(null, $visited));
        }
    }

    /**
     * Device dependency check to see if this node is standalone or not.
     * Standalone is a special case where the device has no parents or children and is denoted by a max_depth of 0
     *
     * Only checks on root nodes (where max_depth is 1 or 0)
     */
    public function validateStandalone(): void
    {
        if ($this->max_depth === 0 && $this->children()->count() > 0) {
            $this->max_depth = 1; // has children
        } elseif ($this->max_depth === 1 && $this->parents()->count() === 0 && $this->children()->count() === 0) {
            $this->max_depth = 0; // no children or parents
        }

        $this->save();
    }

    public function hasAttrib($name): bool
    {
        return $this->attribs->contains('attrib_type', $name);
    }

    public function getAttrib($name, $default = null): mixed
    {
        return $this->attribs->first(fn ($attrib): bool => $attrib->attrib_type === $name)->attrib_value ?? $default;
    }

    public function setAttrib($name, $value): bool
    {
        $attrib = $this->attribs->first(fn ($item): bool => $item->attrib_type === $name);

        if (! $attrib) {
            $attrib = new DeviceAttrib(['attrib_type' => $name]);
            $this->attribs->push($attrib);
        }

        $attrib->attrib_value = $value;

        return (bool) $this->attribs()->save($attrib);
    }

    public function forgetAttrib($name)
    {
        $attrib = $this->attribs->first(fn ($attrib): bool => $attrib->attrib_type === $name);

        if ($attrib !== null) {
            $deleted = (bool) $attrib->delete();
            // only remove the attrib from the relation after delete
            $this->setRelation('attribs', $this->attribs->reject(fn ($item) => $item->is($attrib))->values());

            return $deleted;
        }

        return false;
    }

    public function getAttribs()
    {
        return $this->attribs->pluck('attrib_value', 'attrib_type')->toArray();
    }

    /**
     * Selected port polling only polls ports that are up.
     * The device setting overrides the os setting, which overrides the global setting.
     */
    public function selectedPortPolling(): ModuleStatus
    {
        $deviceSetting = $this->getAttrib('selected_ports');

        return new ModuleStatus(
            (bool) LibrenmsConfig::get('ports.selected_polling', false),
            LibrenmsConfig::has("os.$this->os.ports.selected_polling") ? (bool) LibrenmsConfig::get("os.$this->os.ports.selected_polling") : null,
            $deviceSetting === null ? null : $deviceSetting === 'true',
        );
    }

    /**
     * Update the location to the correct location and update GPS if needed
     *
     * @param  Location|string|null  $new_location  location data
     * @param  bool  $doLookup  try to lookup the GPS coordinates
     * @param  bool  $user_override  Ignore user override and update the location anyway
     */
    public function setLocation(Location|string|null $new_location, bool $doLookup = false, bool $user_override = false): void
    {
        $new_location = $new_location instanceof Location ? $new_location : new Location(['location' => $new_location]);
        $new_location->location = $new_location->location ? Rewrite::location($new_location->location) : null;
        $coord = array_filter($new_location->only(['lat', 'lng']));

        if ($user_override || ! $this->override_sysLocation) {
            if (! $new_location->location) { // disassociate if the location name is empty
                $this->location()->dissociate();

                return;
            }

            if (! $this->relationLoaded('location') || $this->location?->location !== $new_location->location) {
                if (! $new_location->exists) { // don't fetch if new location persisted to the DB, just use it
                    $new_location = Location::firstOrCreate(['location' => $new_location->location], $coord);
                }
                $this->location()->associate($new_location);
            }
        }

        // set coordinates
        if ($this->location && ! $this->location->fixed_coordinates) {
            $this->location->fill($coord);
            if ($doLookup && empty($coord)) { // only if requested and coordinates not passed explicitly
                $this->location->lookupCoordinates($this->hostname);
            }
        }
    }

    // ---- Accessors/Mutators ----

    public function getIconAttribute($icon): string
    {
        return Str::start(Url::findOsImage($this->os, $this->features, $icon), 'images/os/');
    }

    public function getIpAttribute($ip): ?string
    {
        if (empty($ip)) {
            return null;
        }

        // @ suppresses warning, inet_ntop() returns false if it fails
        return @inet_ntop($ip) ?: null;
    }

    public function setIpAttribute($ip): void
    {
        $this->attributes['ip'] = $ip ? inet_pton($ip) : null;
    }

    public function setStatusAttribute($status): void
    {
        $this->attributes['status'] = (int) $status;
    }

    public function setSysDescrAttribute(?string $sysDescr): void
    {
        $this->attributes['sysDescr'] = $sysDescr === null ? null : trim($sysDescr, "\\\" \r\n\t\0");
    }

    public function setSysNameAttribute(?string $sysName): void
    {
        $this->attributes['sysName'] = $sysName === null ? null : str_replace("\n", '', strtolower(trim($sysName)));
    }

    // ---- Query scopes ----

    public function filterState(Builder $query, mixed $value, array $config): void
    {
        $this->applyMappedFilter($query, $value, $config, fn (Builder $q, $state) => match ($state) {
            'up' => $q->where('status', 1)->where('disabled', 0),
            'down' => $q->where('status', 0)->where('disabled', 0),
            default => $q,
        });
    }

    /**
     * Filter devices by related CVE id. The cves table and the device_cve pivot
     * both carry a cve_id column, so the generic relation filter's unqualified
     * column is ambiguous; qualify it to the cves table here.
     *
     * @param  Builder<Device>  $query
     * @param  array<string, mixed>  $config
     */
    public function filterCvesCveId(Builder $query, mixed $value, array $config): void
    {
        if (Gate::denies('vulnerability.view')) {
            return;
        }

        $not = $config['not'] ?? false;

        // "is empty" / "is not empty" constrain the relationship's existence, not a
        // column: a device with no CVEs, or with any CVE, respectively.
        if ($config['null'] ?? false) {
            $not ? $query->whereHas('cves') : $query->whereDoesntHave('cves');

            return;
        }

        // Apply the comparison inside the relationship with a positive operator,
        // then negate (when required) at the relationship level so "not equals"
        // means "has no such CVE", not "has some other CVE".
        $callback = function (Builder $q) use ($value, $config): void {
            $positive = $config;
            $positive['not'] = false;
            $this->applyQueryLogic($q, 'cves.cve_id', $value, $positive);
        };

        $not ? $query->whereDoesntHave('cves', $callback) : $query->whereHas('cves', $callback);
    }

    public function filterSearch(Builder $query, mixed $value, array $config): void
    {
        $this->applyFilterSearch(
            ['sysName', 'hostname', 'display', 'hardware', 'os', 'location.location'],
            $query,
            $value,
            $config,
        );
    }

    public function scopeIsUp($query)
    {
        return $query->where([
            ['status', '=', 1],
            ['ignore', '=', 0],
            ['disable_notify', '=', 0],
            ['disabled', '=', 0],
        ]);
    }

    public function scopeIsActive($query)
    {
        return $query->where([
            ['ignore', '=', 0],
            ['disabled', '=', 0],
        ]);
    }

    public function scopeIsDown($query)
    {
        return $query->where([
            ['status', '=', 0],
            ['ignore', '=', 0],
            ['disabled', '=', 0],
        ]);
    }

    public function scopeIsIgnored($query)
    {
        return $query->where([
            ['ignore', '=', 1],
            ['disabled', '=', 0],
        ]);
    }

    public function scopeNotIgnored($query)
    {
        return $query->where([
            ['ignore', '=', 0],
        ]);
    }

    public function scopeIsDisabled($query)
    {
        return $query->where([
            ['disabled', '=', 1],
        ]);
    }

    public function scopeIsDisableNotify($query)
    {
        return $query->where([
            ['disable_notify', '=', 1],
        ]);
    }

    public function scopeIsNotDisabled($query)
    {
        return $query->where([
            ['disable_notify', '=', 0],
            ['disabled', '=', 0],
        ]);
    }

    protected function scopeWhereAttributeDisabled(Builder $query, string $attribute): Builder
    {
        return $query->leftJoin('devices_attribs', function (JoinClause $query) use ($attribute): void {
            $query->on('devices.device_id', 'devices_attribs.device_id')
                ->where('devices_attribs.attrib_type', $attribute);
        })->where(function (Builder $query): void {
            $query->whereNull('devices_attribs.attrib_value')
                ->orWhere('devices_attribs.attrib_value', '!=', 'true');
        });
    }

    public function scopeWhereUptime($query, $uptime, $modifier = '<')
    {
        return $query->where([
            ['uptime', '>', 0],
            ['uptime', $modifier, $uptime],
        ]);
    }

    protected function scopeCanPing(Builder $query): Builder
    {
        return $query->where('devices.disabled', 0)
            ->whereHas('pollingMethods', function (Builder $query): void {
                $query->where('method_type', PollingMethodType::Icmp)
                    ->where('enabled', true);
            });
    }

    public function scopeHasAccess($query, User $user): Builder
    {
        return $this->hasDeviceAccess($query, $user);
    }

    /**
     * Devices the user can reach, without the device.view check: for items that belong to devices.
     *
     * @param  Builder<Device>  $query
     * @return Builder<Device>
     */
    protected function scopeReachableBy(Builder $query, User $user): Builder
    {
        return static::whereDeviceReachable($query, $user, 'devices.device_id');
    }

    public function scopeInDeviceGroup($query, $deviceGroup)
    {
        $deviceGroup = $deviceGroup instanceof Collection ? $deviceGroup->all() : $deviceGroup;

        return $query->whereIn(
            $query->qualifyColumn('device_id'), function ($query) use ($deviceGroup): void {
                $query->select('device_id')
                ->from('device_group_device')
                ->whereIn('device_group_id', Arr::wrap($deviceGroup));
            }
        );
    }

    public function scopeNotInDeviceGroup($query, $deviceGroup)
    {
        $deviceGroup = $deviceGroup instanceof Collection ? $deviceGroup->all() : $deviceGroup;

        return $query->whereNotIn(
            $query->qualifyColumn('device_id'), function ($query) use ($deviceGroup): void {
                $query->select('device_id')
                ->from('device_group_device')
                ->whereIn('device_group_id', Arr::wrap($deviceGroup));
            }
        );
    }

    public function scopeInServiceTemplate($query, $serviceTemplate)
    {
        return $query->whereIn(
            $query->qualifyColumn('device_id'), function ($query) use ($serviceTemplate): void {
                $query->select('device_id')
                ->from('service_templates_device')
                ->where('service_template_id', $serviceTemplate);
            }
        );
    }

    public function scopeNotInServiceTemplate($query, $serviceTemplate)
    {
        return $query->whereNotIn(
            $query->qualifyColumn('device_id'), function ($query) use ($serviceTemplate): void {
                $query->select('device_id')
                ->from('service_templates_device')
                ->where('service_template_id', $serviceTemplate);
            }
        );
    }

    protected function scopeWhereDeviceSpec(Builder $query, ?string $deviceSpec): Builder
    {
        if (empty($deviceSpec)) {
            return $query;
        }
        if ($deviceSpec === 'all') {
            return $query;
        }
        if ($deviceSpec === 'new') {
            return $query->whereNull('last_discovered');
        }
        if ($deviceSpec === 'even') {
            return $query->whereRaw('device_id % 2 = 0');
        }
        if ($deviceSpec === 'odd') {
            return $query->whereRaw('device_id % 2 = 1');
        }
        if (is_numeric($deviceSpec)) {
            return $query->where('device_id', $deviceSpec);
        }
        if (str_contains($deviceSpec, '*')) {
            return $query->where('hostname', 'like', str_replace('*', '%', $deviceSpec));
        }

        return $query->where('hostname', $deviceSpec);
    }

    /**
     * Order devices that own this address, or are named $name, ahead of devices that only have it on a port.
     */
    protected function scopeOrderByIpOwner(Builder $query, IP $ip, ?string $name = null): Builder
    {
        $name ??= $ip->uncompressed();

        return $query->orderByRaw('CASE WHEN hostname IN (?, ?) OR sysName = ? OR ip = ? THEN 0 ELSE 1 END', [$name, $ip->uncompressed(), $name, $ip->packed()])
            ->orderBy('device_id');
    }

    protected function scopeHasIp(Builder $query, IP $ip): Builder
    {
        return $query->where(function (Builder $query) use ($ip): Builder {
            $family = $ip->getFamily();
            $ip_string = $ip->uncompressed();

            return $query->where('hostname', $ip_string)
                ->orWhere('ip', $ip->packed())
                ->when($family === 'ipv4', fn (Builder $q) => $q->orWhereHas('ipv4', fn (Builder $qi) => $qi->where('ipv4_address', $ip_string)))
                ->when($family === 'ipv6', fn (Builder $q) => $q->orWhereHas('ipv6', fn (Builder $qi) => $qi->where('ipv6_address', $ip_string)));
        });
    }

    // ---- Define Relationships ----
    /**
     * @return HasMany<AccessPoint, $this>
     */
    public function accessPoints(): HasMany
    {
        return $this->hasMany(AccessPoint::class, 'device_id');
    }

    /**
     * @return HasMany<Alert, $this>
     */
    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class, 'device_id');
    }

    /**
     * @return HasMany<AlertLog, $this>
     */
    public function alertLogs(): HasMany
    {
        return $this->hasMany(AlertLog::class, 'device_id');
    }

    /**
     * @return MorphToMany<AlertSchedule, $this>
     */
    public function alertSchedules(): MorphToMany
    {
        return $this->morphToMany(AlertSchedule::class, 'alert_schedulable', 'alert_schedulables', 'alert_schedulable_id', 'schedule_id');
    }

    /**
     * @return HasMany<Application, $this>
     */
    public function applications(): HasMany
    {
        return $this->hasMany(Application::class, 'device_id');
    }

    /**
     * @return HasMany<DeviceAttrib, $this>
     */
    public function attribs(): HasMany
    {
        return $this->hasMany(DeviceAttrib::class, 'device_id');
    }

    /**
     * @return HasMany<Availability, $this>
     */
    public function availability(): HasMany
    {
        return $this->hasMany(Availability::class, 'device_id');
    }

    /**
     * @return BelongsToMany<Cve, $this>
     */
    public function cves(): BelongsToMany
    {
        return $this->belongsToMany(Cve::class, 'device_cve', 'device_id', 'cve_id')
            ->withPivot('matched_version')
            ->withTimestamps();
    }

    /**
     * @return HasMany<BgpPeer, $this>
     */
    public function bgppeers(): HasMany
    {
        return $this->hasMany(BgpPeer::class, 'device_id');
    }

    /**
     * @return HasMany<BgpPeerCbgp, $this>
     */
    public function bgpPeersCbgp(): HasMany
    {
        return $this->hasMany(BgpPeerCbgp::class, 'device_id');
    }

    /**
     * @return HasMany<CefSwitching, $this>
     */
    public function cefSwitching(): HasMany
    {
        return $this->hasMany(CefSwitching::class, 'device_id');
    }

    /**
     * @return BelongsToMany<Device, $this, DeviceRelationship>
     */
    public function children(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'device_relationships', 'parent_device_id', 'child_device_id')
            ->using(DeviceRelationship::class);
    }

    /**
     * @return HasMany<Component, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(Component::class, 'device_id');
    }

    /**
     * @return HasMany<Customoid, $this>
     */
    public function customoids(): HasMany
    {
        return $this->hasMany(Customoid::class, 'device_id');
    }

    /**
     * @return HasMany<DiskIo, $this>
     */
    public function diskIo(): HasMany
    {
        return $this->hasMany(DiskIo::class, 'device_id');
    }

    /**
     * @return BelongsToMany<Secret, $this>
     */
    public function secrets(): BelongsToMany
    {
        return $this->belongsToMany(Secret::class, 'device_polling_methods', 'device_id', 'secret_id')
            ->withPivot('method_type');
    }

    /**
     * @return HasMany<HrDevice, $this>
     */
    public function hostResources(): HasMany
    {
        return $this->hasMany(HrDevice::class, 'device_id');
    }

    /**
     * @return HasOne<HrSystem, $this>
     */
    public function hostResourceValues(): HasOne
    {
        return $this->hasOne(HrSystem::class, 'device_id');
    }

    /**
     * @return HasMany<EntPhysical, $this>
     */
    public function entityPhysical(): HasMany
    {
        return $this->hasMany(EntPhysical::class, 'device_id');
    }

    /**
     * @return HasMany<EntityState, $this>
     */
    public function entityState(): HasMany
    {
        return $this->hasMany(EntityState::class, 'device_id');
    }

    /**
     * @return HasMany<Eventlog, $this>
     */
    public function eventlogs(): HasMany
    {
        return $this->hasMany(Eventlog::class, 'device_id', 'device_id');
    }

    /**
     * @return HasMany<DeviceGraph, $this>
     */
    public function graphs(): HasMany
    {
        return $this->hasMany(DeviceGraph::class, 'device_id');
    }

    /**
     * @return BelongsToMany<DeviceGroup, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(DeviceGroup::class, 'device_group_device', 'device_id', 'device_group_id');
    }

    /**
     * @return HasMany<IpsecTunnel, $this>
     */
    public function ipsecTunnels(): HasMany
    {
        return $this->hasMany(IpsecTunnel::class, 'device_id');
    }

    /**
     * @return HasManyThrough<Ipv4Address, Port, $this>
     */
    public function ipv4(): HasManyThrough
    {
        return $this->hasManyThrough(Ipv4Address::class, Port::class, 'device_id', 'port_id', 'device_id', 'port_id');
    }

    /**
     * @return HasManyThrough<Ipv6Address, Port, $this>
     */
    public function ipv6(): HasManyThrough
    {
        return $this->hasManyThrough(Ipv6Address::class, Port::class, 'device_id', 'port_id', 'device_id', 'port_id');
    }

    /**
     * @return HasMany<IsisAdjacency, $this>
     */
    public function isisAdjacencies(): HasMany
    {
        return $this->hasMany(IsisAdjacency::class, 'device_id', 'device_id');
    }

    /**
     * @return HasManyThrough<JuniAtmVp, Port, $this>
     */
    public function juniAtmVps(): HasManyThrough
    {
        return $this->hasManyThrough(JuniAtmVp::class, Port::class, 'device_id', 'port_id');
    }

    /**
     * @return HasMany<Link, $this>
     */
    public function links(): HasMany
    {
        return $this->hasMany(Link::class, 'local_device_id');
    }

    /**
     * @return HasMany<Link, $this>
     */
    public function remoteLinks(): HasMany
    {
        return $this->hasMany(Link::class, 'remote_device_id');
    }

    /**
     * @return Collection<int, Link>
     */
    public function allLinks(): Collection
    {
        return $this->links->merge($this->remoteLinks);
    }

    /**
     * @return BelongsTo<Location, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'location_id', 'id');
    }

    /**
     * @return HasMany<Ipv4Mac, $this>
     * @return HasMany<MacAccounting, $this>
     */
    public function macAccounting(): HasMany
    {
        return $this->hasMany(MacAccounting::class, 'device_id');
    }

    /**
     * @return HasMany<Ipv4Mac, $this>
     */
    public function macs(): HasMany
    {
        return $this->hasMany(Ipv4Mac::class, 'device_id');
    }

    /**
     * @return HasManyThrough<CustomMap, CustomMapNode, $this>
     */
    public function maps(): HasManyThrough
    {
        return $this->hasManyThrough(CustomMap::class, CustomMapNode::class, 'device_id', 'custom_map_id', 'device_id', 'custom_map_id')
            ->distinct();
    }

    /**
     * @return HasMany<MefInfo, $this>
     */
    public function mefInfo(): HasMany
    {
        return $this->hasMany(MefInfo::class, 'device_id');
    }

    /**
     * @return HasMany<MuninPlugin, $this>
     */
    public function muninPlugins(): HasMany
    {
        return $this->hasMany(MuninPlugin::class, 'device_id');
    }

    /**
     * @return HasMany<Ipv6Nd, $this>
     */
    public function nd(): HasMany
    {
        return $this->hasMany(Ipv6Nd::class, 'device_id');
    }

    /**
     * @return HasMany<NetscalerVserver, $this>
     */
    public function netscalerVservers(): HasMany
    {
        return $this->hasMany(NetscalerVserver::class, 'device_id');
    }

    /**
     * @return HasMany<OspfArea, $this>
     */
    public function ospfAreas(): HasMany
    {
        return $this->hasMany(OspfArea::class, 'device_id');
    }

    /**
     * @return HasMany<OspfInstance, $this>
     */
    public function ospfInstances(): HasMany
    {
        return $this->hasMany(OspfInstance::class, 'device_id');
    }

    /**
     * @return HasMany<OspfNbr, $this>
     */
    public function ospfNbrs(): HasMany
    {
        return $this->hasMany(OspfNbr::class, 'device_id');
    }

    /**
     * @return HasMany<OspfPort, $this>
     */
    public function ospfPorts(): HasMany
    {
        return $this->hasMany(OspfPort::class, 'device_id');
    }

    /**
     * @return HasMany<Ospfv3Area, $this>
     */
    public function ospfv3Areas(): HasMany
    {
        return $this->hasMany(Ospfv3Area::class, 'device_id');
    }

    /**
     * @return HasMany<Ospfv3Instance, $this>
     */
    public function ospfv3Instances(): HasMany
    {
        return $this->hasMany(Ospfv3Instance::class, 'device_id');
    }

    /**
     * @return HasMany<Ospfv3Nbr, $this>
     */
    public function ospfv3Nbrs(): HasMany
    {
        return $this->hasMany(Ospfv3Nbr::class, 'device_id');
    }

    /**
     * @return HasMany<Ospfv3Port, $this>
     */
    public function ospfv3Ports(): HasMany
    {
        return $this->hasMany(Ospfv3Port::class, 'device_id');
    }

    /**
     * @return HasMany<Package, $this>
     */
    public function packages(): HasMany
    {
        return $this->hasMany(Package::class, 'device_id', 'device_id');
    }

    /**
     * @return BelongsToMany<Device, $this, DeviceRelationship>
     */
    public function parents(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'device_relationships', 'child_device_id', 'parent_device_id')
            ->using(DeviceRelationship::class);
    }

    /**
     * @return HasMany<DevicePollingMethod, $this>
     */
    public function pollingMethods(): HasMany
    {
        return $this->hasMany(DevicePollingMethod::class, 'device_id');
    }

    /**
     * @return HasMany<Port, $this>
     */
    public function ports(): HasMany
    {
        return $this->hasMany(Port::class, 'device_id', 'device_id');
    }

    /** @return HasManyThrough<PortPoe, Port, $this> */
    public function portsPoe(): HasManyThrough
    {
        return $this->hasManyThrough(PortPoe::class, Port::class, 'device_id', 'port_id');
    }

    /**
     * @return HasManyThrough<PortAdsl, Port, $this>
     */
    public function portsAdsl(): HasManyThrough
    {
        return $this->hasManyThrough(PortAdsl::class, Port::class, 'device_id', 'port_id');
    }

    /**
     * @return HasMany<PortsFdb, $this>
     */
    public function portsFdb(): HasMany
    {
        return $this->hasMany(PortsFdb::class, 'device_id', 'device_id');
    }

    /**
     * @return HasMany<PortsNac, $this>
     */
    public function portsNac(): HasMany
    {
        return $this->hasMany(PortsNac::class, 'device_id', 'device_id');
    }

    /**
     * @return HasMany<PortStack, $this>
     */
    public function portsStack(): HasMany
    {
        return $this->hasMany(PortStack::class, 'device_id', 'device_id');
    }

    /**
     * @return HasMany<PortStp, $this>
     */
    public function portsStp(): HasMany
    {
        return $this->hasMany(PortStp::class, 'device_id', 'device_id');
    }

    /**
     * @return HasManyThrough<PortSecurity, Port, $this>
     */
    public function portSecurity(): HasManyThrough
    {
        return $this->hasManyThrough(PortSecurity::class, Port::class, 'device_id', 'port_id');
    }

    /**
     * @return HasManyThrough<PortVdsl, Port, $this>
     */
    public function portsVdsl(): HasManyThrough
    {
        return $this->hasManyThrough(PortVdsl::class, Port::class, 'device_id', 'port_id');
    }

    /**
     * @return HasMany<PortVlan, $this>
     */
    public function portsVlan(): HasMany
    {
        return $this->hasMany(PortVlan::class, 'device_id', 'device_id');
    }

    /**
     * @return HasMany<Process, $this>
     */
    public function processes(): HasMany
    {
        return $this->hasMany(Process::class, 'device_id');
    }

    /**
     * @return HasMany<Processor, $this>
     */
    public function processors(): HasMany
    {
        return $this->hasMany(Processor::class, 'device_id');
    }

    /**
     * @return HasMany<Route, $this>
     */
    public function routes(): HasMany
    {
        return $this->hasMany(Route::class, 'device_id');
    }

    /**
     * @return BelongsToMany<AlertRule, $this>
     */
    public function rules(): BelongsToMany
    {
        return $this->belongsToMany(AlertRule::class, 'alert_device_map', 'device_id', 'rule_id');
    }

    /**
     * @return HasMany<Sensor, $this>
     */
    public function sensors(): HasMany
    {
        return $this->hasMany(Sensor::class, 'device_id');
    }

    /**
     * @return BelongsToMany<ServiceTemplate, $this>
     */
    public function serviceTemplates(): BelongsToMany
    {
        return $this->belongsToMany(ServiceTemplate::class, 'service_templates_device', 'device_id', 'service_template_id');
    }

    /**
     * @return HasMany<Service, $this>
     */
    public function services(): HasMany
    {
        return $this->hasMany(Service::class, 'device_id');
    }

    /**
     * @return HasOne<DeviceStats, $this>
     */
    public function stats(): HasOne
    {
        return $this->hasOne(DeviceStats::class, 'device_id');
    }

    /**
     * @return HasMany<Storage, $this>
     */
    public function storage(): HasMany
    {
        return $this->hasMany(Storage::class, 'device_id');
    }

    /**
     * @return HasMany<Stp, $this>
     */
    public function stpInstances(): HasMany
    {
        return $this->hasMany(Stp::class, 'device_id');
    }

    /**
     * @return HasMany<PortStp, $this>
     */
    public function stpPorts(): HasMany
    {
        return $this->hasMany(PortStp::class, 'device_id');
    }

    /**
     * @return HasMany<Mempool, $this>
     */
    public function mempools(): HasMany
    {
        return $this->hasMany(Mempool::class, 'device_id');
    }

    /**
     * @return HasMany<MplsLsp, $this>
     */
    public function mplsLsps(): HasMany
    {
        return $this->hasMany(MplsLsp::class, 'device_id');
    }

    /**
     * @return HasMany<MplsLspPath, $this>
     */
    public function mplsLspPaths(): HasMany
    {
        return $this->hasMany(MplsLspPath::class, 'device_id');
    }

    /**
     * @return HasMany<MplsSdp, $this>
     */
    public function mplsSdps(): HasMany
    {
        return $this->hasMany(MplsSdp::class, 'device_id');
    }

    /**
     * @return HasMany<MplsService, $this>
     */
    public function mplsServices(): HasMany
    {
        return $this->hasMany(MplsService::class, 'device_id');
    }

    /**
     * @return HasMany<MplsSap, $this>
     */
    public function mplsSaps(): HasMany
    {
        return $this->hasMany(MplsSap::class, 'device_id');
    }

    /**
     * @return HasMany<MplsSdpBind, $this>
     */
    public function mplsSdpBinds(): HasMany
    {
        return $this->hasMany(MplsSdpBind::class, 'device_id');
    }

    /**
     * @return HasMany<MplsTunnelArHop, $this>
     */
    public function mplsTunnelArHops(): HasMany
    {
        return $this->hasMany(MplsTunnelArHop::class, 'device_id');
    }

    /**
     * @return HasMany<MplsTunnelCHop, $this>
     */
    public function mplsTunnelCHops(): HasMany
    {
        return $this->hasMany(MplsTunnelCHop::class, 'device_id');
    }

    /**
     * @return HasMany<DeviceOutage, $this>
     */
    public function outages(): HasMany
    {
        return $this->hasMany(DeviceOutage::class, 'device_id');
    }

    /**
     * @return HasMany<PrinterSupply, $this>
     */
    public function printerSupplies(): HasMany
    {
        return $this->hasMany(PrinterSupply::class, 'device_id');
    }

    /**
     * @return HasMany<Pseudowire, $this>
     */
    public function pseudowires(): HasMany
    {
        return $this->hasMany(Pseudowire::class, 'device_id');
    }

    /**
     * @return HasMany<LoadbalancerRserver, $this>
     */
    public function rServers(): HasMany
    {
        return $this->hasMany(LoadbalancerRserver::class, 'device_id');
    }

    /**
     * @return HasMany<Qos, $this>
     */
    public function qos(): HasMany
    {
        return $this->hasMany(Qos::class, 'device_id');
    }

    /**
     * @return HasMany<Sla, $this>
     */
    public function slas(): HasMany
    {
        return $this->hasMany(Sla::class, 'device_id');
    }

    /**
     * @return HasMany<SslCertificate, $this>
     */
    public function sslCertificates(): HasMany
    {
        return $this->hasMany(SslCertificate::class, 'device_id');
    }

    /**
     * @return HasMany<Syslog, $this>
     */
    public function syslogs(): HasMany
    {
        return $this->hasMany(Syslog::class, 'device_id', 'device_id');
    }

    /**
     * @return HasMany<TnmsneInfo, $this>
     */
    public function tnmsNeInfo(): HasMany
    {
        return $this->hasMany(TnmsneInfo::class, 'device_id');
    }

    /**
     * @return HasMany<Transceiver, $this>
     */
    public function transceivers(): HasMany
    {
        return $this->hasMany(Transceiver::class, 'device_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        // FIXME does not include global read
        return $this->belongsToMany(User::class, 'devices_perms', 'device_id', 'user_id');
    }

    /**
     * @return HasMany<Vminfo, $this>
     */
    public function vminfo(): HasMany
    {
        return $this->hasMany(Vminfo::class, 'device_id');
    }

    /**
     * @return HasMany<Vlan, $this>
     */
    public function vlans(): HasMany
    {
        return $this->hasMany(Vlan::class, 'device_id');
    }

    /**
     * @return HasMany<Vrf, $this>
     */
    public function vrfs(): HasMany
    {
        return $this->hasMany(Vrf::class, 'device_id');
    }

    /**
     * Scoped route bindings guess the relationship of {vrf} as vrves
     *
     * @param  string  $childType
     */
    protected function childRouteBindingRelationshipName($childType): string
    {
        return $childType === 'vrf' ? 'vrfs' : parent::childRouteBindingRelationshipName($childType);
    }

    /**
     * @return HasMany<LoadbalancerVserver, $this>
     */
    public function vServers(): HasMany
    {
        return $this->hasMany(LoadbalancerVserver::class, 'device_id');
    }

    /**
     * @return HasMany<WirelessSensor, $this>
     */
    public function wirelessSensors(): HasMany
    {
        return $this->hasMany(WirelessSensor::class, 'device_id');
    }
}
