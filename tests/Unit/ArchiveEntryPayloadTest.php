<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Modules\AmeiseModule\Services\ArchiveEntryPayload;

/**
 * Read-Modify-Write: ein PATCH ohne Tags oder Zuordnungen würde sie in der
 * Ameise leeren.
 */
class ArchiveEntryPayloadTest extends TestCase
{
    private function entry(): array
    {
        return [
            'type' => 'email',
            'subject' => 'Betreff',
            'text' => 'Text',
            'tags' => ['kfz', 'schaden'],
            'contracts' => [['id' => 11], ['id' => '12']],
            'contractLines' => [['id' => 'KFZ']],
            'isPublic' => true,
            'isDeleted' => false,
            'requiresReview' => true,
            'date' => '2026-08-31T10:15:00+02:00',
        ];
    }

    public function testKeepsUnchangedStateComplete(): void
    {
        $payload = ArchiveEntryPayload::fromEntry($this->entry(), ['subject' => 'Neu']);

        $this->assertSame('Neu', $payload['subject']);
        $this->assertSame(['kfz', 'schaden'], $payload['tags']);
        $this->assertSame([11, 12], $payload['contracts']);
        $this->assertSame(['KFZ'], $payload['contractLines']);
        $this->assertTrue($payload['isPublic']);
        $this->assertFalse($payload['isDeleted']);
        $this->assertTrue($payload['requiresReview']);
        $this->assertFalse($payload['notifyBroker']);
    }

    public function testSendsContractIdsAsIntegersAndLinesAsStrings(): void
    {
        $payload = ArchiveEntryPayload::fromEntry($this->entry(), [
            'contracts' => ['21', 22],
            'contractLines' => [7],
        ]);

        $this->assertSame([21, 22], $payload['contracts']);
        $this->assertSame(['7'], $payload['contractLines']);
    }

    public function testClearedSelectionIsSentAsEmptyList(): void
    {
        $payload = ArchiveEntryPayload::fromEntry($this->entry(), ['contracts' => [], 'tags' => []]);

        $this->assertSame([], $payload['contracts']);
        $this->assertSame([], $payload['tags']);
    }

    public function testEmptySubjectBecomesNull(): void
    {
        $entry = $this->entry();
        $entry['subject'] = '   ';

        $this->assertNull(ArchiveEntryPayload::fromEntry($entry)['subject']);
    }

    public function testRequiredFlagsDefaultToFalse(): void
    {
        $payload = ArchiveEntryPayload::fromEntry(['type' => 'email']);

        $this->assertFalse($payload['isPublic']);
        $this->assertFalse($payload['isDeleted']);
        $this->assertSame([], $payload['tags']);
    }

    public function testStripsCharactersOutsideLatin1(): void
    {
        $entry = $this->entry();
        $entry['text'] = "Gruß\n\u{1F4F1} 0171 123\n\u{1F4CD} Musterstraße 1 \u{2013} „Büro“ \u{2764}\u{FE0F}";

        $payload = ArchiveEntryPayload::fromEntry($entry);

        $this->assertSame("Gruß\n 0171 123\n Musterstraße 1 - \"Büro\"", $payload['text']);
        $this->assertDoesNotMatchRegularExpression('/[^\x{0000}-\x{00FF}]/u', $payload['text']);
    }

    public function testTextOfOnlyEmojisBecomesNull(): void
    {
        $payload = ArchiveEntryPayload::fromEntry($this->entry(), ['text' => "\u{1F4F1} \u{1F4CD}"]);

        $this->assertNull($payload['text']);
    }
}
