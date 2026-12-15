<?php

declare(strict_types=1);

namespace CoolPay\Tests\Unit;

use CoolPay\Util\CheckoutItems;
use PHPUnit\Framework\TestCase;

final class CheckoutItemsTest extends TestCase
{
    /**
     * @param list<array<string, mixed>> $items
     */
    private static function total(array $items): int
    {
        $total = 0;
        foreach ($items as $item) {
            $total += $item['qty'] * $item['price'];
        }

        return $total;
    }

    public function testLinesThatAddUpAreKept(): void
    {
        $lines = [
            ['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 180000],
            ['name' => 'Bolu pandan', 'qty' => 2, 'price' => 35000],
        ];

        $items = CheckoutItems::build($lines, 254500, 4500, 'Pesanan #123');

        $this->assertSame([
            ['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 180000],
            ['name' => 'Bolu pandan', 'qty' => 2, 'price' => 35000],
        ], $items);
        $this->assertSame(254500, self::total($items) + 4500);
    }

    public function testCouponMakesOneSummaryLine(): void
    {
        $lines = [['name' => 'Kue lapis legit', 'qty' => 1, 'price' => 180000]];

        $items = CheckoutItems::build($lines, 165000, 5000, 'Pesanan #123');

        $this->assertSame([['name' => 'Pesanan #123', 'qty' => 1, 'price' => 160000]], $items);
    }

    public function testTaxOrFeeMakesOneSummaryLine(): void
    {
        $lines = [['name' => 'Jasa desain', 'qty' => 1, 'price' => 100000]];

        $this->assertSame(
            [['name' => 'Invoice #77', 'qty' => 1, 'price' => 111000]],
            CheckoutItems::build($lines, 111000, 0, 'Invoice #77')
        );
    }

    public function testFractionalPriceMakesOneSummaryLine(): void
    {
        $lines = [['name' => 'Kopi', 'qty' => 3, 'price' => 3333.33]];

        $this->assertSame(
            [['name' => 'Pesanan #9', 'qty' => 1, 'price' => 10000]],
            CheckoutItems::build($lines, 10000, 0, 'Pesanan #9')
        );
    }

    public function testIntegralFloatsAndDigitStringsAreAccepted(): void
    {
        $lines = [
            ['name' => 'A', 'qty' => 2.0, 'price' => 15000.0],
            ['name' => 'B', 'qty' => '1', 'price' => '20000.00'],
        ];

        $this->assertSame([
            ['name' => 'A', 'qty' => 2, 'price' => 15000],
            ['name' => 'B', 'qty' => 1, 'price' => 20000],
        ], CheckoutItems::build($lines, 50000, 0, 'Pesanan'));
    }

    /**
     * @return array<string, array{array<mixed>}>
     */
    public function linesThatCannotBeSent(): array
    {
        return [
            'no lines' => [[]],
            'qty zero' => [[['name' => 'A', 'qty' => 0, 'price' => 50000]]],
            'qty too large' => [[['name' => 'A', 'qty' => 10001, 'price' => 0]]],
            'negative price' => [[['name' => 'A', 'qty' => 1, 'price' => 60000], ['name' => 'Diskon', 'qty' => 1, 'price' => -10000]]],
            'price too large' => [[['name' => 'A', 'qty' => 1, 'price' => 100000001]]],
            'fractional qty' => [[['name' => 'A', 'qty' => 0.5, 'price' => 100000]]],
            'price with decimals string' => [[['name' => 'A', 'qty' => 1, 'price' => '50000.50']]],
            'price not numeric' => [[['name' => 'A', 'qty' => 1, 'price' => 'Rp 50.000']]],
            'missing price' => [[['name' => 'A', 'qty' => 1]]],
            'missing name' => [[['qty' => 1, 'price' => 50000]]],
            'empty name' => [[['name' => "  \u{200B} ", 'qty' => 1, 'price' => 50000]]],
            'line not an array' => [['Kue lapis legit']],
        ];
    }

    /**
     * @dataProvider linesThatCannotBeSent
     *
     * @param array<mixed> $lines
     */
    public function testLinesThatCannotBeSentMakeOneSummaryLine(array $lines): void
    {
        $this->assertSame(
            [['name' => 'Pesanan #5', 'qty' => 1, 'price' => 50000]],
            CheckoutItems::build($lines, 50000, 0, 'Pesanan #5')
        );
    }

    public function testMoreThanOneHundredLinesMakeOneSummaryLine(): void
    {
        $lines = array_fill(0, 101, ['name' => 'Stiker', 'qty' => 1, 'price' => 1000]);

        $this->assertSame(
            [['name' => 'Pesanan #6', 'qty' => 1, 'price' => 101000]],
            CheckoutItems::build($lines, 101000, 0, 'Pesanan #6')
        );
    }

    public function testExactlyOneHundredLinesAreKept(): void
    {
        $lines = array_fill(0, 100, ['name' => 'Stiker', 'qty' => 1, 'price' => 1000]);

        $this->assertCount(100, CheckoutItems::build($lines, 100000, 0, 'Pesanan #6'));
    }

    public function testFreeItemWithZeroPriceIsKept(): void
    {
        $lines = [['name' => 'Kue', 'qty' => 1, 'price' => 50000], ['name' => 'Bonus stiker', 'qty' => 1, 'price' => 0]];

        $this->assertCount(2, CheckoutItems::build($lines, 50000, 0, 'Pesanan'));
    }

    public function testLongNamesAreCutTo120Characters(): void
    {
        $items = CheckoutItems::build([['name' => str_repeat('é', 150), 'qty' => 1, 'price' => 50000]], 50000, 0, 'Pesanan');

        $this->assertSame(str_repeat('é', 120), $items[0]['name']);
    }

    public function testEmojiCountAsTwoUtf16Units(): void
    {
        // 119 ASCII characters plus an emoji would be 121 UTF-16 units: the emoji is dropped.
        $name = str_repeat('a', 119) . '🍰';
        $items = CheckoutItems::build([['name' => $name, 'qty' => 1, 'price' => 50000]], 50000, 0, 'Pesanan');
        $this->assertSame(str_repeat('a', 119), $items[0]['name']);

        $name = str_repeat('a', 118) . '🍰';
        $items = CheckoutItems::build([['name' => $name, 'qty' => 1, 'price' => 50000]], 50000, 0, 'Pesanan');
        $this->assertSame($name, $items[0]['name']);
    }

    public function testNamesAreCleaned(): void
    {
        $lines = [
            ['name' => "  Kue\tlapis\n\nlegit\u{00A0} ", 'qty' => 1, 'price' => 20000],
            ['name' => "Bolu\u{200B} pan\u{00AD}dan\u{FEFF}", 'qty' => 1, 'price' => 20000],
            ['name' => "\u{202E}Teh manis\u{202C}\u{200F}", 'qty' => 1, 'price' => 10000],
        ];

        $items = CheckoutItems::build($lines, 50000, 0, 'Pesanan');

        $this->assertSame(['Kue lapis legit', 'Bolu pandan', 'Teh manis'], array_column($items, 'name'));
    }

    public function testInvalidUtf8IsReadAsLatin1(): void
    {
        $items = CheckoutItems::build([['name' => "Caf\xE9 latte", 'qty' => 1, 'price' => 50000]], 50000, 0, 'Pesanan');

        $this->assertSame('Café latte', $items[0]['name']);
        $this->assertNotFalse(json_encode($items));
    }

    public function testHttpsImageUrlIsKeptOthersDropped(): void
    {
        $lines = [
            ['name' => 'A', 'qty' => 1, 'price' => 10000, 'image_url' => 'https://tokoanda.id/img/lapis.jpg'],
            ['name' => 'B', 'qty' => 1, 'price' => 10000, 'image_url' => 'http://tokoanda.id/img/b.jpg'],
            ['name' => 'C', 'qty' => 1, 'price' => 10000, 'image_url' => 'https://user:pw@tokoanda.id/c.jpg'],
            ['name' => 'D', 'qty' => 1, 'price' => 10000, 'image_url' => 'https://tokoanda.id/' . str_repeat('d', 2048)],
            ['name' => 'E', 'qty' => 1, 'price' => 10000, 'image_url' => ''],
        ];

        $items = CheckoutItems::build($lines, 50000, 0, 'Pesanan');

        $this->assertSame('https://tokoanda.id/img/lapis.jpg', $items[0]['image_url']);
        for ($i = 1; $i < 5; $i++) {
            $this->assertArrayNotHasKey('image_url', $items[$i]);
        }
    }

    public function testFallbackNameIsCleanedToo(): void
    {
        $items = CheckoutItems::build([], 50000, 0, '  Pesanan   #' . str_repeat('9', 200));

        $this->assertSame(120, strlen($items[0]['name']));
        $this->assertStringStartsWith('Pesanan #999', $items[0]['name']);
    }

    public function testShippingOnlyOrderGivesAZeroPriceSummaryLine(): void
    {
        $this->assertSame(
            [['name' => 'Ongkir', 'qty' => 1, 'price' => 0]],
            CheckoutItems::build([], 15000, 15000, 'Ongkir')
        );
    }

    public function testShippingLargerThanAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CheckoutItems::build([], 10000, 15000, 'Pesanan');
    }

    public function testNegativeAmountIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CheckoutItems::build([], -1, 0, 'Pesanan');
    }

