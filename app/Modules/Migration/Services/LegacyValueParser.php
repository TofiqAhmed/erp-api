<?php

namespace App\Modules\Migration\Services;

use Illuminate\Support\Carbon;

class LegacyValueParser
{
    /**
     * Strip currency symbols/letters/commas from a formatted money string
     * like "$ 930.00", "AED 44.00", "SAR 210,936.00" and return the float.
     */
    public static function parseMoney(?string $raw): float
    {
        if ($raw === null || trim($raw) === '') {
            return 0.0;
        }

        $cleaned = preg_replace('/[^0-9.\-]/', '', $raw) ?? '';

        return $cleaned === '' ? 0.0 : (float) $cleaned;
    }

    /**
     * Split a quantity cell like "1700BAG", "600 BAG", "125 MT", "5,000" into
     * its numeric quantity and trailing unit text (if any).
     *
     * @return array{qty: float, unit: ?string}
     */
    public static function parseQtyAndUnit(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return ['qty' => 0.0, 'unit' => null];
        }

        $raw = trim($raw);

        if (! preg_match('/^([\d,]+(?:\.\d+)?)\s*([A-Za-z]*)/', $raw, $matches)) {
            return ['qty' => 0.0, 'unit' => null];
        }

        $qty = (float) str_replace(',', '', $matches[1]);
        $unit = trim($matches[2] ?? '') ?: null;

        return ['qty' => $qty, 'unit' => $unit];
    }

    /**
     * Parse an integer count cell, tolerating blanks/non-numeric junk.
     */
    public static function parseInt(?string $raw): int
    {
        if ($raw === null || trim($raw) === '') {
            return 0;
        }

        $cleaned = preg_replace('/[^0-9\-]/', '', $raw) ?? '';

        return $cleaned === '' ? 0 : (int) $cleaned;
    }

    /**
     * Best-effort date parse for the mixed "26-Sep-23" / "2-Nov-26" style
     * dates used throughout both legacy sheets.
     */
    public static function parseDate(?string $raw): ?Carbon
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($raw));
        } catch (\Throwable) {
            return null;
        }
    }
}
