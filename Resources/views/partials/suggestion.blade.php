{{-- Kundenvorschlag, solange die Konversation keinem Kunden zugeordnet ist.
     Der Inhalt kommt aus Public/js/suggestion.js. --}}
<div class="panel-group accordion accordion-empty">
    <div class="panel panel-default">
        <div class="panel-heading">
            <h4 class="panel-title">
                <a data-toggle="collapse" href=".collapse-conv-ameise-suggestion">{{ __('Ameise-Vorschlag') }}
                    <span class="ameise-suggestion-count"></span>
                    <b class="caret"></b>
                </a>
            </h4>
        </div>
        <div class="collapse-conv-ameise-suggestion panel-collapse collapse in">
            <div class="panel-body ameise-suggestion" id="ameise-suggestion" data-conversation="{{ $conversationId }}">
                <div class="ameise-suggestion-status text-help">{{ __('Kunde wird gesucht …') }}</div>
            </div>
        </div>
    </div>
</div>
