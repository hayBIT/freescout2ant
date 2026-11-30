<?php

namespace AmeiseTests\Unit;

use AmeiseTests\Support\TestCase;
use Modules\AmeiseModule\Http\Controllers\AmeiseController;

/**
 * Kundennummern (10 Stellen, beginnend mit 5) werden in Betreff und Text
 * gesucht — auch in Signaturen und Link-Parametern.
 */
class CustomerNumberExtractionTest extends TestCase
{
    private function extract(string $text): array
    {
        $controller = (new \ReflectionClass(AmeiseController::class))->newInstanceWithoutConstructor();
        $method = new \ReflectionMethod(AmeiseController::class, 'extractCustomerNumbers');
        $method->setAccessible(true);

        return $method->invoke($controller, $text);
    }

    public function testFindsNumberInPlainText(): void
    {
        $this->assertSame(['5123456789'], $this->extract('Kundennummer 5123456789, bitte prüfen'));
    }

    public function testFindsNumberInLinkAttribute(): void
    {
        $this->assertSame(['5123456789'], $this->extract('<a href="https://portal.example/?kid=5123456789">Portal</a>'));
    }

    public function testFindsNumberInUrlEncodedText(): void
    {
        $this->assertSame(['5123456789'], $this->extract('ref%3D5123456789%26x'));
    }

    public function testIgnoresLongerOrOtherNumbers(): void
    {
        $this->assertSame([], $this->extract('IBAN DE12512345678901 Tel 0512345678 Vertrag 4123456789'));
    }

    public function testReturnsEachNumberOnce(): void
    {
        $this->assertSame(['5123456789', '5987654321'], $this->extract('5123456789 / 5987654321 / 5123456789'));
    }
}
