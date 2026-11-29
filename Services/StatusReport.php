<?php

namespace Modules\AmeiseModule\Services;

use App\Conversation;
use App\User;
use Carbon\Carbon;
use Modules\AmeiseModule\Console\Commands\ArchiveThreads;
use Modules\AmeiseModule\Entities\CrmArchiveEntry;
use Modules\AmeiseModule\Entities\CrmArchiveFailure;

/**
 * Daten für die Statusübersicht unter Einstellungen → Ameise.
 *
 * Liest ausschließlich lokal (Token-Dateien, Optionen, eigene Tabellen) und
 * ruft keine API auf — die Seite bleibt damit auch bei gestörter Ameise
 * schnell. Fehlt eine Tabelle, weil die Migration noch nicht gelaufen ist,
 * bleibt der jeweilige Abschnitt leer, statt die Einstellungen zu sperren.
 */
class StatusReport
{
    /** Ab diesem Alter gilt der letzte Cron-Lauf als überfällig. */
    private const CRON_STALE_MINUTES = 15;

    private const FAILURE_LIST_LIMIT = 50;

    public function build(): array
    {
        return [
            'connections' => $this->connections(),
            'cron' => $this->cron(),
            'entries' => $this->entryStates(),
            'failures' => $this->failures(),
        ];
    }

    private function connections(): array
    {
        $rows = [];
        foreach (glob(storage_path('user_*_ant.txt')) ?: [] as $file) {
            if (!preg_match('/user_(\d+)_ant\.txt$/', $file, $matches)) {
                continue;
            }
            $tokens = json_decode((string) @file_get_contents($file), true);
            $scope = is_array($tokens) ? (string) ($tokens['scope'] ?? '') : '';
            $user = User::find((int) $matches[1]);

            $rows[] = [
                'user' => $user ? trim($user->getFullName()) . ' (' . $user->email . ')' : '#' . $matches[1],
                'valid' => is_array($tokens) && !empty($tokens['access_token']),
                'refresh_token' => is_array($tokens) && !empty($tokens['refresh_token']),
                'scope' => $scope,
                'archive_scope' => strpos($scope, 'customer-archives') !== false,
                'updated_at' => Carbon::createFromTimestamp((int) @filemtime($file)),
            ];
        }

        return $rows;
    }

    private function cron(): array
    {
        $raw = \App\Option::get(ArchiveThreads::OPTION_LAST_RUN);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || empty($data['at'])) {
            return ['at' => null, 'stale' => true];
        }

        $at = Carbon::parse($data['at']);

        return [
            'at' => $at,
            'stale' => $at->lt(Carbon::now()->subMinutes(self::CRON_STALE_MINUTES)),
            'dispatched' => (int) ($data['dispatched'] ?? 0),
            'waiting' => (int) ($data['waiting'] ?? 0),
        ];
    }

    private function entryStates(): ?array
    {
        try {
            return CrmArchiveEntry::selectRaw('sync_state, count(*) as total')
                ->groupBy('sync_state')
                ->pluck('total', 'sync_state')
                ->map(function ($total) {
                    return (int) $total;
                })
                ->toArray();
        } catch (\Exception $e) {
            return null;
        }
    }

    private function failures(): ?array
    {
        try {
            $retrying = CrmArchiveFailure::where('given_up', false)->count();
            $givenUp = CrmArchiveFailure::where('given_up', true)->count();
            $list = CrmArchiveFailure::orderBy('given_up', 'desc')
                ->orderBy('last_failed_at', 'desc')
                ->limit(self::FAILURE_LIST_LIMIT)
                ->get();
        } catch (\Exception $e) {
            return null;
        }

        $conversations = Conversation::whereIn('id', $list->pluck('conversation_id')->unique())
            ->get()
            ->keyBy('id');

        return [
            'retrying' => $retrying,
            'given_up' => $givenUp,
            'max_attempts' => ArchiveFailureTracker::MAX_ATTEMPTS,
            'list' => $list->map(function (CrmArchiveFailure $failure) use ($conversations) {
                $conversation = $conversations->get($failure->conversation_id);

                return [
                    'id' => $failure->id,
                    'conversation_number' => $conversation ? $conversation->number : null,
                    'conversation_subject' => $conversation ? $conversation->subject : null,
                    'conversation_url' => $conversation ? $conversation->url() : null,
                    'thread_id' => $failure->thread_id,
                    'attempts' => $failure->attempts,
                    'last_error' => $failure->last_error,
                    'last_failed_at' => $failure->last_failed_at,
                    'next_attempt_at' => $failure->next_attempt_at,
                    'given_up' => $failure->given_up,
                ];
            })->all(),
        ];
    }
}
