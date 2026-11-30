<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Modules\AmeiseModule\Entities\CrmArchiveEntry;
use Modules\AmeiseModule\Services\ArchiveEntryResolver;

/**
 * Die Zuordnungsregel über das Tripel aus Datum, Betreff und Typ. Eine falsche
 * Zuordnung führte später zu einem PATCH auf den falschen Eintrag.
 */
class ArchiveEntryResolverTest extends TestCase
{
    private function item(array $overrides = []): array
    {
        return array_merge([
            'id' => 'uuid-1',
            'type' => 'email',
            'subject' => 'Ihre Anfrage',
            'date' => '2026-08-31T10:15:00+02:00',
        ], $overrides);
    }

    public function testMatchesSameTypeSubjectAndInstant(): void
    {
        $candidates = ArchiveEntryResolver::candidates([$this->item()], 'email', 'Ihre Anfrage', '2026-08-31 10:15:00+02:00');

        $this->assertCount(1, $candidates);
    }

    public function testComparesInstantsAcrossTimezones(): void
    {
        $candidates = ArchiveEntryResolver::candidates([$this->item()], 'email', 'Ihre Anfrage', '2026-08-31T08:15:00Z');

        $this->assertCount(1, $candidates);
    }

    public function testToleratesTwoSecondsButNotMore(): void
    {
        $items = [$this->item(['date' => '2026-08-31T10:15:02+02:00'])];
        $this->assertCount(1, ArchiveEntryResolver::candidates($items, 'email', 'Ihre Anfrage', '2026-08-31T10:15:00+02:00'));

        $items = [$this->item(['date' => '2026-08-31T10:15:03+02:00'])];
        $this->assertCount(0, ArchiveEntryResolver::candidates($items, 'email', 'Ihre Anfrage', '2026-08-31T10:15:00+02:00'));
    }

    public function testRejectsOtherTypeOrSubject(): void
    {
        $this->assertCount(0, ArchiveEntryResolver::candidates([$this->item(['type' => 'document'])], 'email', 'Ihre Anfrage', '2026-08-31T10:15:00+02:00'));
        $this->assertCount(0, ArchiveEntryResolver::candidates([$this->item(['subject' => 'Andere'])], 'email', 'Ihre Anfrage', '2026-08-31T10:15:00+02:00'));
    }

    public function testSkipsEntriesClaimedByAnotherRecord(): void
    {
        $candidates = ArchiveEntryResolver::candidates([$this->item()], 'email', 'Ihre Anfrage', '2026-08-31T10:15:00+02:00', ['uuid-1']);

        $this->assertCount(0, $candidates);
    }

    public function testComparesSubjectOnTruncatedLength(): void
    {
        $long = str_repeat('a', 200);
        $items = [$this->item(['subject' => mb_substr($long, 0, 128)])];

        $this->assertCount(1, ArchiveEntryResolver::candidates($items, 'email', $long, '2026-08-31T10:15:00+02:00'));
    }

    public function testReturnsAllEqualCandidatesSoTheCallerCanRefuse(): void
    {
        $items = [$this->item(), $this->item(['id' => 'uuid-2'])];

        $this->assertCount(2, ArchiveEntryResolver::candidates($items, 'email', 'Ihre Anfrage', '2026-08-31T10:15:00+02:00'));
    }

    public function testImageAttachmentsAlsoMatchTheirPdfName(): void
    {
        $this->assertSame(['scan.JPG', 'scan.pdf'], ArchiveEntryResolver::subjectAlternatives('scan.JPG', CrmArchiveEntry::KIND_ATTACHMENT));
        $this->assertSame(['vertrag.docx'], ArchiveEntryResolver::subjectAlternatives('vertrag.docx', CrmArchiveEntry::KIND_ATTACHMENT));
        $this->assertSame(['bild.png'], ArchiveEntryResolver::subjectAlternatives('bild.png', CrmArchiveEntry::KIND_THREAD));
    }
}
