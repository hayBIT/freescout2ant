<?php

namespace Modules\AmeiseModule\Services;

/**
 * Sperre je Konversation für alle Archivierungswege.
 *
 * Archiviert wird aus drei Richtungen: dem Hook beim Antworten/Weiterleiten,
 * dem manuellen Dialog und den Queue-Jobs des Crons. Hängt die Queue länger
 * als die fünf Minuten zwischen zwei Cron-Läufen, wird derselbe Thread erneut
 * eingereiht; parallele Worker oder ein gleichzeitiger Hook würden ihn dann
 * doppelt in die Ameise schreiben. Die Prüfung „schon archiviert?“ allein
 * reicht nicht, weil der Merker erst nach dem API-Aufruf entsteht.
 *
 * Gesperrt wird per flock() auf eine Datei — das funktioniert unabhängig vom
 * Cache-Treiber und wird vom Betriebssystem freigegeben, falls ein Prozess
 * abstürzt.
 */
class ConversationLock
{
    private const POLL_INTERVAL_MS = 200;

    /**
     * Führt $callback unter der Sperre aus. Ist die Sperre nach $waitSeconds
     * nicht frei, wird nichts ausgeführt und false geliefert; der Cron greift
     * den Thread dann im nächsten Lauf erneut auf, denn er gilt erst als
     * archiviert, wenn der Merker in crm_archive_threads steht.
     *
     * @return mixed Rückgabe von $callback, oder false ohne Sperre.
     */
    public static function run($conversationId, callable $callback, int $waitSeconds = 10)
    {
        $handle = self::acquire($conversationId, $waitSeconds);
        if ($handle === null) {
            config('ameisemodule.ameise_log_status') && \Helper::log(
                'conversation_archive',
                'Archivierung übersprungen, da die Konversation gerade von einem anderen Prozess archiviert wird (conversation_id: '
                    . $conversationId . ').'
            );

            return false;
        }

        try {
            return $callback();
        } finally {
            if (is_resource($handle)) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /**
     * @return resource|true|null Sperr-Handle; true, wenn ohne Sperre
     *                            gearbeitet wird; null, wenn sie belegt ist.
     */
    private static function acquire($conversationId, int $waitSeconds)
    {
        $dir = storage_path('app/ameise-locks');
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        $handle = @fopen($dir . '/conversation_' . (int) $conversationId . '.lock', 'c');
        if (!$handle) {
            // Ohne Sperrdatei lieber archivieren als gar nicht: das entspricht
            // dem Verhalten vor Einführung der Sperre.
            \Helper::log('conversation_archive', 'Sperrdatei konnte nicht angelegt werden: ' . $dir);

            return true;
        }

        $deadline = microtime(true) + max(0, $waitSeconds);
        do {
            if (flock($handle, LOCK_EX | LOCK_NB)) {
                return $handle;
            }
            usleep(self::POLL_INTERVAL_MS * 1000);
        } while (microtime(true) < $deadline);

        fclose($handle);

        return null;
    }
}
