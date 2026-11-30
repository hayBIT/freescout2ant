@php
    // Texte der Modul-Skripte in der Sprache des Benutzers. Als JSON-Block
    // statt als Skript: er wird nicht ausgeführt und braucht deshalb keine
    // CSP-Nonce. Fehlt ein Schlüssel, zeigen die Skripte den Originaltext.
    $ameiseJsTexts = [
        'An error occurred while fetching data.',
        'Ameise Users',
        'Archivierung läuft …',
        'Der Archiveintrag konnte nicht geladen werden.',
        'Der Eintrag konnte nicht gelöscht werden.',
        'Der Verlauf konnte nicht geladen werden.',
        'Die Archivierung in der Ameise ist fehlgeschlagen. Die Zuordnung wurde nicht gespeichert.',
        'Die Zuordnung wurde nicht übernommen.',
        'Die Änderung wurde nicht gespeichert.',
        'Diesen Archiveintrag in der Ameise als gelöscht markieren?',
        'Für diesen Kunden ist noch kein Eintrag zugeordnet.',
        'Keine Einträge im Verlauf.',
        'Other Users',
        'Searching...',
        'Sparten',
        'Verträge',
        'Wird geladen …',
    ];
    $ameiseJsLang = [];
    foreach ($ameiseJsTexts as $ameiseJsText) {
        $ameiseJsLang[$ameiseJsText] = __($ameiseJsText);
    }
@endphp
<script type="application/json" id="ameise-lang">{!! json_encode($ameiseJsLang, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) !!}</script>
