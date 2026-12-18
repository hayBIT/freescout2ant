<form class="form-horizontal margin-top margin-bottom" method="POST" action="" enctype="multipart/form-data">
    {{ csrf_field() }}

    <div class="form-group">
        <label for="" class="col-sm-2 control-label">{{ __('API Mode') }}</label>

        <div class="col-sm-6">
            <select class="form-control" name="settings[ameise_mode]">
                <option value="test" {{ old('settings[ameise_mode]', $settings['ameise_mode']) == 'test' ? 'selected' : '' }}>{{ __('Test') }}</option>
                <option value="live" {{ old('settings[ameise_mode]', $settings['ameise_mode']) == 'live' ? 'selected' : '' }}>{{ __('Live') }}</option>
            </select>
        </div>
    </div>
    <div class="form-group">
        <label for="" class="col-sm-2 control-label">{{ __('Archive API URL') }}</label>

        <div class="col-sm-6">
            <input class="form-control" name="settings[ameise_archive_api_url]" type="text" value="{{ old('settings[ameise_archive_api_url]', $settings['ameise_archive_api_url'])}}" placeholder="https://customer-archives-ameiseapis.inte.dionera.dev">
            <p class="help-block">{{ __('Host der Archive-API zum Bearbeiten von Archiveinträgen. Im Test-Modus kann das Feld leer bleiben, im Live-Modus muss es gesetzt sein.') }}</p>
        </div>
    </div>

    <div class="form-group">
        <label for="" class="col-sm-2 control-label">{{ __('OAuth Scope') }}</label>

        <div class="col-sm-6">
            <input class="form-control" name="settings[ameise_scope]" type="text" value="{{ old('settings[ameise_scope]', $settings['ameise_scope'])}}">
            <p class="help-block">{{ __('Beim Verbinden angefragte Berechtigungen, durch Leerzeichen getrennt. Der Scope wird im Token festgeschrieben: eine Änderung wirkt erst, nachdem die Verbindung getrennt und neu hergestellt wurde.') }}</p>
        </div>
    </div>

    <div class="form-group">
      <label for="" class="col-sm-2 control-label">{{ __('Client ID') }}</label>

      <div class="col-sm-6">
          <input class="form-control" name="settings[ameise_client_id]" type="text" value="{{ old('settings[ameise_client_id]', $settings['ameise_client_id'])}}">
      </div>
    </div>

    <div class="form-group">
        <label for="" class="col-sm-2 control-label">{{ __('Client Secret') }}</label>

        <div class="col-sm-6">
            <input class="form-control" name="settings[ameise_client_secret]" type="text" value="{{ old('settings[ameise_client_secret]', $settings['ameise_client_secret'])}}">
        </div>
    </div>
    <div class="form-group">
        <label for="" class="col-sm-2 control-label">{{ __('Redirect URL') }}</label>

        <div class="col-sm-6">
            <input class="form-control" name="settings[ameise_redirect_uri]" type="text" value="{{ old('settings[ameise_redirect_uri]', $settings['ameise_redirect_uri'])}}" readonly>
        </div>
    </div>

    <div class="form-group">
        <label for="ameise_max_attachment_mb" class="col-sm-2 control-label">{{ __('Max. Anhanggröße (MB)') }}</label>

        <div class="col-sm-6">
            <input class="form-control" id="ameise_max_attachment_mb" name="settings[ameise_max_attachment_mb]" type="number" min="0" step="1" value="{{ old('settings[ameise_max_attachment_mb]', $settings['ameise_max_attachment_mb']) }}" placeholder="0">
            <p class="help-block">
                {{ __('Größere Anhänge werden nicht in die Ameise übertragen; der Benutzer erhält beim Archivieren einen Hinweis. 0 = keine Grenze.') }}
                {{ __('Anhänge, die nicht in den Arbeitsspeicher passen (PHP memory_limit), werden unabhängig davon übersprungen.') }}
            </p>
        </div>
    </div>

    <div class="form-group">
        <label for="ameise_excluded_senders" class="col-sm-2 control-label">{{ __('Ausgeschlossene Absender') }}</label>

        <div class="col-sm-6">
            <textarea class="form-control" id="ameise_excluded_senders" name="settings[ameise_excluded_senders]" rows="5" placeholder="newsletter@example.com&#10;*@no-reply.example.com">{{ old('settings.ameise_excluded_senders', $settings['ameise_excluded_senders']) }}</textarea>
            <p class="help-block">
                {{ __('Eine Absenderadresse pro Zeile. E-Mails dieser Absender werden nicht in der Ameise archiviert; der Benutzer erhält stattdessen eine Mitteilung.') }}
                {{ __('Platzhalter sind erlaubt (z. B. *@example.com). Ein Eintrag ohne lokalen Teil (z. B. @example.com) schließt die komplette Domain aus.') }}
            </p>
        </div>
    </div>

    <div class="form-group">
        <label for="ameise_customer_suggestion" class="col-sm-2 control-label">{{ __('Kundenvorschlag') }}</label>

        <div class="col-sm-6">
            <div class="checkbox">
                <label>
                    {{-- Ohne Haken schickt der Browser nichts: der versteckte Wert speichert dann 0. --}}
                    <input type="hidden" name="settings[ameise_customer_suggestion]" value="0">
                    <input type="checkbox" id="ameise_customer_suggestion" name="settings[ameise_customer_suggestion]" value="1" @if (old('settings.ameise_customer_suggestion', $settings['ameise_customer_suggestion'])) checked @endif>
                    {{ __('In nicht zugeordneten Konversationen den passenden Ameise-Kunden vorschlagen') }}
                </label>
            </div>
            <p class="help-block">{{ __('Gesucht wird wie im Archivierungsdialog über die E-Mail-Adresse und Kundennummern im Text. Das kostet beim Öffnen einer nicht zugeordneten Konversation einige Abfragen an die Ameise; das Ergebnis gilt 10 Minuten.') }}</p>
        </div>
    </div>

    <div class="form-group">
        <label for="ameise_archive_guard" class="col-sm-2 control-label">{{ __('Erst archivieren, dann schließen') }}</label>

        <div class="col-sm-6">
            <div class="checkbox">
                <label>
                    <input type="hidden" name="settings[ameise_archive_guard]" value="0">
                    <input type="checkbox" id="ameise_archive_guard" name="settings[ameise_archive_guard]" value="1" @if (old('settings.ameise_archive_guard', $settings['ameise_archive_guard'])) checked @endif>
                    {{ __('Konversationen mit Kundenvorschlag erst nach der Archivierung schließen lassen') }}
                </label>
            </div>
            <p class="help-block">{{ __('Gilt für Benutzer mit Ameise-Verbindung. Ohne gefundenen Kunden, bei ausgeschlossenen Absendern und wenn die Ameise nicht erreichbar ist, wird nicht gesperrt. Wer ohne Archivierung schließen muss, gibt eine Begründung an; sie wird als Notiz gespeichert.') }}</p>
        </div>
    </div>

    <div class="form-group margin-top margin-bottom">
        <div class="col-sm-6 col-sm-offset-2">
            <button type="submit" class="btn btn-primary">
                {{ __('Save') }}
            </button>
        </div>
    </div>
</form>

@include('ameise::partials.status')
