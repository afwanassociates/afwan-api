<?php

namespace App\Models\Concerns;

use App\Enums\ApprovalStatus;
use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An accounts entry that needs approval: status, who prepared, last edited,
 * approved or returned it. Approve and return through App\Services\ApprovalService.
 *
 * @property ApprovalStatus $status
 */
trait HasApproval
{
    /** isPreparedByHead(), worked out once per loaded entry (the queue asks it per action). */
    private ?bool $preparedByHeadMemo = null;

    public function initializeHasApproval(): void
    {
        $this->mergeCasts([
            'status' => ApprovalStatus::class,
            'approved_at' => 'datetime',
            'returned_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ]);
    }

    public function isApproved(): bool
    {
        return $this->status === ApprovalStatus::Approved;
    }

    public function isCancelled(): bool
    {
        return $this->status === ApprovalStatus::Cancelled;
    }

    public function isPending(): bool
    {
        return $this->status === ApprovalStatus::Pending;
    }

    /**
     * Whether the user prepared or last edited this entry (and so may not approve it).
     */
    public function isPreparedBy(User $user): bool
    {
        return $this->created_by === $user->id || $this->updated_by === $user->id;
    }

    /**
     * Whether an accounts head prepared or last edited this entry: then the super admin approves
     * it (nobody approves their own entry); the accounts head approves the rest.
     */
    public function isPreparedByHead(): bool
    {
        $ids = array_values(array_filter([$this->created_by, $this->updated_by]));

        return $this->preparedByHeadMemo ??= $ids !== []
            && User::query()->whereKey($ids)->where('role', UserRole::AccountsHead->value)->exists();
    }

    /**
     * Only the entries an accounts head prepared or last edited ($byHead), or only the others.
     *
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function preparedByHead(Builder $query, bool $byHead = true): void
    {
        $heads = User::query()->select('id')->where('role', UserRole::AccountsHead->value);
        $created = $this->qualifyColumn('created_by');
        $updated = $this->qualifyColumn('updated_by');

        if ($byHead) {
            $query->where(fn (Builder $q) => $q->whereIn($created, $heads)->orWhereIn($updated, $heads));
        } else {
            $query->where(fn (Builder $q) => $q->whereNull($created)->orWhereNotIn($created, $heads))
                ->where(fn (Builder $q) => $q->whereNull($updated)->orWhereNotIn($updated, $heads));
        }
    }

    /**
     * @param  Builder<static>  $query
     */
    #[Scope]
    protected function approved(Builder $query): void
    {
        $query->where($this->qualifyColumn('status'), ApprovalStatus::Approved->value);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function returner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'returned_by');
    }
}
