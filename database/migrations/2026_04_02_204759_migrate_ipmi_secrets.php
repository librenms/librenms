<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** @var array<string, int> */
    private array $secretMap = [];

    /** @var array<int, array{count: int, hostname: string}> */
    private array $secretMeta = [];

    /** @var array<string, bool> */
    private array $usedDescriptions = [];

    public function up(): void
    {
        // Small chunks, each in a short transaction, to avoid holding locks for long
        DB::table('devices')
            ->select(['device_id', 'hostname'])
            ->chunkById(100, function ($devices): void {
                DB::transaction(function () use ($devices): void {
                    $deviceIds = $devices->pluck('device_id')->all();

                    // Skip devices that already have an IPMI polling method
                    $existingDeviceIds = DB::table('device_polling_methods')
                        ->where('method_type', 'ipmi')
                        ->whereIn('device_id', $deviceIds)
                        ->pluck('device_id')
                        ->all();

                    $attribsByDevice = DB::table('devices_attribs')
                        ->whereIn('device_id', $deviceIds)
                        ->whereIn('attrib_type', ['ipmi_hostname', 'ipmi_port', 'ipmi_ciphersuite', 'ipmi_timeout', 'ipmi_type', 'ipmi_username', 'ipmi_password', 'ipmi_kg_key'])
                        ->get()
                        ->groupBy('device_id');

                    $hostnamesByDevice = $devices->pluck('hostname', 'device_id');

                    $pollingMethods = [];

                    foreach ($deviceIds as $deviceId) {
                        if (in_array($deviceId, $existingDeviceIds)) {
                            continue;
                        }

                        $attribs = ($attribsByDevice[$deviceId] ?? collect())
                            ->pluck('attrib_value', 'attrib_type');

                        if (empty($attribs['ipmi_hostname'])) {
                            continue;
                        }

                        $data = [
                            'username' => $attribs['ipmi_username'] ?? '',
                            'password' => $attribs['ipmi_password'] ?? '',
                            'kg_key' => $attribs['ipmi_kg_key'] ?? null,
                        ];

                        $secretId = $this->getOrCreateSecret($data, "IPMI for device {$hostnamesByDevice[$deviceId]}", 'ipmi');

                        if (! isset($this->secretMeta[$secretId])) {
                            $this->secretMeta[$secretId] = [
                                'count' => 1,
                                'hostname' => $hostnamesByDevice[$deviceId],
                            ];
                        } else {
                            $this->secretMeta[$secretId]['count']++;
                        }

                        $settings = array_filter([
                            'hostname' => $attribs['ipmi_hostname'] ?? null,
                            'port' => isset($attribs['ipmi_port']) ? (int) $attribs['ipmi_port'] : null,
                            'ciphersuite' => isset($attribs['ipmi_ciphersuite']) && $attribs['ipmi_ciphersuite'] !== '' ? (int) $attribs['ipmi_ciphersuite'] : null,
                            'timeout' => isset($attribs['ipmi_timeout']) ? (int) $attribs['ipmi_timeout'] : null,
                            'type' => empty($attribs['ipmi_type']) ? null : $attribs['ipmi_type'], // detected, so it is not detected again
                        ], fn ($v): bool => $v !== null); // only values that were set

                        $pollingMethods[] = [
                            'device_id' => $deviceId,
                            'method_type' => 'ipmi',
                            'enabled' => true,
                            'affects_availability' => false,
                            'secret_id' => $secretId,
                            'settings' => json_encode($settings),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ];
                    }

                    if (! empty($pollingMethods)) {
                        DB::table('device_polling_methods')->insert($pollingMethods);
                    }
                });
            }, 'device_id');

        $id = 0;
        foreach ($this->secretMeta as $secretId => $meta) {
            if ($meta['count'] > 1) {
                $id++;
                DB::table('secrets')->where('id', $secretId)->update([
                    'description' => $this->uniqueDescription("IPMI (shared #$id)"),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('device_polling_methods')->where('method_type', 'ipmi')->delete();
        DB::table('secrets')->where('secret_type', 'ipmi')->delete();
    }

    /**
     * Failing to store a secret fails the migration, the legacy credentials are still there to run it again.
     *
     * @param  array<string, mixed>  $data
     */
    private function getOrCreateSecret(array $data, string $desc, string $type = 'ipmi'): int
    {
        $hash = hash('sha256', serialize($data));
        if (isset($this->secretMap[$hash])) {
            return $this->secretMap[$hash];
        }

        $secretId = DB::table('secrets')->insertGetId([
            'description' => $this->uniqueDescription($desc),
            'secret_type' => $type,
            'data' => encrypt(json_encode($data, JSON_THROW_ON_ERROR)),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $this->secretMap[$hash] = $secretId;

        return $secretId;
    }

    /**
     * Descriptions are unique, existing secrets may be left from an earlier run.
     */
    private function uniqueDescription(string $desc): string
    {
        $unique = $desc;
        $counter = 1;
        while (isset($this->usedDescriptions[$unique]) || DB::table('secrets')->where('description', $unique)->exists()) {
            $counter++;
            $unique = "$desc #$counter";
        }
        $this->usedDescriptions[$unique] = true;

        return $unique;
    }
};
