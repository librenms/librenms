<?php

namespace App\Http\Requests;

use App\Discovery\CustomSensors;
use App\Models\Customoid;
use App\Models\Device;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use LibreNMS\Enum\SensorType;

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
            'name' => 'required|string|max:200',
            'oid' => 'required|string|max:255',
            'class' => ['required', Rule::enum(SensorType::class)->except(SensorType::State)], // a custom OID has no states
            'datatype' => 'required|string|in:COUNTER,GAUGE',
            'unit' => 'nullable|string|max:10',
            'divisor' => 'nullable|numeric',
            'multiplier' => 'nullable|numeric',
            'user_func' => 'nullable|in:celsius_to_fahrenheit,fahrenheit_to_celsius,kelvin_to_celsius,uw_to_dbm',
            'limit' => 'nullable|numeric',
            'limit_warn' => 'nullable|numeric',
            'limit_low' => 'nullable|numeric',
            'limit_low_warn' => 'nullable|numeric',
            'alerts' => 'nullable|in:on,off',
            'passed' => 'nullable|in:on,off',
        ];

        // device_id is required only when creating
        if ($this->isMethod('post') && ! $this->route('customoid')) {
            $rules['device_id'] = 'required|integer|exists:devices,device_id';
        }

        return $rules;
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $customoid = $this->route('customoid');
            $device = $customoid instanceof Customoid ? $customoid->device : Device::find($this->input('device_id'));
            if (new CustomSensors($device)->numericOid($this->string('oid')->value()) === null) {
                $validator->errors()->add('oid', __('Unable to translate the OID, check its name or use the numeric OID'));
            }
        }];
    }
}
