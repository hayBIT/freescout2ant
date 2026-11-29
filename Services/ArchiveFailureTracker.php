<?php

namespace Modules\AmeiseModule\Services;

use Carbon\Carbon;
use Modules\AmeiseModule\Entities\CrmArchiveFailure;

/**
 * Merkt sich fehlgeschlagene Archivierungen und steuert die Wiederholung.
 *
 * Der Cron versucht einen gescheiterten Thread nicht mehr alle fünf Minuten,
 * sondern mit wachsendem Abstand (5, 10, 20 … Minuten, höchstens ein Tag) und
 * gibt nach MAX_ATTEMPTS Versuchen auf. Ein kurzer Ausfall der Ameise wird so
 * überbrückt, ein dauerhaft abgelehnter Eintrag erzeugt keine Endlosschleife.
 * Aufgegebene Threads lassen sich in den Einstellungen erneut anstoßen.
 *
 * Fehlt eine gültige Verbindung (Token), zählt das nicht als Versuch: Nach dem
 * erneuten Verbinden soll nichts aufgegeben sein.
 *
 * Wie der ArchiveEntryRecorder darf der Tracker die Archivierung nie
 * beeinträchtigen — fehlt etwa die Tabelle, wird nur geloggt.
 */
class ArchiveFailureTracker
{
    public const MAX_ATTEMPTS = 10;

    private const BASE_DELAY_MINUTES = 5;
    private const MAX_DELAY_MINUTES = 1440;
    private const MAX_ERROR_LENGTH = 1000;

    /**
     * Darf der Thread für diese Zuordnung jetzt (erneut) archiviert werden?
     */
    public function isDue($threadId, $crmArchiveId): bool
    {
        try {
            $failure = $this->find($threadId, $crmArchiveId);
        } catch (\Exception $e) {
            return true;
        }

        if (!$failure) {
            return true;
        }
        if ($failure->given_up) {
            return false;
        }

        return !$failure->next_attempt_at || $failure->next_attempt_at->lte(Carbon::now());
    }

    public function record($conversationId, $threadId, $crmArchiveId, $userId, $error, bool $countsAsAttempt = true)
    {
        try {
            $failure = $this->find($threadId, $crmArchiveId) ?: new CrmArchiveFailure([
                'conversation_id' => $conversationId,
                'thread_id' => $threadId,
                'crm_archive_id' => $crmArchiveId,
                'attempts' => 0,
            ]);

            $now = Carbon::now();
            if ($countsAsAttempt) {
                $failure->attempts = (int) $failure->attempts + 1;
            }
            $failure->user_id = $userId;
            $failure->last_error = mb_substr((string) ($error ?: __('Unbekannter Fehler')), 0, self::MAX_ERROR_LENGTH);
            $failure->last_failed_at = $now;
            $failure->given_up = $failure->attempts >= self::MAX_ATTEMPTS;
            $failure->next_attempt_at = $failure->given_up
                ? null
                : $now->copy()->addMinutes($this->delayMinutes(max(1, (int) $failure->attempts)));
            $failure->save();
        } catch (\Exception $e) {
            \Helper::log('conversation_archive', 'Fehlversuch konnte nicht gespeichert werden: ' . $e->getMessage());
        }
    }

    public function clear($threadId, $crmArchiveId)
    {
        try {
            $this->query($threadId, $crmArchiveId)->delete();
        } catch (\Exception $e) {
            // Tabelle fehlt: nichts zu bereinigen.
        }
    }

    /**
     * Setzt einen oder alle Fehlversuche zurück; der Cron greift die Threads
     * im nächsten Lauf wieder auf.
     *
     * @return int Anzahl zurückgesetzter Einträge
     */
    public function retry($failureId = null): int
    {
        $query = CrmArchiveFailure::query();
        if ($failureId !== null) {
            $query->where('id', (int) $failureId);
        }

        return $query->update([
            'attempts' => 0,
            'given_up' => false,
            'next_attempt_at' => null,
        ]);
    }

    private function delayMinutes(int $attempts): int
    {
        return (int) min(self::MAX_DELAY_MINUTES, self::BASE_DELAY_MINUTES * (2 ** ($attempts - 1)));
    }

    private function find($threadId, $crmArchiveId)
    {
        return $this->query($threadId, $crmArchiveId)->first();
    }

    private function query($threadId, $crmArchiveId)
    {
        $query = CrmArchiveFailure::where('thread_id', $threadId);

        return $crmArchiveId === null
            ? $query->whereNull('crm_archive_id')
            : $query->where('crm_archive_id', $crmArchiveId);
    }
}
