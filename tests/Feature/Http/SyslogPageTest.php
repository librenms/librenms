<?php

declare(strict_types=1);

namespace LibreNMS\Tests\Feature\Http;

use App\Models\Device;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use LibreNMS\Tests\TestCase;
use LibreNMS\Util\Time;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\Response;

final class SyslogPageTest extends TestCase
{
    use DatabaseTransactions;

    public function testRemembersPresetOnTheMainPage(): void
    {
        $this->actingAsAdmin();
        $this->get(route('syslog'))->assertViewHas(['from' => '', 'to' => '']);

        $this->savePreference('syslog_from', '-1d')->assertOk();
        $this->get(route('syslog'))->assertViewHas(['from' => '-1d', 'to' => '']);
        $this->get(route('syslog', ['from' => '-2d']))->assertViewHas(['from' => '-2d', 'to' => '']);
        $this->get(route('syslog') . '?from=&to=')->assertViewHas(['from' => '', 'to' => '']);
        $this->get(route('device.syslog', Device::factory()->create()))->assertViewHas(['from' => '', 'to' => '']);

        $this->savePreference('syslog_from', '1798243200')->assertJsonValidationErrors('value');
        $this->savePreference('syslog_from', 'default')->assertOk();
        $this->get(route('syslog'))->assertViewHas(['from' => '', 'to' => '']);
    }

    public function testTodayStartsAtMidnightOfTheUser(): void
    {
        $this->actingAsAdmin();
        $this->savePreference('syslog_from', 'today')->assertOk();
        $this->withSession(['preferences.timezone' => 'America/New_York']);

        $this->travelTo(Carbon::parse('2026-06-02 03:00:00', 'UTC')); // still June 1st in New York
        $this->get(route('syslog'))->assertViewHas(['today' => true, 'from' => (string) Carbon::parse('2026-06-01 04:00:00', 'UTC')->timestamp]);

        $this->travelTo(Carbon::parse('2026-06-02 05:00:00', 'UTC'));
        $this->get(route('syslog'))->assertViewHas(['today' => true, 'from' => (string) Carbon::parse('2026-06-02 04:00:00', 'UTC')->timestamp]);
    }

    public function testTodayUsesTheBrowserTimezoneUnlessOneIsSet(): void
    {
        $this->actingAsAdmin();
        $this->get(route('syslog'))->assertDontSee('setHours(0, 0, 0, 0)', false);

        $this->savePreference('syslog_from', 'today')->assertOk();
        $this->get(route('syslog'))->assertSee('setHours(0, 0, 0, 0)', false);

        $this->savePreference('timezone', 'Asia/Tokyo')->assertOk();
        $this->withSession(['preferences.timezone' => 'Asia/Tokyo', 'preferences.timezone_static' => true]);
        $this->get(route('syslog'))->assertDontSee('setHours(0, 0, 0, 0)', false);
    }

    public function testTodayOnADevicePage(): void
    {
        $this->actingAsAdmin();
        $device = Device::factory()->create();

        $this->get(route('device.syslog', $device))->assertViewHas(['today' => false, 'from' => '']);
        $this->get(route('device.syslog', ['device' => $device, 'from' => 'today']))
            ->assertViewHas(['today' => true, 'from' => (string) Time::now()->startOfDay()->timestamp]);
        $this->get(route('device.syslog', $device))->assertViewHas(['today' => false, 'from' => '']);
        $this->getJson(route('device.syslog', ['device' => $device, 'from' => 'nonsense']))->assertJsonValidationErrors('from');
    }

    public function testRemembersPerPage(): void
    {
        $this->actingAsAdmin();
        $this->get(route('syslog'))->assertViewHas('perPage', 50);

        $this->savePreference('syslog_per_page', 500)->assertOk();
        $this->get(route('syslog'))->assertViewHas('perPage', 500);
        $this->get(route('device.syslog', Device::factory()->create()))->assertViewHas('perPage', 500);

        $this->savePreference('syslog_per_page', 5000)->assertJsonValidationErrors('value');
        $this->savePreference('syslog_per_page', -1)->assertJsonValidationErrors('value');
    }

    private function actingAsAdmin(): void
    {
        Role::findOrCreate('admin');
        $this->actingAs(User::factory()->create(['enabled' => 1])->assignRole('admin'));
    }

    /**
     * @return TestResponse<Response>
     */
    private function savePreference(string $pref, int|string $value): TestResponse
    {
        return $this->postJson(route('preferences.store'), ['pref' => $pref, 'value' => $value]);
    }
}
