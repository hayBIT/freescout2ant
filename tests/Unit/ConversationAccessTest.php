<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use AmeiseTests\Support\TestEnvironment;
use App\Conversation;
use Modules\AmeiseModule\Http\Controllers\Concerns\ChecksConversationAccess;

/**
 * Nur wer die Konversation in FreeScout sehen darf, kommt an sie heran.
 */
class ConversationAccessTest extends TestCase
{
    private $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrate();
        \Illuminate\Support\Facades\DB::table('conversations')->insert([
            ['id' => 1, 'mailbox_id' => 10],
            ['id' => 2, 'mailbox_id' => 20],
        ]);
        $this->subject = new class {
            use ChecksConversationAccess {
                findAccessibleConversation as public;
                mayAccessConversation as public;
            }
        };
    }

    private function actingAs(array $mailboxes, bool $policy = false): void
    {
        TestEnvironment::$user = new class ($mailboxes, $policy) {
            private $mailboxes;
            private $policy;

            public function __construct($mailboxes, $policy)
            {
                $this->mailboxes = $mailboxes;
                $this->policy = $policy;
            }

            public function can($ability, $conversation)
            {
                return $this->policy && $ability === 'view' && in_array((int) $conversation->mailbox_id, $this->mailboxes, true);
            }

            public function hasAccessToMailbox($mailboxId)
            {
                return in_array((int) $mailboxId, $this->mailboxes, true);
            }
        };
    }

    public function testAllowsOwnMailbox(): void
    {
        $this->actingAs([10], true);

        $this->assertSame(1, $this->subject->findAccessibleConversation(1)->id);
    }

    public function testDeniesForeignMailboxLikeMissingConversation(): void
    {
        $this->actingAs([10], true);

        $this->assertNull($this->subject->findAccessibleConversation(2));
        $this->assertNull($this->subject->findAccessibleConversation(999));
    }

    public function testFallsBackToMailboxAccess(): void
    {
        $this->actingAs([20], false);

        $this->assertNotNull($this->subject->findAccessibleConversation(2));
        $this->assertNull($this->subject->findAccessibleConversation(1));
    }

    public function testRejectsGuestsAndInvalidIds(): void
    {
        TestEnvironment::$user = null;
        $this->assertNull($this->subject->findAccessibleConversation(1));

        $this->actingAs([10], true);
        foreach ([null, '', '1 or 1=1', 'abc', []] as $id) {
            $this->assertNull($this->subject->findAccessibleConversation($id), var_export($id, true));
        }
        $this->assertFalse($this->subject->mayAccessConversation(null));
    }
}
