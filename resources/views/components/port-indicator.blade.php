@props(['label', 'tone' => 'default', 'href' => null, 'icon' => null])

@php($tag = $href ? 'a' : 'span')

<{{ $tag }} @if($href) href="{{ $href }}" @else role="img" @endif
    {{ $attributes->class([
        'tw:inline-flex tw:size-6 tw:shrink-0 tw:items-center tw:justify-center tw:text-base',
        'tw:rounded-sm tw:focus-visible:outline-2 tw:focus-visible:outline-offset-1' => $href,
    ]) }}
    title="{{ $label }}" aria-label="{{ $label }}">
    <span @class([
        'tw:inline-flex tw:w-4 tw:shrink-0 tw:items-center tw:justify-center',
        'icon-theme' => $tone === 'default',
        'text-' . $tone => $tone !== 'default',
    ]) aria-hidden="true">
        @if($icon)
            <i class="fa {{ $icon }}"></i>
        @else
            {{ $slot }}
        @endif
    </span>
</{{ $tag }}>
