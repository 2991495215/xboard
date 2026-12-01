<?php

namespace App\Support;

use App\Models\Setting;
use Illuminate\Http\Request;

final class PricingCurrency
{
    public const BASE = 'USD';
    public const SETTING = 'storefront_pricing_currency';
    public const SYMBOLS = ['USD' => '$', 'CNY' => '¥'];

    public static function storefront(bool $lock = false): string
    {
        $query = Setting::where('name', self::SETTING);
        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail()->value;
    }

    public static function forQuote(Request $request): string
    {
        if (!$request->boolean('pricing_quote')) {
            return self::BASE;
        }
        if (!$request->attributes->has(self::SETTING)) {
            $request->attributes->set(self::SETTING, self::storefront());
        }
        return $request->attributes->get(self::SETTING);
    }

    public static function convert(int $cents, string $from, string $to): int
    {
        if (!isset(self::SYMBOLS[$from], self::SYMBOLS[$to])) {
            throw new \InvalidArgumentException('Unsupported currency');
        }
        if ($from === $to) {
            return $cents;
        }
        // Fixed site rate: USD 0.88 = CNY 5.88, rounded to the nearest cent.
        [$n, $d] = $from === 'USD' ? [147, 22] : [22, 147];
        return ($cents < 0 ? -1 : 1) * intdiv(abs($cents) * $n + intdiv($d, 2), $d);
    }
}
