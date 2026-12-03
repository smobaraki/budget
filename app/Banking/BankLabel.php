<?php

namespace App\Banking;

/**
 * Default cleaning of raw bank labels, before the household's rename rules:
 * "CARTE 17/10/26 BONNEAU BOULANG CB*2594" becomes "BONNEAU BOULANG", card 2594;
 * "*5678 03.11 NOK 189.00 KIWI 505 BISLETT Kurs: 1.0000" becomes "Kiwi", card 5678.
 */
class BankLabel
{
    /**
     * Prefixes added by French and Norwegian banks in front of the merchant or
     * counterparty.
     */
    private const PREFIXES = [
        '/^CARTE \d{2}\/\d{2}\/\d{2,4} /i',
        '/^PRLV SEPA /i',
        '/^VIR (SEPA )?/i',
        '/^(Varekjøp|Kortkjøp) (\d{2}\.\d{2}(\.\d{2,4})? )?/iu',
        '/^Visa \d{2}\.\d{2}(\.\d{2,4})? /iu',
        '/^(Nettgiro|Overføring|Straksbetaling) (til|fra):? /iu',
        '/^(AvtaleGiro|eFaktura) (til:? )?/iu',
        '/^Vipps\s?\*\s?/iu',
    ];

    /**
     * Details Norwegian banks add after the merchant: exchange rate, date and
     * time, payment date.
     */
    private const SUFFIXES = [
        '/\s+Kurs:? \d+[.,]\d+$/iu',
        '/\s+Betalt:? \d{2}\.\d{2}(\.\d{2,4})?$/iu',
        '/\s+Dato:? \d{2}\.\d{2}(\.\d{2,4})?( Kl\.? \d{2}[.:]\d{2})?$/iu',
    ];

    private const CARD_SUFFIX = '/\s*CB\*(\d{4})$/i';

    /**
     * Norwegian card payments (DNB): "*5678 03.11 NOK 189.00 " in front.
     */
    private const CARD_PREFIX = '/^\*(\d{4}) \d{2}\.\d{2} [A-Z]{3} [\d.,]+ /';

    /**
     * Norwegian chains whose every shop gets the same payee: "KIWI 505 BISLETT"
     * becomes "Kiwi", "REMA 1000 MAJORSTUEN" "Rema 1000".
     */
    private const CHAINS = [
        'Rema 1000', 'Kiwi', 'Coop Extra', 'Coop Prix', 'Coop Mega', 'Coop Obs', 'Coop Marked',
        'Meny', 'Bunnpris', 'Joker', 'Vinmonopolet', 'Narvesen', 'Ruter', 'Vy', 'Elkjøp',
        'Europris', 'Apotek 1', 'Vitusapotek', 'Boots Apotek', 'Circle K', 'Uno-X', 'Clas Ohlson',
        'Biltema', 'Nille', 'Power', 'XXL',
    ];

    /**
     * @return array{label: string, card_suffix: string|null}
     */
    public static function clean(string $raw): array
    {
        $label = self::squish($raw);
        $cardSuffix = null;

        if (preg_match(self::CARD_SUFFIX, $label, $matches) === 1) {
            $cardSuffix = $matches[1];
            $label = (string) preg_replace(self::CARD_SUFFIX, '', $label);
        }

        if (preg_match(self::CARD_PREFIX, $label, $matches) === 1) {
            $cardSuffix = $matches[1];
            $label = (string) preg_replace(self::CARD_PREFIX, '', $label);
        }

        foreach (self::PREFIXES as $prefix) {
            $label = (string) preg_replace($prefix, '', $label);
        }

        foreach (self::SUFFIXES as $suffix) {
            $label = (string) preg_replace($suffix, '', $label);
        }

        $label = self::chain(trim($label));

        return ['label' => $label === '' ? self::squish($raw) : $label, 'card_suffix' => $cardSuffix];
    }

    /**
     * Uppercase, single-spaced label used to compare labels.
     */
    public static function normalize(string $raw): string
    {
        return mb_strtoupper(self::squish($raw));
    }

    private static function chain(string $label): string
    {
        foreach (self::CHAINS as $chain) {
            if (preg_match('/^'.preg_quote($chain, '/').'(?![\p{L}\p{N}])/iu', $label) === 1) {
                return $chain;
            }
        }

        return $label;
    }

    private static function squish(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }
}
