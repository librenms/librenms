<?php

namespace App\Http\Controllers;

use App\Http\Interfaces\ToastInterface;
use App\Models\Port;
use App\Models\PortGroup;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PortGroupController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\View\View
     */
    public function index(Request $request): \Illuminate\Contracts\View\Factory|View
    {
        $this->authorize('viewAny', PortGroup::class);

        return view('port-group.index', [
            'port_groups' => PortGroup::hasAccess($request->user())
                ->orderBy('name')->withCount('ports')->get(),
        ]);
    }

    /**
     * Show the form for creating a new resource.
     *
     * @return \Illuminate\View\View
     */
    public function create(): \Illuminate\Contracts\View\Factory|View
    {
        $this->authorize('create', PortGroup::class);

        return view('port-group.create', [
            'port_group' => new PortGroup(),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     *
     * @return \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
     */
    public function store(Request $request, ToastInterface $toast)
    {
        $this->authorize('create', PortGroup::class);

        $this->validate($request, [
            'name' => 'required|string|unique:port_groups',
        ]);

        $portGroup = new PortGroup($request->only(['name', 'desc']));
        $portGroup->save();

        if ($request->expectsJson()) {
            return response()->json([
                'id' => $portGroup->id,
                'text' => $portGroup->name,
                'message' => __('Port Group :name created', ['name' => $portGroup->name]),
            ], 201);
        }

        $toast->success(__('Port Group :name created', ['name' => $portGroup->name]));

        return redirect()->route('port-groups.index');
    }

    /**
     * Show the form for editing the specified resource.
     *
     * @return \Illuminate\View\View
     */
    public function edit(PortGroup $portGroup): \Illuminate\Contracts\View\Factory|View
    {
        $this->authorize('update', $portGroup);

        return view('port-group.edit', [
            'port_group' => $portGroup,
        ]);
    }

    /**
     * Update the specified resource in storage.
     *
     * @return \Illuminate\Http\RedirectResponse
     */
    public function update(Request $request, PortGroup $portGroup, ToastInterface $toast)
    {
        $this->authorize('update', $portGroup);

        $this->validate($request, [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('port_groups', 'name')->where(function ($query) use ($portGroup): void {
                    $query->where('id', '!=', $portGroup->id);
                }),
            ],
            'desc' => 'string|max:255',
        ]);

        $portGroup->fill($request->only(['name', 'desc']));

        if ($portGroup->save()) {
            $toast->success(__('Port Group :name updated', ['name' => $portGroup->name]));
        } else {
            $toast->error(__('Failed to save'));

            return redirect()->back()->withInput();
        }

        return redirect()->route('port-groups.index');
    }

    /**
     * Remove the specified resource from storage.
     *
     * @return \Illuminate\Http\Response
     */
    public function destroy(PortGroup $portGroup): \Illuminate\Contracts\Routing\ResponseFactory|\Illuminate\Http\Response
    {
        $this->authorize('delete', $portGroup);

        $portGroup->delete();

        $msg = __('Port Group :name deleted', ['name' => htmlentities($portGroup->name)]);

        return response($msg, 200);
    }

    /**
     * Show graph of all ports in a group
     */
    public function graph(Request $request, PortGroup $group): View
    {
        $this->authorize('view', $group);

        return view('port-group.graph', [
            'group' => $group,
            'ports' => Port::hasAccess($request->user())->inPortGroup($group->id)->with('device')->withCount('macAccounting')->get(),
        ]);
    }
}
