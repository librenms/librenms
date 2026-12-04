@props([
    /**
     * Array of field definitions — either from buildSchemaFields()
     * or schema() (keyed by field name).
     */
    'fields' => [],

    /**
     * HTML name prefix for inputs.
     * E.g. "secret_data" → name="secret_data[version]"
     */
    'namePrefix' => '',

    /**
     * Alpine x-model prefix. When non-empty the component emits x-model bindings.
     * E.g. "formData" → x-model="formData['version']"
     */
    'modelPrefix' => '',

    /**
     * Used to build unique IDs for password toggle buttons.
     * E.g. "snmp" → id="secret_snmp_community"
     */
    'methodType' => '',

    /**
     * Prefix for input IDs, change it when the same fields are rendered twice on a page.
     * E.g. "new_secret" → id="new_secret_snmp_community"
     */
    'idPrefix' => 'secret',

    /**
     * When true, password fields check the 'unmask' gate for Secret before
     * showing the toggle button. When false the button is always shown.
     */
    'checkCanUnmask' => false,

    /**
     * Pre-populated values for plain POST mode (from the model / old input).
     */
    'data' => [],

    /**
     * When true the component wraps fields in a two-column responsive grid.
     */
    'grid' => false,
])

@php
    /**
     * Normalise both calling conventions to a unified internal shape:
     *
     *   [
     *     'key'         => string,
     *     'type'        => string,   // select|password|number|text|checkbox
     *     'label'       => string,
     *     'options'     => array,    // [value => label, ...]
     *     'visible_if'  => string|null,   // Alpine x-show expression
     *     'fixed_if'    => string|null,   // Alpine expression, a select then shows fixed_text disabled
     *     'fixed_text'  => string|null,
     *     'min'         => int|float|null,
     *     'max'         => int|float|null,
     *     'step'        => string|null,
     *     'placeholder' => string|null,
     *     'required'    => bool,
     *   ]
     */
    $normalised = [];

    foreach ($fields as $key => $config) {
        $fieldKey = is_array($config) && isset($config['key']) ? $config['key'] : (string) $key;

        $translationKey = $methodType ? "poller.method_settings.{$methodType}.{$fieldKey}" : null;
        $label = ($translationKey && __($translationKey) !== $translationKey)
            ? $translationKey
            : ($config['label'] ?? ucfirst($fieldKey));

        $type = $config['field_type'] ?? $config['type'] ?? 'text';
        $visibleIf = $config['visible_if_expression'] ?? null;

        if (! $visibleIf && ! empty($config['visible_if'])) {
            $dataVar = $modelPrefix ?: 'formData';
            $visibleIf = \App\View\FieldSchema\FieldDefinition::buildVisibleIfExpressionFromArray($config['visible_if'], $dataVar);
        }

        $normalised[] = [
            'key'         => $fieldKey,
            'type'        => $type,
            'label'       => $label,
            'options'     => $config['options'] ?? [],
            'visible_if'  => $visibleIf,
            'fixed_if'    => $config['fixed_if_expression'] ?? null,
            'fixed_text'  => $config['fixed_text'] ?? null,
            'min'         => $config['min'] ?? null,
            'max'         => $config['max'] ?? null,
            'step'        => $config['step'] ?? null,
            'placeholder' => $config['placeholder'] ?? null,
            'default'     => $config['default'] ?? null,
            'default_option' => $config['default_option'] ?? null,
            'required'    => ! empty($config['required']),
        ];
    }

    $hasErrors = isset($errors) && $errors instanceof \Illuminate\Support\ViewErrorBag;

    // Build the HTML name for an input
    $inputName = fn(string $key): string => $namePrefix !== ''
        ? "{$namePrefix}[{$key}]"
        : $key;

    // Build a unique DOM id for password toggle
    $inputId = fn(string $key): string => implode('_', array_filter([$idPrefix, $methodType, $key]));

    // Resolve current value for plain POST fields
    $currentValue = function(string $key) use ($data, $namePrefix): string {
        $oldKey = $namePrefix !== '' ? "{$namePrefix}.{$key}" : $key;
        $val = old($oldKey, $data[$key] ?? '');
        return is_null($val) ? '' : (string) $val;
    };
@endphp

@if($grid)
    <div class="tw:grid tw:grid-cols-1 tw:md:grid-cols-2 tw:gap-4 tw:max-w-2xl">
@endif

