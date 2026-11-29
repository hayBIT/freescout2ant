@php
    try {
        $ameiseStatus = (new \Modules\AmeiseModule\Services\StatusReport())->build();
    } catch (\Exception $e) {
        \Helper::log('ameise_status', 'Statusübersicht konnte nicht erstellt werden: ' . $e->getMessage());
        $ameiseStatus = null;
    }
    $ameiseStateLabels = [
        'ok' => __('zugeordnet'),
        'pending' => __('ausstehend'),
        'unmapped' => __('nicht zugeordnet'),
        'conflict' => __('Konflikt'),
        'missing' => __('in der Ameise nicht gefunden'),
    ];
@endphp

<div class="ameise-status margin-top">
    <h3 class="subheader">{{ __('Status') }}</h3>

    @if (!$ameiseStatus)
        <p class="text-danger">{{ __('Die Statusübersicht konnte nicht erstellt werden. Details stehen im Log.') }}</p>
    @else
        {{-- Cron --}}
        <h4>{{ __('Nacharchivierung (Cron)') }}</h4>
        @if (!$ameiseStatus['cron']['at'])
            <p class="text-warning">
                {{ __('Noch kein Lauf erfasst. Läuft der FreeScout-Cron (php artisan schedule:run)?') }}
            </p>
        @else
            <p class="{{ $ameiseStatus['cron']['stale'] ? 'text-warning' : '' }}">
                {{ __('Letzter Lauf: :at', ['at' => $ameiseStatus['cron']['at']->format('d.m.Y H:i')]) }}
                ({{ __(':dispatched eingereiht, :waiting warten auf erneuten Versuch', [
                    'dispatched' => $ameiseStatus['cron']['dispatched'],
                    'waiting' => $ameiseStatus['cron']['waiting'],
                ]) }})
                @if ($ameiseStatus['cron']['stale'])
                    — {{ __('überfällig, bitte den FreeScout-Cron prüfen.') }}
                @endif
            </p>
        @endif

        {{-- Verbindungen --}}
        <h4>{{ __('Verbundene Benutzer') }}</h4>
        @if (empty($ameiseStatus['connections']))
            <p>{{ __('Kein Benutzer ist mit der Ameise verbunden.') }}</p>
        @else
            <div class="table-responsive">
                <table class="table table-condensed">
                    <thead>
                        <tr>
                            <th>{{ __('Benutzer') }}</th>
                            <th>{{ __('Token') }}</th>
                            <th>{{ __('Archive-API') }}</th>
                            <th>{{ __('Zuletzt erneuert') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ameiseStatus['connections'] as $connection)
                            <tr>
                                <td>{{ $connection['user'] }}</td>
                                <td>
                                    @if (!$connection['valid'])
                                        <span class="text-danger">{{ __('ungültig') }}</span>
                                    @elseif (!$connection['refresh_token'])
                                        <span class="text-warning">{{ __('ohne Refresh-Token') }}</span>
                                    @else
                                        <span class="text-success">{{ __('gültig') }}</span>
                                    @endif
                                </td>
                                <td title="{{ $connection['scope'] }}">
                                    {{ $connection['archive_scope'] ? __('Scope vorhanden') : __('kein Scope') }}
                                </td>
                                <td>{{ $connection['updated_at']->format('d.m.Y H:i') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        {{-- Archiveinträge --}}
        @if (!empty($ameiseStatus['entries']))
            <h4>{{ __('Archiveinträge') }}</h4>
            <p>
                @foreach ($ameiseStatus['entries'] as $state => $total)
                    {{ $ameiseStateLabels[$state] ?? $state }}: <strong>{{ $total }}</strong>@if (!$loop->last) · @endif
                @endforeach
            </p>
        @endif

        {{-- Fehlgeschlagene Archivierungen --}}
        <h4>{{ __('Fehlgeschlagene Archivierungen') }}</h4>
        @if ($ameiseStatus['failures'] === null)
            <p class="text-muted">{{ __('Noch nicht verfügbar — die Datenbankmigration des Moduls steht aus.') }}</p>
        @elseif (empty($ameiseStatus['failures']['list']))
            <p>{{ __('Keine.') }}</p>
        @else
            <p>
                {{ __(':retrying werden erneut versucht, :given_up aufgegeben (nach :max Versuchen).', [
                    'retrying' => $ameiseStatus['failures']['retrying'],
                    'given_up' => $ameiseStatus['failures']['given_up'],
                    'max' => $ameiseStatus['failures']['max_attempts'],
                ]) }}
            </p>
            <form method="POST" action="{{ route('ameise.failures.retry') }}" class="margin-bottom">
                {{ csrf_field() }}
                <button type="submit" class="btn btn-default btn-sm">{{ __('Alle jetzt erneut versuchen') }}</button>
            </form>
            <div class="table-responsive">
                <table class="table table-condensed">
                    <thead>
                        <tr>
                            <th>{{ __('Konversation') }}</th>
                            <th>{{ __('Versuche') }}</th>
                            <th>{{ __('Letzter Fehler') }}</th>
                            <th>{{ __('Nächster Versuch') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($ameiseStatus['failures']['list'] as $failure)
                            <tr>
                                <td>
                                    @if ($failure['conversation_url'])
                                        <a href="{{ $failure['conversation_url'] }}">#{{ $failure['conversation_number'] }}</a>
                                        {{ \Illuminate\Support\Str::limit((string) $failure['conversation_subject'], 60) }}
                                    @else
                                        {{ __('gelöscht') }}
                                    @endif
                                </td>
                                <td>{{ $failure['attempts'] }}</td>
                                <td style="max-width: 420px; word-break: break-word;">
                                    {{ \Illuminate\Support\Str::limit((string) $failure['last_error'], 300) }}
                                    @if ($failure['last_failed_at'])
                                        <br><small class="text-muted">{{ $failure['last_failed_at']->format('d.m.Y H:i') }}</small>
                                    @endif
                                </td>
                                <td>
                                    @if ($failure['given_up'])
                                        <span class="text-danger">{{ __('aufgegeben') }}</span>
                                    @elseif ($failure['next_attempt_at'])
                                        {{ $failure['next_attempt_at']->format('d.m.Y H:i') }}
                                    @else
                                        {{ __('nächster Cron-Lauf') }}
                                    @endif
                                </td>
                                <td>
                                    <form method="POST" action="{{ route('ameise.failures.retry') }}">
                                        {{ csrf_field() }}
                                        <input type="hidden" name="failure_id" value="{{ $failure['id'] }}">
                                        <button type="submit" class="btn btn-link btn-xs">{{ __('Erneut versuchen') }}</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
