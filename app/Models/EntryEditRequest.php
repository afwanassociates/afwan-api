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
 * A cancel request (kind "cancel") has no draft: the super admin approves or declines it.
 * Once approved, applied_changes keeps what changed (field, from, to) and snapshot the entry
 * as it was, for checking later.
 *
 * @property EditRequestStatus $status
 * @property string $kind
 * @property array<string, mixed>|null $changes
 * @property list<array{field: string, from: string, to: string}>|null $applied_changes
 * @property array<string, mixed>|null $snapshot
 */
class EntryEditRequest extends Model
{
    public const KIND_EDIT = 'edit';

    public const KIND_CANCEL = 'cancel';

    protected $guarded = [];

    public function isCancel(): bool
    {
        return $this->kind === self::KIND_CANCEL;
    }

    /** The status in words, for its kind ("Cancel requested", "Edit approved"…). */
    public function statusLabel(): string
    {
        $label = $this->status->label();

        return $this->isCancel() ? str_replace('Edit', 'Cancel', $label) : $label;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EditRequestStatus::class,
            'changes' => 'array',
            'applied_changes' => 'array',
            'snapshot' => 'array',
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
