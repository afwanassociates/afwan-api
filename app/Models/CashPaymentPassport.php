<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A returned passport a refund pays back, and how much. */
#[Fillable(['passport_entry_id', 'amount'])]
class CashPaymentPassport extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['amount' => 'decimal:2'];
    }

    /**
     * @return BelongsTo<PassportEntry, $this>
     */
    public function passport(): BelongsTo
    {
        return $this->belongsTo(PassportEntry::class, 'passport_entry_id')->withTrashed();
    }
}
