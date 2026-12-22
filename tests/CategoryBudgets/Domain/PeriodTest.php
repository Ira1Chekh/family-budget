<?php

declare(strict_types=1);

namespace App\Tests\CategoryBudgets\Domain;

use App\CategoryBudgets\Domain\ValueObjects\Period;
use PHPUnit\Framework\TestCase;

final class PeriodTest extends TestCase
{
    public function testEqualityByValue(): void
    {
        self::assertTrue((new Period(2026, 5))->equals(Period::fromString('2026-05')));
        self::assertFalse((new Period(2026, 5))->equals(new Period(2026, 6)));
    }

    public function testToStringIsZeroPadded(): void
    {
        self::assertSame('2026-05', (new Period(2026, 5))->toString());
    }

    public function testRejectsInvalidMonth(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Period(2026, 13);
    }
}
