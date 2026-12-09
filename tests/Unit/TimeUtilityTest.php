<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Unit;

use Illuminate\Support\Carbon;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Time;

final class TimeUtilityTest extends TestCase
{
    /**
     * A basic unit test example.
     */
    public function testFormatInterval(): void
    {
        $this->assertSame('', Time::formatInterval(0));
        $this->assertSame('', Time::formatInterval(null));
        $this->assertSame('1 second', Time::formatInterval(1));
        $this->assertSame('3s', Time::formatInterval(3, true));
        $this->assertSame('1 minute', Time::formatInterval(60));
        $this->assertSame('1 minute ago', Time::formatInterval(-60));
        $this->assertSame('1m 1s', Time::formatInterval(61, true));
        $this->assertSame('1 hour', Time::formatInterval(60 * 60));
        $this->assertSame('1 day', Time::formatInterval(24 * 60 * 60));
        $this->assertSame('2 weeks 3 days 24 minutes 16 seconds', Time::formatInterval(17 * 24 * 60 * 60 + 1456));
        $this->assertSame('2 weeks 3 days', Time::formatInterval(17 * 24 * 60 * 60 + 1456, parts: 2));

        // different months could change this
        $this->travelTo(Carbon::createFromTimestampUTC(30042), function (): void {
            $this->assertSame('1 month 1 week 2 days 24 minutes', Time::formatInterval(39 * 24 * 60 * 60 + 1456));
            $this->assertSame('1mo 1w 2d 24m 16s', Time::formatInterval(39 * 24 * 60 * 60 + 1456, true, 5));
        });

        // calculate if there is a leap year (could freeze time, try this instead)
        if (Carbon::createFromDate(Carbon::now()->year, 2, 28)->isPast()) {
            $days = Carbon::now()->isLeapYear() ? 366 : 365;
        } else {
            $days = Carbon::now()->subYear()->isLeapYear() ? 366 : 365;
        }

        $this->assertSame('1 year', Time::formatInterval($days * 24 * 60 * 60));
        $this->assertSame('1 year ago', Time::formatInterval(-$days * 24 * 60 * 60));

        $this->assertSame('4 years', Time::formatInterval(1461 * 24 * 60 * 60));
    }

    public function testParseAtTime(): void
    {
        $this->assertEquals(time(), Time::parseAt('now'), 'now did not match');
        $this->assertEquals(time() + 180, Time::parseAt('+3m'), '+3m did not match');
        $this->assertEquals(time() + 7200, Time::parseAt('+2h'), '+2h did not match');
        $this->assertEquals(time() + 172800, Time::parseAt('+2d'), '+2d did not match');
        $this->assertEquals(time() + 63115200, Time::parseAt('+2y'), '+2y did not match');
        $this->assertEquals(time() - 180, Time::parseAt('-3m'), '-3m did not match');
        $this->assertEquals(time() - 7200, Time::parseAt('-2h'), '-2h did not match');
        $this->assertEquals(time() - 172800, Time::parseAt('-2d'), '-2d did not match');
        $this->assertEquals(time() - 604800, Time::parseAt('-1w'), '-1w did not match');
        $this->assertEquals(time() - 1209600, Time::parseAt('-2w'), '-2w did not match');
        $this->assertEquals(time() - 2592000, Time::parseAt('-1mo'), '-1mo did not match');
        $this->assertEquals(time() - 5184000, Time::parseAt('-2mo'), '-2mo did not match');
        $this->assertEquals(time() - 90, Time::parseAt('-90s'), '-90s did not match');
        $this->assertEquals(time() - 63115200, Time::parseAt('-2y'), '-2y did not match');
        $this->assertEquals(429929439, Time::parseAt('429929439'));
        $this->assertEquals(212334234, Time::parseAt(212334234));
        $this->assertEquals(time() - 43, Time::parseAt('-43'), '-43 did not match');
        $this->assertEquals(0, Time::parseAt('invalid'));
        $this->assertEquals(606614400, Time::parseAt('March 23 1989 UTC'));
        $this->assertEquals(time() + 86400, Time::parseAt('+1 day'));
    }

    public function testParseInput(): void
    {
        $this->assertNull(Time::parseInput(null));
        $this->assertNull(Time::parseInput(''));

        $this->assertSame(315532800, Time::parseInput(315532800));

        $this->travelTo(Carbon::createFromTimestampUTC(1700000000), function (): void {
            $now = 1700000000;
            $this->assertSame($now - 600, Time::parseInput('10m'));
            $this->assertSame($now + 3600, Time::parseInput('+1h'));
            $this->assertSame($now - 86400, Time::parseInput('-1d'));
            $this->assertSame($now - 604800, Time::parseInput('-1w'));
            $this->assertSame($now + 31622400, Time::parseInput('+1y'));
        });

        $expected = Carbon::parse('2023-01-02 03:04:05 UTC')->getTimestamp();
        $this->assertSame($expected, Time::parseInput('2023-01-02 03:04:05 UTC'));

        $this->assertNull(Time::parseInput('not a date'));
    }

    public function testDateToMinutes(): void
    {
        // valid date should diff normally and not throw (dateToRuntime() semantics
        // allow either sign -- negative means the date has already passed -- so this
        // only checks it resolves to a real int rather than asserting a direction)
        $this->assertIsInt(Time::dateToMinutes('2020-01-01'));

        // malformed values reported live from an APC UPS's
        // upsAdvBatteryRecommendedReplaceDate OID (see GH #20555, and the
        // same broken pattern in #19184 and #17390). These used to throw an
        // uncaught Carbon\Exceptions\InvalidFormatException that aborted the
        // entire sensors discovery module for the device; they must now be
        // caught and fall back to 0 instead.
        $this->assertSame(0, Time::dateToMinutes('07/30/20:7'));
        $this->assertSame(0, Time::dateToMinutes('06/08/20:3'));
        $this->assertSame(0, Time::dateToMinutes('01/23/20<3'));
    }

    public function testRandomTimeBetween(): void
    {
        $start = time();
        $end = time() + 3600;
        $randomTime = Time::randomBetween($start, $end)->format('U');
        $this->assertGreaterThanOrEqual($start, $randomTime);
        $this->assertLessThanOrEqual($end, $randomTime);

        // test with pesudo random
        $randomTime = Time::pseudoRandomBetween($start, $end, 'U');
        $this->assertGreaterThanOrEqual($start, $randomTime);
        $this->assertLessThanOrEqual($end, $randomTime);

        $this->assertEquals(
            Time::pseudoRandomBetween($start, $end),
            Time::pseudoRandomBetween($start, $end),
        );
    }
}
