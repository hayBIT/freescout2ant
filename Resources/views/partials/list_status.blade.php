@php
    $ameiseListIcons = [
        \Modules\AmeiseModule\Services\ArchiveListStatus::COMPLETE => ['ameise_icon_bold_green.svg', __('In der Ameise archiviert'), 1],
        \Modules\AmeiseModule\Services\ArchiveListStatus::PENDING => ['ameise_icon_bold.svg', __('Teilweise in der Ameise archiviert – weitere Nachrichten folgen'), 0.45],
        \Modules\AmeiseModule\Services\ArchiveListStatus::FAILED => ['ameise_icon_bold_red.svg', __('Archivierung in der Ameise fehlgeschlagen – siehe Einstellungen → Ameise'), 1],
    ];
@endphp
@if (isset($ameiseListIcons[$status]))
<img class="ameise-list-status" src="{{ asset(Module::getPublicPath(AMEISE_MODULE) . '/images/' . $ameiseListIcons[$status][0]) }}" alt="{{ $ameiseListIcons[$status][1] }}" title="{{ $ameiseListIcons[$status][1] }}" width="14" height="12" style="vertical-align: baseline; margin-right: 4px; opacity: {{ $ameiseListIcons[$status][2] }};">
@endif
