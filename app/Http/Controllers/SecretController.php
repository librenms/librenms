<?php

/**
 * SecretController.php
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
 * @copyright  2026 Tony Murray
 * @author     Tony Murray <murraytony@gmail.com>
 */

namespace App\Http\Controllers;

use App\Http\Interfaces\ToastInterface;
use App\Models\Secret;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use LibreNMS\Enum\SecretType;

class SecretController extends Controller
{
    public function index(Request $request): View
    {
        Gate::authorize('viewAny', Secret::class);

        return view('secrets.index', [
            'secrets' => Secret::hasAccess($request->user())->withCount('devices')->orderBy('description')->get(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('create', Secret::class);

        $secretType = SecretType::tryFromKnown((string) $request->query('type')) ?? SecretType::SnmpCommunity;
        $definition = $secretType->definition();
        $schema = $definition->schema();
        $data = array_merge($definition->schemaDefaults(), old());

        return view('secrets.create', [
            'types' => SecretType::known(),
            'currentType' => $secretType,
            'schema' => $schema,
            'data' => $data,
        ]);
    }

    public function store(Request $request, ToastInterface $toast): RedirectResponse
    {
        Gate::authorize('create', Secret::class);

        $validated = $request->validate([
            'description' => ['required', 'string', 'max:255', 'unique:secrets,description'],
            'secret_type' => 'required|string',
        ]);

        $secretType = SecretType::tryFromKnown($validated['secret_type']);
        if (! $secretType instanceof SecretType) {
            abort(400, 'Invalid secret type.');
        }

        $data = $request->validate($secretType->definition()->rules());

        Secret::create([
            'description' => $validated['description'],
            'secret_type' => $secretType,
            'data' => $data,
        ]);

        $toast->success(__('Secret created'));

        return redirect()->route('secrets.index');
    }

    /**
     * Secret details for forms, loaded when a secret is selected.
     */
    public function show(Request $request, Secret $secret): JsonResponse
    {
        Gate::authorize('viewAny', Secret::class);
        $this->abortUnlessAccessible($request, $secret);

        return response()->json([
            'id' => $secret->id,
            'description' => $secret->description,
            'secret_type' => $secret->typeName(),
            'usage_count' => $secret->devices()->count(),
            'data' => (object) $this->secretData($secret),
        ]);
    }

    public function edit(Request $request, Secret $secret): View
    {
        Gate::authorize('update', $secret);
        $this->abortUnlessAccessible($request, $secret);

        $definition = $secret->secret_type->definition();
        $data = $secret->secret_type === SecretType::Unknown
            ? $this->secretData($secret)
            : array_merge($definition->schemaDefaults(), $this->secretData($secret), old());

        return view('secrets.edit', [
            'secret' => $secret,
            'schema' => $definition->schema(),
            'data' => $data,
        ]);
    }

    public function update(Request $request, Secret $secret, ToastInterface $toast): RedirectResponse
    {
        Gate::authorize('update', $secret);
        $this->abortUnlessAccessible($request, $secret);

        $validated = $request->validate([
            'description' => ['required', 'string', 'max:255', Rule::unique('secrets', 'description')->ignore($secret->id)],
        ]);

        // only the description of an unknown type can be edited
        if ($secret->secret_type !== SecretType::Unknown) {
            $definition = $secret->secret_type->definition();
            $request->merge($definition->unmask($request->all(), $secret->data)); // masked means unchanged
            $secret->data = $request->validate($definition->rules());
        }

        $secret->description = $validated['description'];
        $secret->save();

        $toast->success(__('Secret updated'));

        return redirect()->route('secrets.index');
    }

    public function destroy(Request $request, Secret $secret, ToastInterface $toast): RedirectResponse
    {
        Gate::authorize('delete', $secret);
        $this->abortUnlessAccessible($request, $secret);

        if ($secret->isInUse()) {
            $toast->error(__('Cannot delete a secret that is in use.'));

            return redirect()->route('secrets.index');
        }

        $secret->delete();

        $toast->success(__('Secret deleted'));

        return redirect()->route('secrets.index');
    }

    /**
     * Secrets outside the user's access are not found, like in the index.
     */
    private function abortUnlessAccessible(Request $request, Secret $secret): void
    {
        abort_unless(Secret::hasAccess($request->user())->whereKey($secret->id)->exists(), 404);
    }

    /**
     * The secret's data, with sensitive values masked if the user may not see them.
     *
     * @return array<string, mixed>
     */
    private function secretData(Secret $secret): array
    {
        return Gate::allows('unmask', $secret) ? $secret->data : $secret->secret_type->definition()->mask($secret->data);
    }
}
