<?php

namespace App\Casts;

use App\Models\ExpenseType;

/**
 * A stored expense type key (expense_category), with its current name from the Expense Types
 * list: ->value is the key, ->label() the name (as the fixed enum had).
 */
final class ExpenseCategoryValue
{
    public function __construct(public readonly string $value) {}

    public function label(): string
    {
        return (string) ExpenseType::labelFor($this->value);
    }
}
