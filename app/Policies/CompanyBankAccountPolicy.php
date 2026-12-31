<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\CompanyBankAccount;
use App\Models\User;
use App\Support\Permissions;

/**
 * The accounts head adds, edits and (de)activates our bank accounts (Settings → Permissions:
 * Bank Accounts); the accounts team picks one on a bank payment or receipt.
 */
class CompanyBankAccountPolicy
{
    /**
     * The active accounts for the payment and receipt dropdowns.
     */
    public function lookup(User $user): bool
    {
        return $user->hasRole(...UserRole::accountsTeam());
    }

    public function manage(User $user): bool
    {
        return Permissions::allows($user, 'accounts.bank_accounts');
    }

    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    public function update(User $user, CompanyBankAccount $account): bool
    {
        return $this->manage($user);
    }
}
