<?php

namespace App\Support;

use App\Enums\ApprovalStatus;
use App\Enums\PaymentMethod;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Bank ledgers (user, 2026-12-14), from approved bank receipts (money in) and bank payments
 * (money out): one of our accounts, or an outside bank account we dealt with (the party's bank
 * on a receipt, the payee's on a payment). Waiting, returned and cancelled entries do not count.
 */
class BankLedger
{
    /**
     * The ledger of the entries the scope picks: rows by date with the running balance, and
     * the totals.
     *
     * @param  Closure(Builder<CashReceipt>|Builder<CashPayment>): mixed  $scope
     * @return array{money_in: float, money_out: float, balance: float, rows: Collection<int, array<string, mixed>>}
     */
    public function for(Closure $scope): array
    {
        $balance = 0.0;
        $rows = $this->entries($scope)
            ->sort(fn (array $a, array $b) => $a['sort'] <=> $b['sort'])
            ->values()
            ->map(function (array $row) use (&$balance) {
                $balance = round($balance + $row['money_in'] - $row['money_out'], 2);
                unset($row['sort'], $row['key'], $row['bank']);

                return [...$row, 'balance' => $balance];
            });

        return [
            'money_in' => round($rows->sum('money_in'), 2),
            'money_out' => round($rows->sum('money_out'), 2),
            'balance' => $balance,
            'rows' => $rows,
        ];
    }

    /**
     * Every outside bank account in the entries, by account number (the latest entry names its
     * bank, branch and holder): money in from it, money out to it, and how many entries.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function outsideAccounts(): Collection
    {
        return $this->entries(fn ($q) => $q->whereNotNull('bank_account_number'))
            ->groupBy('key')
            ->map(function (Collection $rows, string $number) {
                $latest = $rows->sortBy('sort')->last();

                return [
                    'account_number' => $number,
                    'bank_name' => $latest['bank']['bank_name'],
                    'branch' => $latest['bank']['branch'],
                    'account_name' => $latest['bank']['account_name'],
                    'names' => $rows->pluck('name')->unique()->values()->all(),
                    'entries' => $rows->count(),
                    'money_in' => round($rows->sum('money_in'), 2),
                    'money_out' => round($rows->sum('money_out'), 2),
                    'last_date' => $latest['date'],
                ];
            })
            ->sortByDesc('last_date')
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    protected function entries(Closure $scope): Collection
    {
        $base = fn ($query) => $query->with(['party:id,name,code', 'companyBankAccount'])
            ->where('payment_method', PaymentMethod::Bank->value)
            ->where('status', ApprovalStatus::Approved->value)
            ->where($scope);

        $receipts = $base(CashReceipt::query())->get()->map(fn (CashReceipt $r) => $this->row($r, 'receipt', (float) $r->amount, 0.0));
        $payments = $base(CashPayment::query())->get()->map(fn (CashPayment $p) => $this->row($p, 'payment', 0.0, (float) $p->amount));

        return $receipts->concat($payments);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(CashReceipt|CashPayment $entry, string $kind, float $in, float $out): array
    {
        $name = $entry->party
            ? "{$entry->party->name} ({$entry->party->code})"
            : ($entry instanceof CashPayment ? ($entry->payee_name ?? '—') : '—');
        $other = trim(implode(', ', array_filter([$entry->bank_name, $entry->bank_branch]))
            .($entry->bank_account_number ? " · {$entry->bank_account_name} {$entry->bank_account_number}" : ''));

        return [
            'kind' => $kind,
            'id' => $entry->id,
            'number' => $entry instanceof CashReceipt ? $entry->receipt_no : $entry->payment_no,
            'date' => $entry->date->format('Y-m-d'),
            'name' => $name,
            'detail' => $entry instanceof CashReceipt ? $entry->receipt_type->label() : $entry->payment_type->label(),
            // What it was for: a payment's purpose, a receipt's note.
            'purpose' => $entry instanceof CashPayment ? $entry->purpose : $entry->note,
            'other_bank' => $other,
            'our_account' => $entry->companyBankAccount?->label(),
            'money_in' => $in,
            'money_out' => $out,
            'key' => strtoupper((string) $entry->bank_account_number),
            'bank' => ['bank_name' => $entry->bank_name, 'branch' => $entry->bank_branch, 'account_name' => $entry->bank_account_name],
            'sort' => [$entry->date->format('Y-m-d'), $entry->approved_at?->getTimestamp() ?? 0, $kind === 'receipt' ? 0 : 1, $entry->id],
        ];
    }
}
