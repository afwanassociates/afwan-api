<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One passport of a clearance, with its money as at approval (price or return charge, paid,
 * refunded) for the clearance letter.
 */
#[Fillable(['passport_entry_id', 'kind', 'stage_label', 'price', 'paid', 'refunded'])]
class ClearancePassport extends Model
{
    public const DONE = 'done';

    public const RETURNED = 'returned';

    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'paid' => 'decimal:2',
            'refunded' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<PassportEntry, $this>
     */
    public function passport(): BelongsTo
    {
        return $this->belongsTo(PassportEntry::class, 'passport_entry_id')->withTrashed();
    }

    /**
     * @return BelongsTo<Clearance, $this>
     */
    public function clearance(): BelongsTo
    {
        return $this->belongsTo(Clearance::class);
    }
}
