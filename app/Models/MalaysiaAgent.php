<?php

namespace App\Models;

use App\Support\Normalize;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Malaysia agent (user, 2026-12-13): the accounts team keeps the list and pays them by
 * cash payments (payee_type "malaysia_agent"), part payments only, no rate, like recruitment
 * agents. Never deleted: deactivated instead.
 *
 * code, is_active and created_by are not fillable: the code (MA-001) is given once on insert.
 */
#[Fillable(['name', 'phone', 'address', 'notes'])]
class MalaysiaAgent extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (MalaysiaAgent $agent) {
            if ($agent->code === null) {
                $agent->assignCode();
            }
        });
    }

    /**
     * The next MA-### number. Save inside a transaction: the lock keeps two agents saved at
     * once from getting the same number.
     */
    public function assignCode(): void
    {
        $last = static::query()->lockForUpdate()->pluck('code')
            ->map(fn (string $code) => (int) preg_replace('/\D/', '', $code))
            ->max() ?? 0;

        $this->code = 'MA-'.str_pad((string) ($last + 1), 3, '0', STR_PAD_LEFT);
    }

    protected function name(): Attribute
    {
        return Attribute::make(set: fn (?string $value) => Normalize::name($value));
    }

    /**
     * @param  Builder<MalaysiaAgent>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * "Name (MA-001)", as shown on cash payments and in the cash book.
     */
    public function label(): string
    {
        return "{$this->name} ({$this->code})";
    }

    /**
     * @return HasMany<CashPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(CashPayment::class);
    }
}
