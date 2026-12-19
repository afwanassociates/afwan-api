<?php

namespace App\Http\Controllers\MalaysiaAgents;

use App\Enums\ApprovalStatus;
use App\Enums\PayeeType;
use App\Http\Controllers\Controller;
use App\Http\Resources\CashPaymentResource;
use App\Http\Resources\MalaysiaAgentResource;
use App\Models\CashPayment;
use App\Models\MalaysiaAgent;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Malaysia Agent Payments (read-only): what the company paid each Malaysia agent. No rate, so
 * no due or balance: only the payments and their total, like the recruitment agent ledgers.
 */
class MalaysiaAgentPaymentsController extends Controller
{
    /**
     * Every agent with its paid totals.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('viewPayments', MalaysiaAgent::class);

        $totals = $this->totals();

        $rows = MalaysiaAgent::query()->orderByDesc('is_active')->orderBy('code')->get()
            ->map(fn (MalaysiaAgent $agent) => [
                ...MalaysiaAgentResource::summary($agent),
                'is_active' => $agent->is_active,
                ...$this->cards($totals[$agent->id] ?? null),
            ]);

        return response()->json(['data' => $rows]);
    }

    /**
     * One agent's ledger: approved payments with a running total (oldest first).
     */
    public function show(MalaysiaAgent $malaysiaAgent): JsonResponse
    {
        Gate::authorize('viewPayments', MalaysiaAgent::class);

        $payments = CashPayment::query()
            ->where('payee_type', PayeeType::MalaysiaAgent->value)
            ->where('malaysia_agent_id', $malaysiaAgent->id)
            ->with(['creator:id,name', 'approver:id,name'])
            ->orderBy('date')
            ->orderBy('id')
            ->get();

        $running = 0.0;
        $lines = $payments->where('status', ApprovalStatus::Approved)->values()->map(function (CashPayment $payment) use (&$running) {
            $running = round($running + (float) $payment->amount, 2);

            return [...(new CashPaymentResource($payment))->resolve(), 'running_total' => $running];
        });
        $pending = $payments->where('status', ApprovalStatus::Pending)->values()
            ->map(fn (CashPayment $payment) => (new CashPaymentResource($payment))->resolve());

        return response()->json(['data' => [
            'agent' => [
                ...MalaysiaAgentResource::summary($malaysiaAgent),
                'is_active' => $malaysiaAgent->is_active,
                'address' => $malaysiaAgent->address,
            ],
            ...$this->cards($this->totals($malaysiaAgent->id)[$malaysiaAgent->id] ?? null),
            'payments' => $lines,
            'pending_payments' => $pending,
        ]]);
    }

    /**
     * @return array<int, object{paid: float, pending: float, pending_count: int, paid_count: int}>
     */
    private function totals(?int $agentId = null): array
    {
        return CashPayment::query()
            ->where('payee_type', PayeeType::MalaysiaAgent->value)
            ->when($agentId, fn ($q, int $id) => $q->where('malaysia_agent_id', $id))
            ->groupBy('malaysia_agent_id')
            ->selectRaw('malaysia_agent_id')
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'approved' THEN amount END), 0) as paid")
            ->selectRaw("SUM(CASE WHEN status = 'approved' THEN 1 ELSE 0 END) as paid_count")
            ->selectRaw("COALESCE(SUM(CASE WHEN status = 'pending' THEN amount END), 0) as pending")
            ->selectRaw("SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) as pending_count")
            ->toBase()
            ->get()
            ->keyBy('malaysia_agent_id')
            ->all();
    }

    /**
     * @return array{total_paid: float, paid_count: int, pending_amount: float, pending_count: int}
     */
    private function cards(?object $totals): array
    {
        return [
            'total_paid' => round((float) ($totals->paid ?? 0), 2),
            'paid_count' => (int) ($totals->paid_count ?? 0),
            'pending_amount' => round((float) ($totals->pending ?? 0), 2),
            'pending_count' => (int) ($totals->pending_count ?? 0),
        ];
    }
}
