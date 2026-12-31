<?php

declare(strict_types=1);

namespace LibreNMS\Modules;

use App\Facades\LibrenmsConfig;
use App\Models\Component;
use App\Models\ComponentPref;
use App\Models\ComponentStatusLog;
use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\PollingMethodType;
use LibreNMS\Enum\Severity;
use LibreNMS\Exceptions\SnmpConnectionException;
use LibreNMS\Interfaces\Data\WriteInterface;
use LibreNMS\Interfaces\Discovery\LoadBalancerDiscovery;
use LibreNMS\Interfaces\Module;
use LibreNMS\Interfaces\Polling\LoadBalancerPolling;
use LibreNMS\OS;
use LibreNMS\Traits\RequiresPollingMethod;
use LibreNMS\Util\ProgressList;
use LibreNMS\Util\StringHelpers;

class Loadbalancers implements Module
{
    use RequiresPollingMethod;

    /**
     * @return string[]
     */
    public function dependencies(): array
    {
        return [];
    }

    /**
     * @return list<PollingMethodType>
     */
    public function pollingMethods(Device $device): array
    {
        return [PollingMethodType::Snmp];
    }

    public function shouldDiscover(OS $os): bool
    {
        return $os instanceof LoadBalancerDiscovery && $this->hasAvailableMethod($os);
    }

    public function discover(OS $os): void
    {
        if (! $os instanceof LoadBalancerDiscovery) {
            return;
        }

        try {
            $discovered = $os->discoverLoadBalancers();
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, keeping the discovered load balancer components: ' . $snmpConnectionException->getMessage());

            return;
        }

        $device = $os->getDevice();
        $existing = $device->components()
            ->whereIn('type', $os::loadBalancerTypes())
            ->with('prefs')
            ->get();

        /** @var array<string, Component> $existingByKey */
        $existingByKey = [];
        /** @var list<Component> $duplicates */
        $duplicates = [];
        foreach ($existing as $component) {
            $key = $this->componentKey($component);
            if ($key !== '|' && ! isset($existingByKey[$key])) {
                $existingByKey[$key] = $component;
            } else {
                $duplicates[] = $component;
            }
        }

        $progress = ProgressList::start('Load Balancer components');
        /** @var array<string, true> $seenKeys */
        $seenKeys = [];

        foreach ($discovered as $item) {
            $key = $this->componentKey($item);
            $seenKeys[$key] = true;

            if (! isset($existingByKey[$key])) {
                $existingByKey[$key] = $this->createComponent($device, $item);
                $progress->mark('+');
            } else {
                $changed = $this->syncComponent($existingByKey[$key], $item);
                $progress->mark($changed ? 'U' : '.');
            }
        }

        foreach ($existingByKey as $key => $component) {
            if (! isset($seenKeys[$key])) {
                $this->deleteComponent($component);
                $progress->mark('-');
            }
        }

        foreach ($duplicates as $duplicate) {
            $this->deleteComponent($duplicate);
            $progress->mark('-');
        }

        $progress->end();
    }

    public function shouldPoll(OS $os): bool
    {
        return $os instanceof LoadBalancerPolling
            && $this->hasAvailableMethod($os)
            && $os->getDevice()->components()
                ->whereIn('type', $os::loadBalancerTypes())
                ->where('disabled', 0)
                ->exists();
    }

    public function poll(OS $os, WriteInterface $datastore): void
    {
        if (! $os instanceof LoadBalancerPolling) {
            return;
        }

        $components = $os->getDevice()->components()
            ->whereIn('type', $os::loadBalancerTypes())
            ->where('disabled', 0)
            ->with('prefs')
            ->get();

        if ($components->isEmpty()) {
            return;
        }

        try {
            $os->pollLoadBalancers($components, $datastore);
        } catch (SnmpConnectionException $snmpConnectionException) {
            Log::warning('Device did not answer, load balancer components were not updated: ' . $snmpConnectionException->getMessage());

            return;
        }

        foreach ($components as $component) {
            $this->persistComponentChanges($component);
        }
    }

