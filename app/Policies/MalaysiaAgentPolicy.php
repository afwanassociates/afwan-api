<?php

namespace App\Policies;

use App\Enums\UserRole;
use App\Models\MalaysiaAgent;
use App\Models\User;
use App\Support\Permissions;

/**
 * The accounts team adds, edits and (de)activates Malaysia agents (Settings → Permissions:
 * Malaysia Agents) and picks one on a cash payment; Malaysia Agent Payments shows what each
 * was paid (read-only).
 */
class MalaysiaAgentPolicy
{
    /**
     * Search active agents for the cash payment dropdown.
     */
    public function lookup(User $user): bool
    {
        return $user->hasRole(...UserRole::accountsTeam());
    }

    public function manage(User $user): bool
    {
        return Permissions::allows($user, 'accounts.malaysia_agents');
    }

    public function create(User $user): bool
    {
        return $this->manage($user);
    }

    public function update(User $user, MalaysiaAgent $agent): bool
    {
        return $this->manage($user);
    }

    public function viewPayments(User $user): bool
    {
        return Permissions::allows($user, 'accounts.malaysia_agent_payments');
    }
}
