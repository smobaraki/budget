<?php

namespace App\Support;

class Money
{
    /**
     * Format an amount in cents like the front-end helper, in the given
     * language (the current one by default) and currency (the app's by
     * default): `1 234,56 €` in French, `€1,234.56` in English, `1234,56 €`
     * or `12.345,67 €` in Spanish, `1 234,56 kr` in Norwegian with NOK.
     */
    public static function format(int $cents, ?string $locale = null, ?string $currency = null): string
    {
        $locale ??= app()->getLocale();
        $currency = strtoupper($currency ?? (string) config('app.currency', 'EUR'));
        $absolute = abs($cents);
        $whole = intdiv($absolute, 100);
        $decimals = str_pad((string) ($absolute % 100), 2, '0', STR_PAD_LEFT);
        // Norwegian writes negative amounts with a true minus sign, like Intl.
        $sign = $cents < 0 ? ($locale === 'nb' ? "\u{2212}" : '-') : '';

        $number = match ($locale) {
            'en' => number_format($whole, 0, '', ',').'.'.$decimals,
            // Spanish groups thousands only from five digits on.
            'es' => number_format($whole, 0, '', $whole >= 10_000 ? '.' : '').','.$decimals,
            'nb' => number_format($whole, 0, '', "\u{a0}").','.$decimals,
            default => number_format($whole, 0, '', "\u{202f}").','.$decimals,
        };

        if ($locale === 'en') {
            return $sign.($currency === 'EUR' ? '€' : $currency."\u{a0}").$number;
        }

        $symbol = match (true) {
            $currency === 'EUR' => '€',
            $currency === 'NOK' && $locale === 'nb' => 'kr',
            default => $currency,
        };

        return $sign.$number."\u{a0}".$symbol;
    }
}
