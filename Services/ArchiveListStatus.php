<?php

namespace Modules\AmeiseModule\Services;

use App\Thread;
use Modules\AmeiseModule\Entities\CrmArchive;
use Modules\AmeiseModule\Entities\CrmArchiveFailure;
use Modules\AmeiseModule\Entities\CrmArchiveThread;

/**
 * Archivstatus je Konversation für die Konversationsliste.
 *
 * Liest ausschließlich lokal und für alle Zeilen einer Seite auf einmal
 * (preload), damit die Liste nicht je Zeile eine Abfrage auslöst.
 *
 *  - null       keine Zuordnung zur Ameise — kein Symbol
 *  - complete   alle archivierbaren Threads sind für jede Zuordnung archiviert
 *  - pending    einzelne Threads fehlen noch (Cron, erneuter Versuch)
 *  - failed     mindestens ein Thread wurde nach allen Versuchen aufgegeben
 */
class ArchiveListStatus
{
    public const COMPLETE = 'complete';
    public const PENDING = 'pending';
    public const FAILED = 'failed';

    /** @var array<int, string|null> */
    private static $statuses = [];

    /**
     * Ermittelt den Status für alle übergebenen Konversationen.
     *
     * @param iterable $conversations
     */
    public static function preload($conversations): void
    {
        $byId = [];
        foreach ($conversations as $conversation) {
            if ($conversation && !empty($conversation->id)) {
                $byId[(int) $conversation->id] = $conversation;
            }
        }
        if (empty($byId)) {
            return;
        }

        try {
            $statuses = self::compute($byId);
        } catch (\Exception $e) {
            // Fehlt eine Tabelle, zeigt die Liste einfach keine Symbole.
            $statuses = array_fill_keys(array_keys($byId), null);
        }

        self::$statuses = $statuses + self::$statuses;
    }

    /**
     * @return string|null
     */
    public static function get($conversation)
    {
        $id = (int) ($conversation->id ?? 0);
        if (!$id) {
            return null;
        }
        if (!array_key_exists($id, self::$statuses)) {
            self::preload([$conversation]);
        }

        return self::$statuses[$id] ?? null;
    }

    public static function reset(): void
    {
        self::$statuses = [];
    }

    private static function compute(array $conversations): array
    {
        $ids = array_keys($conversations);
        $statuses = array_fill_keys($ids, null);

        $archiveIds = [];
        foreach (CrmArchive::whereIn('conversation_id', $ids)->get(['id', 'conversation_id']) as $archive) {
            $archiveIds[(int) $archive->conversation_id][] = (int) $archive->id;
        }
        if (empty($archiveIds)) {
            return $statuses;
        }
        $archived = array_keys($archiveIds);

        $done = [];
        foreach (CrmArchiveThread::whereIn('conversation_id', $archived)->get(['crm_archive_id', 'thread_id']) as $row) {
            $done[(int) $row->crm_archive_id . ':' . (int) $row->thread_id] = true;
        }

        $failed = [];
        try {
            $failed = array_flip(array_map('intval', CrmArchiveFailure::whereIn('conversation_id', $archived)
                ->where('given_up', true)
                ->pluck('conversation_id')
                ->all()));
        } catch (\Exception $e) {
            // Tabelle der Fehlversuche fehlt: nur "vollständig" oder "offen".
        }

        $threads = Thread::whereIn('conversation_id', $archived)
            ->where('type', '!=', Thread::TYPE_LINEITEM)
            ->orderBy('id')
            ->get(['id', 'conversation_id', 'type', 'state', 'from']);
        // Erster Thread je Konversation, wie ihn die Archivierung bestimmt
        // (alle Typen) — eine Abfrage für die ganze Seite statt einer je Notiz.
        $firstThreadIds = Thread::whereIn('conversation_id', $archived)
            ->groupBy('conversation_id')
            ->selectRaw('conversation_id, min(id) as first_id')
            ->pluck('first_id', 'conversation_id')
            ->all();

        $exclusion = new SenderExclusion();
        $missing = [];
        foreach ($threads as $thread) {
            $conversationId = (int) $thread->conversation_id;
            $conversation = $conversations[$conversationId];
            if (!ConversationArchiver::isArchivableThread($conversation, $thread, $firstThreadIds[$conversationId] ?? 0)) {
                continue;
            }
            if ($exclusion->isConfigured() && $exclusion->getExcludedSender($conversation, $thread) !== null) {
                continue;
            }
            foreach ($archiveIds[$conversationId] as $archiveId) {
                if (!isset($done[$archiveId . ':' . (int) $thread->id])) {
                    $missing[$conversationId] = true;
                }
            }
        }

        foreach ($archived as $conversationId) {
            if (isset($failed[$conversationId])) {
                $statuses[$conversationId] = self::FAILED;
            } elseif (isset($missing[$conversationId])) {
                $statuses[$conversationId] = self::PENDING;
            } else {
                $statuses[$conversationId] = self::COMPLETE;
            }
        }

        return $statuses;
    }
}
