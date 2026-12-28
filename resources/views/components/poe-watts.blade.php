@props(['value'])

{{ $value === null ? '—' : __('port.poe.watts', ['value' => rtrim(rtrim(number_format($value, 3), '0'), '.')]) }}
