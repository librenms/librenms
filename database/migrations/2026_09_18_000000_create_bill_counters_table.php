<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_counters', function (Blueprint $table): void {
            $table->unsignedInteger('bill_id');
            $table->string('source_type', 32);
            $table->unsignedInteger('source_id');
            $table->tinyInteger('autoadded')->default(0);
            $table->timestamp('timestamp')->useCurrent();
            $table->bigInteger('in_counter')->nullable();
            $table->bigInteger('in_delta')->default(0);
            $table->bigInteger('out_counter')->nullable();
            $table->bigInteger('out_delta')->default(0);
            $table->primary(['bill_id', 'source_type', 'source_id']);
            $table->index(['source_type', 'source_id']);
        });

        $ports = DB::table('bill_ports')
            ->leftJoin('bill_port_counters', function ($join): void {
                $join->on('bill_port_counters.bill_id', '=', 'bill_ports.bill_id')
                    ->on('bill_port_counters.port_id', '=', 'bill_ports.port_id');
            })
            ->select([
                'bill_ports.bill_id',
                DB::raw("'interface' as source_type"),
                'bill_ports.port_id',
                'bill_ports.bill_port_autoadded',
                DB::raw('COALESCE(bill_port_counters.timestamp, CURRENT_TIMESTAMP) as timestamp'),
                'bill_port_counters.in_counter',
                DB::raw('COALESCE(bill_port_counters.in_delta, 0) as in_delta'),
                'bill_port_counters.out_counter',
                DB::raw('COALESCE(bill_port_counters.out_delta, 0) as out_delta'),
            ]);

        DB::table('bill_counters')->insertOrIgnoreUsing(
            ['bill_id', 'source_type', 'source_id', 'autoadded', 'timestamp', 'in_counter', 'in_delta', 'out_counter', 'out_delta'],
            $ports
        );

        Schema::drop('bill_port_counters');
        Schema::drop('bill_ports');

        $this->rewriteStoredRules(self::FIELDS_UP, ['bill_ports', 'bill_port_counters']);
    }

    public function down(): void
    {
        Schema::create('bill_ports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('bill_id');
            $table->unsignedInteger('port_id');
            $table->tinyInteger('bill_port_autoadded')->default(0);
        });

        Schema::create('bill_port_counters', function (Blueprint $table): void {
            $table->unsignedInteger('port_id');
            $table->timestamp('timestamp')->useCurrent();
            $table->bigInteger('in_counter')->nullable();
            $table->bigInteger('in_delta')->default(0);
            $table->bigInteger('out_counter')->nullable();
            $table->bigInteger('out_delta')->default(0);
            $table->unsignedInteger('bill_id');
            $table->primary(['port_id', 'bill_id']);
        });

        $counters = DB::table('bill_counters')->where('source_type', 'interface');

        DB::table('bill_ports')->insertUsing(
            ['bill_id', 'port_id', 'bill_port_autoadded'],
            (clone $counters)->select(['bill_id', 'source_id', 'autoadded'])
        );
        DB::table('bill_port_counters')->insertOrIgnoreUsing(
            ['port_id', 'timestamp', 'in_counter', 'in_delta', 'out_counter', 'out_delta', 'bill_id'],
            (clone $counters)->whereNotNull('in_counter')->select(['source_id', 'timestamp', 'in_counter', 'in_delta', 'out_counter', 'out_delta', 'bill_id'])
        );

        Schema::drop('bill_counters');

        $this->rewriteStoredRules(self::FIELDS_DOWN, ['bill_counters']);
    }

    private const array FIELDS_UP = [
        'bill_ports.bill_id' => 'bill_counters.bill_id',
        'bill_ports.port_id' => 'bill_counters.source_id',
        'bill_ports.bill_port_autoadded' => 'bill_counters.autoadded',
        'bill_port_counters.bill_id' => 'bill_counters.bill_id',
        'bill_port_counters.port_id' => 'bill_counters.source_id',
        'bill_port_counters.timestamp' => 'bill_counters.timestamp',
        'bill_port_counters.in_counter' => 'bill_counters.in_counter',
        'bill_port_counters.in_delta' => 'bill_counters.in_delta',
        'bill_port_counters.out_counter' => 'bill_counters.out_counter',
        'bill_port_counters.out_delta' => 'bill_counters.out_delta',
    ];

    private const array FIELDS_DOWN = [
        'bill_counters.bill_id' => 'bill_ports.bill_id',
        'bill_counters.source_id' => 'bill_ports.port_id',
        'bill_counters.autoadded' => 'bill_ports.bill_port_autoadded',
        'bill_counters.timestamp' => 'bill_port_counters.timestamp',
        'bill_counters.in_counter' => 'bill_port_counters.in_counter',
        'bill_counters.in_delta' => 'bill_port_counters.in_delta',
        'bill_counters.out_counter' => 'bill_port_counters.out_counter',
        'bill_counters.out_delta' => 'bill_port_counters.out_delta',
    ];

    /**
     * @param  array<string, string>  $fields
     * @param  list<string>  $tables
     */
    private function rewriteStoredRules(array $fields, array $tables): void
    {
        $quoted = fn (array $names): array => array_map(fn (string $name): string => "\"$name\"", $names);
        $rename = fn (?string $json): ?string => $json === null ? null : strtr($json, array_combine($quoted(array_keys($fields)), $quoted($fields)));
        $uses_table = fn (?string $text): bool => (bool) preg_match('/\\b(' . implode('|', $tables) . ')\\b/', (string) $text);

        DB::table('alert_rules')->get(['id', 'query', 'builder', 'extra'])
            ->filter(fn ($rule) => $uses_table($rule->query) || $uses_table($rule->builder))
            ->each(function ($rule) use ($rename, $uses_table): void {
                $builder = $rename($rule->builder);
                $update = ['builder' => $builder];
                $override = in_array(json_decode((string) $rule->extra, true)['options']['override_query'] ?? null, ['on', true], true);
                if (! $override && $uses_table($rule->query) && ! empty(json_decode((string) $builder, true)['rules'])) {
                    $update['query'] = '';
                }
                DB::table('alert_rules')->where('id', $rule->id)->update($update);
            });

        foreach (['device_groups', 'service_templates'] as $rule_table) {
            DB::table($rule_table)->whereNotNull('rules')->get(['id', 'rules'])
                ->filter(fn ($row) => $uses_table($row->rules))
                ->each(function ($row) use ($rule_table, $rename, $tables): void {
                    $rules = json_decode((string) $rename($row->rules), true);
                    $join_tables = array_column($rules['joins'] ?? [], 0);
                    if (array_intersect($tables, $join_tables) || $rename($row->rules) !== $row->rules) {
                        unset($rules['joins']);
                    }
                    DB::table($rule_table)->where('id', $row->id)->update(['rules' => json_encode($rules)]);
                });
        }
    }
};
