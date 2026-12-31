<?php

namespace App\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * An expense type from the list: an active one, or the entry's own when editing (it may have
 * been deactivated since).
 */
class ExpenseTypeRule
{
    public static function activeOr(?string $current): Exists
    {
        return Rule::exists('expense_types', 'key')->where(fn ($q) => $q->where('is_active', true)
            ->when($current, fn ($q, $key) => $q->orWhere('key', $key)));
    }
}
