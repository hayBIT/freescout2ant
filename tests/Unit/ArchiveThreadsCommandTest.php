<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use App\Thread;
use Illuminate\Support\Facades\DB;
use Modules\AmeiseModule\Console\Commands\ArchiveThreads;
use Modules\AmeiseModule\Jobs\ArchiveThreadsJob;
use Modules\AmeiseModule\Services\ArchiveFailureTracker;

/**
 * Welche Threads die Nacharchivierung einreiht.
 */
class ArchiveThreadsCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();

        DB::table('users')->insert(['id' => 7]);
        DB::table('conversations')->insert([
            ['id' => 1, 'type' => \App\Conversation::TYPE_EMAIL],
            ['id' => 2, 'type' => \App\Conversation::TYPE_PHONE],
            ['id' => 3, 'type' => \App\Conversation::TYPE_EMAIL],
        ]);
        $threads = [
            // id, Konversation, Typ, Status
            [1, 1, Thread::TYPE_CUSTOMER, Thread::STATE_PUBLISHED], // archiviert
            [2, 1, Thread::TYPE_MESSAGE, Thread::STATE_PUBLISHED],  // neu → einreihen
            [3, 1, Thread::TYPE_LINEITEM, Thread::STATE_PUBLISHED], // Statuswechsel
            [4, 1, Thread::TYPE_NOTE, Thread::STATE_PUBLISHED],     // Notiz in E-Mail
            [5, 1, Thread::TYPE_MESSAGE, Thread::STATE_DRAFT],      // Entwurf
            [6, 2, Thread::TYPE_NOTE, Thread::STATE_PUBLISHED],     // erste Notiz Telefon → einreihen
            [7, 2, Thread::TYPE_NOTE, Thread::STATE_PUBLISHED],     // archiviert
            [8, 2, Thread::TYPE_LINEITEM, Thread::STATE_PUBLISHED], // Statuswechsel
            [9, 3, Thread::TYPE_CUSTOMER, Thread::STATE_PUBLISHED], // Konversation nie archiviert
        ];
        foreach ($threads as [$id, $conversationId, $type, $state]) {
            DB::table('threads')->insert(['id' => $id, 'conversation_id' => $conversationId, 'type' => $type, 'state' => $state]);
        }
        DB::table('crm_archives')->insert([
            ['id' => 1, 'conversation_id' => 1, 'crm_user_id' => '5000000001', 'crm_user' => '{}', 'archived_by' => 7],
            ['id' => 2, 'conversation_id' => 2, 'crm_user_id' => '5000000002', 'crm_user' => '{}', 'archived_by' => 7],
        ]);
        DB::table('crm_archive_threads')->insert([
            ['crm_archive_id' => 1, 'thread_id' => 1, 'conversation_id' => 1],
            ['crm_archive_id' => 2, 'thread_id' => 7, 'conversation_id' => 2],
        ]);
    }

    private function runCommand(): array
    {
        ArchiveThreadsJob::$dispatched = [];
        $command = new ArchiveThreads();
        $command->setLaravel(\app());
        $command->handle();

        return array_column(ArchiveThreadsJob::$dispatched, 'thread');
    }

    public function testDispatchesOnlyArchivableUnarchivedThreads(): void
    {
        $this->assertSame([2, 6], $this->runCommand());
    }

    public function testSkipsThreadsWaitingAfterFailureAndReportsRun(): void
    {
        (new ArchiveFailureTracker())->record(1, 2, 1, 7, 'HTTP 500');

        $this->assertSame([6], $this->runCommand());

        $lastRun = json_decode(\App\Option::get(ArchiveThreads::OPTION_LAST_RUN), true);
        $this->assertSame(1, $lastRun['dispatched']);
        $this->assertSame(1, $lastRun['waiting']);
    }

    public function testSkipsExcludedSenders(): void
    {
        DB::table('threads')->where('id', 2)->update(['from' => 'newsletter@example.com']);
        \App\Option::set('ameise_excluded_senders', 'newsletter@example.com');

        $this->assertSame([6], $this->runCommand());
    }
}
