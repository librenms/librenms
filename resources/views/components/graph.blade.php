@php
    $imgClass = trim('graph-image ' . ($attributes->get('img-class') ?? ''));
    $imgAttrs = $isLinked
        ? $attributes->except(['legend', 'height', 'img-class', 'class', 'style'])
        : $attributes->except(['legend', 'height', 'img-class']);
@endphp
@if($isLinked)<a href="{{ $link }}" {{ $attributes->only(['class', 'style'])->class('tw:inline-block') }}@if($popupData) data-graph-popup="{{ $popupData }}"@endif><img width="{{ $width }}" height="{{ $height }}" src="{{ $src }}" alt="{{ $type }}" {{ $imgAttrs->merge(['class' => $imgClass]) }}></a>@else<img width="{{ $width }}" height="{{ $height }}" src="{{ $src }}" alt="{{ $type }}" {{ $imgAttrs->merge(['class' => $imgClass]) }}@if($popupData) data-graph-popup="{{ $popupData }}"@endif>@endif
