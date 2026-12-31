<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * What an expense was spent on (user, 2026-12-14): the accounts head's list on the Expense Types
 * page; "Other" payees' payments and owner loan bills store its key (expense_category). Never
 * deleted: deactivate one. The key is made once from the first name and never changes, so
 * renaming a type renames it on every old entry too.
 */
#[Fillable(['label'])]
class ExpenseType extends Model
{
    /** @var array<string, string>|null key → label, for this request */
    protected static ?array $labels = null;

    protected static function booted(): void
    {
        static::creating(function (self $type) {
            $type->key ??= static::newKey($type->label);
            $type->sort_order = (int) static::query()->max('sort_order') + 10;
        });
        static::saved(fn () => static::$labels = null);
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'sort_order' => 'integer'];
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * The name of a type by its key (the key itself when unknown).
     */
    public static function labelFor(?string $key): ?string
    {
        if ($key === null) {
            return null;
        }
        static::$labels ??= static::query()->pluck('label', 'key')->all();

        return static::$labels[$key] ?? $key;
    }

    /**
     * "Bank charges" → "bank_charges" (letters, digits and _; up to 30), unique.
     */
    protected static function newKey(string $label): string
    {
        $base = substr(Str::slug(Str::ascii($label), '_'), 0, 26) ?: 'type';
        $key = $base;
        for ($n = 2; static::query()->where('key', $key)->exists(); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }
}
