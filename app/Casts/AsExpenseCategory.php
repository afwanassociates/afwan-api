<?php

namespace App\Casts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * expense_category ↔ ExpenseCategoryValue (the key, with its name from the Expense Types list).
 *
 * @implements CastsAttributes<ExpenseCategoryValue|null, ExpenseCategoryValue|string|null>
 */
class AsExpenseCategory implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?ExpenseCategoryValue
    {
        return $value === null || $value === '' ? null : new ExpenseCategoryValue((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof ExpenseCategoryValue ? $value->value : ($value === null || $value === '' ? null : (string) $value);
    }
}
