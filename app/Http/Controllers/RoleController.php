<?php

namespace App\Http\Controllers;

use App\Http\Interfaces\ToastInterface;
use App\Http\Requests\StoreRoleRequest;
use App\Http\Requests\UpdateRoleRequest;
use Illuminate\Contracts\View\View;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Arr;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Yaml\Yaml;

class RoleController
{
    use AuthorizesRequests;

    public function index(): View
    {
        $this->authorize('viewAny', Role::class);

        return view('roles.index', [
            'roles' => Role::with('permissions')->orderBy('name')->get(),
            'protected' => ['admin', 'global-read', 'user'],
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Role::class);

        return view('roles.create', $this->getPermissionData());
    }

    public function store(StoreRoleRequest $request, ToastInterface $toast): RedirectResponse
    {
        $this->authorize('create', Role::class);

        $validated = $request->validated();

        $permissions = $this->withRequiredPermissions($validated['permissions'] ?? []);

        $role = Role::create(['name' => $validated['name']]);
        $this->ensurePermissionsExist($permissions);
        $role->syncPermissions($permissions);

        $toast->success(__('permissions.rbac.created', ['name' => $role->name]));

        return redirect()->route('roles.index');
    }

    public function edit(Role $role): View
    {
        $this->authorize('update', $role);

        return view('roles.edit', array_merge(
            ['role' => $role],
            $this->getPermissionData()
        ));
    }

    public function update(UpdateRoleRequest $request, Role $role, ToastInterface $toast): RedirectResponse
    {
        $this->authorize('update', $role);

        $validated = $request->validated();
        $permissions = $this->withRequiredPermissions($validated['permissions'] ?? []);

        $role->update(['name' => $validated['name']]);
        $this->ensurePermissionsExist($permissions);
        $role->syncPermissions($permissions);

        $toast->success(__('permissions.rbac.updated', ['name' => $role->name]));

        return redirect()->route('roles.index');
    }

    public function destroy(Role $role, ToastInterface $toast): RedirectResponse
    {
        $this->authorize('delete', $role);

        $role->delete();

        $toast->success(__('permissions.rbac.deleted', ['name' => $role->name]));

        return redirect()->route('roles.index');
    }

    /**
     * @param  string[]  $permissions
     */
    private function ensurePermissionsExist(array $permissions): void
    {
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission);
        }
    }

    /**
     * Update and delete require the group's view permission, so add it.
     *
     * @param  array<array-key, string>  $permissions
     * @return list<string>
     */
    private function withRequiredPermissions(array $permissions): array
    {
        $defined = Arr::flatten($this->getDefinitions()['groups'] ?? []);

        foreach ($permissions as $permission) {
            $view = preg_replace('/\.(update|delete)$/', '.view', $permission);
            if ($view !== $permission && in_array($view, $defined)) {
                $permissions[] = $view;
            }
        }

        return array_values(array_unique($permissions));
    }

    /**
     * @return array{groups?: array<string, list<string>>, risky?: list<string>}
     */
    private function getDefinitions(): array
    {
        return Yaml::parseFile(resource_path('definitions/permissions.yaml'));
    }

    /**
     * @return array<string, mixed[]|string>
     */
    private function getPermissionData(): array
    {
        $definitions = $this->getDefinitions();

        return [
            'groups' => $definitions['groups'] ?? [],
            'risky' => $definitions['risky'] ?? [],
            'labels' => __('permissions'),
        ];
    }
}