    public function dataExists(Device $device): bool
    {
        $types = $this->componentTypes($device);

        return $types !== [] && $device->components()->whereIn('type', $types)->exists();
    }

    public function cleanup(Device $device): int
    {
        $types = $this->componentTypes($device);
        if ($types === []) {
            return 0;
        }

        $ids = $device->components()->whereIn('type', $types)->pluck('id');
        if ($ids->isEmpty()) {
            return 0;
        }

        ComponentPref::whereIn('component', $ids)->delete();
        ComponentStatusLog::whereIn('component_id', $ids)->delete();

        return $device->components()->whereIn('id', $ids)->delete();
    }

    /**
     * @return array{component: list<array<string, mixed>>}|null
     */
    public function dump(Device $device, string $type): ?array
    {
        $types = $this->componentTypes($device);
        if ($types === []) {
            return null;
        }

        $components = $device->components()
            ->whereIn('type', $types)
            ->with('prefs')
            ->get()
            ->map(fn (Component $component): array => $component->prefs
                ->pluck('value', 'attribute')
                ->merge($component->only(['type', 'label', 'status', 'ignore', 'disabled', 'error']))
                ->all())
            ->sort(fn (array $a, array $b): int => strcmp(
                (string) ($a['type'] ?? '') . (string) ($a['label'] ?? ''),
                (string) ($b['type'] ?? '') . (string) ($b['label'] ?? ''),
            ) ?: strcmp((string) ($a['UID'] ?? ''), (string) ($b['UID'] ?? '')))
            ->values()
            ->all();

        return ['component' => $components];
    }

    private function createComponent(Device $device, Component $discovered): Component
    {
        $attributes = [
            'type' => $discovered->type,
            'label' => $discovered->label,
        ];

        $raw = $discovered->getAttributes();
        if (array_key_exists('status', $raw)) {
            $attributes['status'] = $discovered->status;
        }
        if (array_key_exists('error', $raw)) {
            $attributes['error'] = $discovered->error;
        }

        $component = $device->components()->create($attributes);
        $this->createStatusLog($component->id, 0, 'Component Created');
        if ((int) $component->status !== 0) {
            $this->createStatusLog($component->id, (int) $component->status, (string) $component->error);
        }

        $prefs = $discovered->prefs->map(fn (ComponentPref $pref): ComponentPref => new ComponentPref([
            'attribute' => $pref->attribute,
            'value' => $pref->value,
        ]));

        if ($prefs->isNotEmpty()) {
            $component->prefs()->saveMany($prefs);
        }
        $component->setRelation('prefs', $prefs);

        return $component;
    }

    private function syncComponent(Component $existing, Component $discovered): bool
    {
        $existing->label = $discovered->label;

        $raw = $discovered->getAttributes();
        if (array_key_exists('status', $raw)) {
            $existing->status = $discovered->status;
        }
        if (array_key_exists('error', $raw)) {
            $existing->error = $discovered->error;
        }

        $changed = $this->saveComponentAttributes($existing);

        $existingPrefs = $existing->prefs->keyBy('attribute');
        $seenAttributes = [];

        foreach ($discovered->prefs as $pref) {
            $attribute = (string) $pref->attribute;
            $seenAttributes[$attribute] = true;

            $current = $existingPrefs->get($attribute);
            if ($current !== null) {
                $current->value = $pref->value;
                if ($current->isDirty()) {
                    Eventlog::log(
                        "Component: $existing->type($existing->id). Attribute: $attribute, was modified from: " . $current->getOriginal('value') . ", to: $current->value",
                        $existing->device_id,
                        'component',
                        Severity::Notice,
                        $existing->id,
                    );
                    $current->save();
                    $changed = true;
                }
            } else {
                $saved = $existing->prefs()->save(new ComponentPref([
                    'attribute' => $attribute,
                    'value' => $pref->value,
                ]));
                $existing->prefs->push($saved);
                Eventlog::log(
                    "Component: $existing->type($existing->id). Attribute: $attribute, was added with value: $saved->value",
                    $existing->device_id,
                    'component',
                    Severity::Notice,
                    $existing->id,
                );
                $changed = true;
            }
        }

        foreach ($existingPrefs as $attribute => $pref) {
            if (! isset($seenAttributes[$attribute])) {
                $pref->delete();
                Eventlog::log(
                    "Component: $existing->type($existing->id). Attribute: $attribute, was deleted.",
                    $existing->device_id,
                    'component',
                    Severity::Warning,
                );
                $changed = true;
            }
        }

        return $changed;
    }

