<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * One of our company's bank accounts (user, 2026-12-14), kept by the accounts head and picked
 * on a bank payment (the money left from it) or a bank receipt (the money came into it).
 * Never deleted: deactivate one. is_active and created_by are set explicitly. held_by (user,
 * 2026-12-15): empty for the company's own account, else the person whose personal account holds
 * company money; it counts like ours (ledger, cash book).
 */
#[Fillable(['bank_name', 'branch', 'account_name', 'account_number', 'held_by', 'notes'])]
class CompanyBankAccount extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * "Dutch-Bangla Bank, Motijheel · 1234567890 (Afwan Associates)", plus " · held by Md. Karim"
     * for a person's account.
     */
    public function label(): string
    {
        $label = "{$this->bank_name}, {$this->branch} · {$this->account_number} ({$this->account_name})";

        return $this->held_by ? "{$label} · held by {$this->held_by}" : $label;
    }

    /**
     * The short shape embedded in payments and receipts.
     *
     * @return array{id: int, bank_name: string, branch: string, account_name: string, account_number: string, held_by: string|null, label: string}
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'bank_name' => $this->bank_name,
            'branch' => $this->branch,
            'account_name' => $this->account_name,
            'account_number' => $this->account_number,
            'held_by' => $this->held_by,
            'label' => $this->label(),
        ];
    }
}
