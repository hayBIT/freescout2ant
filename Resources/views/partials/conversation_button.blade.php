@if (\Modules\AmeiseModule\Services\TokenService::isConnected(auth()->user()->id))
    <span class="conv-action ameise-action"><a href="#" data-toggle="modal" data-target="#ameise-modal" title="{{ __('In Ameise archivieren') }}" aria-label="{{ __('In Ameise archivieren') }}"><img class="ameise-logo" alt="logo"
        src="{{ Module::getPublicPath(AMEISE_MODULE) . '/images/ameise_icon_bold_green.svg' }}"></a></span>
@else
    @php
        session(['redirect_back' => url()->current()]);
    @endphp
    <span class="conv-action ameise-action"><a href="{{$url}}" title="{{ __('Mit Ameise verbinden') }}" aria-label="{{ __('Mit Ameise verbinden') }}"><img class="ameise-logo" alt="logo"
    src="{{ Module::getPublicPath(AMEISE_MODULE) . '/images/ameise_icon_bold_red.svg' }}"></a></span>
@endif
<link href="{{ asset(\Modules\AmeiseModule\Services\Assets::url('css/style.css')) }}" rel="stylesheet" type="text/css">
<input type="hidden" id="ameise_base_url" value="{{ (config('ameisemodule.ameise_mode') == 'test' ? 'https://maklerinfo.inte.dionera.dev/' : 'https://ameise.app/') }}">
@section('javascripts')
    @parent
    <link href="{{ asset(\Modules\AmeiseModule\Services\Assets::url('css/awesomplete.css')) }}" rel="stylesheet"
        type="text/css">
    <script src="{{ \Modules\AmeiseModule\Services\Assets::url('js/awesomplete.js') }}"  {!! \Helper::cspNonceAttr() !!}></script>
    <script src="{{ \Modules\AmeiseModule\Services\Assets::url('js/suggestion.js') }}"  {!! \Helper::cspNonceAttr() !!}></script>
    <script src="{{ \Modules\AmeiseModule\Services\Assets::url('js/crm.js') }}"  {!! \Helper::cspNonceAttr() !!}></script>
    <script {!! \Helper::cspNonceAttr() !!}>
        setInterval(function () {
            fetch('/ameise/refresh-token');
        }, 3300000);
    </script>
@endsection
