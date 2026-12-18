// Übersetzung aus dem JSON-Block #ameise-lang (partials/lang_js), sonst der
// Originaltext. Steht in jedem Modul-Skript, weil die Ladereihenfolge offen ist.
function ameiseT(text) {
    if (ameiseT.map === undefined) {
        var el = document.getElementById('ameise-lang');
        try {
            ameiseT.map = el ? JSON.parse(el.textContent) : {};
        } catch (e) {
            ameiseT.map = {};
        }
    }
    return ameiseT.map[text] || text;
}

// Sperre beim Schließen (Services/ArchiveGuard). Lehnt FreeScout das Schließen
// ab, weil ein Kundenvorschlag noch nicht archiviert ist, steht in der Antwort
// ameise_guard. FreeScout zeigt die Meldung selbst an; dieser Dialog bietet
// zusätzlich das Archivieren oder eine begründete Ausnahme an und schickt die
// ursprüngliche Anfrage danach erneut.
(function ($) {
    if (!$) {
        return;
    }

    var pending = null;

    function csrfToken() {
        return $('meta[name="csrf-token"]').attr('content');
    }

    function currentConversationId() {
        return typeof getGlobalAttr === 'function' ? parseInt(getGlobalAttr('conversation_id'), 10) || null : null;
    }

    $(document).ajaxComplete(function (event, xhr, settings) {
        var response = xhr && xhr.responseJSON;
        if (!response || !response.ameise_guard || settings.ameiseGuardRetry) {
            return;
        }
        var conversations = response.ameise_guard.conversations || [];
        if (!conversations.length || !$('#ameise-guard-modal').length) {
            return;
        }
        show(conversations, settings);
    });

    function show(conversations, settings) {
        var modal = $('#ameise-guard-modal');
        pending = { conversations: conversations, settings: settings };

        var single = conversations.length === 1;
        modal.find('.ameise-guard-single').toggle(single);
        modal.find('.ameise-guard-multiple').toggle(!single);

        var list = modal.find('.ameise-guard-list').empty();
        var current = currentConversationId();
        conversations.forEach(function (conversation) {
            if (single && conversation.id === current) {
                return;
            }
            list.append($('<li>').append($('<a>', {
                href: conversation.url,
                target: '_blank',
                text: '#' + conversation.number + (conversation.subject ? ' – ' + conversation.subject : '')
            })));
        });

        // Archivieren geht nur auf der Seite der Konversation selbst.
        modal.find('.ameise-guard-archive').toggle(single && conversations[0].id === current);
        modal.find('.ameise-guard-override, .ameise-guard-confirm, .ameise-guard-error').hide();
        modal.find('.ameise-guard-show-override').show();
        modal.find('#ameise-guard-reason').val('');
        modal.find('button').prop('disabled', false);
        modal.modal('show');
    }

    $(document).on('click', '#ameise-guard-modal .ameise-guard-archive', function () {
        $('#ameise-guard-modal').modal('hide');
        var suggestion = $('#ameise-suggestion');
        if (suggestion.length) {
            // Kundenvorschlag in der Seitenleiste: aufklappen, hinscrollen, hervorheben.
            suggestion.closest('.panel-collapse').collapse('show');
            $('html, body').animate({ scrollTop: Math.max(suggestion.offset().top - 120, 0) }, 200);
            suggestion.addClass('ameise-guard-highlight');
            setTimeout(function () { suggestion.removeClass('ameise-guard-highlight'); }, 2000);
        } else if ($('#ameise-modal').length) {
            $('#ameise-modal').modal('show');
        }
    });

    $(document).on('click', '#ameise-guard-modal .ameise-guard-show-override', function () {
        var modal = $('#ameise-guard-modal');
        $(this).hide();
        modal.find('.ameise-guard-override, .ameise-guard-confirm').show();
        modal.find('#ameise-guard-reason').focus();
    });

    $(document).on('click', '#ameise-guard-modal .ameise-guard-confirm', function () {
        var modal = $('#ameise-guard-modal');
        var error = modal.find('.ameise-guard-error').hide();
        var reason = $.trim(modal.find('#ameise-guard-reason').val());
        if (!pending) {
            return;
        }
        if (reason.length < 3) {
            error.text(ameiseT('Bitte eine Begründung angeben.')).show();
            return;
        }

        var buttons = modal.find('button').prop('disabled', true);
        $.ajax({
            url: '/ameise/ajax',
            type: 'POST',
            data: {
                action: 'archive_guard_override',
                conversation_ids: pending.conversations.map(function (c) { return c.id; }),
                reason: reason,
                _token: csrfToken()
            },
            success: function (response) {
                if (!response || !response.status) {
                    buttons.prop('disabled', false);
                    error.text((response && response.message) || ameiseT('Die Ausnahme konnte nicht gespeichert werden.')).show();
                    return;
                }
                modal.modal('hide');
                retry();
            },
            error: function () {
                buttons.prop('disabled', false);
                error.text(ameiseT('Die Ausnahme konnte nicht gespeichert werden.')).show();
            }
        });
    });

    // Die ursprüngliche Anfrage von FreeScout noch einmal, mit ihren eigenen
    // Rückrufen — die leiten nach dem Schließen weiter wie sonst auch.
    function retry() {
        var settings = pending.settings;
        pending = null;
        try {
            $.ajax($.extend({}, settings, { ameiseGuardRetry: true }));
        } catch (e) {
            window.location.reload();
        }
    }
})(window.jQuery);
