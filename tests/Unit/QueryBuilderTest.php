<?php

declare(strict_types=1);

/**
 * QueryBuilderTest.php
 *
 * -Description-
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
 * @copyright  2018 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace LibreNMS\Tests\Unit;

use LibreNMS\Alerting\QueryBuilderFilter;
use LibreNMS\Alerting\QueryBuilderFluentParser;
use LibreNMS\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class QueryBuilderTest extends TestCase
{
    private static string $data_file = 'tests/data/misc/querybuilder.json';

    public function testHasQueryData(): void
    {
        $this->assertNotEmpty(
            self::loadQueryData(),
            'Could not load query builder test data from ' . self::$data_file
        );
    }

    public function testFieldPickersHideInternalTablesAndKeepMonitoringFields(): void
    {
        foreach (['alert', 'group'] as $type) {
            $fields = array_column(new QueryBuilderFilter($type)->jsonSerialize(), 'id');

            $this->assertNotContains('secrets.data', $fields, $type);
            $this->assertNotContains('users.password', $fields, $type);
            $this->assertNotContains('sessions.payload', $fields, $type);
            $this->assertNotContains('alert_faults.state', $fields, $type);
            $this->assertContains('devices.hostname', $fields, $type);
            $this->assertContains('device_polling_methods.last_check_successful', $fields, $type);
            $this->assertContains('device_groups.name', $fields, $type);
            $this->assertContains('service_templates.name', $fields, $type);
            $this->assertContains('eventlog.message', $fields, $type);
            $this->assertContains('syslog.msg', $fields, $type);
        }
    }

    /**
     * @param  string  $legacy
     * @param  array  $builder
     * @param  string  $display
     * @param  string  $sql
     */
    #[DataProvider('loadQueryData')]
    public function testQueryConversion($legacy, $builder, $display, $sql, $query): void
    {
        $qb = QueryBuilderFluentParser::fromJson($builder);
        $this->assertEquals($display, $qb->toSql(false));
        $this->assertEquals($sql, $qb->toSql());

        $qbq = $qb->toQuery();
        $this->assertEquals($query[0], $qbq->toSql(), 'Fluent SQL does not match');
        $this->assertEquals($query[1], $qbq->getBindings(), 'Fluent bindings do not match');
    }

    public function testCidrFieldOnlyInDeviceGroupContext(): void
    {
        $this->assertContains('devices.ip', array_column(new QueryBuilderFilter('group', withCidrFields: true)->jsonSerialize(), 'id'));
        $this->assertNotContains('devices.ip', array_column(new QueryBuilderFilter('group')->jsonSerialize(), 'id'));
        $this->assertNotContains('devices.ip', array_column(new QueryBuilderFilter('alert')->jsonSerialize(), 'id'));
    }

    public function testInCidrQueryConversion(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.0/24'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertStringContainsString('OCTET_LENGTH(devices.ip) = ?', $query->toSql());
        $this->assertStringContainsString('between ? and ?', $query->toSql());
        $this->assertSame([4, (string) inet_pton('149.217.128.0'), (string) inet_pton('149.217.128.255')], $query->getBindings());
    }

    public function testInCidrQueryConversionIpv6(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '2001:db8::/32'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertStringContainsString('OCTET_LENGTH(devices.ip) = ?', $query->toSql());
        $this->assertStringContainsString('between ? and ?', $query->toSql());
        $this->assertSame(
            [16, (string) inet_pton('2001:db8::'), (string) inet_pton('2001:db8:ffff:ffff:ffff:ffff:ffff:ffff')],
            $query->getBindings()
        );
    }

    public function testNotInCidrQueryConversion(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'not_in_cidr', 'value' => '10.0.0.0/8'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertStringContainsString('not (OCTET_LENGTH(devices.ip) = ?', $query->toSql());
    }

    public function testInvalidCidrDoesNotBreakQuery(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => 'not-a-network'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertStringContainsString('1 = 0', $query->toSql());
    }

    public function testInCidrQueryConversionSingleAddress(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.21'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertSame([4, (string) inet_pton('149.217.128.21'), (string) inet_pton('149.217.128.21')], $query->getBindings());
    }

    public function testInCidrQueryConversionIpRange(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.10-149.217.128.20'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertSame([4, (string) inet_pton('149.217.128.10'), (string) inet_pton('149.217.128.20')], $query->getBindings());
    }

    public function testInCidrQueryConversionReversedIpRange(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '149.217.128.20-149.217.128.10'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertSame([4, (string) inet_pton('149.217.128.10'), (string) inet_pton('149.217.128.20')], $query->getBindings());
    }

    public function testInCidrQueryConversionIpv6Range(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '2001:db8::1-2001:db8::ff'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertSame(
            [16, (string) inet_pton('2001:db8::1'), (string) inet_pton('2001:db8::ff')],
            $query->getBindings()
        );
    }

    public function testInvalidIpRangeDoesNotBreakQuery(): void
    {
        foreach (['149.217.128.10-not-an-address', '149.217.128.10-2001:db8::1', '149.217.128.10-'] as $value) {
            $builder = ['condition' => 'AND', 'rules' => [
                ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => $value],
            ]];
            $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

            $this->assertNotNull($query);
            $this->assertStringContainsString('1 = 0', $query->toSql(), $value);
        }
    }

    public function testCidrRejectsNonTableField(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip; drop', 'operator' => 'in_cidr', 'value' => '10.0.0.0/8'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertStringNotContainsString('OCTET_LENGTH', $query->toSql());
    }

    public function testCidrRejectsNonIpField(): void
    {
        $builder = ['condition' => 'AND', 'rules' => [
            ['field' => 'devices.hostname', 'operator' => 'in_cidr', 'value' => '10.0.0.0/8'],
        ]];
        $query = QueryBuilderFluentParser::fromJson($builder)->toQuery();

        $this->assertNotNull($query);
        $this->assertStringNotContainsString('OCTET_LENGTH', $query->toSql());
    }

    public function testFindInvalidCidrRuleRejectsUnsupportedField(): void
    {
        $problem = QueryBuilderFluentParser::findInvalidCidrRule(['condition' => 'AND', 'rules' => [
            ['field' => 'devices.hostname', 'operator' => 'in_cidr', 'value' => '10.0.0.0/8'],
        ]]);

        $this->assertIsString($problem);
        $this->assertStringContainsString('devices.hostname', (string) $problem);
    }

    public function testFindInvalidCidrRuleAcceptsValidRules(): void
    {
        $problem = QueryBuilderFluentParser::findInvalidCidrRule(['condition' => 'AND', 'rules' => [
            ['field' => 'devices.ip', 'operator' => 'in_cidr', 'value' => '10.0.0.0/8'],
            ['field' => 'devices.hostname', 'operator' => 'equal', 'value' => 'router1'],
        ]]);

        $this->assertNull($problem);
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadQueryData(): array
    {
        $data = file_get_contents(self::basePath(self::$data_file));

        return json_decode($data, true);
    }
}
