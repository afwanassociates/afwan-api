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
class PaymentMovePolicy extends AccountsEntryPolicy
{
    public function view(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry): bool
    {
        return $user->hasRole(...UserRole::accountsTeam(), ...UserRole::approvers());
    }

    /** A clearance's move is changed only with its clearance. */
    protected function change(User $user, CashReceipt|CashPayment|CashTransfer|PartyTransaction|OwnerLoanBill|PaymentMove|Clearance $entry, string $verb): Response
    {
        if ($entry instanceof PaymentMove && $entry->clearance_id !== null) {
            return Response::deny("This move belongs to a clearance: {$verb} the clearance instead.");
        }

        return parent::change($user, $entry, $verb);
    }

    public function cancel(User $user, PaymentMove|Clearance $entry): Response
    {
        if ($entry instanceof PaymentMove && $entry->clearance_id !== null) {
            return Response::deny('This move belongs to a clearance: cancel the clearance instead.');
        }

        return $user->role === UserRole::SuperAdmin && $entry->isApproved()
            ? Response::allow()
            : Response::deny('Only the super admin cancels an approved entry.');
    }
}
