<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\CashHandover;
use App\Enums\CashReceiptType;
use App\Enums\PaymentMethod;
use App\Enums\TransferDirection;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\CashSetting;
use App\Models\CashTransfer;
use App\Support\LocalDate;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash in hand: the opening balance, plus cash receipts and withdrawals from
 * a bank, minus cash payments and deposits to a bank. Only receipts and
 * payments made as cash in hand count: money received or paid by bank or
 * mobile banking never passes through the cash box. Only approved entries
 * count.
 *
 * Every cash write runs through guarded(): it locks the cash settings row,
 * writes, and rolls back if cash in hand, the bank or mobile banking would
 * close below zero on any day. Amounts are worked in paisa (integers) so
 * totals never drift.
 */
class CashBook
{
    /** The accounts besides cash in hand that may not be overdrawn, with the words for the error. */
    private const ACCOUNTS = [
        'bank' => 'Not enough money in the bank: the bank balance would be',
        'mobile_banking' => 'Not enough money in mobile banking: the mobile banking balance would be',
    ];

    /**
     * Run a cash write and refuse it (422 on $field) if any day would close
     * with negative cash in hand, or if it takes the bank or mobile banking
     * below zero on any day. With $asIfApproved, the entry the write returns is
     * counted as if it were approved, so a pending entry that could never be
     * approved is refused when it is saved, not later.
     *
     * The bank and mobile banking have no opening balance, so books kept before
     * this check may already dip below zero: a write is refused there only when
     * it makes the lowest balance lower, never for an older shortfall.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     */
    public function guarded(Closure $write, string $field = 'amount', bool $asIfApproved = false): mixed
    {
        return DB::transaction(function () use ($write, $field, $asIfApproved) {
            CashSetting::current(lock: true);

            $lowestBefore = $this->lowestAccountBalances();

            $result = $write();

            $also = $asIfApproved && $result instanceof Model ? $result : null;
            $this->assertNeverNegative($field, $also);
            $this->assertAccountsNotOverdrawn($field, $lowestBefore, $also);

            return $result;
        });
    }

