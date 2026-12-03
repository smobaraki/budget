import { currency, intlLocale, locale } from '@/lib/i18n';

const money = new Intl.NumberFormat(intlLocale(), {
    style: 'currency',
    currency: currency(),
});

/**
 * Format an amount in cents in the member's language and the app currency:
 * `1 234,56 €`, `€1,234.56`, `1 234,56 kr`.
 */
export function formatMoney(cents: number): string {
    return money.format(cents / 100);
}

/**
 * A short amount formatter for chart axes (`1,2 k €`, `12k kr`), in the app
 * currency. Takes amounts in units, not cents.
 */
export function compactMoney(maximumFractionDigits: number): Intl.NumberFormat {
    return new Intl.NumberFormat(intlLocale(), {
        style: 'currency',
        currency: currency(),
        notation: 'compact',
        maximumFractionDigits,
    });
}

// What people type or paste around an amount, besides spaces: the euro sign,
// the app currency's code and its sign in the member's language (`kr`).
const currencySigns = [
    '€',
    currency(),
    ...money
        .formatToParts(0)
        .filter((part) => part.type === 'currency')
        .map((part) => part.value.trim()),
]
    .filter((sign) => sign !== '')
    .sort((a, b) => b.length - a.length)
    .map((sign) => sign.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));

const currencyPattern = new RegExp(currencySigns.join('|'), 'gi');

function compact(input: string): string {
    return input
        .replace(/[\s\u00a0\u202f]/g, '')
        .replace(/\u2212/g, '-')
        .replace(currencyPattern, '');
}

/**
 * Parse an amount typed by a person (`1 234,56`, `1234.56`, `-21,56`, `21 €`,
 * `21 kr`) into integer cents, without going through floating point. Returns
 * null when the input is not an amount.
 */
export function parseMoney(input: string): number | null {
    const match = /^([+-]?)(\d+)(?:[.,](\d{0,2}))?$/.exec(compact(input));

    if (!match) {
        return null;
    }

    const [, sign, units, decimals = ''] = match;
    const cents =
        Number.parseInt(units, 10) * 100 +
        Number.parseInt(decimals.padEnd(2, '0'), 10);

    return sign === '-' && cents !== 0 ? -cents : cents;
}

/**
 * Write cents in a form field the way people type them: `1234,56` (or
 * `1234.56` in English).
 */
export function moneyToInput(cents: number): string {
    const sign = cents < 0 ? '-' : '';
    const absolute = Math.abs(cents);
    const decimals = String(absolute % 100).padStart(2, '0');

    const separator = locale() === 'en' ? '.' : ',';

    return `${sign}${Math.floor(absolute / 100)}${separator}${decimals}`;
}

/**
 * Parse an amount or a simple sum typed in a budget field (`650+20`, `100-12,50`)
 * into integer cents. Returns null when the input is not a valid expression.
 */
export function evaluateMoney(input: string): number | null {
    const compacted = compact(input);

    if (compacted === '') {
        return null;
    }

    const terms = compacted.match(/[+-]?[^+-]+/g);

    if (!terms || terms.join('') !== compacted) {
        return null;
    }

    let total = 0;

    for (const term of terms) {
        const cents = parseMoney(term);

        if (cents === null) {
            return null;
        }

        total += cents;
    }

    return total;
}
