<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A reference's passport step payment (user, 2026-12-10), apart from its price: for all its
 * companies (company_id null) or, used instead, for one company (user, 2026-12-15): what each step done adds to what it owes now (Fit, Calling, Visa;
 * Flight is the rest of each passport's price). Set by the accounts head on Party Rates
 * (App\Support\StepCharges).
 */
#[Fillable(['party_id', 'company_id', 'fit_amount', 'calling_amount', 'visa_amount'])]
class StepRate extends Model
{
    protected function casts(): array
    {
        return [
            'fit_amount' => 'decimal:2',
            'calling_amount' => 'decimal:2',
            'visa_amount' => 'decimal:2',
        ];
    }

    /** @return BelongsTo<Party, $this> */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /** The one company these amounts are for (null: all the party's companies). */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class)->withTrashed();
    }
}
