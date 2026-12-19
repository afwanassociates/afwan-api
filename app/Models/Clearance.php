<?php

namespace App\Models;

use App\Models\Concerns\HasApproval;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A party clearance (user, 2026-12-10): the party's passports declared fully settled, each
 * done (Visa done or later) and paid, or returned with its charge paid and any extra refunded
 * or moved. It may carry a payment move that makes them paid, approved with it. Once approved
 * the passports are cleared (passport_entries.clearance_id): locked until the super admin
 * cancels the clearance. Written only through App\Services\Clearances.
 */
#[Fillable(['party_id', 'date', 'amount', 'note'])]
class Clearance extends Model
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
     * @return HasMany<ClearancePassport, $this>
     */
    public function passports(): HasMany
    {
        return $this->hasMany(ClearancePassport::class);
    }

    /**
     * The money moved to make its passports paid, if any.
     *
     * @return HasOne<PaymentMove, $this>
     */
    public function move(): HasOne
    {
        return $this->hasOne(PaymentMove::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
