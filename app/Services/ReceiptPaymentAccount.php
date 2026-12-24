<?php

namespace App\Services;

use App\Enums\ApprovalStatus;
use App\Enums\CashPaymentType;
use App\Enums\PaymentMethod;
use App\Models\ExpenseType;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The Receipt & Payment Account (user, 2026-12-22, from the accounts team's monthly sheet): the
 * opening balance, every receipt of the period, every payment grouped by head with its entries
 * (the sheet's notes), and the closing balance. Cash, bank and mobile banking together (deposits
 * and withdrawals only move money between them, so they are not here); approved entries only.
 *
 * Heads: the expense types in their list order (each with the expense payments of its type),
 * then Refund to Party (refunds to parties), Transfer to Malaysia Visa Purpose (Malaysia agent and
 * processing agent payments, as on the sheet) and Owner loans. A fixed head goes into the expense
 * type of the same name when there is one (the list has a "Refund to Party" type). A head with no
 * money in the period is still listed (the sheet shows "-"), except an inactive expense type.
 */
class ReceiptPaymentAccount
{
    public function __construct(private readonly CashBook $cashBook) {}

    /**
     * @return array<string, mixed>
     */
    public function report(?string $from, ?string $to): array
    {
        $summary = $this->cashBook->rangeSummary($from, $to);
        $places = fn (string $key) => [
            'cash' => $summary['cash'][$key],
            'bank' => $summary['bank'][$key],
            'mobile_banking' => $summary['mobile_banking'][$key],
            'total' => $summary['total'][$key],
        ];

        $receipts = $this->inRange(DB::table('cash_receipts as r'), 'r', $from, $to)
            ->leftJoin('parties as p', 'p.id', '=', 'r.party_id')
            ->orderBy('r.date')->orderBy('r.id')
            ->get(['r.id', 'r.date', 'r.receipt_no', 'r.note', 'r.payment_method', 'r.amount', 'p.name as party_name', 'p.code as party_code'])
            ->map(fn (object $r) => [
                'id' => (int) $r->id,
                'date' => $r->date,
                'number' => $r->receipt_no,
                'particulars' => trim(implode(' · ', array_filter([
                    $r->party_name !== null ? 'Received from '.$r->party_name.($r->party_code ? " ({$r->party_code})" : '') : null,
                    $r->note,
                ]))),
                'via' => PaymentMethod::from($r->payment_method)->label(),
                'amount' => round((float) $r->amount, 2),
            ]);

        $payments = $this->inRange(DB::table('cash_payments as c'), 'c', $from, $to)
            ->leftJoin('parties as p', 'p.id', '=', 'c.party_id')
            ->leftJoin('recruitment_agents as ra', 'ra.id', '=', 'c.recruitment_agent_id')
            ->leftJoin('malaysia_agents as ma', 'ma.id', '=', 'c.malaysia_agent_id')
            ->orderBy('c.date')->orderBy('c.id')
            ->get([
                'c.id', 'c.date', 'c.payment_no', 'c.payment_type', 'c.expense_category', 'c.purpose', 'c.bill_no', 'c.note',
                'c.payment_method', 'c.amount', 'c.payee_name', 'p.name as party_name', 'p.code as party_code',
                'ra.name as agent_name', 'ra.code as agent_code', 'ma.name as malaysia_name', 'ma.code as malaysia_code',
            ]);

        $types = ExpenseType::query()->orderBy('sort_order')->orderBy('id')->get(['key', 'label', 'is_active']);
        $heads = [];
        foreach ($types as $type) {
            $heads[$type->key] = ['key' => $type->key, 'label' => $type->label, 'active' => $type->is_active];
        }
        // The fixed heads, by payment type; into the expense type of the same name if there is one.
        $fixed = [
            CashPaymentType::Refund->value => 'Refund to Party',
            CashPaymentType::MalaysiaAgentPayment->value => 'Transfer to Malaysia Visa Purpose',
            CashPaymentType::AgentPayment->value => 'Transfer to Malaysia Visa Purpose',
            CashPaymentType::OwnerLoan->value => 'Owner loans',
        ];
        $headOfType = [];
        foreach ($fixed as $paymentType => $label) {
            $same = collect($heads)->first(fn (array $h) => mb_strtolower(trim($h['label'])) === mb_strtolower($label));
            $key = $same['key'] ?? 'payment:'.mb_strtolower(str_replace(' ', '_', $label));
            $heads[$key] ??= ['key' => $key, 'label' => $label, 'active' => true];
            $headOfType[$paymentType] = $key;
        }

        $entries = [];
        foreach ($payments as $p) {
            $key = $p->payment_type === CashPaymentType::Expense->value
                ? (string) $p->expense_category
                : ($headOfType[$p->payment_type] ?? 'other');
            // An expense whose type is gone from the list still shows, under its own key.
            $heads[$key] ??= ['key' => $key, 'label' => ExpenseType::labelFor($key) ?? $key, 'active' => false];
            $payee = $p->party_name ?? $p->agent_name ?? $p->malaysia_name ?? $p->payee_name;
            $code = $p->party_code ?? $p->agent_code ?? $p->malaysia_code;
            $entries[$key][] = [
                'id' => (int) $p->id,
                'date' => $p->date,
                'number' => $p->payment_no,
                'particulars' => trim(implode(' · ', array_filter([
                    $payee !== null ? 'Paid to '.$payee.($code ? " ({$code})" : '') : null,
                    $p->purpose,
                    $p->bill_no ? 'Bill no. '.$p->bill_no : null,
                    $p->note,
                ]))),
                'via' => PaymentMethod::from($p->payment_method)->label(),
                'amount' => round((float) $p->amount, 2),
            ];
        }

        $list = [];
        $note = 1;
        foreach ($heads as $key => $head) {
            $mine = $entries[$key] ?? [];
            if ($mine === [] && ! $head['active']) {
                continue;
            }
            $list[] = [
                'note' => ++$note,
                'key' => $key,
                'label' => $head['label'],
                'amount' => round(array_sum(array_column($mine, 'amount')), 2),
                'entries' => $mine,
            ];
        }

        return [
            'from' => $from,
            'to' => $to,
            'opening' => $places('opening'),
            'receipts' => [
                'note' => 1,
                'amount' => $summary['total']['received'],
                'entries' => $receipts->values()->all(),
            ],
            'payments' => [
                'amount' => $summary['total']['paid'],
                'heads' => $list,
            ],
            'closing' => $places('remaining'),
        ];
    }

    private function inRange(Builder $query, string $alias, ?string $from, ?string $to): Builder
    {
        return $query->where("{$alias}.status", ApprovalStatus::Approved->value)
            ->when($from, fn (Builder $q) => $q->where("{$alias}.date", '>=', $from))
            ->when($to, fn (Builder $q) => $q->where("{$alias}.date", '<=', $to));
    }
}
