<?php

namespace Tests\Unit\Migration;

use App\Modules\Migration\Services\LegacyValueParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LegacyValueParserTest extends TestCase
{
    #[DataProvider('moneyExamples')]
    public function test_parse_money(?string $raw, float $expected): void
    {
        $this->assertSame($expected, LegacyValueParser::parseMoney($raw));
    }

    public static function moneyExamples(): array
    {
        return [
            'dollar with spacing' => ['$                         930.00', 930.0],
            'aed with decimals' => ['AED                      44.00', 44.0],
            'sar with thousands separator' => ['SAR      210,936.00', 210936.0],
            'plain number' => ['174840', 174840.0],
            'blank' => ['', 0.0],
            'null' => [null, 0.0],
        ];
    }

    #[DataProvider('qtyExamples')]
    public function test_parse_qty_and_unit(?string $raw, float $expectedQty, ?string $expectedUnit): void
    {
        $result = LegacyValueParser::parseQtyAndUnit($raw);

        $this->assertSame($expectedQty, $result['qty']);
        $this->assertSame($expectedUnit, $result['unit']);
    }

    public static function qtyExamples(): array
    {
        return [
            'no space before unit' => ['1700BAG', 1700.0, 'BAG'],
            'space before unit' => ['600 BAG', 600.0, 'BAG'],
            'mt unit' => ['125 MT', 125.0, 'MT'],
            'thousands separator, no unit' => ['5,000', 5000.0, null],
            'blank' => ['', 0.0, null],
        ];
    }

    public function test_parse_int_tolerates_blanks(): void
    {
        $this->assertSame(0, LegacyValueParser::parseInt(null));
        $this->assertSame(0, LegacyValueParser::parseInt(''));
        $this->assertSame(4, LegacyValueParser::parseInt('4'));
    }

    public function test_parse_date_handles_legacy_formats(): void
    {
        $this->assertSame('2023-09-26', LegacyValueParser::parseDate('26-Sep-23')->toDateString());
        $this->assertSame('2026-11-02', LegacyValueParser::parseDate('2-Nov-26')->toDateString());
        $this->assertNull(LegacyValueParser::parseDate(''));
        $this->assertNull(LegacyValueParser::parseDate('not a date'));
    }
}
