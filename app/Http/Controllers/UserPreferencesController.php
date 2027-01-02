<?php

/**
 * UserPreferencesController.php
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
 * @copyright  2019 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers;

use App\Data\Graphing\GraphViewOptions;
use App\Facades\LibrenmsConfig;
use App\Http\Requests\HostSearchRequest;
use App\Models\Dashboard;
use App\Models\Device;
use App\Models\UserPref;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use LibreNMS\Authentication\LegacyAuth;
use LibreNMS\Authentication\TwoFactor;
use LibreNMS\Util\DynamicConfig;
use Session;

class UserPreferencesController extends Controller implements HasMiddleware
{
    /**
     * @var string[]
     */
    private array $cachedPreferences = ['locale', 'site_style', 'timezone'];

    public static function middleware(): array
    {
        return [
            'deny-demo',
        ];
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\View\View
     */
    public function index(Request $request): \Illuminate\Contracts\View\Factory|\Illuminate\Contracts\View\View
    {
        $user = $request->user();

        $locales = $this->getValidLocales();
        $styles = $this->getValidStyles();
        $default_locale = \config('app.default_locale'); // always the system default
        $default_style = LibrenmsConfig::get('site_style');

        $data = [
            'user' => $user,
            'can_change_password' => LegacyAuth::get()->canUpdatePasswords($user->username),
            'dashboards' => Dashboard::hasAccess($user)->with('user')->get(),
            'default_dashboard' => UserPref::getPref($user, 'dashboard'),
            'note_to_device' => UserPref::getPref($user, 'add_schedule_note_to_device'),
            'locale' => UserPref::getPref($user, 'locale'),
            'locale_default' => $locales[$default_locale] ?? $default_locale,
            'locales' => $locales,
            'site_style' => UserPref::getPref($user, 'site_style'),
            'site_style_default' => $styles[$default_style] ?? $default_style,
            'site_styles' => $styles,
            'timezone' => UserPref::getPref($user, 'timezone'),
            'temp_units' => UserPref::getPref($user, 'temp_units'),
            'hide_dashboard_editor' => UserPref::getPref($user, 'hide_dashboard_editor') ?? 0,
        ];

        if (LibrenmsConfig::get('twofactor')) {
            $twofactor = UserPref::getPref($user, 'twofactor');
            if ($twofactor) {
                $data['twofactor_uri'] = TwoFactor::generateUri($user->username, $twofactor['key'], $twofactor['counter'] !== false);
            }
            $data['twofactor'] = $twofactor;
        }

        if (Gate::denies('viewAll', Device::class)) {
            $data['devices'] = Device::hasAccess($user)->get();
        }

        return view('user.preferences', $data);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        $valid_prefs = [
            'dashboard' => 'required|integer',
            'add_schedule_note_to_device' => 'required|integer',
            'locale' => [
                'required',
                Rule::in(array_merge(['default'], array_keys($this->getValidLocales()))),
            ],
            'site_style' => [
                'required',
                Rule::in(array_merge(['default'], array_keys($this->getValidStyles()))),
            ],
            'timezone' => [
                'required',
                Rule::in(array_merge(['default'], timezone_identifiers_list())),
            ],
            'temp_units' => 'required|in:default,f',
            'hide_dashboard_editor' => 'required|integer',
            'network_search_mac_format' => 'required|in:default,colon,dash,dot,bare',
            'network_search_per_page' => ['required', 'integer', Rule::in(HostSearchRequest::PER_PAGE)],
            'graph_renderer' => 'required|in:default,js',
            // default forgets them
            'graph_options' => $request->value === 'default' ? 'required' : 'required|array:' . implode(',', GraphViewOptions::PREFERENCES),
            'syslog_per_page' => 'required|integer|in:50,100,250,500',
            'syslog_from' => ['required', 'regex:/^(default|today|-\d+(h|d|w|mo|y))$/'],
        ];

        $this->validate($request, [
            'pref' => ['required', Rule::in(array_keys($valid_prefs))],
            'value' => $valid_prefs[$request->pref] ?? 'required|integer',
            ...($request->pref === 'graph_options' && is_array($request->value) ? GraphViewOptions::rules('value') : []),
        ]);

        $this->updatePreference($request->pref, $request->value);

        return response()->json(['status' => 'success']);
    }

    public function update(Request $request, string $preference): void
    {
        $request->validate([
            'name' => ['required', 'string'],
            'filters' => ['array'],
        ]);

        if ($preference === 'filters') {
            $name = 'filters.' . $request->string('name');
            $filters = $request->array('filters');
            $this->updatePreference($name, $filters ? json_encode($filters) : 'default');
        }
    }

    private function getValidLocales(): mixed
    {
        return array_reduce(glob(base_path('lang') . '/*', GLOB_ONLYDIR), function (array $locales, $locale): array {
            $locale = basename($locale);
            $lang = __('preferences.lang', [], $locale);
            $locales[$locale] = ($lang == 'preferences.lang' ? $locale : $lang);

            return $locales;
        }, []);
    }

    private function getValidStyles()
    {
        $definitions = new DynamicConfig();

        return $definitions->get('site_style')->getOptions();
    }

    private function updatePreference($preference, $value): void
    {
        if ($value == 'default') {
            UserPref::forgetPref(Auth::user(), $preference);
            if (in_array($preference, $this->cachedPreferences)) {
                Session::forget('preferences.' . $preference);
            }
        } else {
            UserPref::setPref(Auth::user(), $preference, $value);
            if (in_array($preference, $this->cachedPreferences)) {
                Session::put('preferences.' . $preference, $value);
            }
        }
    }
}
