<?php

namespace App\Http\Controllers\BankAccounts;

use App\Http\Controllers\Controller;
use App\Http\Requests\BankAccounts\StoreCompanyBankAccountRequest;
use App\Http\Requests\BankAccounts\UpdateCompanyBankAccountRequest;
use App\Models\CompanyBankAccount;
use App\Support\BankLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * Our bank accounts (user, 2026-12-14): the accounts head's list, and the dropdown of active
 * accounts on a bank payment or receipt. Never deleted: deactivate one.
 */
class CompanyBankAccountController extends Controller
{
    /**
     * Every account, active and inactive.
     */
    public function index(): JsonResponse
    {
        Gate::authorize('manage', CompanyBankAccount::class);

        $accounts = CompanyBankAccount::query()->orderBy('bank_name')->orderBy('account_number')->get()
            ->map(fn (CompanyBankAccount $a) => $this->row($a));

        return response()->json(['data' => $accounts]);
    }

    /**
     * The active accounts (the payment and receipt dropdowns).
     */
    public function lookup(): JsonResponse
    {
        Gate::authorize('lookup', CompanyBankAccount::class);

        $accounts = CompanyBankAccount::query()->active()->orderBy('bank_name')->orderBy('account_number')->get()
            ->map(fn (CompanyBankAccount $a) => $a->summary());

        return response()->json(['data' => $accounts]);
    }

    public function store(StoreCompanyBankAccountRequest $request): JsonResponse
    {
        Gate::authorize('create', CompanyBankAccount::class);

        $account = new CompanyBankAccount($request->validated());
        $account->is_active = true;
        $account->created_by = $request->user()->id;
        $account->save();

        return response()->json(['data' => $this->row($account)], 201);
    }

    public function update(UpdateCompanyBankAccountRequest $request, CompanyBankAccount $bankAccount): JsonResponse
    {
        Gate::authorize('update', $bankAccount);

        $bankAccount->fill($request->safe()->except('is_active'));
        if ($request->has('is_active')) {
            $bankAccount->is_active = $request->boolean('is_active');
        }
        $bankAccount->save();

        return response()->json(['data' => $this->row($bankAccount)]);
    }

    /**
     * One account's ledger (user, 2026-12-14): approved bank receipts into it (money in) and
     * approved bank payments from it (money out), by date, with the running balance. Pending,
     * returned and cancelled entries do not count, like the cash book.
     */
    public function ledger(CompanyBankAccount $bankAccount, BankLedger $ledger): JsonResponse
    {
        Gate::authorize('manage', CompanyBankAccount::class);

        return response()->json(['data' => [
            'account' => $this->row($bankAccount),
            ...$ledger->for(fn ($q) => $q->where('company_bank_account_id', $bankAccount->id)),
        ]]);
    }

    /**
     * The outside bank accounts we dealt with (user, 2026-12-14): not ours, but money came from
     * them (a party's bank on a receipt) or went to them (a payee's bank on a payment). Read-only,
     * built from the approved bank entries, by account number.
     */
    public function outside(BankLedger $ledger): JsonResponse
    {
        Gate::authorize('manage', CompanyBankAccount::class);

        return response()->json(['data' => $ledger->outsideAccounts()]);
    }

    /**
     * One outside bank account's ledger: money in from it and money out to it.
     */
    public function outsideLedger(string $number, BankLedger $ledger): JsonResponse
    {
        Gate::authorize('manage', CompanyBankAccount::class);

        $account = $ledger->outsideAccounts()->firstWhere('account_number', strtoupper($number));
        abort_if($account === null, 404);

        return response()->json(['data' => [
            'account' => $account,
            ...$ledger->for(fn ($q) => $q->where('bank_account_number', $number)),
        ]]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(CompanyBankAccount $account): array
    {
        return [
            ...$account->summary(),
            'notes' => $account->notes,
            'is_active' => $account->is_active,
            'created_at' => $account->created_at?->toIso8601String(),
        ];
    }
}
