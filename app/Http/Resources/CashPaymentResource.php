<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\ApprovalFields;
use App\Models\CashPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A cash payment; a party/owner payee comes with their details from the party record.
 *
 * @mixin CashPayment
 */
class CashPaymentResource extends JsonResource
{
    use ApprovalFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'payment_no' => $this->payment_no,
            'date' => $this->date->format('Y-m-d'),
            'payee_type' => $this->payee_type->value,
            'payee_type_label' => $this->payee_type->label(),
            'party' => $this->whenLoaded('party', fn () => $this->party ? [
                'id' => $this->party->id,
                'code' => $this->party->code,
                'type' => $this->party->type->value,
                'name' => $this->party->name,
                'mobile' => $this->party->mobile,
                'address' => $this->party->address,
            ] : null),
            'agent' => $this->whenLoaded('agent', fn () => $this->agent ? RecruitmentAgentResource::summary($this->agent) : null),
            'malaysia_agent' => $this->whenLoaded('malaysiaAgent', fn () => $this->malaysiaAgent ? MalaysiaAgentResource::summary($this->malaysiaAgent) : null),
            'payee_name' => $this->payeeName(),
            'payment_type' => $this->payment_type->value,
            'payment_type_label' => $this->payment_type->label(),
            'expense_category' => $this->expense_category?->value,
            'expense_category_label' => $this->expense_category?->label(),
            'purpose' => $this->purpose,
            'bill_no' => $this->bill_no,
            // The bill copy's name and size, when one was uploaded (GET …/bill-copy shows it).
            'bill_copy' => $this->bill_copy_path === null ? null : [
                'name' => $this->bill_copy_original_name,
                'mime' => $this->bill_copy_mime,
                'size' => $this->bill_copy_size,
            ],
            'amount' => (float) $this->amount,
            'payment_method' => $this->payment_method->value,
            'payment_method_label' => $this->payment_method->label(),
            'cash_handover' => $this->cash_handover?->value,
            'cash_handover_label' => $this->cash_handover?->label(),
            'company_bank_account' => $this->whenLoaded('companyBankAccount', fn () => $this->companyBankAccount?->summary()),
            'bank_name' => $this->bank_name,
            'bank_branch' => $this->bank_branch,
            'bank_account_name' => $this->bank_account_name,
            'bank_account_number' => $this->bank_account_number,
            'deposit_slip_no' => $this->deposit_slip_no,
            'mobile_provider' => $this->mobile_provider?->value,
            'mobile_provider_label' => $this->mobile_provider?->label(),
            'mobile_number' => $this->mobile_number,
            'mobile_trx_id' => $this->mobile_trx_id,
            'received_by_name' => $this->received_by_name,
            'received_by_mobile' => $this->received_by_mobile,
            'received_by_nid_passport' => $this->received_by_nid_passport,
            'note' => $this->note,
            // The returned passports a refund pays back.
            'refund_passports' => $this->whenLoaded('refundPassports', fn () => $this->refundPassports->map(fn ($l) => [
                'passport_entry_id' => $l->passport_entry_id,
                'entry_no' => $l->passport?->entry_no,
                'passport_name' => $l->passport?->passport_name,
                'passport_number' => $l->passport?->passport_number,
                'amount' => (float) $l->amount,
            ])->values()),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            ...$this->approvalFields($request),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
