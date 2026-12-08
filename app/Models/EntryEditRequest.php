<?php

namespace App\Models;

use App\Enums\EditRequestStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * A request to edit an approved cash receipt, payment or transfer, and the corrected
 * entry (changes, the same data its edit form sends) once the team has saved it. Run
 * through App\Services\EntryEdits.
 *
 * @property EditRequestStatus $status
 * @property array<string, mixed>|null $changes
 */
class EntryEditRequest extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EditRequestStatus::class,
            'changes' => 'array',
            'requested_at' => 'datetime',
            'granted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return in_array($this->status->value, EditRequestStatus::open(), true);
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function entry(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function granter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'granted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function submitter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function decider(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
