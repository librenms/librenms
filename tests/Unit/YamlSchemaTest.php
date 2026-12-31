<?php

declare(strict_types=1);

/**
 * YamlSchemaTest.php
 *
 * Verifies yaml files conform to the schema definitions
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * @link       https://www.librenms.org
 *
 * @copyright  2016 Neil Lathwood
 * @author     Neil Lathwood <librenms+n@laf.io>
 */

namespace LibreNMS\Tests\Unit;

use Illuminate\Support\Str;
use JsonSchema\Constraints\Constraint;
use JsonSchema\Exception\JsonDecodingException;
use JsonSchema\Exception\ValidationException;
use JsonSchema\Validator;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\OsDiscoveryDefinition;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\ExpectationFailedException;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

#[Group('yaml')]
final class YamlSchemaTest extends TestCase
{
    /**
     * @var string[]
     */
    private array $excluded = [
        '/os_detection/default.yaml',
        '/os_detection/generic.yaml',
        '/os_detection/ping.yaml',
    ];

    public function testConfigSchema(): void
    {
        $error = $this->validateFileAgainstSchema(resource_path('definitions/config_definitions.json'), resource_path('definitions/schema/config_schema.json'), new Validator);

        $this->assertNull($error, (string) $error);
    }

    #[TestDox('OS definition schema')]
    public function testOSDefinitionSchema(): void
    {
        $this->validateYamlFilesAgainstSchema(resource_path('definitions/os_detection'), resource_path('definitions/schema/os_schema.json'));
    }

    #[TestDox('OS match filename')]
    public function testOSMatchFilename(): void
    {
        foreach ($this->listFiles(resource_path('definitions/os_detection/*.yaml')) as $filename => $file) {
            $this->assertEquals(
                Yaml::parseFile($file)['os'],
                substr((string) $filename, 0, -5),
                "Parameter 'os' doesn't match the filename $filename"
            );
        }
    }

    public function testDiscoveryDefinitionSchema(): void
    {
        $this->validateYamlFilesAgainstSchema(resource_path('definitions/os_discovery'), resource_path('definitions/schema/discovery_schema.json'));
    }

