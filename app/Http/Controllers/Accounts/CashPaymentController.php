<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\ApprovalStatus;
use App\Enums\CashPaymentType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Accounts\ListCashPaymentsRequest;
use App\Http\Requests\Accounts\StoreCashPaymentRequest;
use App\Http\Resources\CashPaymentResource;
use App\Models\CashPayment;
use App\Rules\PassportScanFile;
use App\Services\CashPaymentService;
use App\Services\ExpenseBillCopies;
use App\Support\Like;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Cash management: money paid to parties, owners and other payees.
 */
class CashPaymentController extends Controller
{
    /** Who prepared, edited, approved or returned an entry. */
    private const PEOPLE = ['creator:id,name', 'updater:id,name', 'approver:id,name', 'returner:id,name', 'canceller:id,name', 'openEditRequest'];

    public function __construct(
        private readonly CashPaymentService $payments,
        private readonly ExpenseBillCopies $copies,
    ) {}

    /**
     * Payments, newest first, with the total of every payment matching the
     * filters (all pages) in meta.totals.
     */
    public function index(ListCashPaymentsRequest $request): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', CashPayment::class);

        $filters = $request->validated();
        $search = trim((string) ($filters['q'] ?? ''));

        $query = CashPayment::query()
            ->when($filters['from'] ?? null, fn (Builder $q, string $from) => $q->where('date', '>=', $from))
            ->when($filters['to'] ?? null, fn (Builder $q, string $to) => $q->where('date', '<=', $to))
            ->when($filters['party_id'] ?? null, fn (Builder $q, int $id) => $q->where('party_id', $id))
            ->when($filters['recruitment_agent_id'] ?? null, fn (Builder $q, int $id) => $q->where('recruitment_agent_id', $id))
            ->when($filters['malaysia_agent_id'] ?? null, fn (Builder $q, int $id) => $q->where('malaysia_agent_id', $id))
            ->when($filters['payee_type'] ?? null, fn (Builder $q, string $type) => $q->where('payee_type', $type))
            ->when($filters['payment_type'] ?? null, fn (Builder $q, string $type) => $q->where('payment_type', $type))
            ->when($filters['payment_method'] ?? null, fn (Builder $q, string $method) => $q->where('payment_method', $method))
            ->when($filters['expense_category'] ?? null, fn (Builder $q, string $key) => $q->where('expense_category', $key))
            // Cancelled entries stay on record but out of the list unless asked for.
            ->when($filters['status'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status),
                fn (Builder $q) => $q->where('status', '!=', ApprovalStatus::Cancelled->value))
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($search) {
                $pattern = Like::contains($search);
                $q->where('payment_no', 'like', $pattern)
                    ->orWhere('payee_name', 'like', $pattern)
                    ->orWhere('purpose', 'like', $pattern)
                    ->orWhere('bill_no', 'like', $pattern)
                    ->orWhereHas('party', fn (Builder $p) => $p->where('name', 'like', $pattern)->orWhere('code', 'like', $pattern));
            }));

        // Totals count approved entries only (what is in the books); pending ones separately.
        $pending = (clone $query)->where('status', ApprovalStatus::Pending->value)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(amount), 0) as amount')
            ->toBase()
            ->first();

        $totals = (clone $query)->where('status', ApprovalStatus::Approved->value)
            ->selectRaw('COUNT(*) as count, COALESCE(SUM(amount), 0) as amount')
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_method = 'cash' THEN amount END), 0) as cash")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_method = 'bank' THEN amount END), 0) as bank")
            ->selectRaw("COALESCE(SUM(CASE WHEN payment_method = 'mobile_banking' THEN amount END), 0) as mobile_banking")
            ->toBase()
            ->first();

        $payments = $query
            ->with(['party', 'agent', 'malaysiaAgent', 'companyBankAccount', 'refundPassports.passport:id,entry_no,passport_name,passport_number', ...self::PEOPLE])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15))
            ->withQueryString();

        return CashPaymentResource::collection($payments)->additional([
            'meta' => ['totals' => [
                'count' => (int) $totals->count,
                'amount' => round((float) $totals->amount, 2),
                'cash' => round((float) $totals->cash, 2),
                'bank' => round((float) $totals->bank, 2),
                'mobile_banking' => round((float) $totals->mobile_banking, 2),
            ], 'pending' => [
                'count' => (int) $pending->count,
                'amount' => round((float) $pending->amount, 2),
            ]],
        ]);
    }

    public function show(CashPayment $cashPayment): CashPaymentResource
    {
        Gate::authorize('view', $cashPayment);

        return new CashPaymentResource($cashPayment->load(['party', 'agent', 'malaysiaAgent', 'companyBankAccount', 'refundPassports.passport:id,entry_no,passport_name,passport_number', ...self::PEOPLE]));
    }

    public function store(StoreCashPaymentRequest $request): CashPaymentResource
    {
        Gate::authorize('create', CashPayment::class);

        $payment = $this->payments->create($request->validated(), $request->user());

        return new CashPaymentResource($payment->load(['party', 'agent', 'malaysiaAgent', 'companyBankAccount', 'refundPassports.passport:id,entry_no,passport_name,passport_number', ...self::PEOPLE]));
    }

    public function update(StoreCashPaymentRequest $request, CashPayment $cashPayment): CashPaymentResource
    {
        Gate::authorize('update', $cashPayment);

        $payment = $this->payments->update($cashPayment, $request->validated(), $request->user());
        // No longer an expense: its bill copy goes.
        if ($payment->payment_type !== CashPaymentType::Expense) {
            $this->copies->remove($payment);
        }

        return new CashPaymentResource($payment->load(['party', 'agent', 'malaysiaAgent', 'companyBankAccount', 'refundPassports.passport:id,entry_no,passport_name,passport_number', ...self::PEOPLE]));
    }

    public function destroy(CashPayment $cashPayment): Response
    {
        Gate::authorize('delete', $cashPayment);

        $path = $cashPayment->bill_copy_path;
        $this->payments->delete($cashPayment);
        $this->copies->forget($path);

        return response()->noContent();
    }

    /**
     * The expense's bill copy, inline (or ?download=1 as a file).
     */
    public function billCopy(Request $request, CashPayment $cashPayment): StreamedResponse|JsonResponse
    {
        Gate::authorize('view', $cashPayment);

        if (! $this->copies->exists($cashPayment)) {
            return response()->json(['message' => 'This payment has no bill copy.'], 404);
        }

        $headers = [
            'Content-Type' => $cashPayment->bill_copy_mime,
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ];
        $name = $cashPayment->bill_copy_original_name ?: basename($cashPayment->bill_copy_path);

        return $request->boolean('download')
            ? $this->copies->disk()->download($cashPayment->bill_copy_path, $name, $headers)
            : $this->copies->disk()->response($cashPayment->bill_copy_path, $name, $headers);
    }

    /**
     * Upload (or replace) an expense's bill copy (user, 2026-12-24): optional, a JPG, PNG or PDF
     * of at most 5 MB, while the payment may still be edited.
     */
    public function storeBillCopy(Request $request, CashPayment $cashPayment): CashPaymentResource
    {
        Gate::authorize('update', $cashPayment);
        $this->assertExpense($cashPayment);
        $request->validate(['copy' => PassportScanFile::rules(true)], [
            'copy.required' => 'Choose the bill copy to upload.',
            'copy.mimes' => 'The bill copy must be a JPG, PNG or PDF.',
            'copy.max' => 'The bill copy must be 5 MB or smaller.',
        ]);

        $payment = $this->copies->attach($cashPayment, $request->file('copy'));

        return new CashPaymentResource($payment->load(['party', 'agent', 'malaysiaAgent', 'companyBankAccount', 'refundPassports.passport:id,entry_no,passport_name,passport_number', ...self::PEOPLE]));
    }

    /**
     * Remove an expense's bill copy, while the payment may still be edited.
     */
    public function destroyBillCopy(CashPayment $cashPayment): CashPaymentResource
    {
        Gate::authorize('update', $cashPayment);

        $payment = $this->copies->remove($cashPayment);

        return new CashPaymentResource($payment->load(['party', 'agent', 'malaysiaAgent', 'companyBankAccount', 'refundPassports.passport:id,entry_no,passport_name,passport_number', ...self::PEOPLE]));
    }

    private function assertExpense(CashPayment $payment): void
    {
        if ($payment->payment_type !== CashPaymentType::Expense) {
            throw ValidationException::withMessages(['copy' => 'Only an expense has a bill copy.']);
        }
    }
}
