<?php

namespace Tests\Unit;

use App\Banking\BankLabel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BankLabelTest extends TestCase
{
    /**
     * @return array<string, array{string, string, string|null}>
     */
    public static function labels(): array
    {
        return [
            'card payment' => ['CARTE 17/10/26 BONNEAU BOULANG CB*2594', 'BONNEAU BOULANG', '2594'],
            'card payment, four-digit year' => ['CARTE 17/10/2026 LECLERC  CB*7812', 'LECLERC', '7812'],
            'direct debit' => ['PRLV SEPA EDF CLIENTS PARTICULIERS', 'EDF CLIENTS PARTICULIERS', null],
            'transfer' => ['VIR SEPA EMPLOYEUR SAS', 'EMPLOYEUR SAS', null],
            'transfer without SEPA' => ['VIR CAMILLE', 'CAMILLE', null],
            'plain label' => ['COTISATION CARTE', 'COTISATION CARTE', null],
            'nothing left keeps the raw label' => ['VIR ', 'VIR', null],
            'Norwegian card payment' => ['*5678 03.11 NOK 189.00 KIWI 505 BISLETT Kurs: 1.0000', 'Kiwi', '5678'],
            'Norwegian card payment abroad' => ['*5678 01.11 USD 12.99 NETFLIX.COM Kurs: 10.9210', 'NETFLIX.COM', '5678'],
            'Norwegian purchase with date' => ['Varekjøp REMA 1000 MAJORSTUEN OSLO Dato 03.11 Kl 14.33', 'Rema 1000', null],
            'Vipps' => ['Vipps*Ruter AS', 'Ruter', null],
            'Nettgiro' => ['Nettgiro til: Kari Testesen Betalt: 03.11.26', 'Kari Testesen', null],
            'AvtaleGiro' => ['AvtaleGiro til Eksempel Strøm AS', 'Eksempel Strøm AS', null],
            'eFaktura' => ['eFaktura Eksempel Forsikring', 'Eksempel Forsikring', null],
            'chain with a store name' => ['COOP EXTRA SAGENE', 'Coop Extra', null],
            'chain name inside a word is kept' => ['POWERBANK SHOP', 'POWERBANK SHOP', null],
        ];
    }

    #[DataProvider('labels')]
    public function test_default_cleaning(string $raw, string $label, ?string $cardSuffix): void
    {
        $this->assertSame(['label' => $label, 'card_suffix' => $cardSuffix], BankLabel::clean($raw));
    }

    public function test_normalized_labels_ignore_case_and_spacing(): void
    {
        $this->assertSame('CARTE BONNEAU BOULANG', BankLabel::normalize(' carte  bonneau   Boulang '));
    }
}
