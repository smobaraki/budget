<?php

namespace App\Console\Commands;

use App\Banking\BankLabel;
use App\Banking\BankSynchronizer;
use App\Banking\BankTransaction;
use App\Enums\BankStatus;
use App\Enums\ReviewReason;
use App\Models\Account;
use App\Models\Scopes\CurrentTeamScope;
use App\Models\Team;
use App\Models\Transaction;
use App\Support\Money;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Import the transactions of an American Express activity export (CSV) into an
 * account. American Express has no PSD2 access in Norway, so its card cannot
 * be synced like DNB or Nordea.
 *
 * The whole file is checked first: one malformed row and nothing is imported.
 * Rows already imported (same date, amount and description, or same reference)
 * are skipped, so the same or an overlapping export can be imported again.
 * Amex writes charges as positive amounts and refunds and payments as negative
 * ones: charges become outflows, refunds and payments inflows.
 */
class ImportAmexCommand extends Command
{
    protected $signature = 'budget:import-amex
        {household : Slug of the household}
        {account : ID or name of the account (e.g. "Amex")}
        {file=- : CSV export of the card activity, "-" for stdin}
        {--dry-run : Show what would be imported, without importing}
        {--us-dates : Dates are month/day/year (American export)}
        {--bank-signs : Amounts are already negative for charges}';

    protected $description = 'Import an American Express CSV export into an account';

    /**
     * Accepted column titles, lowercased: Norwegian and English exports.
     */
    private const COLUMNS = [
        'date' => ['dato', 'date', 'transaksjonsdato', 'transaction date'],
        'description' => ['beskrivelse', 'description', 'tekst'],
        'amount' => ['beløp', 'belop', 'amount', 'beløp (nok)', 'amount (nok)'],
        'reference' => ['referanse', 'reference'],
        'card' => ['konto #', 'account #', 'kontonummer', 'account number'],
    ];

    public function handle(BankSynchronizer $synchronizer): int
    {
        $team = Team::query()->where('slug', $this->argument('household'))->first();

        if ($team === null) {
            $this->components->error("No household “{$this->argument('household')}”.");

            return self::FAILURE;
        }

        $account = $this->findAccount($team, (string) $this->argument('account'));

        if ($account === null) {
            $this->components->error("No open account “{$this->argument('account')}” in “{$team->name}”.");

            return self::FAILURE;
        }

        $file = (string) $this->argument('file');
        $content = @file_get_contents($file === '-' ? 'php://stdin' : $file);

        if ($content === false) {
            $this->components->error("Cannot read “{$file}”.");

            return self::FAILURE;
        }

        [$rows, $errors] = $this->parse($content);

        if ($errors !== []) {
            $this->components->error('Nothing imported: the file has errors.');

            foreach ($errors as $error) {
                $this->line("  {$error}");
            }

            return self::FAILURE;
        }

        $plan = $this->plan($account, $rows);

        $this->table(
            ['Row', 'Date', 'Description', 'Amount', 'Status'],
            array_map(fn (array $row) => [
                $row['line'],
                $row['transaction']->date->toDateString(),
                $row['transaction']->label,
                Money::format($row['transaction']->amount),
                $row['status'],
            ], $plan),
        );

        $new = array_values(array_filter($plan, fn (array $row) => $row['status'] === 'new'));
        $duplicates = count(array_filter($plan, fn (array $row) => $row['status'] === 'duplicate'));
        $early = count($plan) - count($new) - $duplicates;

        if ($this->option('dry-run')) {
            $this->components->info(sprintf('Dry run: %d to import, %d already imported, %d before the account’s start date.', count($new), $duplicates, $early));

            return self::SUCCESS;
        }

        DB::transaction(function () use ($new, $account, $synchronizer) {
            foreach ($new as $row) {
                $this->create($synchronizer, $account, $row['transaction']);
            }
        });

        $this->components->info(sprintf('Imported %d transactions into “%s” (%d already imported, %d before the account’s start date). They wait in the inbox.', count($new), $account->name, $duplicates, $early));

        return self::SUCCESS;
    }

