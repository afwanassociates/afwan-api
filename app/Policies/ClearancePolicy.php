<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\CashPayment;
use App\Models\CashReceipt;
use App\Models\CashTransfer;
use App\Models\Clearance;
use App\Models\OwnerLoanBill;
use App\Models\PartyTransaction;
use App\Models\PaymentMove;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Follows the approval rules of the other accounts entries: the accounts team prepares and
 * fixes it, an approver approves it, and approvers (admins too) may open it. Once approved only
 * the super admin cancels it (App\Http\Controllers\Accounts\SettlementController).
 */
class ClearancePolicy extends AccountsEntryPolicy
{
    public function view(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): bool
    {
        return $user->hasRole(...UserRole::accountsTeam(), ...UserRole::approvers());
    }

    public function cancel(User $user, PaymentMove|Clearance $entry): Response
    {
        return $user->role === UserRole::SuperAdmin && $entry->isApproved()
            ? Response::allow()
            : Response::deny('Only the super admin cancels an approved entry.');
    }
}
