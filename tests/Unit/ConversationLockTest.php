<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Modules\AmeiseModule\Services\ConversationLock;

class ConversationLockTest extends TestCase
{
    public function testRunsCallbackAndReturnsItsResult(): void
    {
        $this->assertSame('ok', ConversationLock::run(42, function () {
            return 'ok';
        }));
    }

    public function testReleasesLockEvenOnException(): void
    {
        try {
            ConversationLock::run(42, function () {
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
        }

        $this->assertSame('again', ConversationLock::run(42, function () {
            return 'again';
        }, 0));
    }

    public function testSkipsWhileAnotherProcessHoldsTheLockAndRunsAfterwards(): void
    {
        $file = \storage_path('app/ameise-locks/conversation_42.lock');
        ConversationLock::run(42, function () {
            return null;
        });

        $holder = proc_open(
            [PHP_BINARY, '-r', '$h = fopen($argv[1], "c"); flock($h, LOCK_EX); echo "locked\n"; usleep(1500000);', $file],
            [1 => ['pipe', 'w']],
            $pipes
        );
        $this->assertSame("locked\n", fgets($pipes[1]));

        $ran = false;
        $result = ConversationLock::run(42, function () use (&$ran) {
            $ran = true;
        }, 0);
        $this->assertFalse($result);
        $this->assertFalse($ran);

        $this->assertSame('after', ConversationLock::run(42, function () {
            return 'after';
        }, 5), 'läuft, sobald die Sperre frei ist');
        proc_close($holder);
    }

    public function testOtherConversationsAreNotBlocked(): void
    {
        $outer = ConversationLock::run(1, function () {
            return ConversationLock::run(2, function () {
                return 'inner';
            }, 0);
        });

        $this->assertSame('inner', $outer);
    }
}
