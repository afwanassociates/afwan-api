<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\ApprovalStatus;
use App\Enums\PayeeType;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The other side's bank from last time (user, 2026-12-14), to fill the cash forms: on a payment
 * the receiver's bank (the payee's last bank payment), on a receipt the sender's bank (the
 * party's last bank receipt). Cancelled entries are left out. Null when there is none.
 */
class LastBankDetailsController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $data = $request->validate([
            'for' => ['required', Rule::in(['payment', 'receipt'])],
            'payee_type' => ['nullable', Rule::in(PayeeType::values())],
            'party_id' => ['nullable', 'integer'],
            'recruitment_agent_id' => ['nullable', 'integer'],
            'malaysia_agent_id' => ['nullable', 'integer'],
            'payee_name' => ['nullable', 'string', 'max:150'],
        ]);

        $query = $data['for'] === 'receipt'
            ? CashReceipt::query()->where('party_id', $data['party_id'] ?? 0)
            : $this->payments($data);

        $last = $query
            ->where('payment_method', PaymentMethod::Bank->value)
            ->where('status', '!=', ApprovalStatus::Cancelled->value)
            ->latest('id')
            ->first(['bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number']);

        return response()->json(['data' => $last?->only(['bank_name', 'bank_branch', 'bank_account_name', 'bank_account_number'])]);
    }

    /**
     * The payee's own payments: by party, agent or Malaysia agent, or by name for another payee.
     *
     * @param  array<string, mixed>  $data
     * @return Builder<CashPayment>
     */
    protected function payments(array $data): Builder
    {
        $payee = PayeeType::tryFrom((string) ($data['payee_type'] ?? ''));
        $query = CashPayment::query()->where('payee_type', $payee?->value ?? '');

        return match ($payee) {
            PayeeType::Agent => $query->where('recruitment_agent_id', $data['recruitment_agent_id'] ?? 0),
            PayeeType::MalaysiaAgent => $query->where('malaysia_agent_id', $data['malaysia_agent_id'] ?? 0),
            PayeeType::Other => $query->where('payee_name', trim((string) ($data['payee_name'] ?? '')) ?: '-'),
            default => $query->where('party_id', $data['party_id'] ?? 0),
        };
    }
}
