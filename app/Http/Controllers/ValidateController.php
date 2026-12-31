<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use LibreNMS\Interfaces\ValidationFixer;
use LibreNMS\Validator;

class ValidateController extends Controller
{
    public function index(): View
    {
        $this->authorize('settings.view');

        $validationGroups = new Validator()->getValidationGroups();

        $groups = collect($validationGroups)
            ->map(fn (bool $enabled, string $group): array => [
                'group' => $group,
                'enabled' => $enabled,
                'name' => trans("validation.validations.groups.{$group}"),
            ])
            ->values()
            ->all();

        return view('validate.index', [
            'groups' => $groups,
        ]);
    }

    public function runValidation(?string $group = null): JsonResponse
    {
        $this->authorize('settings.view');

        $validator = new Validator();
        $validator->validate($group ? [$group] : []);

        return response()->json($validator->toArray());
    }

    public function runFixer(Request $request): JsonResponse
    {
        $this->authorize('settings.update');

        $this->validate($request, [
            'fixer' => [
                'starts_with:LibreNMS\Validations',
                function ($attribute, $value, $fail): void {
                    if (! class_exists($value) || ! in_array(ValidationFixer::class, class_implements($value))) {
                        $fail(trans('validation.results.invalid_fixer'));
                    }
                },
            ],
        ]);
        $fixer = $request->input('fixer');

        return response()->json([
            'result' => (new $fixer)->fix(),
        ]);
    }
}
