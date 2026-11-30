@props(['enabled', 'count' => null, 'href' => null])

@php
    [$label, $icon, $class] = match ($enabled) {
        true => [__('port.poe.enabled'), 'fa-bolt', 'lnms-btn-success'],
        false => [__('port.poe.disabled'), 'fa-ban', 'label-default tw:text-white!'],
        null => [__('port.poe.enablement_unknown'), 'fa-question-circle', 'lnms-btn-warning'],
    };
    $tag = $href ? 'a' : 'span';
@endphp

<{{ $tag }} class="lnms-btn {{ $class }}" @if($href) href="{{ $href }}" role="button" @endif>
    <i class="fa {{ $icon }}" aria-hidden="true"></i>
    {{ $label }}@if($count !== null):
        <span @class(['lnms-btn-badge', 'tw:bg-white tw:text-neutral-700' => $enabled === false])>{{ $count }}</span>
    @endif
</{{ $tag }}>