@foreach($normalised as $field)
    @php
        $key   = $field['key'];
        $type  = $field['type'];
        $name  = $inputName($key);
        $id    = $inputId($key);
        $value = $currentValue($key);
        $dotPrefix = preg_replace('/\[([^\]]+)\]/', '.$1', $namePrefix);
        $dotErrorKey = $dotPrefix !== '' ? "{$dotPrefix}.{$key}" : $key;
        $errorKey = $namePrefix !== '' ? "{$namePrefix}.{$key}" : $key;
    @endphp

    <div class="form-group {{ ($hasErrors && ($errors->has($dotErrorKey) || $errors->has($errorKey) || $errors->has($key))) ? 'has-error' : '' }}"
         :class="(typeof errors !== 'undefined' && errors && (errors['{{ $dotErrorKey }}'] || errors['{{ $errorKey }}'] || errors['{{ $key }}'])) ? 'has-error' : ''"
         @if($field['visible_if']) x-show="{{ $field['visible_if'] }}" x-cloak @endif
         id="group-{{ $id }}">

        <label for="{{ $id }}" class="control-label">
            {{ __($field['label']) }}
            @if($field['required'])<span class="tw:text-red-500 tw:ml-0.5" aria-hidden="true">*</span>@endif
        </label>

        @if($type === 'select')
            @if($field['fixed_if'])
                {{-- shows what applies in place of the select, which keeps and submits its own value --}}
                <select class="form-control" disabled aria-label="{{ __($field['label']) }}" x-show="{{ $field['fixed_if'] }}" x-cloak>
                    <option>{{ __($field['fixed_text']) }}</option>
                </select>
            @endif
            <select name="{{ $name }}"
                    id="{{ $id }}"
                    class="form-control"
                    @if($modelPrefix) x-model="{{ $modelPrefix }}['{{ $key }}']" @endif
                    @if($field['fixed_if']) x-show="!({{ $field['fixed_if'] }})" @endif>
                @if($field['default_option'] !== null)
                    <option value="">{{ $field['default_option'] }}</option>
                @endif
                @foreach($field['options'] as $optVal => $optLabel)
                    <option value="{{ $optVal }}"
                            @if((string) $value === (string) $optVal || ($value === '' && isset($field['default']) && (string) $field['default'] === (string) $optVal)) selected @endif>
                        {{ __($optLabel) }}
                    </option>
                @endforeach
            </select>

        @elseif($type === 'password')
            @if($checkCanUnmask && !\Illuminate\Support\Facades\Gate::check('unmask', \App\Models\Secret::class))
                {{-- User cannot unmask; show a masked readonly placeholder --}}
                <input type="password"
                       id="{{ $id }}"
                       name="{{ $name }}"
                       value="{{ \LibreNMS\Polling\Secrets\Definitions\SecretDefinition::MASK }}"
                       class="form-control"
                       readonly>
            @else
                <div class="input-group tw:w-full" x-data="{ showPassword: false }">
                    <input :type="showPassword ? 'text' : 'password'"
                           type="password"
                           id="{{ $id }}"
                           name="{{ $name }}"
                           value="{{ $value }}"
                           class="form-control"
                           @if($modelPrefix) x-model="{{ $modelPrefix }}['{{ $key }}']" @endif
                           @if(filled($field['placeholder'])) placeholder="{{ __($field['placeholder']) }}" @endif
                           @if($field['required']) required @endif
                           data-bwignore="true"
                           data-lpignore="true"
                           data-1p-ignore="true"
                           autocomplete="new-password">
                    <span class="input-group-btn">
                        <button type="button"
                                class="btn btn-default btn-toggle-password"
                                @click="showPassword = !showPassword"
                                data-target="{{ $id }}"
                                title="{{ __('Show/hide') }}"
                                aria-label="{{ __('Show/hide') }}">
                            <i class="fa-solid" :class="showPassword ? 'fa-eye' : 'fa-eye-slash'"></i>
                        </button>
                    </span>
                </div>
            @endif

        @elseif($type === 'checkbox')
            <div class="tw:flex tw:h-9 tw:items-center">
                <x-toggle :name="$name"
                          :model="$modelPrefix ? $modelPrefix . '[' . json_encode($key) . ']' : null"
                          :id="$id"
                          :checked="filter_var($value, FILTER_VALIDATE_BOOLEAN)"
                          :required="$field['required']" />
            </div>

        @elseif($type === 'number')
            <input type="number"
                   id="{{ $id }}"
                   name="{{ $name }}"
                   value="{{ $value }}"
                   class="form-control"
                   @if($modelPrefix) x-model="{{ $modelPrefix }}['{{ $key }}']" @endif
                   @if(filled($field['placeholder'])) placeholder="{{ __($field['placeholder']) }}" @endif
                   @if($field['required']) required @endif
                   @isset($field['min']) min="{{ $field['min'] }}" @endisset
                   @isset($field['step']) step="{{ $field['step'] }}" @endisset
                   @isset($field['max']) max="{{ $field['max'] }}" @endisset>

        @else
            <input type="text"
                   id="{{ $id }}"
                   name="{{ $name }}"
                   value="{{ $value }}"
                   class="form-control"
                   @if($modelPrefix) x-model="{{ $modelPrefix }}['{{ $key }}']" @endif
                   @if(filled($field['placeholder'])) placeholder="{{ __($field['placeholder']) }}" @endif
                   @if($field['required']) required @endif>
        @endif

        @if($hasErrors && ($errors->has($dotErrorKey) || $errors->has($errorKey) || $errors->has($key)))
            <span class="help-block">{{ $errors->first($dotErrorKey) ?: ($errors->first($errorKey) ?: $errors->first($key)) }}</span>
        @endif
        <template x-if="typeof errors !== 'undefined' && errors && (errors['{{ $dotErrorKey }}'] || errors['{{ $errorKey }}'] || errors['{{ $key }}'])">
            <span class="help-block" x-text="(errors['{{ $dotErrorKey }}'] || errors['{{ $errorKey }}'] || errors['{{ $key }}'])?.[0]"></span>
        </template>
    </div>
@endforeach

@if($grid)
    </div>
@endif
