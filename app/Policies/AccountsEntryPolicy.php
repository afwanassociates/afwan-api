<?php

namespace App\Policies;

use App\Enums\ApprovalStatus;
use App\Enums\UserRole;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\CashTransfer;
use App\Models\Clearance;
use App\Models\OwnerLoanBill;
use App\Models\PartyTransaction;
use App\Models\PaymentMove;
use App\Models\User;
use App\Support\Permissions;
use Illuminate\Auth\Access\Response;

/**
 * Shared rules of the accounts entries that need approval (cash receipts,
 * payments, transfers, hand-entered ledger lines):
 *
 * - the accounts team (accounts, accounts head) prepares them;
 * - a pending or returned entry may be edited or deleted by whoever prepared
 *   it, or by an approver; an approved entry is locked for everyone (it is
 *   corrected through an edit request, App\Services\EntryEdits);
 * - the accounts head (Settings → Permissions: accounts.approve) approves or
 *   returns the accounts staff's pending entries; an entry an accounts head
 *   prepared or last edited goes to the super admin instead; nobody approves
 *   an entry they prepared or last edited; admins only look;
 * - an approved entry is never returned.
 */
abstract class AccountsEntryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(...UserRole::accountsTeam());
    }

    public function view(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): bool
    {
        return $this->viewAny($user);
    }

    /** Prepare an entry (Settings → Permissions; the accounts team by default). */
    public function create(User $user): bool
    {
        return Permissions::allows($user, 'accounts.prepare');
    }

    public function update(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): Response
    {
        return $this->change($user, $entry, 'edit');
    }

    public function delete(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): Response
    {
        return $this->change($user, $entry, 'delete');
    }

    public function approve(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): Response
    {
        if (! $entry->isPending()) {
            return Response::deny('Only pending entries can be approved.');
        }

        if ($entry->isPreparedBy($user)) {
            return Response::deny($user->role === UserRole::AccountsHead
                ? 'You prepared or edited this entry, so the super admin approves it.'
                : 'You prepared or edited this entry, so someone else must approve it.');
        }

        return $this->decides($user, $entry);
    }

    /**
     * Who decides a pending entry: the super admin when an accounts head prepared or last
     * edited it, otherwise the accounts head (accounts.approve).
     */
    private function decides(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): Response
    {
        if ($entry->isPreparedByHead()) {
            return $user->role === UserRole::SuperAdmin
                ? Response::allow()
                : Response::deny('An accounts head prepared or edited this entry, so the super admin approves it.');
        }

        return Permissions::allows($user, 'accounts.approve')
            ? Response::allow()
            : Response::deny('Only the accounts & finance head approves the accounts staff\'s entries.');
    }

    public function sendBack(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): Response
    {
        return match ($entry->status) {
            ApprovalStatus::Pending => $this->decides($user, $entry),
            ApprovalStatus::Approved => Response::deny('An approved entry is not returned: ask to edit it (Request edit).'),
            ApprovalStatus::Rejected => Response::deny('This entry was already returned.'),
            ApprovalStatus::Cancelled => Response::deny('This entry was cancelled.'),
        };
    }

    protected function change(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry, string $verb): Response
    {
        if (! $this->viewAny($user)) {
            return Response::deny();
        }

        if ($entry->isApproved()) {
            return Response::deny('Approved entries are locked. Use Request edit to correct it.');
        }

        if ($entry->isCancelled()) {
            return Response::deny('Cancelled entries are kept as they are, for the record.');
        }

        return $entry->created_by === $user->id || Permissions::allows($user, 'accounts.approve')
            ? Response::allow()
            : Response::deny("Only the person who prepared this entry, or an approver, can {$verb} it.");
    }
}
