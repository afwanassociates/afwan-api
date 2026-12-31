<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One passport of a payment move: + moved in, - moved out. */
#[Fillable(['passport_entry_id', 'amount'])]
class PaymentMoveLine extends Model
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

    /**
     * @return BelongsTo<PaymentMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(PaymentMove::class, 'payment_move_id');
    }
}
