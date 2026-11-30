<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use App\Conversation;
use App\Thread;
use Illuminate\Support\Facades\DB;
use Modules\AmeiseModule\Services\ArchiveFailureTracker;
use Modules\AmeiseModule\Services\ArchiveListStatus as Status;

class ArchiveListStatusTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        Status::reset();
    }

    private function conversation(int $id, int $type = Conversation::TYPE_EMAIL, array $threads = [], array $archives = [], array $archivedThreads = [])
    {
        DB::table('conversations')->insert(['id' => $id, 'type' => $type, 'customer_email' => 'kunde' . $id . '@example.org']);
        foreach ($threads as [$threadId, $threadType]) {
            DB::table('threads')->insert(['id' => $threadId, 'conversation_id' => $id, 'type' => $threadType, 'state' => Thread::STATE_PUBLISHED]);
        }
        foreach ($archives as $archiveId) {
            DB::table('crm_archives')->insert(['id' => $archiveId, 'conversation_id' => $id, 'crm_user_id' => '500000000' . $archiveId, 'crm_user' => '{}', 'archived_by' => 7]);
        }
        foreach ($archivedThreads as [$archiveId, $threadId]) {
            DB::table('crm_archive_threads')->insert(['crm_archive_id' => $archiveId, 'thread_id' => $threadId, 'conversation_id' => $id]);
        }

        return Conversation::find($id);
    }

    public function testWithoutArchiveThereIsNoStatus(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [[1, Thread::TYPE_CUSTOMER]]);

        $this->assertNull(Status::get($conversation));
    }

    public function testCompleteIgnoresLineItemsAndEmailNotes(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [
            [1, Thread::TYPE_CUSTOMER], [2, Thread::TYPE_LINEITEM], [3, Thread::TYPE_NOTE], [4, Thread::TYPE_MESSAGE],
        ], [1], [[1, 1], [1, 4]]);

        $this->assertSame(Status::COMPLETE, Status::get($conversation));
    }

    public function testPendingWhenANewReplyIsNotArchivedYet(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [[1, Thread::TYPE_CUSTOMER], [2, Thread::TYPE_MESSAGE]], [1], [[1, 1]]);

        $this->assertSame(Status::PENDING, Status::get($conversation));
    }

    public function testPendingWhenOnlyOneOfTwoCustomersHasTheThread(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [[1, Thread::TYPE_CUSTOMER]], [1, 2], [[1, 1]]);

        $this->assertSame(Status::PENDING, Status::get($conversation));
    }

    public function testFirstNoteOfPhoneConversationCountsLaterNotesDoNot(): void
    {
        $missingFirst = $this->conversation(1, Conversation::TYPE_PHONE, [[1, Thread::TYPE_NOTE], [2, Thread::TYPE_NOTE]], [1], [[1, 2]]);
        $complete = $this->conversation(2, Conversation::TYPE_PHONE, [[3, Thread::TYPE_NOTE], [4, Thread::TYPE_NOTE]], [2], [[2, 3]]);

        $this->assertSame(Status::PENDING, Status::get($missingFirst));
        $this->assertSame(Status::COMPLETE, Status::get($complete));
    }

    public function testExcludedSendersDoNotKeepItPending(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [[1, Thread::TYPE_CUSTOMER], [2, Thread::TYPE_CUSTOMER]], [1], [[1, 1]]);
        DB::table('threads')->where('id', 2)->update(['from' => 'newsletter@example.com']);
        \App\Option::set('ameise_excluded_senders', 'newsletter@example.com');

        $this->assertSame(Status::COMPLETE, Status::get($conversation));
    }

    public function testFailedWhenAThreadWasGivenUp(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [[1, Thread::TYPE_CUSTOMER], [2, Thread::TYPE_MESSAGE]], [1], [[1, 1]]);
        $tracker = new ArchiveFailureTracker();
        for ($i = 0; $i < ArchiveFailureTracker::MAX_ATTEMPTS; $i++) {
            $tracker->record(1, 2, 1, 7, 'HTTP 400');
        }

        $this->assertSame(Status::FAILED, Status::get($conversation));
    }

    public function testWholePageNeedsAFixedNumberOfQueries(): void
    {
        $conversations = [];
        for ($i = 1; $i <= 20; $i++) {
            $conversations[] = $this->conversation($i, Conversation::TYPE_PHONE, [[$i * 10, Thread::TYPE_NOTE], [$i * 10 + 1, Thread::TYPE_MESSAGE]], [$i], [[$i, $i * 10]]);
        }
        $connection = $this->db->getConnection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        Status::preload($conversations);
        foreach ($conversations as $conversation) {
            $this->assertSame(Status::PENDING, Status::get($conversation));
        }

        $this->assertLessThanOrEqual(5, count($connection->getQueryLog()), 'unabhängig von der Zahl der Zeilen');
    }

    public function testMissingTablesShowNoStatus(): void
    {
        $conversation = $this->conversation(1, Conversation::TYPE_EMAIL, [[1, Thread::TYPE_CUSTOMER]], [1], [[1, 1]]);
        $this->db->schema()->drop('crm_archive_threads');

        $this->assertNull(Status::get($conversation));
    }
}