    public function testEmptyFallbackNameIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CheckoutItems::build([], 50000, 0, " \u{200B} ");
    }

    public function testResultAlwaysSatisfiesTheApiRule(): void
    {
        mt_srand(20261216);
        for ($run = 0; $run < 200; $run++) {
            $lines = [];
            $count = mt_rand(0, 120);
            for ($i = 0; $i < $count; $i++) {
                $lines[] = ['name' => 'Barang ' . $i, 'qty' => mt_rand(0, 3), 'price' => mt_rand(-1, 3) * 2500 + (mt_rand(0, 9) === 0 ? 0.5 : 0)];
            }
            $shipping = mt_rand(0, 2) * 5000;
            $amount = mt_rand(0, 1) === 0 ? $shipping + mt_rand(0, 400) * 1000 : 0;
            if ($amount === 0) {
                foreach ($lines as $line) {
                    $amount += (int) ($line['qty'] * $line['price']);
                }
                $amount = max($amount, 0) + $shipping;
            }

            $items = CheckoutItems::build($lines, $amount, $shipping, 'Pesanan #' . $run);

            $this->assertGreaterThanOrEqual(1, count($items));
            $this->assertLessThanOrEqual(100, count($items));
            $this->assertSame($amount, self::total($items) + $shipping, "run $run");
            foreach ($items as $item) {
                $this->assertIsInt($item['qty']);
                $this->assertIsInt($item['price']);
                $this->assertGreaterThanOrEqual(1, $item['qty']);
                $this->assertGreaterThanOrEqual(0, $item['price']);
            }
        }
    }
}