    private function findAccount(Team $team, string $account): ?Account
    {
        $accounts = Account::withoutGlobalScope(CurrentTeamScope::class)
            ->where('team_id', $team->id)
            ->whereNull('closed_at');

        return ctype_digit($account)
            ? $accounts->whereKey((int) $account)->first()
            : $accounts->where('name', $account)->first();
    }

    /**
     * Read and check every row.
     *
     * @return array{0: list<array{line: int, transaction: BankTransaction}>, 1: list<string>}
     */
    private function parse(string $content): array
    {
        $content = preg_replace('/^\xEF\xBB\xBF/', '', $content) ?? $content;

        if (! mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        $lines = preg_split('/\r\n|\r|\n/', $content) ?: [];
        $header = array_shift($lines);

        if ($header === null || trim($header) === '') {
            return [[], ['The file is empty.']];
        }

        $delimiter = substr_count($header, ';') > substr_count($header, ',') ? ';' : ',';
        $columns = $this->columns(str_getcsv($header, $delimiter, '"', ''));

        $missing = array_diff(['date', 'description', 'amount'], array_keys($columns));

        if ($missing !== []) {
            return [[], ['Missing columns: '.implode(', ', $missing).' (expected Dato/Date, Beskrivelse/Description and Beløp/Amount).']];
        }

        $rows = [];
        $errors = [];

        foreach ($lines as $index => $line) {
            $number = $index + 2;

            if (trim($line) === '') {
                continue;
            }

            $cells = str_getcsv($line, $delimiter, '"', '');
            $value = fn (string $column) => isset($columns[$column]) ? trim((string) ($cells[$columns[$column]] ?? '')) : '';

            $date = $this->date($value('date'));
            $amount = $this->cents($value('amount'));
            $description = (string) preg_replace('/\s+/u', ' ', $value('description'));

            if ($date === null || $amount === null || $description === '') {
                $problems = array_filter([
                    $date === null ? "invalid date “{$value('date')}”" : null,
                    $amount === null ? "invalid amount “{$value('amount')}”" : null,
                    $description === '' ? 'empty description' : null,
                ]);
                $errors[] = "Row {$number}: ".implode(', ', $problems).'.';

                continue;
            }

            $amount = $this->option('bank-signs') ? $amount : -$amount;
            $rawLabel = mb_substr($description, 0, 255);
            $reference = $value('reference');
            $card = substr((string) preg_replace('/\D/', '', $value('card')), -5);

            $rows[] = ['line' => $number, 'transaction' => new BankTransaction(
                externalId: $reference === '' ? null : 'amex:'.$reference,
                amount: $amount,
                status: BankStatus::Booked,
                date: $date,
                rawLabel: $rawLabel,
                label: BankLabel::clean($rawLabel)['label'],
                cardSuffix: $card === '' ? null : $card,
                fingerprint: hash('sha256', implode('|', [$date->toDateString(), $amount, BankLabel::normalize($rawLabel)])),
            )];
        }

        if ($rows === [] && $errors === []) {
            $errors[] = 'The file has no transactions.';
        }

        return [$rows, $errors];
    }

    /**
     * Position of each known column.
     *
     * @param  list<string|null>  $header
     * @return array<string, int>
     */
    private function columns(array $header): array
    {
        $positions = [];

        foreach ($header as $position => $title) {
            $title = mb_strtolower(trim((string) $title));

            foreach (self::COLUMNS as $column => $titles) {
                if (! isset($positions[$column]) && in_array($title, $titles, true)) {
                    $positions[$column] = $position;
                }
            }
        }

        return $positions;
    }

    /**
     * `31.10.2026`, `31/10/2026`, `31.10.26` or `2026-10-31` (`10/31/2026` with --us-dates).
     */
    private function date(string $value): ?Carbon
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $matches) === 1) {
            [, $year, $month, $day] = $matches;
        } elseif (preg_match('/^(\d{1,2})[.\/-](\d{1,2})[.\/-](\d{4}|\d{2})$/', $value, $matches) === 1) {
            [, $day, $month, $year] = $matches;

            if ($this->option('us-dates')) {
                [$day, $month] = [$month, $day];
            }

            $year = strlen($year) === 2 ? '20'.$year : $year;
        } else {
            return null;
        }

        return checkdate((int) $month, (int) $day, (int) $year)
            ? Carbon::create((int) $year, (int) $month, (int) $day)->startOfDay()
            : null;
    }

    /**
     * `1 234,56`, `1234.56`, `-12,50`, `1,234.56` or `kr 249,00` to integer cents, without floats.
     */
    private function cents(string $value): ?int
    {
        $compact = (string) preg_replace('/[\s\x{a0}\x{202f}]|kr|nok/iu', '', $value);
        $compact = str_replace("\u{2212}", '-', $compact);

        if (preg_match('/^([+-]?)(\d{1,3}(?:([.,])\d{3})*|\d+)(?:([.,])(\d{1,2}))?$/', $compact, $matches) !== 1) {
            return null;
        }

        $sign = $matches[1];
        $units = (string) preg_replace('/[.,]/', '', $matches[2]);
        $thousands = $matches[3] ?? '';
        $decimalSeparator = $matches[4] ?? '';
        $decimals = $matches[5] ?? '';

        if ($thousands !== '' && $thousands === $decimalSeparator) {
            return null;
        }

        $cents = (int) $units * 100 + (int) str_pad($decimals, 2, '0');

        return $sign === '-' ? -$cents : $cents;
    }

    /**
     * What happens to each row: new, duplicate (already in the account, or
     * twice in the file only as many times as the account already has it), or
     * before the account's start date (like the bank sync).
     *
     * @param  list<array{line: int, transaction: BankTransaction}>  $rows
     * @return list<array{line: int, transaction: BankTransaction, status: string}>
     */
    private function plan(Account $account, array $rows): array
    {
        $existing = Transaction::withoutGlobalScope(CurrentTeamScope::class)
            ->where('account_id', $account->id)
            ->whereNotNull('fingerprint')
            ->get(['id', 'external_id', 'fingerprint']);

        $references = $existing->pluck('external_id')->filter()->flip()->all();
        $fingerprints = $existing->countBy('fingerprint')->all();

        return array_map(function (array $row) use ($account, &$references, &$fingerprints) {
            $transaction = $row['transaction'];

            if (! $transaction->date->gt($account->starting_date)) {
                return $row + ['status' => 'before start date'];
            }

            if ($transaction->externalId !== null && isset($references[$transaction->externalId])) {
                return $row + ['status' => 'duplicate'];
            }

            if (($fingerprints[$transaction->fingerprint] ?? 0) > 0) {
                $fingerprints[$transaction->fingerprint]--;

                if ($transaction->externalId !== null) {
                    $references[$transaction->externalId] = true;
                }

                return $row + ['status' => 'duplicate'];
            }

            if ($transaction->externalId !== null) {
                $references[$transaction->externalId] = true;
            }

            return $row + ['status' => 'new'];
        }, $rows);
    }

    private function create(BankSynchronizer $synchronizer, Account $account, BankTransaction $transaction): void
    {
        $payee = $synchronizer->payeeFor($account->team_id, $transaction);

        Transaction::create([
            'team_id' => $account->team_id,
            'account_id' => $account->id,
            'date' => $transaction->date,
            'payee_id' => $payee->id,
            'category_id' => $account->on_budget ? $payee->defaultCategoryId() : null,
            'amount' => $transaction->amount,
            'cleared' => true,
            'approved_at' => null,
            'external_id' => $transaction->externalId,
            'fingerprint' => $transaction->fingerprint,
            'bank_status' => BankStatus::Booked,
            'raw_label' => $transaction->rawLabel,
            'card_suffix' => $transaction->cardSuffix,
            'review_reason' => $this->typedByHand($account, $transaction) ? ReviewReason::PossibleDuplicate : null,
        ]);
    }

    /**
     * Determine if a member already typed this transaction by hand.
     */
    private function typedByHand(Account $account, BankTransaction $transaction): bool
    {
        return Transaction::withoutGlobalScope(CurrentTeamScope::class)
            ->where('account_id', $account->id)
            ->whereNull('fingerprint')
            ->where('is_starting_balance', false)
            ->where('amount', $transaction->amount)
            ->whereBetween('date', [
                $transaction->date->copy()->subDays(BankSynchronizer::MATCH_DAYS)->toDateString(),
                $transaction->date->copy()->addDays(BankSynchronizer::MATCH_DAYS)->toDateString(),
            ])
            ->exists();
    }
}
