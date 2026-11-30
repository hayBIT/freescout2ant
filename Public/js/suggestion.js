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

// Kundenvorschlag in der Seitenleiste (partials/suggestion). crm.js ruft
// init() auf, sobald die Seitenleiste geladen ist.
window.ameiseSuggestion = (function () {
    var REASONS = {
        email: function () { return ameiseT('E-Mail-Adresse'); },
        number: function () { return ameiseT('Kundennummer im Text'); }
    };

    function csrfToken() {
        return $('meta[name="csrf-token"]').attr('content');
    }

    function baseUrl() {
        return $('#ameise_base_url').val() || 'https://ameise.app/';
    }

    function init() {
        var box = $('#ameise-suggestion');
        // Nur einmal je Kasten: crm.js und der Beobachter unten rufen beide.
        if (!box.length || box.data('ameise-init')) {
            return;
        }
        box.data('ameise-init', true);
        var conversationId = box.data('conversation');

        $.ajax({
            url: '/ameise/ajax',
            type: 'POST',
            data: { action: 'crm_suggest', conversation_id: conversationId, _token: csrfToken() },
            success: function (data) {
                if (data.hidden) {
                    box.closest('.conv-sidebar-block').remove();
                    return;
                }
                if (data.error === 'Redirect') {
                    status(box, ameiseT('Die Verbindung zur Ameise muss erneuert werden.'), 'text-danger');
                    box.append($('<div>', { 'class': 'ameise-suggestion-actions' }).append(
                        $('<a>', { 'class': 'btn btn-default btn-sm', href: data.url, target: '_blank', text: ameiseT('Neu verbinden') })
                    ));
                    return;
                }
                render(box, conversationId, data.crmUsers || []);
            },
            error: function () {
                status(box, ameiseT('Der Vorschlag konnte nicht geladen werden.'), 'text-danger');
            }
        });
    }

    function status(box, text, cssClass) {
        box.empty().append($('<div>', { 'class': 'ameise-suggestion-status ' + (cssClass || 'text-help'), text: text }));
    }

    function customerLink(user) {
        return $('<a>', {
            'class': 'ameise-suggestion-name',
            href: baseUrl() + 'maklerportal/?show=kunde&kunde=' + encodeURIComponent(user.id),
            target: '_blank',
            text: user.text
        });
    }

    function details(user) {
        var wrap = $('<div>');
        var address = [user.address, [user.zip, user.city].filter(Boolean).join(' ')].filter(Boolean).join(', ');
        if (address) {
            wrap.append($('<div>', { 'class': 'ameise-suggestion-meta', text: address }));
        }
        var reasons = $('<div>', { 'class': 'ameise-suggestion-reasons' });
        (user.reasons || []).forEach(function (reason) {
            if (REASONS[reason]) {
                reasons.append($('<span>', { 'class': 'ameise-suggestion-reason', text: REASONS[reason]() }));
            }
        });
        return wrap.append(reasons);
    }

    function render(box, conversationId, users) {
        box.empty();
        $('.ameise-suggestion-count').text(users.length > 1 ? '(' + users.length + ' ' + ameiseT('Treffer') + ')' : '');

        if (!users.length) {
            status(box, ameiseT('Kein passender Kunde in der Ameise gefunden.'));
            box.append($('<div>', { 'class': 'ameise-suggestion-actions' }).append(
                $('<button>', { type: 'button', 'class': 'btn btn-default btn-sm', text: ameiseT('Kunde suchen …') })
                    .on('click', function () { openDialog(null); })
            ));
            return;
        }

        var selected = users.length === 1 ? users[0] : null;

        if (users.length === 1) {
            box.append($('<div>', { 'class': 'ameise-suggestion-customer' }).append(customerLink(users[0]), details(users[0])));
        } else {
            users.forEach(function (user, index) {
                var radio = $('<input>', { type: 'radio', name: 'ameise-suggestion-choice', value: index });
                radio.on('change', function () {
                    selected = user;
                    archiveBtn.prop('disabled', false);
                });
                // Name als Text, nicht als Link: ein Klick darauf wählt aus.
                box.append($('<label>', { 'class': 'ameise-suggestion-choice' }).append(
                    radio,
                    $('<span>').append($('<span>', { 'class': 'ameise-suggestion-name', text: user.text }), details(user))
                ));
            });
        }

        var archiveBtn = $('<button>', { type: 'button', 'class': 'btn btn-primary btn-sm', text: ameiseT('Archivieren') })
            .prop('disabled', !selected)
            .on('click', function () {
                if (selected) {
                    archive(box, conversationId, selected, archiveBtn);
                }
            });
        var dialogBtn = $('<button>', { type: 'button', 'class': 'btn btn-default btn-sm', text: ameiseT('Verträge wählen …') })
            .on('click', function () { openDialog(selected); });

        box.append($('<div>', { 'class': 'ameise-suggestion-message' }));
        box.append($('<div>', { 'class': 'ameise-suggestion-actions' }).append(archiveBtn, dialogBtn));
    }

    // Öffnet den bisherigen Dialog, auf Wunsch mit bereits gewähltem Kunden.
    function openDialog(user) {
        window.ameiseModalPreselect = user ? { id: user.id, text: user.text } : null;
        $('#ameise-modal').modal('show');
    }

    function archive(box, conversationId, user, button) {
        var buttons = box.find('button, input').prop('disabled', true);
        var idleLabel = button.text();
        button.empty()
            .append($('<span>', { 'class': 'ameise-spinner', 'aria-hidden': 'true' }))
            .append(document.createTextNode(ameiseT('Archivierung läuft …')));
        box.find('.ameise-suggestion-message').empty();

        // Dieselbe Anfrage wie der Dialog ohne gewählte Verträge und Sparten.
        $.ajax({
            url: '/ameise/ajax',
            type: 'POST',
            data: {
                action: 'crm_conversation_archive',
                conversation_id: conversationId,
                customer_id: user.id,
                crm_user_data: JSON.stringify({ id: user.id, text: user.text }),
                contracts: '[]',
                divisions_data: '[]',
                _token: csrfToken()
            },
            success: function (response) {
                if (response.error === 'Redirect') {
                    window.open(response.url, '_blank');
                }
                var alerts = [];
                if (response.status) {
                    alerts.push(['alert-success', ameiseT('In der Ameise archiviert.')]);
                }
                if (response.message) {
                    alerts.push(['alert-danger', response.message]);
                }
                if (response.notice) {
                    alerts.push(['alert-warning', response.notice]);
                }
                showResult(box, alerts, function () {
                    buttons.prop('disabled', false);
                    button.text(idleLabel);
                });
            },
            error: function () {
                showResult(box, [['alert-danger', ameiseT('Die Archivierung in der Ameise ist fehlgeschlagen. Die Zuordnung wurde nicht gespeichert.')]], function () {
                    buttons.prop('disabled', false);
                    button.text(idleLabel);
                });
            }
        });
    }

    // Ist die Konversation jetzt zugeordnet (auch bei Teilerfolg), ersetzt die
    // gewohnte Liste „Ameise Archivierungen“ den Vorschlag. Sonst bleibt der
    // Vorschlag mit der Meldung stehen und kann erneut versucht werden.
    function showResult(box, alerts, restore) {
        $.get('/ameise/' + box.data('conversation') + '/get-contracts', function (html) {
            var block = box.closest('.conv-sidebar-block');
            if (html.trim() !== '' && html.indexOf('id="ameise-suggestion"') === -1) {
                block.html(html);
                var target = block.find('#contracts-list');
                alerts.slice().reverse().forEach(function (alert) {
                    target.prepend($('<div>', { 'class': 'alert ' + alert[0] + ' ameise-suggestion-alert', text: alert[1] }));
                });
                return;
            }
            restore();
            var message = box.find('.ameise-suggestion-message').empty();
            alerts.forEach(function (alert) {
                message.append($('<div>', { 'class': 'alert ' + alert[0] + ' ameise-suggestion-alert', text: alert[1] }));
            });
            if (alerts.length && alerts[0][0] === 'alert-warning') {
                // Nur ausgeschlossene Absender: hier gibt es nichts zu archivieren.
                box.find('.ameise-suggestion-actions').remove();
            }
        }).fail(function () {
            restore();
        });
    }

    // Startet von selbst, sobald die Seitenleiste den Kasten einfügt — auch
    // wenn ein älteres crm.js aus dem Browser-Cache init() nicht aufruft.
    if (window.MutationObserver) {
        $(function () {
            var target = document.getElementById('conv-layout-customer') || document.body;
            new MutationObserver(function () {
                if (document.getElementById('ameise-suggestion')) {
                    init();
                }
            }).observe(target, { childList: true, subtree: true });
        });
    }

    return { init: init };
})();
