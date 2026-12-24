<?php

namespace App\Http\Controllers\Accounts;

use App\Http\Controllers\Controller;
use App\Models\CashPayment;
use App\Models\ExpenseType;
use App\Models\OwnerLoanBill;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * What expenses are spent on (user, 2026-12-14): the accounts head's list, and the dropdown of
 * active types. Never deleted: deactivate one (old entries keep it).
 */
class ExpenseTypeController extends Controller
{
    /**
     * Every type, active and inactive, with how many entries use it.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('manage', ExpenseType::class);

        $payments = CashPayment::query()->whereNotNull('expense_category')
            ->selectRaw('expense_category, count(*) as n')->groupBy('expense_category')->pluck('n', 'expense_category');
        $bills = OwnerLoanBill::query()->whereNotNull('expense_category')
            ->selectRaw('expense_category, count(*) as n')->groupBy('expense_category')->pluck('n', 'expense_category');

        $types = ExpenseType::query()->orderBy('sort_order')->get()
            ->map(fn (ExpenseType $t) => [
                ...$this->row($t),
                'entries_count' => (int) ($payments[$t->key] ?? 0) + (int) ($bills[$t->key] ?? 0),
            ]);

        return response()->json(['data' => $types]);
    }

    /**
     * The active types, in list order (the dropdowns).
     */
    public function lookup(): JsonResponse
    {
        $types = ExpenseType::query()->active()->orderBy('sort_order')->get()
            ->map(fn (ExpenseType $t) => ['value' => $t->key, 'label' => $t->label]);

        return response()->json(['data' => $types]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('create', ExpenseType::class);

        $data = $request->validate($this->rules(), $this->messages());

        $type = new ExpenseType(['label' => trim($data['label'])]);
        $type->is_active = true;
        $type->created_by = $request->user()->id;
        $type->save();

        return response()->json(['data' => $this->row($type)], 201);
    }

    public function update(Request $request, ExpenseType $expenseType): JsonResponse
    {
        Gate::authorize('update', $expenseType);

        $data = $request->validate([
            ...array_map(fn (array $rules) => ['sometimes', ...$rules], $this->rules($expenseType)),
            'is_active' => ['sometimes', 'boolean'],
        ], $this->messages());

        if (array_key_exists('label', $data)) {
            $expenseType->label = trim($data['label']);
        }
        if (array_key_exists('is_active', $data)) {
            $expenseType->is_active = (bool) $data['is_active'];
        }
        $expenseType->save();

        return response()->json(['data' => $this->row($expenseType)]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(?ExpenseType $type = null): array
    {
        return [
            'label' => ['required', 'string', 'max:100', Rule::unique('expense_types', 'label')->ignore($type)],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        return [
            'label.required' => 'Enter the expense type name.',
            'label.unique' => 'This expense type already exists.',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function row(ExpenseType $type): array
    {
        return [
            'id' => $type->id,
            'key' => $type->key,
            'label' => $type->label,
            'is_active' => $type->is_active,
        ];
    }
}
