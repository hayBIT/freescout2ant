{{-- Sperre beim Schließen: Dialog, den Public/js/archive_guard.js öffnet,
     wenn FreeScout das Schließen wegen eines Kundenvorschlags ablehnt. --}}
<div class="modal fade" tabindex="-1" role="dialog" id="ameise-guard-modal" aria-labelledby="ameise-guard-title">
    <div class="modal-dialog" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('Schließen') }}"><span aria-hidden="true">&times;</span></button>
                <h4 class="modal-title" id="ameise-guard-title">{{ __('Erst in der Ameise archivieren') }}</h4>
            </div>
            <div class="modal-body">
                <p class="ameise-guard-single">{{ __('Zu dieser Konversation wurde ein Ameise-Kunde gefunden. Bitte zuerst archivieren, dann schließen.') }}</p>
                <p class="ameise-guard-multiple">{{ __('Zu diesen Konversationen wurde ein Ameise-Kunde gefunden. Bitte zuerst archivieren, dann schließen.') }}</p>
                <ul class="ameise-guard-list"></ul>

                <div class="ameise-guard-override" style="display:none;">
                    <label for="ameise-guard-reason">{{ __('Warum wird ohne Archivierung geschlossen?') }}</label>
                    <textarea class="form-control" id="ameise-guard-reason" rows="3" maxlength="{{ \Modules\AmeiseModule\Services\ArchiveGuard::REASON_MAX_LENGTH }}"></textarea>
                    <p class="help-block">{{ __('Die Begründung wird als Notiz in der Konversation gespeichert.') }}</p>
                </div>
                <div class="alert alert-danger ameise-guard-error" style="display:none;"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link ameise-guard-show-override">{{ __('Ohne Archivierung schließen …') }}</button>
                <button type="button" class="btn btn-default ameise-guard-confirm" style="display:none;">{{ __('Begründen und schließen') }}</button>
                <button type="button" class="btn btn-primary ameise-guard-archive">{{ __('Jetzt archivieren') }}</button>
            </div>
        </div>
    </div>
</div>