    public function testScalarSensorDiscoverySchema(): void
    {
        $schemaFile = resource_path('definitions/schema/discovery_schema.json');
        $validator = new Validator;

        $valid = [
            'modules' => [
                'sensors' => [
                    'temperature' => [
                        'data' => [
                            [
                                'value' => 'ACME-MIB::chassisTemp.0',
                                'num_oid' => '.1.3.6.1.4.1.99999.3.2.0',
                                'descr' => 'Chassis Temperature',
                            ],
                            [
                                'value' => '.1.3.6.1.4.1.99999.3.3.0',
                                'descr' => 'Numeric Scalar Temperature',
                            ],
                            [
                                'value' => '.1.3.6.1.4.1.99999.3.4.1',
                                'num_oid' => '.1.3.6.1.4.1.99999.3.4.1',
                                'descr' => 'Numeric Scalar With Explicit Num Oid',
                            ],
                        ],
                    ],
                    'state' => [
                        'data' => [
                            [
                                'value' => 'ACME-MIB::psuStatus.0',
                                'num_oid' => '.1.3.6.1.4.1.99999.4.1.0',
                                'descr' => 'PSU Status',
                                'state_name' => 'psuStatus',
                                'states' => [
                                    ['value' => 1, 'descr' => 'ok', 'generic' => 0],
                                ],
                            ],
                            [
                                'value' => '.1.3.6.1.4.1.99999.4.2.0',
                                'descr' => 'Numeric PSU Status',
                                'state_name' => 'numericPsuStatus',
                                'states' => [
                                    ['value' => 1, 'descr' => 'ok', 'generic' => 0],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $this->assertNull($this->validateDataAgainstSchema($valid, 'valid-scalar-sensors', $schemaFile, $validator));

        $invalidCases = [
            'textual scalar missing instance suffix' => [
                'value' => 'ACME-MIB::chassisTemp',
                'num_oid' => '.1.3.6.1.4.1.99999.3.2.0',
                'descr' => 'Chassis Temperature',
            ],
            'textual scalar with string instance suffix' => [
                'value' => 'ACME-MIB::chassisTemp."cpu"',
                'num_oid' => '.1.3.6.1.4.1.99999.3.2.3.99.112.117',
                'descr' => 'Chassis Temperature',
            ],
            'textual scalar missing num_oid' => [
                'value' => 'ACME-MIB::chassisTemp.0',
                'descr' => 'Chassis Temperature',
            ],
            'missing both table and value' => [
                'num_oid' => '.1.3.6.1.4.1.99999.3.2.0',
                'descr' => 'Missing Table',
            ],
            'table sensor with fixed num_oid instead of index template' => [
                'table' => 'ACME-MIB::tempTable',
                'num_oid' => '.1.3.6.1.4.1.99999.3.2.0',
                'descr' => 'Table Temp',
            ],
            'legacy oid key rejected on sensor' => [
                'oid' => 'ACME-MIB::tempTable',
                'num_oid' => '.1.3.6.1.4.1.99999.3.2.{{ $index }}',
                'descr' => 'Legacy Oid Temp',
            ],
        ];

        foreach ($invalidCases as $label => $item) {
            $data = ['modules' => ['sensors' => ['temperature' => ['data' => [$item]]]]];
            $this->assertNotNull(
                $this->validateDataAgainstSchema($data, $label, $schemaFile, $validator),
                "Expected schema validation to reject: $label"
            );
        }

        $legacyModuleCases = [
            'legacy oid key rejected on state sensor' => [
                'modules' => [
                    'sensors' => [
                        'state' => [
                            'data' => [[
                                'oid' => 'ACME-MIB::psuTable',
                                'num_oid' => '.1.3.6.1.4.1.99999.4.1.{{ $index }}',
                                'descr' => 'PSU Status',
                                'states' => [['value' => 1, 'descr' => 'ok', 'generic' => 0]],
                            ]],
                        ],
                    ],
                ],
            ],
            'legacy oid key rejected on processors' => [
                'modules' => [
                    'processors' => [
                        'data' => [[
                            'oid' => 'ACME-MIB::cpuTable',
                            'num_oid' => '.1.3.6.1.4.1.99999.1.1.{{ $index }}',
                        ]],
                    ],
                ],
            ],
            'legacy oid key rejected on mempools' => [
                'modules' => [
                    'mempools' => [
                        'data' => [[
                            'oid' => 'ACME-MIB::memTable',
                            'used' => 'ACME-MIB::memUsed',
                            'total' => 'ACME-MIB::memTotal',
                        ]],
                    ],
                ],
            ],
            'legacy oid key rejected on storage' => [
                'modules' => [
                    'storage' => [
                        'data' => [[
                            'oid' => 'ACME-MIB::fsTable',
                            'used' => 'ACME-MIB::fsUsed',
                            'size' => 'ACME-MIB::fsSize',
                        ]],
                    ],
                ],
            ],
        ];

        foreach ($legacyModuleCases as $label => $data) {
            $this->assertNotNull(
                $this->validateDataAgainstSchema($data, $label, $schemaFile, $validator),
                "Expected schema validation to reject: $label"
            );
        }
    }

    #[TestDox('Shared discovery fragments conform to schema and do not nest includes')]
    public function testSharedDiscoveryFragmentsSchema(): void
    {
        $schemaFile = resource_path('definitions/schema/discovery_schema.json');
        $validator = new Validator;
        $errors = [];

        foreach (OsDiscoveryDefinition::listSharedFragments() as $name => $file) {
            if (! OsDiscoveryDefinition::isValidFragmentName($name)) {
                $errors[] = "Shared discovery fragment '$name' has an invalid name";
            }

            $error = $this->validateFileAgainstSchema($file, $schemaFile, $validator);
            if ($error) {
                $errors[] = $error;
                continue;
            }

            $parsed = Yaml::parseFile($file);
            if (isset($parsed['include'])) {
                $errors[] = "Shared discovery fragment '$name' must not contain nested 'include' entries";
            }
            if (! isset($parsed['modules'])) {
                $errors[] = "Shared discovery fragment '$name' must define 'modules'";
            }
        }

        $this->assertEmpty($errors, implode("\n", $errors));
    }

    #[TestDox('OS discovery includes reference existing fragments and merge to valid schema')]
    public function testDiscoveryIncludesResolveToValidSchema(): void
    {
        $schemaFile = resource_path('definitions/schema/discovery_schema.json');
        $validator = new Validator;
        $errors = [];

        foreach ($this->listFiles(resource_path('definitions/os_discovery/*.yaml')) as $filename => $file) {
            if (! str_contains((string) file_get_contents($file), 'include')) {
                continue;
            }

            $os = substr((string) $filename, 0, -5);
            $includes = OsDiscoveryDefinition::includes($os);
            if ($includes === []) {
                continue;
            }

            $missing = false;
            foreach ($includes as $fragment) {
                $fragmentFile = OsDiscoveryDefinition::fragmentPath($fragment);
                if ($fragmentFile === null || ! is_file($fragmentFile)) {
                    $errors[] = "OS discovery '$os' includes '$fragment', which does not exist in os_discovery/shared/";
                    $missing = true;
                }
            }

            if ($missing) {
                continue;
            }

            $resolved = OsDiscoveryDefinition::load($os);
            $error = $this->validateDataAgainstSchema($resolved, "$filename (resolved)", $schemaFile, $validator);
            if ($error) {
                $errors[] = $error;
            }
        }

        $this->assertEmpty($errors, implode("\n", $errors));
    }

    private function validateYamlFilesAgainstSchema(string $dir, string $schema_file): void
    {
        $errors = [];
        // reuse one validator so the schema is loaded and checked once, not per file
        $validator = new Validator;

        foreach ($this->listFiles($dir . '/*.yaml') as $file) {
            $error = $this->validateFileAgainstSchema($file, $schema_file, $validator);
            if ($error) {
                $errors[] = $error;
            }
        }

        $count = count($errors);
        $this->assertEmpty($errors, implode("\n", $errors) . "\nFiles with errors: $count\n\n");
    }

    private function listFiles(string $pattern): array
    {
        return collect(glob($pattern))
            ->reduce(function ($array, $file) {
                if (Str::contains($file, $this->excluded)) {
                    return $array;
                }

                $name = basename($file);
                $array[$name] = $file;

                return $array;
            }, []);
    }

    /**
     * @param  string  $schema_file  full path
     * @param  Validator  $validator  reuse a validator to avoid reloading the schema
     */
    private function validateFileAgainstSchema(string $filePath, string $schema_file, Validator $validator): ?string
    {
        $filename = basename($filePath);

        try {
            $data = str_ends_with($filePath, '.json')
            ? json_decode(file_get_contents($filePath))
            : Yaml::parse(file_get_contents($filePath));
        } catch (ParseException $parseException) {
            throw new ExpectationFailedException("$filePath Could not be parsed", null, $parseException);
        }

        return $this->validateDataAgainstSchema($data, $filename, $schema_file, $validator);
    }

    private function validateDataAgainstSchema(mixed $data, string $label, string $schema_file, Validator $validator): ?string
    {
        $schema = (object) ['$ref' => 'file://' . $schema_file];

        try {
            $validator->validate(
                $data,
                $schema,
                Constraint::CHECK_MODE_TYPE_CAST | Constraint::CHECK_MODE_VALIDATE_SCHEMA | Constraint::CHECK_MODE_EXCEPTIONS
            );
        } catch (JsonDecodingException|ValidationException $parseException) {
            // Output the filename so we know what file failed
            $error = $parseException->getMessage();
            if (str_contains($error, 'Error validating /discovery/')) {
                $error = 'Discovery must contain an identifier sysObjectID or sysDescr';
            }

            return "$label failed to validate against $schema_file\n\n$error";
        }

        if (! $validator->isValid()) {
            $errors = collect($validator->getErrors())
                ->reduce(fn ($out, $error): string => sprintf("%s[%s] %s\n", $out, $error['property'], $error['message']), '');

            return "$label failed to validate against $schema_file\n\n$errors";
        }

        return null;
    }
}
