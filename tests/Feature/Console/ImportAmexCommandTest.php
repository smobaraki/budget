<?php

namespace Tests\Feature\Console;

use App\Enums\BankStatus;
use App\Enums\ReviewReason;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class ImportAmexCommandTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = 'tests/Fixtures/amex/activity.csv';

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-10 12:00'));

        $team = User::factory()->create()->currentTeam;
        $this->account = Account::factory()->for($team)->create(['name' => 'Amex', 'starting_date' => '2026-11-01']);
    }

    private function import(string $file, array $options = []): PendingCommand
    {
        return $this->artisan('budget:import-amex', [
            'household' => $this->account->team->slug,
            'account' => 'Amex',
            'file' => $file,
            ...$options,
        ]);
    }

    /**
     * @return array<int, int>
     */
    private function amounts(): array
    {
        return Transaction::withoutGlobalScopes()->where('account_id', $this->account->id)->orderBy('date')->orderBy('id')->pluck('amount')->all();
    }

    public function test_charges_become_outflows_and_refunds_and_payments_inflows(): void
    {
        $this->import(base_path(self::FIXTURE))->assertSuccessful();

        $this->assertSame([-249_90, -44_00, -1_234_56, 100_00, 5_000_00, -35_00, -35_00], $this->amounts());

        $transaction = Transaction::withoutGlobalScopes()->where('account_id', $this->account->id)->where('amount', -1_234_56)->sole();
        $this->assertNull($transaction->approved_at);
        $this->assertTrue($transaction->cleared);
        $this->assertTrue($transaction->isImported());
        $this->assertSame(BankStatus::Booked, $transaction->bank_status);
        $this->assertSame('KIWI 505 BISLETT', $transaction->raw_label);
        $this->assertSame('11005', $transaction->card_suffix);
        $this->assertSame('2026-11-05', $transaction->date->toDateString());
    }

    public function test_importing_the_same_rows_again_adds_only_the_new_ones(): void
    {
        $this->import(base_path(self::FIXTURE))->assertSuccessful();
        $this->import(base_path(self::FIXTURE))->assertSuccessful();

        $this->assertCount(7, $this->amounts());

        $overlap = tempnam(sys_get_temp_dir(), 'amex');
        file_put_contents($overlap, implode("\n", [
            'Date,Description,Amount',
            '07/11/2026,NARVESEN OSLO S,35.00',
            '07/11/2026,NARVESEN OSLO S,35.00',
            '07/11/2026,NARVESEN OSLO S,35.00',
            '08/11/2026,EXAMPLE STORE AS,"1,000.00"',
        ]));

        $this->import($overlap)->assertSuccessful();
        unlink($overlap);

        $this->assertSame([-35_00, -35_00, -35_00], Transaction::withoutGlobalScopes()->where('raw_label', 'NARVESEN OSLO S')->pluck('amount')->all());
        $this->assertSame(1, Transaction::withoutGlobalScopes()->where('amount', -1_000_00)->count());
    }

    public function test_a_malformed_file_imports_nothing(): void
    {
        $this->import(base_path('tests/Fixtures/amex/malformed.csv'))
            ->expectsOutputToContain('Row 3: invalid date')
            ->expectsOutputToContain('Row 4: empty description')
            ->expectsOutputToContain('Row 5: invalid amount')
            ->assertFailed();

        $this->assertSame([], $this->amounts());
    }

    public function test_an_external_reference_is_imported_only_once_per_file(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'amex');
        file_put_contents($file, implode("\n", [
            'Date,Description,Amount,Reference',
            '05/11/2026,EXAMPLE STORE,10.00,TX-123',
            '05/11/2026,EXAMPLE STORE,10.00,TX-123',
        ]));

        try {
            $this->import($file)->assertSuccessful();
        } finally {
            unlink($file);
        }

        $this->assertSame(1, Transaction::withoutGlobalScopes()->where('account_id', $this->account->id)->count());
    }

    public function test_a_dry_run_imports_nothing(): void
    {
        $this->import(base_path(self::FIXTURE), ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: 7 to import, 0 already imported, 1 before the account’s start date.')
            ->assertSuccessful();

        $this->assertSame([], $this->amounts());
    }

    public function test_a_transaction_typed_by_hand_is_flagged(): void
    {
        Transaction::factory()->for($this->account->team)->create(['account_id' => $this->account->id, 'date' => '2026-11-04', 'amount' => -249_90]);

        $this->import(base_path(self::FIXTURE))->assertSuccessful();

        $imported = Transaction::withoutGlobalScopes()->where('account_id', $this->account->id)->whereNotNull('fingerprint')->where('amount', -249_90)->sole();
        $this->assertSame(ReviewReason::PossibleDuplicate, $imported->review_reason);
    }

    public function test_an_unknown_account_is_refused(): void
    {
        $this->artisan('budget:import-amex', ['household' => $this->account->team->slug, 'account' => 'Visa', 'file' => base_path(self::FIXTURE)])
            ->assertFailed();
    }
}
