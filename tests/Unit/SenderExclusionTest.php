<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Modules\AmeiseModule\Services\SenderExclusion;

class SenderExclusionTest extends TestCase
{
    private function exclusion(string $setting): SenderExclusion
    {
        \App\Option::set('ameise_excluded_senders', $setting);

        return new SenderExclusion();
    }

    private function conversation($customerEmail = 'kunde@example.org')
    {
        return (object) ['customer_email' => $customerEmail];
    }

    private function thread($from)
    {
        return (object) ['from' => $from];
    }

    public function testNothingConfiguredExcludesNothing(): void
    {
        $exclusion = $this->exclusion('');

        $this->assertFalse($exclusion->isConfigured());
        $this->assertNull($exclusion->getExcludedSender($this->conversation(), $this->thread('a@b.de')));
    }

    public function testSplitsByNewlineCommaAndSemicolon(): void
    {
        $exclusion = $this->exclusion("A@x.de\r\nb@x.de, c@x.de;d@x.de\n\n a@x.de ");

        $this->assertSame(['a@x.de', 'b@x.de', 'c@x.de', 'd@x.de'], $exclusion->getPatterns());
    }

    public function testExactAddressIgnoresCaseAndDisplayName(): void
    {
        $exclusion = $this->exclusion('newsletter@example.com');

        $this->assertSame(
            'newsletter@example.com',
            $exclusion->getExcludedSender($this->conversation(null), $this->thread('Newsletter <NewsLetter@Example.com>'))
        );
    }

    public function testWildcards(): void
    {
        $exclusion = $this->exclusion('*@no-reply.example.com');

        $this->assertNotNull($exclusion->getExcludedSender($this->conversation(null), $this->thread('x@no-reply.example.com')));
        $this->assertNull($exclusion->getExcludedSender($this->conversation(null), $this->thread('x@example.com')));
    }

    public function testDomainWithAndWithoutAtSign(): void
    {
        foreach (['@example.com', 'example.com'] as $pattern) {
            $exclusion = $this->exclusion($pattern);
            $this->assertNotNull($exclusion->getExcludedSender($this->conversation(null), $this->thread('info@example.com')), $pattern);
            $this->assertNull($exclusion->getExcludedSender($this->conversation(null), $this->thread('info@notexample.com')), $pattern);
        }
    }

    public function testOwnReplyToExcludedCustomerIsExcludedToo(): void
    {
        $exclusion = $this->exclusion('kunde@example.org');

        $this->assertSame(
            'kunde@example.org',
            $exclusion->getExcludedSender($this->conversation('kunde@example.org'), $this->thread('agent@makler.de'))
        );
    }
}
