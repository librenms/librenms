@props(['enabled', 'count' => null])

@php
    [$label, $icon, $class] = match ($enabled) {
        true => [__('port.poe.enabled'), 'fa-bolt', 'lnms-btn-success'],
        false => [__('port.poe.disabled'), 'fa-ban', 'label-default tw:text-white!'],
        null => [__('port.poe.enablement_unknown'), 'fa-question-circle', 'lnms-btn-warning'],
    };
@endphp

<span class="lnms-btn {{ $class }}">
    <i class="fa {{ $icon }}" aria-hidden="true"></i>
    {{ $label }}@if($count !== null):
        <span @class(['lnms-btn-badge', 'tw:bg-white tw:text-neutral-700' => $enabled === false])>{{ $count }}</span>
    @endif
</span>
