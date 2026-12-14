<?php

declare(strict_types=1);

namespace App\Tests\Shared\Domain;

use App\Shared\Domain\ValueObjects\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    public function testArithmeticIsExact(): void
    {
        $sum = Money::fromString('0.1')->add(Money::fromString('0.2'));

        self::assertSame('0.3000', $sum->amount());
        self::assertTrue($sum->equals(Money::fromString('0.3')));
    }

    public function testNormalizesToFourDecimals(): void
    {
        self::assertSame('10.5000', Money::fromString('10.5')->amount());
        self::assertSame('-3.0000', Money::fromString('-3')->amount());
        self::assertSame('0.0000', Money::zero()->amount());
    }

    public function testComparisons(): void
    {
        $ten = Money::fromString('10');

        self::assertTrue($ten->isGreaterThan(Money::fromString('9.9999')));
        self::assertTrue($ten->isLessThan(Money::fromString('10.0001')));
        self::assertTrue($ten->isPositive());
        self::assertTrue($ten->negate()->isNegative());
        self::assertTrue(Money::fromString('0.00')->isZero());
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidInput(string $amount): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::fromString($amount);
    }

    /**
     * @return iterable<array{string}>
     */
    public static function invalidAmounts(): iterable
    {
        yield 'empty' => [''];
        yield 'text' => ['abc'];
        yield 'exponent' => ['1.0E-5'];
        yield 'too precise' => ['1.00001'];
        yield 'comma' => ['1,5'];
    }
}
