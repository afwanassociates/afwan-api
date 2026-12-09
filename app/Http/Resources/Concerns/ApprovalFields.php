<?php

namespace App\Http\Resources\Concerns;

use App\Enums\EditRequestStatus;
use App\Enums\UserRole;
use Illuminate\Http\Request;

/**
 * The approval part of an accounts entry: status, who prepared, approved or
 * returned it, and what the current user may do with it.
 */
trait ApprovalFields
{
    /**
     * @return array<string, mixed>
     */
    protected function approvalFields(Request $request): array
    {
        $user = $request->user();

        return [
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'prepared_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'updated_by' => $this->whenLoaded('updater', fn () => $this->updater?->name),
            'approved_by' => $this->whenLoaded('approver', fn () => $this->approver?->name),
            'approved_at' => $this->approved_at,
            'returned_by' => $this->whenLoaded('returner', fn () => $this->returner?->name),
            'returned_at' => $this->returned_at,
            'return_reason' => $this->return_reason,
            // Cancelled with the super admin's approval: kept on record, out of the books.
            'cancelled_by' => $this->whenLoaded('canceller', fn () => $this->canceller?->name),
            'cancelled_at' => $this->cancelled_at,
            'cancel_reason' => $this->cancel_reason,
            // An approved cash entry is corrected through an edit request (App\Services\EntryEdits).
            'edit_request' => $this->whenLoaded('openEditRequest', fn () => $this->openEditRequest ? [
                'id' => $this->openEditRequest->id,
                'kind' => $this->openEditRequest->kind,
                'status' => $this->openEditRequest->status->value,
                'status_label' => $this->openEditRequest->statusLabel(),
                'reason' => $this->openEditRequest->reason,
                'return_reason' => $this->openEditRequest->return_reason,
            ] : null),
            'can' => [
                'request_edit' => $this->resource->relationLoaded('openEditRequest')
                    && $this->isApproved()
                    && $this->openEditRequest === null
                    && (bool) $user?->hasRole(...UserRole::accountsTeam()),
                'request_cancel' => $this->resource->relationLoaded('openEditRequest')
                    && $this->isApproved()
                    && $this->openEditRequest === null
                    && (bool) $user?->hasRole(...UserRole::accountsTeam()),
                'submit_edit' => $this->resource->relationLoaded('openEditRequest')
                    && ! $this->openEditRequest?->isCancel()
                    && $this->openEditRequest?->status === EditRequestStatus::Granted
                    && (bool) $user?->hasRole(...UserRole::accountsTeam()),
                'update' => (bool) $user?->can('update', $this->resource),
                'delete' => (bool) $user?->can('delete', $this->resource),
                'approve' => (bool) $user?->can('approve', $this->resource),
                'send_back' => (bool) $user?->can('sendBack', $this->resource),
            ],
        ];
    }
}