    private function persistComponentChanges(Component $component): void
    {
        $this->saveComponentAttributes($component);

        foreach ($component->prefs as $pref) {
            if (! $pref->exists) {
                $component->prefs()->save($pref);
                Eventlog::log(
                    "Component: $component->type($component->id). Attribute: $pref->attribute, was added with value: $pref->value",
                    $component->device_id,
                    'component',
                    Severity::Notice,
                    $component->id,
                );
            } elseif ($pref->isDirty()) {
                Eventlog::log(
                    "Component: $component->type($component->id). Attribute: $pref->attribute, was modified from: " . $pref->getOriginal('value') . ", to: $pref->value",
                    $component->device_id,
                    'component',
                    Severity::Notice,
                    $component->id,
                );
                $pref->save();
            }
        }
    }

    private function saveComponentAttributes(Component $component): bool
    {
        if (! $component->isDirty()) {
            return false;
        }

        $dirty = $component->getDirty();
        $message = "Component $component->id has been modified: ";
        $message .= collect($dirty)->map(fn (mixed $value, string $key): string => "$key => $value")->implode(',');

        if ($component->isDirty('status')) {
            Log::debug('Status Changed - Old: ' . $component->getOriginal('status') . ", New: $component->status");
            $this->createStatusLog($component->id, (int) $component->status, (string) $component->error);
        }

        $component->save();
        Eventlog::log($message, $component->device_id, 'component', Severity::Notice, $component->id);

        return true;
    }

    private function deleteComponent(Component $component): void
    {
        $component->prefs()->delete();
        $component->logs()->delete();
        $component->delete();
    }

    private function createStatusLog(int $componentId, int $status, string $message): void
    {
        try {
            ComponentStatusLog::create([
                'component_id' => $componentId,
                'status' => $status,
                'message' => $message,
            ]);
        } catch (\Throwable) {
            Log::debug('Failed to create component status log');
        }
    }

    private function componentKey(Component $component): string
    {
        return ($component->type ?? '') . '|' . ($component->getPref('UID') ?? '');
    }

    /**
     * @return list<string>
     */
    private function componentTypes(Device $device): array
    {
        $osClass = $this->resolveOsClass($device);
        if ($osClass !== null && (is_subclass_of($osClass, LoadBalancerDiscovery::class) || is_subclass_of($osClass, LoadBalancerPolling::class))) {
            return $osClass::loadBalancerTypes();
        }

        return [];
    }

    /**
     * @return class-string<OS>|null
     */
    private function resolveOsClass(Device $device): ?string
    {
        if (! $device->os) {
            return null;
        }

        $class = StringHelpers::toClass($device->os, 'LibreNMS\\OS\\');
        if (class_exists($class) && is_subclass_of($class, OS::class)) {
            return $class;
        }

        $osGroup = LibrenmsConfig::getOsSetting($device->os, 'group');
        if (is_string($osGroup) && $osGroup !== '') {
            $groupClass = StringHelpers::toClass($osGroup, 'LibreNMS\\OS\\Shared\\');
            if (class_exists($groupClass) && is_subclass_of($groupClass, OS::class)) {
                return $groupClass;
            }
        }

        return null;
    }
}
