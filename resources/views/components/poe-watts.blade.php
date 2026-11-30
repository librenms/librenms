@props(['value'])

{{ $value === null ? '—' : __('port.poe.watts', ['value' => rtrim(rtrim(number_format($value / 1000, 3), '0'), '.')]) }}
