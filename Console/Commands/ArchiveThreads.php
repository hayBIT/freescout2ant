<?php

namespace Modules\AmeiseModule\Console\Commands;

use App\Thread;
use App\User;
use Illuminate\Console\Command;
use Modules\AmeiseModule\Entities\CrmArchive;
use Modules\AmeiseModule\Entities\CrmArchiveThread;
use Modules\AmeiseModule\Jobs\ArchiveThreadsJob;
use Modules\AmeiseModule\Services\ArchiveFailureTracker;
use Modules\AmeiseModule\Services\SenderExclusion;

class ArchiveThreads extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'ameise:archive-threads';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Archiviere neue Threads ins CRM für alle Nutzer, die die Konversation archiviert haben';

    /**
     * Create a new command instance.
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     */
    /** Zeitpunkt und Ergebnis des letzten Laufs, für die Statusübersicht. */
    public const OPTION_LAST_RUN = 'ameise_cron_last_run';

    public function handle()
    {
        $startedAt = now();
        $dispatched = 0;
        $waiting = 0;

        // IDs aller archivierten Konversationen
        $conversationIds = CrmArchiveThread::distinct()->pluck('conversation_id')->toArray();
        // IDs aller Threads, die bereits archiviert wurden
        $threadIds = CrmArchiveThread::distinct()->pluck('thread_id')->toArray();

        $threads = Thread::select('threads.*')
            ->where('state', Thread::STATE_PUBLISHED)
            ->whereNotIn('threads.id', $threadIds)
            ->whereIn('threads.conversation_id', $conversationIds)
            ->with(['conversation', 'attachments'])
            ->get();

        $senderExclusion = new SenderExclusion();
        $failures = new ArchiveFailureTracker();

        foreach ($threads as $thread) {
            // Ausgeschlossene Absender gar nicht erst einreihen, sonst würde
            // der Cron alle fünf Minuten vergeblich Jobs erzeugen.
            if ($senderExclusion->isConfigured() && $thread->conversation) {
                $excludedSender = $senderExclusion->getExcludedSender($thread->conversation, $thread);
                if ($excludedSender !== null) {
                    $senderExclusion->notify($thread->conversation, $excludedSender);
                    continue;
                }
            }

            // Nach einem Fehlschlag wartet der Thread auf seinen nächsten
            // Versuch: keinen Job einreihen, der ohnehin nichts täte.
            if (!$this->hasDueArchive($thread, $failures)) {
                $waiting++;
                continue;
            }

            $archives = CrmArchive::where('conversation_id', $thread->conversation_id)
                ->groupBy('archived_by')
                ->pluck('archived_by')
                ->toArray();

            $users = User::whereIn('id', $archives)->get();

            foreach ($users as $user) {
                // Dispatch des Jobs
                ArchiveThreadsJob::dispatch($thread->conversation, $thread, $user);
                $dispatched++;
            }
        }

        try {
            \App\Option::set(self::OPTION_LAST_RUN, json_encode([
                'at' => $startedAt->toDateTimeString(),
                'dispatched' => $dispatched,
                'waiting' => $waiting,
            ]));
        } catch (\Exception $e) {
            // Die Statusanzeige ist verzichtbar, der Lauf nicht.
        }
    }

    /**
     * Gibt es für den Thread eine Zuordnung, für die er noch nicht archiviert
     * ist und deren Wartezeit nach einem Fehlschlag abgelaufen ist?
     */
    private function hasDueArchive($thread, ArchiveFailureTracker $failures): bool
    {
        $archiveIds = CrmArchive::where('conversation_id', $thread->conversation_id)->pluck('id');
        foreach ($archiveIds as $archiveId) {
            $done = CrmArchiveThread::where('crm_archive_id', $archiveId)
                ->where('thread_id', $thread->id)
                ->exists();
            if (!$done && $failures->isDue($thread->id, $archiveId)) {
                return true;
            }
        }

        return false;
    }
}
