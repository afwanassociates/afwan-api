<?php

namespace App\Policies;

use App\Models\ExpenseType;
use App\Models\User;
use App\Support\Permissions;

/**
 * The accounts head adds, renames and (de)activates expense types (Settings → Permissions:
 * Expense Types); the accounts team picks one on an expense payment or an owner loan bill.
 */
class ExpenseTypePolicy
{
    public function manage(User $user): bool
    {
        return Permissions::allows($user, 'accounts.expense_types');
    }

    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    public function update(User $user, ExpenseType $type): bool
    {
        return $this->manage($user);
    }
}
