<?php

namespace App\Models;

use App\Models\Concerns\HasApproval;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Money already received moved between one party's passports (user, 2026-12-10): no cash
 * moves, so the cash book and the party's ledger balance stay as they are; only what each
 * passport has paid changes (App\Support\PassportMoney). Counts once approved. One made inside
 * a clearance (clearance_id) is approved, returned or cancelled with it, never on its own.
 * Written only through App\Services\PaymentMoves.
 */
#[Fillable(['party_id', 'date', 'amount', 'note'])]
class PaymentMove extends Model
{
    use HasApproval;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date:Y-m-d',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Party, $this>
     */
    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    /**
     * @return BelongsTo<Clearance, $this>
     */
    public function clearance(): BelongsTo
    {
        return $this->belongsTo(Clearance::class);
    }

    /**
     * + moved in, - moved out.
     *
     * @return HasMany<PaymentMoveLine, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(PaymentMoveLine::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
