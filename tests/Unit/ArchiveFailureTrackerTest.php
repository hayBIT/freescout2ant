<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Carbon\Carbon;
use Modules\AmeiseModule\Entities\CrmArchiveFailure;
use Modules\AmeiseModule\Services\ArchiveFailureTracker;

class ArchiveFailureTrackerTest extends TestCase
{
    /** @var ArchiveFailureTracker */
    private $tracker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        $this->tracker = new ArchiveFailureTracker();
        Carbon::setTestNow('2026-11-29 12:00:00');
    }

    public function testThreadWithoutFailureIsDue(): void
    {
        $this->assertTrue($this->tracker->isDue(1, 5));
    }

    public function testBacksOffExponentiallyAndCapsAtOneDay(): void
    {
        $expected = [5, 10, 20, 40, 80, 160, 320, 640, 1280];
        foreach ($expected as $attempt => $minutes) {
            $this->tracker->record(10, 1, 5, 3, 'HTTP 400');
            $failure = CrmArchiveFailure::first();
            $this->assertSame($attempt + 1, $failure->attempts);
            $this->assertSame($minutes, (int) Carbon::now()->diffInMinutes($failure->next_attempt_at), 'Versuch ' . ($attempt + 1));
        }
    }

    public function testIsNotDueDuringWaitButAfterwards(): void
    {
        $this->tracker->record(10, 1, 5, 3, 'HTTP 500');

        $this->assertFalse($this->tracker->isDue(1, 5));
        Carbon::setTestNow('2026-11-29 12:05:00');
        $this->assertTrue($this->tracker->isDue(1, 5));
    }

    public function testGivesUpAfterMaxAttempts(): void
    {
        for ($i = 0; $i < ArchiveFailureTracker::MAX_ATTEMPTS; $i++) {
            $this->tracker->record(10, 1, 5, 3, 'HTTP 400');
        }
        $failure = CrmArchiveFailure::first();

        $this->assertTrue($failure->given_up);
        $this->assertNull($failure->next_attempt_at);
        Carbon::setTestNow('2030-01-01');
        $this->assertFalse($this->tracker->isDue(1, 5));
    }

    public function testConnectionErrorsDoNotCountAsAttempt(): void
    {
        $this->tracker->record(10, 1, 5, 3, 'HTTP 400');
        $this->tracker->record(10, 1, 5, 3, 'Token abgelaufen', false);

        $failure = CrmArchiveFailure::first();
        $this->assertSame(1, $failure->attempts);
        $this->assertSame('Token abgelaufen', $failure->last_error);
    }

    public function testFailuresAreKeptPerArchive(): void
    {
        $this->tracker->record(10, 1, 5, 3, 'x');

        $this->assertTrue($this->tracker->isDue(1, 6));
        $this->tracker->record(10, 2, null, 3, 'x');
        $this->assertFalse($this->tracker->isDue(2, null));
        $this->assertTrue($this->tracker->isDue(2, 7));
    }

    public function testTruncatesLongErrors(): void
    {
        $this->tracker->record(10, 1, 5, 3, str_repeat('a', 5000));

        $this->assertSame(1000, mb_strlen(CrmArchiveFailure::first()->last_error));
    }

    public function testRetryAndClear(): void
    {
        for ($i = 0; $i < ArchiveFailureTracker::MAX_ATTEMPTS; $i++) {
            $this->tracker->record(10, 1, 5, 3, 'x');
        }
        $this->tracker->record(11, 2, 5, 3, 'x');

        $this->assertSame(1, $this->tracker->retry(CrmArchiveFailure::where('thread_id', 1)->value('id')));
        $this->assertTrue($this->tracker->isDue(1, 5));
        $this->assertSame(2, $this->tracker->retry());

        $this->tracker->clear(1, 5);
        $this->assertSame(0, CrmArchiveFailure::where('thread_id', 1)->count());
    }

    public function testMissingTableNeverBreaksArchiving(): void
    {
        $this->db->schema()->drop('crm_archive_failures');

        $this->assertTrue($this->tracker->isDue(1, 5));
        $this->tracker->record(1, 1, 1, 1, 'x');
        $this->tracker->clear(1, 1);
        $this->assertNotEmpty(\Helper::$logs);
    }
}
