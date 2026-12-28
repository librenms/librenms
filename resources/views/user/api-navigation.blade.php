@config('api.v1.enabled')
    <nav aria-label="{{ __('API Settings') }}" class="tw:mb-4">
        <ul class="nav nav-tabs">
            <li @class(['active' => ! $isReferencePage])>
                <a href="{{ route('api-access.index') }}" @unless($isReferencePage) aria-current="page" @endunless>
                    {{ __('API Tokens') }}
                </a>
            </li>
            <li @class(['active' => $isReferencePage])>
                <a href="{{ route('api-docs.v1.index') }}" @if($isReferencePage) aria-current="page" @endif>
                    {{ __('API v1 Reference') }}
                </a>
            </li>
            @if($isReferencePage)
                <li class="pull-right">
                    <a href="{{ route('api-docs.v1.specification') }}" download="librenms-api-v1.json"
                       aria-label="{{ __('Download OpenAPI JSON') }}" title="{{ __('Download OpenAPI JSON') }}">
                        <i class="fa fa-download" aria-hidden="true"></i>
                        <span class="hidden-xs">{{ __('Download OpenAPI JSON') }}</span>
                    </a>
                </li>
            @endif
        </ul>
    </nav>
@endconfig
