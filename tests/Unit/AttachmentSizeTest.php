<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use AmeiseTests\Support\TestEnvironment;
use Modules\AmeiseModule\Services\ConversationArchiver;
use Modules\AmeiseModule\Services\CrmApiClient;

class AttachmentSizeTest extends TestCase
{
    private const MB = 1048576;

    public function testParsesMemoryLimit(): void
    {
        $this->assertSame(128 * self::MB, ConversationArchiver::phpMemoryLimit('128M'));
        $this->assertSame(2 * 1024 * self::MB, ConversationArchiver::phpMemoryLimit('2G'));
        $this->assertSame(512 * 1024, ConversationArchiver::phpMemoryLimit('512k'));
        $this->assertSame(1000, ConversationArchiver::phpMemoryLimit('1000'));
        $this->assertSame(0, ConversationArchiver::phpMemoryLimit('-1'));
        $this->assertSame(0, ConversationArchiver::phpMemoryLimit('viel'));
    }

    public function testNoConfiguredLimitByDefault(): void
    {
        $this->assertSame(0, ConversationArchiver::maxAttachmentBytes());
        $this->assertNull(ConversationArchiver::attachmentSizeProblem('a.pdf', 500 * self::MB, 0));
    }

    public function testConfiguredLimit(): void
    {
        TestEnvironment::$config['ameisemodule.ameise_max_attachment_mb'] = '10';

        $this->assertNull(ConversationArchiver::attachmentSizeProblem('a.pdf', 10 * self::MB, 0));
        $this->assertStringContainsString(
            'überschreitet die eingestellte Grenze von 10,0 MB',
            ConversationArchiver::attachmentSizeProblem('a.pdf', 10 * self::MB + 1, 0)
        );
    }

    public function testMemoryGuardNeedsRoomForThreeCopies(): void
    {
        // 128 MB Limit, 8 MB belegt → 120 MB frei → 40 MB passen, 41 MB nicht.
        $this->assertNull(ConversationArchiver::attachmentSizeProblem('a.pdf', 40 * self::MB, 128 * self::MB, 8 * self::MB));
        $this->assertStringContainsString(
            'memory_limit',
            ConversationArchiver::attachmentSizeProblem('a.pdf', 41 * self::MB, 128 * self::MB, 8 * self::MB)
        );
    }

    public function testOversizedAttachmentIsSkippedOthersAreArchivedAndReasonIsReported(): void
    {
        $this->migrate();
        TestEnvironment::$config['ameisemodule.ameise_max_attachment_mb'] = '1';
        mkdir(\storage_path('app/attachment/1'), 0777, true);
        file_put_contents(\storage_path('app/attachment/1/klein.txt'), 'inhalt');
        file_put_contents(\storage_path('app/attachment/1/gross.zip'), str_repeat('x', 2 * self::MB));

        $api = new class extends CrmApiClient {
            public $sent = [];

            public function __construct()
            {
            }

            public function archiveConversation($data)
            {
                $this->sent[] = $data['subject'];

                return true;
            }

            public function getLastArchiveEntryId()
            {
                return null;
            }
        };
        $thread = (object) [
            'id' => 5,
            'conversation_id' => 1,
            'created_at' => '2026-11-30 10:00:00',
            'conversation' => (object) ['id' => 1],
            'attachments' => collect([
                ['id' => 1, 'file_dir' => '1/', 'file_name' => 'gross.zip'],
                ['id' => 2, 'file_dir' => '1/', 'file_name' => 'klein.txt'],
            ]),
        ];
        $archiver = new ConversationArchiver($api);

        $result = $archiver->archiveConversationWithAttachments(
            $thread,
            ['x-dio-metadaten' => [], 'X-Dio-Zuordnungen' => [['Typ' => 'kunde', 'Id' => '5000000001']]],
            (object) ['id' => 7, 'timezone' => 'Europe/Berlin']
        );

        $this->assertFalse($result);
        $this->assertSame(['klein.txt'], $api->sent);
        $this->assertCount(1, $archiver->getAttachmentErrors());
        $this->assertStringContainsString('gross.zip (2,0 MB)', $archiver->getAttachmentErrors()[0]);
    }
}