    /**
     * Cash-in-hand entries waiting for approval: how many, and the cash they
     * would bring in and take out.
     *
     * @return array{count: int, in: float, out: float}
     */
    public function pendingSummary(): array
    {
        $pending = ApprovalStatus::Pending->value;
        $cash = PaymentMethod::Cash->value;
        $receipts = DB::table('cash_receipts')->where('status', $pending)->where('payment_method', $cash)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(amount), 0) as total')->first();
        $payments = DB::table('cash_payments')->where('status', $pending)->where('payment_method', $cash)
            ->selectRaw('COUNT(*) as n, COALESCE(SUM(amount), 0) as total')->first();
        $transfers = DB::table('cash_transfers')->where('status', $pending)
            ->selectRaw('COUNT(*) as n')
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE 0 END), 0) as cash_in', [TransferDirection::Withdrawal->value])
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE 0 END), 0) as cash_out', [TransferDirection::Deposit->value])
            ->first();

        return [
            'count' => (int) $receipts->n + (int) $payments->n + (int) $transfers->n,
            'in' => self::money(self::cents($receipts->total) + self::cents($transfers->cash_in)),
            'out' => self::money(self::cents($payments->total) + self::cents($transfers->cash_out)),
        ];
    }

    /**
     * Cash entries may not be dated before the cash opening date.
     */
    public function assertOnOrAfterOpening(string $date, string $field = 'date'): void
    {
        $opening = CashSetting::current()->opening_date?->format('Y-m-d');

        if ($opening !== null && $date < $opening) {
            throw ValidationException::withMessages([
                $field => 'Cash entries start on the cash opening date ('.self::displayDate($opening).'). Choose that date or later.',
            ]);
        }
    }

    /**
     * Cash in hand at the end of the given day (today by default).
     */
    public function balanceOn(?string $date = null): float
    {
        $date ??= LocalDate::today()->format('Y-m-d');

        return self::money($this->openingCents() + array_sum($this->dailyNet(to: $date)));
    }

    /**
     * Bank balance at the end of the given day (today by default): approved
     * bank receipts and cash deposited to the bank, minus approved bank
     * payments and cash withdrawn from the bank. There is no bank opening
     * balance, so it starts at zero.
     */
    public function bankBalanceOn(?string $date = null): float
    {
        $date ??= LocalDate::today()->format('Y-m-d');
        $bank = PaymentMethod::Bank->value;
        $transfers = $this->approvedUpTo('cash_transfers', $date)->where('channel', $bank)
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE -amount END), 0) as net', [TransferDirection::Deposit->value])
            ->value('net');

        return self::money(
            self::cents($this->approvedUpTo('cash_receipts', $date)->where('payment_method', $bank)->sum('amount'))
            - self::cents($this->approvedUpTo('cash_payments', $date)->where('payment_method', $bank)->sum('amount'))
            + self::cents($transfers)
        );
    }

    /**
     * Mobile banking balance at the end of the given day (today by default):
     * approved mobile banking receipts and cash in, minus approved mobile
     * banking payments and cash out.
     * There is no mobile banking opening balance, so it starts at zero.
     */
    public function mobileBankingBalanceOn(?string $date = null): float
    {
        $date ??= LocalDate::today()->format('Y-m-d');
        $mobile = PaymentMethod::MobileBanking->value;
        $transfers = $this->approvedUpTo('cash_transfers', $date)->where('channel', $mobile)
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE -amount END), 0) as net', [TransferDirection::Deposit->value])
            ->value('net');

        return self::money(
            self::cents($this->approvedUpTo('cash_receipts', $date)->where('payment_method', $mobile)->sum('amount'))
            - self::cents($this->approvedUpTo('cash_payments', $date)->where('payment_method', $mobile)->sum('amount'))
            + self::cents($transfers)
        );
    }

    /**
     * Approved receipts (or payments) up to the given day (today by default),
     * by any method. Transfers are not counted: they only move money between
     * cash and the bank.
     */
    public function totalOn(string $table, ?string $date = null): float
    {
        $date ??= LocalDate::today()->format('Y-m-d');

        return self::money(self::cents($this->approvedUpTo($table, $date)->sum('amount')));
    }

    private function approvedUpTo(string $table, string $date): Builder
    {
        return DB::table($table)->where('status', ApprovalStatus::Approved->value)->where('date', '<=', $date);
    }

    /**
     * A book for a date range: the balance brought forward, then each day with
     * its opening, lines (running balance), totals and closing. $book picks
     * which money: cash in hand (the hand cash book, from the cash opening
     * balance), the bank or mobile banking (each starting at zero, like their
     * balances on the summary), or null for all three together (the all cash
     * book: a deposit or withdrawal only moves money between them, so it is
     * listed as a contra line that adds nothing in or out).
     *
     * @return array<string, mixed>
     */
    public function report(?string $from, ?string $to, ?PaymentMethod $book = PaymentMethod::Cash): array
    {
        $cashOpening = fn () => $this->openingCents() + ($from !== null ? array_sum($this->dailyNet(before: $from)) : 0);
        $accountOpening = fn (PaymentMethod $account) => $from !== null ? $this->accountNetBefore($account, $from) : 0;
        $opening = match ($book) {
            PaymentMethod::Cash => $cashOpening(),
            null => $cashOpening() + $accountOpening(PaymentMethod::Bank) + $accountOpening(PaymentMethod::MobileBanking),
            default => $accountOpening($book),
        };

        $balance = $opening;
        $totalIn = 0;
        $totalOut = 0;
        $days = [];

        $lines = match ($book) {
            PaymentMethod::Cash => $this->lines($from, $to),
            null => $this->allLines($from, $to),
            default => $this->accountLines($book, $from, $to),
        };

        foreach ($lines as $line) {
            $date = $line['date'];

            if (! isset($days[$date])) {
                $days[$date] = ['date' => $date, 'opening' => self::money($balance), 'lines' => [], 'in' => 0, 'out' => 0];
            }

            $balance += $line['in'] - $line['out'];
            $days[$date]['in'] += $line['in'];
            $days[$date]['out'] += $line['out'];
            $totalIn += $line['in'];
            $totalOut += $line['out'];

            $days[$date]['lines'][] = [
                ...$line,
                'in' => self::money($line['in']),
                'out' => self::money($line['out']),
                'balance' => self::money($balance),
            ];
            $days[$date]['closing'] = self::money($balance);
        }

        return [
            'book' => $book->value ?? 'all',
            'from' => $from,
            'to' => $to,
            'opening_balance' => self::money($opening),
            'days' => array_values(array_map(fn (array $day) => [
                ...$day,
                'in' => self::money($day['in']),
                'out' => self::money($day['out']),
            ], $days)),
            'totals' => ['in' => self::money($totalIn), 'out' => self::money($totalOut)],
            'closing_balance' => self::money($balance),
        ];
    }

    /**
     * The Summary tab of the Payment Report (user, 2026-12-19, their paper sheet): money
     * received, paid and remaining in a date range (no dates: everything), by cash, bank and
     * mobile banking apart. Deposits and withdrawals are the company's own money moving: not
     * received nor paid, but they change the balances. Approved entries only:
     * remaining = opening + received - paid + transfers, as the cash books close.
     *
     * @return array{from: string|null, to: string|null, cash: array<string, float>, bank: array<string, float>, mobile_banking: array<string, float>, total: array<string, float>}
     */
    public function rangeSummary(?string $from, ?string $to): array
    {
        $inRange = fn (string $table) => DB::table($table)
            ->where('status', ApprovalStatus::Approved->value)
            ->when($from, fn (Builder $q) => $q->where('date', '>=', $from))
            ->when($to, fn (Builder $q) => $q->where('date', '<=', $to));
        $sum = fn (string $table, PaymentMethod $method) => self::cents($inRange($table)->where('payment_method', $method->value)->sum('amount'));
        // Cash put in an account less cash taken out of it.
        $deposited = fn (PaymentMethod $account) => self::cents($inRange('cash_transfers')->where('channel', $account->value)
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE -amount END), 0) as net', [TransferDirection::Deposit->value])
            ->value('net'));

        $rows = [];
        foreach ([PaymentMethod::Cash, PaymentMethod::Bank, PaymentMethod::MobileBanking] as $method) {
            $isCash = $method === PaymentMethod::Cash;
            $row = [
                'opening' => match (true) {
                    $isCash => $this->openingCents() + ($from !== null ? array_sum($this->dailyNet(before: $from)) : 0),
                    $from !== null => $this->accountNetBefore($method, $from),
                    default => 0,
                },
                'received' => $sum('cash_receipts', $method),
                'paid' => $sum('cash_payments', $method),
                'transfers' => $isCash
                    ? -$deposited(PaymentMethod::Bank) - $deposited(PaymentMethod::MobileBanking)
                    : $deposited($method),
            ];
            $row['remaining'] = $row['opening'] + $row['received'] - $row['paid'] + $row['transfers'];
            $rows[$method->value] = $row;
        }
        $total = [];
        foreach (array_keys($rows['cash']) as $key) {
            $total[$key] = array_sum(array_column($rows, $key));
        }
        $rows['total'] = $total;

        return [
            'from' => $from,
            'to' => $to,
            ...array_map(fn (array $row) => array_map(self::money(...), $row), $rows),
        ];
    }

    /**
     * Money in and out per month (approved, cash + bank + mobile banking; deposits and
     * withdrawals only move money, so they are left out) for the last $months months up to this
     * one, with the money left at each month's end. For the dashboard chart (user, 2026-12-21).
     *
     * @return list<array{month: string, in: float, out: float, balance: float}>
     */
    public function monthly(int $months = 12): array
    {
        $first = LocalDate::today()->startOfMonth()->subMonths($months - 1);
        $byMonth = fn (string $table) => DB::table($table)
            ->where('status', ApprovalStatus::Approved->value)
            ->where('date', '>=', $first->format('Y-m-d'))
            ->selectRaw("DATE_FORMAT(date, '%Y-%m') as month, SUM(amount) as amount")
            ->groupBy('month')
            ->pluck('amount', 'month');
        $before = fn (string $table) => self::cents(DB::table($table)
            ->where('status', ApprovalStatus::Approved->value)
            ->where('date', '<', $first->format('Y-m-d'))
            ->sum('amount'));

        $in = $byMonth('cash_receipts');
        $out = $byMonth('cash_payments');
        $balance = $this->openingCents() + $before('cash_receipts') - $before('cash_payments');

        $rows = [];
        for ($i = 0; $i < $months; $i++) {
            $month = $first->addMonths($i)->format('Y-m');
            $monthIn = self::cents($in[$month] ?? 0);
            $monthOut = self::cents($out[$month] ?? 0);
            $balance += $monthIn - $monthOut;
            $rows[] = [
                'month' => $month,
                'in' => self::money($monthIn),
                'out' => self::money($monthOut),
                'balance' => self::money($balance),
            ];
        }

        return $rows;
    }

    /**
     * Throw if cash in hand closes below zero on any day, counting $alsoCount
     * as approved.
     */
    private function assertNeverNegative(string $field, ?Model $alsoCount = null): void
    {
        $balance = $this->openingCents();

        foreach ($this->dailyNet(also: $alsoCount) as $date => $net) {
            $balance += $net;

            if ($balance < 0) {
                throw ValidationException::withMessages([
                    $field => 'Not enough cash in hand: the balance would be −৳'.number_format(-$balance / 100, 2)
                        .' on '.self::displayDate($date).'.',
                ]);
            }
        }
    }

    /**
     * Throw if the write took the bank or mobile banking below zero on some day
     * and lower than its lowest balance before the write ($lowestBefore).
     *
     * @param  array<string, array{0: int, 1: string|null}>  $lowestBefore
     */
    private function assertAccountsNotOverdrawn(string $field, array $lowestBefore, ?Model $alsoCount = null): void
    {
        foreach ($this->lowestAccountBalances($alsoCount) as $account => [$lowest, $date]) {
            if ($lowest < 0 && $lowest < $lowestBefore[$account][0]) {
                throw ValidationException::withMessages([
                    $field => self::ACCOUNTS[$account].' −৳'.number_format(-$lowest / 100, 2)
                        .' on '.self::displayDate((string) $date).'.',
                ]);
            }
        }
    }

    /**
     * The lowest closing balance (paisa, zero at most) of the bank and of mobile
     * banking over every day, and the first day it is reached (null when it never
     * goes below zero). $also is counted as approved too.
     *
     * @return array<string, array{0: int, 1: string|null}>
     */
    private function lowestAccountBalances(?Model $also = null): array
    {
        $lowest = [];

        foreach (array_keys(self::ACCOUNTS) as $account) {
            $balance = 0;
            $min = 0;
            $minDate = null;

            foreach ($this->accountDailyNet(PaymentMethod::from($account), $also) as $date => $net) {
                $balance += $net;

                if ($balance < $min) {
                    $min = $balance;
                    $minDate = $date;
                }
            }

            $lowest[$account] = [$min, $minDate];
        }

        return $lowest;
    }

    /**
     * Net movement of the bank (or mobile banking) per day in paisa, oldest
     * first, of approved entries and $also: receipts and cash put in, less
     * payments and cash taken out.
     *
     * @return array<string, int>
     */
    private function accountDailyNet(PaymentMethod $account, ?Model $also = null): array
    {
        return $this->netByDay([
            DB::table('cash_receipts')->where('payment_method', $account->value)
                ->selectRaw('date, SUM(amount) as net'),
            DB::table('cash_payments')->where('payment_method', $account->value)
                ->selectRaw('date, -SUM(amount) as net'),
            DB::table('cash_transfers')->where('channel', $account->value)
                ->selectRaw('date, SUM(CASE WHEN direction = ? THEN amount ELSE -amount END) as net', [TransferDirection::Deposit->value]),
        ], also: $also);
    }

    /**
     * Net cash movement of approved entries per day in paisa, oldest first,
     * optionally limited to days before $before or up to $to. $also is counted
     * as approved too.
     *
     * @return array<string, int>
     */
    private function dailyNet(?string $before = null, ?string $to = null, ?Model $also = null): array
    {
        return $this->netByDay([
            DB::table('cash_receipts')->where('payment_method', PaymentMethod::Cash->value)
                ->selectRaw('date, SUM(amount) as net'),
            DB::table('cash_payments')->where('payment_method', PaymentMethod::Cash->value)
                ->selectRaw('date, -SUM(amount) as net'),
            DB::table('cash_transfers')
                ->selectRaw('date, SUM(CASE WHEN direction = ? THEN amount ELSE -amount END) as net', [TransferDirection::Withdrawal->value]),
        ], $before, $to, $also);
    }

    /**
     * Sum the "net" of each query per day (approved rows and $also only), in
     * paisa, oldest first.
     *
     * @param  list<Builder>  $queries
     * @return array<string, int>
     */
    private function netByDay(array $queries, ?string $before = null, ?string $to = null, ?Model $also = null): array
    {
        $limit = function (Builder $query) use ($before, $to, $also) {
            return $query
                ->where(fn (Builder $q) => $q->where('status', ApprovalStatus::Approved->value)
                    ->when($also && $query->from === $also->getTable(), fn (Builder $q) => $q->orWhere('id', $also->getKey())))
                ->when($before, fn (Builder $q) => $q->where('date', '<', $before))
                ->when($to, fn (Builder $q) => $q->where('date', '<=', $to))
                ->groupBy('date');
        };

        $net = [];
        foreach (array_merge(...array_map(fn (Builder $query) => $limit($query)->get()->all(), $queries)) as $row) {
            $date = substr((string) $row->date, 0, 10);
            $net[$date] = ($net[$date] ?? 0) + self::cents($row->net);
        }
        ksort($net);

        return $net;
    }

    /**
     * Every cash-in-hand entry in the range, in book order.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(?string $from, ?string $to): array
    {
        $range = fn ($query) => $query
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to, fn ($q) => $q->where('date', '<=', $to));

        $lines = [];

        $cash = PaymentMethod::Cash->value;

        foreach ($range(CashReceipt::query()->approved()->where('payment_method', $cash)->with('party'))->get() as $r) {
            $lines[] = $this->line($r, 'receipt', $r->receipt_no, 'Received from '.$r->party->name.' ('.$r->party->code.')',
                implode(' · ', array_filter([self::typeOf($r), $r->note])) ?: null, self::cents($r->amount), 0, $r->party_id);
        }

        foreach ($range(CashPayment::query()->approved()->where('payment_method', $cash)->with('party'))->get() as $p) {
            $who = $p->party ? $p->party->name.' ('.$p->party->code.')' : $p->payee_name;
            $detail = $p->summary().($p->note ? ' · '.$p->note : '');
            $lines[] = self::withAccount($this->line($p, 'payment', $p->payment_no, 'Paid to '.$who, $detail, 0, self::cents($p->amount), $p->party_id), $p);
        }

        foreach ($range(CashTransfer::query()->approved())->get() as $t) {
            $bank = $t->channel === PaymentMethod::MobileBanking
                ? $t->mobile_provider?->label().' '.$t->mobile_number
                : $t->bank_name.', '.$t->bank_branch;
            $isWithdrawal = $t->direction === TransferDirection::Withdrawal;
            $lines[] = self::withAccount($this->line($t, 'transfer', $t->transfer_no,
                $isWithdrawal ? 'Withdrawn from '.$bank : 'Deposited to '.$bank, $t->note,
                $isWithdrawal ? self::cents($t->amount) : 0, $isWithdrawal ? 0 : self::cents($t->amount), null), $t);
        }

        return self::inBookOrder($lines);
    }

    /**
     * Net movement (paisa) of the bank or mobile banking before the given day:
     * approved receipts and cash put in, less approved payments and cash taken out.
     */
    private function accountNetBefore(PaymentMethod $account, string $before): int
    {
        $before = fn (string $table) => DB::table($table)
            ->where('status', ApprovalStatus::Approved->value)
            ->where('date', '<', $before);
        $transfers = $before('cash_transfers')->where('channel', $account->value)
            ->selectRaw('COALESCE(SUM(CASE WHEN direction = ? THEN amount ELSE -amount END), 0) as net', [TransferDirection::Deposit->value])
            ->value('net');

        return self::cents($before('cash_receipts')->where('payment_method', $account->value)->sum('amount'))
            - self::cents($before('cash_payments')->where('payment_method', $account->value)->sum('amount'))
            + self::cents($transfers);
    }

    /**
     * Every bank (or mobile banking) entry in the range, in book order: receipts
     * and cash deposited in; payments and cash withdrawn out.
     *
     * @return list<array<string, mixed>>
     */
    private function accountLines(PaymentMethod $account, ?string $from, ?string $to): array
    {
        $range = fn ($query) => $query
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to, fn ($q) => $q->where('date', '<=', $to));

        $lines = [];

        foreach ($range(CashReceipt::query()->approved()->where('payment_method', $account->value)->with(['party', 'companyBankAccount']))->get() as $r) {
            $detail = implode(' · ', array_filter([self::typeOf($r), self::walletOf($r), $r->note])) ?: null;
            $lines[] = self::withAccount($this->line($r, 'receipt', $r->receipt_no, 'Received from '.$r->party->name.' ('.$r->party->code.')',
                $detail, self::cents($r->amount), 0, $r->party_id), $r);
        }

        foreach ($range(CashPayment::query()->approved()->where('payment_method', $account->value)->with(['party', 'companyBankAccount']))->get() as $p) {
            $who = $p->party ? $p->party->name.' ('.$p->party->code.')' : $p->payee_name;
            $detail = implode(' · ', array_filter([$p->summary(), self::walletOf($p), $p->note]));
            $lines[] = self::withAccount($this->line($p, 'payment', $p->payment_no, 'Paid to '.$who, $detail, 0, self::cents($p->amount), $p->party_id), $p);
        }

        foreach ($range(CashTransfer::query()->approved()->where('channel', $account->value))->get() as $t) {
            $isDeposit = $t->direction === TransferDirection::Deposit;
            $detail = implode(' · ', array_filter([self::accountOf($t), $t->note]));
            $lines[] = self::withAccount($this->line($t, 'transfer', $t->transfer_no,
                $isDeposit ? 'Deposited from cash in hand' : 'Withdrawn to cash in hand', $detail ?: null,
                $isDeposit ? self::cents($t->amount) : 0, $isDeposit ? 0 : self::cents($t->amount), null), $t);
        }

        return self::inBookOrder($lines);
    }

    /**
     * Every entry in the range across cash in hand, bank and mobile banking, in
     * book order, each with the money it went through ("via"). A deposit or
     * withdrawal is a contra line: its amount is shown, but nothing comes in
     * or goes out of the company.
     *
     * @return list<array<string, mixed>>
     */
    private function allLines(?string $from, ?string $to): array
    {
        $range = fn ($query) => $query
            ->when($from, fn ($q) => $q->where('date', '>=', $from))
            ->when($to, fn ($q) => $q->where('date', '<=', $to));

        $lines = [];

        foreach ($range(CashReceipt::query()->approved()->with(['party', 'companyBankAccount']))->get() as $r) {
            $detail = implode(' · ', array_filter([self::typeOf($r), self::walletOf($r), $r->note])) ?: null;
            $lines[] = self::withAccount([...$this->line($r, 'receipt', $r->receipt_no, 'Received from '.$r->party->name.' ('.$r->party->code.')',
                $detail, self::cents($r->amount), 0, $r->party_id), 'via' => $r->payment_method->label()], $r);
        }

        foreach ($range(CashPayment::query()->approved()->with(['party', 'companyBankAccount']))->get() as $p) {
            $who = $p->party ? $p->party->name.' ('.$p->party->code.')' : $p->payee_name;
            $detail = implode(' · ', array_filter([$p->summary(), self::walletOf($p), $p->note]));
            $lines[] = self::withAccount([...$this->line($p, 'payment', $p->payment_no, 'Paid to '.$who, $detail, 0, self::cents($p->amount), $p->party_id),
                'via' => self::handoverRoute($p) ?? $p->payment_method->label()], $p);
        }

        foreach ($range(CashTransfer::query()->approved())->get() as $t) {
            $isDeposit = $t->direction === TransferDirection::Deposit;
            $account = $t->channel->label();
            $detail = implode(' · ', array_filter(['Contra: ৳'.number_format((float) $t->amount, 2).' moved, total unchanged', self::accountOf($t), $t->note]));
            $lines[] = self::withAccount([...$this->line($t, 'transfer', $t->transfer_no,
                $isDeposit ? 'Deposited from cash in hand to '.strtolower($account) : 'Withdrawn from '.strtolower($account).' to cash in hand',
                $detail, 0, 0, null), 'via' => $isDeposit ? 'Cash in hand → '.$account : $account.' → Cash in hand', 'contra' => self::money(self::cents($t->amount))], $t);
        }

        return self::inBookOrder($lines);
    }

    /**
     * Every book shows, on one line under the detail (user, 2026-12-24), the bank account of a
     * bank receipt or payment ("Bank A/C: DUTCH BANGLA BANK PLC, BASHUNDARA · 1471570022442") and
     * where a cash payment went when it was not handed over. A deposit or withdrawal already
     * names its bank and has no account number, so it gets none.
     *
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private static function withAccount(array $line, CashReceipt|CashPayment|CashTransfer $voucher): array
    {
        $text = $voucher instanceof CashTransfer ? null : self::accountLine($voucher);
        $route = $voucher instanceof CashPayment ? self::handoverRoute($voucher) : null;

        return [...$line, ...($text !== null ? ['account' => $text] : []), ...($route !== null ? ['handover' => $route] : [])];
    }

    /**
     * Where the cash of a cash payment went when it was not handed over (user, 2026-12-24):
     * "Cash → Bank" or "Cash → Mobile banking". Only our cash went down.
     */
    private static function handoverRoute(CashPayment $payment): ?string
    {
        return match ($payment->payment_method === PaymentMethod::Cash ? $payment->cash_handover : null) {
            CashHandover::BankDeposit => 'Cash → Bank',
            CashHandover::MobileSend => 'Cash → Mobile banking',
            default => null,
        };
    }

    /**
     * The line itself: "Bank A/C: …" for a bank entry, and for a cash payment deposited into
     * the payee's bank or sent by mobile banking, where it went (user, 2026-12-24).
     */
    private static function accountLine(CashReceipt|CashPayment $voucher): ?string
    {
        $join = fn (array $parts) => implode(' · ', array_filter($parts)) ?: null;
        $theirBank = fn () => $join([implode(', ', array_filter([$voucher->bank_name, $voucher->bank_branch])), $voucher->bank_account_number]);

        if ($voucher->payment_method === PaymentMethod::Bank) {
            // Our account picked on the entry; entries saved before that keep what was typed on them.
            $ours = $voucher->companyBankAccount;
            $account = $ours
                ? $join([implode(', ', array_filter([$ours->bank_name, $ours->branch])), $ours->account_number])
                : $theirBank();

            return $account ? 'Bank A/C: '.$account : null;
        }
        if (! $voucher instanceof CashPayment) {
            return null;
        }

        return match ($voucher->cash_handover) {
            CashHandover::BankDeposit => 'Deposited to: '.$join([$theirBank(), $voucher->deposit_slip_no ? 'Slip '.$voucher->deposit_slip_no : null]),
            CashHandover::MobileSend => 'Sent by '.$voucher->mobile_provider?->label().': '.$join([$voucher->mobile_number, $voucher->mobile_trx_id ? 'TrxID '.$voucher->mobile_trx_id : null]),
            default => null,
        };
    }

    /**
     * A receipt's type for its detail: only "Loan return" is shown. Ordinary money received is
     * type "Cash", which read like the payment method on a bank line (user, 2026-12-24).
     */
    private static function typeOf(CashReceipt $receipt): ?string
    {
        return $receipt->receipt_type === CashReceiptType::Cash ? null : $receipt->receipt_type->label();
    }

    /**
     * The mobile wallet of a mobile banking receipt or payment, for its detail (a bank one
     * shows its bank on the account line instead; a cash one has neither).
     */
    private static function walletOf(CashReceipt|CashPayment $voucher): ?string
    {
        return $voucher->payment_method === PaymentMethod::MobileBanking ? self::accountOf($voucher) : null;
    }

    /**
     * Which bank account or mobile wallet an entry went through.
     */
    private static function accountOf(CashReceipt|CashPayment|CashTransfer $voucher): ?string
    {
        $channel = $voucher instanceof CashTransfer ? $voucher->channel : $voucher->payment_method;

        $parts = $channel === PaymentMethod::MobileBanking
            ? [$voucher->mobile_provider?->label(), $voucher->mobile_number]
            : [$voucher->bank_name, $voucher->bank_branch];

        return implode(', ', array_filter($parts)) ?: null;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    private static function inBookOrder(array $lines): array
    {
        usort($lines, fn (array $a, array $b) => [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']]);

        return array_map(function (array $line) {
            unset($line['sort']);

            return $line;
        }, $lines);
    }

    /**
     * @return array<string, mixed>
     */
    private function line(CashReceipt|CashPayment|CashTransfer $voucher, string $kind, string $reference, string $particulars, ?string $detail, int $in, int $out, ?int $partyId): array
    {
        return [
            'date' => $voucher->date->format('Y-m-d'),
            'kind' => $kind,
            'id' => $voucher->id,
            'reference' => $reference,
            'particulars' => $particulars,
            'detail' => $detail,
            'party_id' => $partyId,
            'in' => $in,
            'out' => $out,
            // Within a day: in the order the entries were made.
            'sort' => $voucher->created_at?->format('Y-m-d H:i:s').'|'.$kind.'|'.str_pad((string) $voucher->id, 10, '0', STR_PAD_LEFT),
        ];
    }

    private function openingCents(): int
    {
        return self::cents(CashSetting::current()->opening_balance);
    }

    private static function cents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private static function money(int $cents): float
    {
        return round($cents / 100, 2);
    }

    private static function displayDate(string $date): string
    {
        return LocalDate::parse($date)->format('d-m-Y');
    }
}
