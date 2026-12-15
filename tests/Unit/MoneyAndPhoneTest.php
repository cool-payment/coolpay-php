<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Util\Money;
use CoolPay\Util\Phone;
use PHPUnit\Framework\TestCase;

final class MoneyAndPhoneTest extends TestCase
{
    /**
     * @return array<string, array{int|float|string, int}>
     */
    public function rupiahValues(): array
    {
        return [
            'int' => [15000, 15000],
            'zero' => [0, 0],
            'float whole' => [15000.0, 15000],
            'float half rounds up' => [15000.5, 15001],
            'float below half rounds down' => [15000.49, 15000],
            'float 2.5' => [2.5, 3],
            'float 0.5' => [0.5, 1],
            'float error just under half' => [1.4999999999999998, 2],
            'float sum' => [0.1 + 0.2, 0],
            'string' => ['15000', 15000],
            'string with decimals' => ['15000.00', 15000],
            'string half' => ['15000.50', 15001],
            'string below half' => ['15000.4999', 15000],
            'string spaces' => [' 25000 ', 25000],
            'string leading dot' => ['.6', 1],
            'string trailing dot' => ['10.', 10],
            'string plus' => ['+100', 100],
            'string exponent' => ['1.5e4', 15000],
            'string leading zeros' => ['0007', 7],
            'negative zero string' => ['-0.00', 0],
            'negative zero float' => [-0.0, 0],
            'large' => [100000000, 100000000],
        ];
    }

    /**
     * @dataProvider rupiahValues
     *
     * @param int|float|string $value
     */
    public function testToRupiah($value, int $expected): void
    {
        $this->assertSame($expected, Money::toRupiah($value));
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function invalidRupiahValues(): array
    {
        return [
            'negative int' => [-1],
            'negative float' => [-0.5],
            'negative string' => ['-15000'],
            'formatted price' => ['Rp 15.000'],
            'comma decimal' => ['15000,50'],
            'empty' => [''],
            'text' => ['abc'],
            'hex' => ['0x1A'],
            'nan' => [NAN],
            'infinite' => [INF],
            'too large float' => [1e30],
            'too large string' => ['99999999999999999999'],
            'null' => [null],
            'bool' => [true],
            'array' => [[15000]],
        ];
    }

    /**
     * @dataProvider invalidRupiahValues
     *
     * @param mixed $value
     */
    public function testToRupiahRefusesInvalidValues($value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::toRupiah($value);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function validPhones(): array
    {
        return [
            'prefix 08' => ['081234567890', '081234567890'],
            'prefix 628' => ['6281234567890', '081234567890'],
            'prefix +628' => ['+6281234567890', '081234567890'],
            'spaces' => ['+62 812 3456 7890', '081234567890'],
            'dashes' => ['0812-3456-7890', '081234567890'],
            'mixed' => [' +62 812-3456-7890 ', '081234567890'],
            'shortest' => ['0812345678', '0812345678'],
            'longest' => ['0812345678901', '0812345678901'],
        ];
    }

    /**
     * @dataProvider validPhones
     */
    public function testPhoneNormalize(string $input, string $expected): void
    {
        $this->assertSame($expected, Phone::normalize($input));
    }

    /**
     * @return array<string, array{string|null}>
     */
    public function invalidPhones(): array
    {
        return [
            'null' => [null],
            'empty' => [''],
            'jakarta landline' => ['021 555 1234'],
            'landline with country code' => ['+62 21 5551234'],
            'too short' => ['081234567'],
            'too long' => ['08123456789012'],
            'letters' => ['0812-ABCD-7890'],
            'other country' => ['+60 12 345 6789'],
            'double plus' => ['++6281234567890'],
            'zero after 62' => ['+62081234567890'],
            'dots' => ['0812.3456.7890'],
            'parentheses' => ['(0812) 34567890'],
        ];
    }

    /**
     * @dataProvider invalidPhones
     */
    public function testPhoneNormalizeRefusesNonMobileNumbers(?string $input): void
    {
        $this->assertNull(Phone::normalize($input));
    }
}
