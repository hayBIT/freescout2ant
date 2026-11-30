<?php
return [
    'name' => 'AmeiseModule',
    'ameise_client_secret' => env('AMEISE_CLIENT_SECRET'),
    'ameise_mode' => env('AMEISE_MODE', 'test'), // test or live
    'ameise_response_type' => env('AMEISE_RESPONSE_TYPE', 'code'),
    'ameise_client_id' => env('AMEISE_CLIENT_ID'),
    'ameise_scope' => env('AMEISE_SCOPE', 'ameise/mitarbeiterwebservice offline'),
    'ameise_redirect_uri' => env('AMEISE_REDIRECT_URI', '/crm/auth'),
    // Host der Archive-API (customer-archives). Leer lassen, um im Test-Modus den
    // Standard-Host zu verwenden; im Live-Modus ist der Wert zwingend zu setzen.
    'ameise_archive_api_url' => env('AMEISE_ARCHIVE_API_URL'),
    // Verbose logging can quickly grow the FreeScout activity_logs table.
    // Disable by default and allow opt-in via AMEISE_LOG_STATUS=true.
    'ameise_log_status' => env('AMEISE_LOG_STATUS', false),
    // Absenderadressen, die nicht in die Ameise archiviert werden sollen.
    // Mehrere Adressen per Komma, Semikolon oder Zeilenumbruch trennen.
    // Die Einstellung im Ameise-Einstellungsmenü hat Vorrang vor diesem Wert.
    'ameise_excluded_senders' => env('AMEISE_EXCLUDED_SENDERS', ''),
    // Obergrenze je Anhang in MB, 0 = keine. Unabhängig davon wird ein Anhang
    // übersprungen, der nicht in den Arbeitsspeicher (memory_limit) passt.
    'ameise_max_attachment_mb' => env('AMEISE_MAX_ATTACHMENT_MB', 0),

];

