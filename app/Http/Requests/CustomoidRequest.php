<?php

namespace App\Http\Requests;

use App\Data\Graphing\GraphParameters;
use App\Models\Customoid;
use Illuminate\Foundation\Http\FormRequest;

class CustomoidRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        $customoid = $this->route('customoid');
        if ($customoid instanceof Customoid) {
            return $this->user()->can('update', $customoid);
        }

        return $this->user()->can('create', Customoid::class);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:200'],
            'oid' => 'required|string|max:255',
            'datatype' => 'required|string|in:COUNTER,GAUGE',
            'unit' => 'nullable|string|max:10',
            'divisor' => 'nullable|numeric',
            'multiplier' => 'nullable|numeric',
            'user_func' => 'nullable|string|max:50',
            'limit' => 'nullable|numeric',
            'limit_warn' => 'nullable|numeric',
            'limit_low' => 'nullable|numeric',
            'limit_low_warn' => 'nullable|numeric',
            'alerts' => 'nullable|in:on,off',
            'passed' => 'nullable|in:on,off',
        ];

        // graphs are requested by name, an existing name is kept because renaming can start a new RRD file
        $customoid = $this->route('customoid');
        if (! $customoid instanceof Customoid || $this->input('name') !== $customoid->customoid_descr) {
            array_push($rules['name'], 'regex:' . GraphParameters::SUBTYPE_PATTERN, 'not_regex:/\.\./', 'not_in:auth,0');
        }

        // device_id is required only when creating
        if ($this->isMethod('post') && ! $this->route('customoid')) {
            $rules['device_id'] = 'required|integer|exists:devices,device_id';
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $message = __('The name may only contain letters, numbers, spaces, dashes, underscores and single dots, and cannot be "auth" or "0".');

        return ['name.regex' => $message, 'name.not_regex' => $message, 'name.not_in' => $message];
    }
}
