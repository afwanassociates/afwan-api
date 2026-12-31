<?php

namespace App\Http\Controllers\Accounts;

use App\Enums\ApprovalStatus;
use App\Enums\BusinessType;
use App\Http\Controllers\Controller;
use App\Models\Clearance;
use App\Models\Company;
use App\Models\Party;
use App\Models\PartyCompanyRate;
use App\Models\PassportEntry;
use App\Support\PartyBalance;
use App\Support\PassportMoney;
use App\Support\PassportPricing;
use App\Support\PassportSearch;
use App\Support\ReferenceMoney;
use App\Support\StepCharges;
use App\Support\Workflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The payment report (accounts head and super admin), by reference, then
 * company, then passport:
 *
 * - each reference (the party who gave the passports) with its totals;
 * - each company of that reference with the amount the reference paid for it
 *   (the receipts' company lines: received = approved, waiting = pending or
 *   returned) and its passport counts;
 * - each reference's receipts, one amount each (the page shows money per party
 *   and company only, not per passport: user, 2026-12-06);
 * - each passport with its status, price, due and the receipts behind it. A
 *   receipt belongs to the reference, not to single passports (user, 2026-12-19): a
 *   passport's amount is the part of that money paying for it, step by step
 *   (App\Support\ReferenceMoney); what no passport owes yet is the reference's advance.
 *
 * Step payments (App\Support\StepCharges, user 2026-12-10): due_now is what its done steps
 * cost less what was paid and waits (never below 0); due is what is left of the whole price.
 *
 * Price (App\Support\PassportPricing): locked on the passport. A passport's due
 * = price - its received and waiting shares; a returned passport costs its return charge
 * (what was paid for it shows as a credit); one without a price has no due.
 * Company, reference and summary dues add up the passports' dues (null when no
 * passport has one).
 *
 * Status as on a party's ledger: paid (an approved full payment), pending (the
 * full payment waits for approval or was returned), part paid or unpaid; a
 * passport returned to its owner is "returned" instead, left out of the
 * passport total and the other statuses. Money already received for a returned
 * passport stays on its receipt and becomes the reference's credit
 * (returned_credit), to refund or use against other passports.
 *
 * Filters: q (name, passport number or entry no), reference_id, company_id,
 * status. Counts and amounts cover every filter except status, so the status
 * tabs keep their numbers; status picks the references, companies and
 * passports listed. Paginated by reference.
 */
class PaymentReportController extends Controller
{
    /** The statuses that make up the passport total. */
    private const STATUSES = ['paid', 'pending', 'part_paid', 'unpaid'];

    private const RETURNED = 'returned';

    private StepCharges $steps;

    private ReferenceMoney $money;

    /** @var array<int, string> passport id => payment status */
    private array $statuses = [];

    public function __invoke(Request $request, Workflow $workflow, StepCharges $steps): JsonResponse
    {
        $this->steps = $steps;
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'reference_id' => ['nullable', 'integer', Rule::exists('parties', 'id')],
            'company_id' => ['nullable', 'integer', Rule::exists('companies', 'id')],
            'status' => ['nullable', Rule::in([...self::STATUSES, self::RETURNED])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:300'],
            // The dashboard chart (user, 2026-12-21): the amounts only, without the passport and receipt lists.
            'brief' => ['nullable', 'boolean'],
        ]);
        $wanted = $filters['status'] ?? null;
        $base = $this->filtered($filters);
        // The references' money placed on their passports, and each passport's status by it.
        $light = (clone $base)->get(['passport_entries.id', 'passport_entries.reference_id', 'passport_entries.company_id', 'passport_entries.price',
            'passport_entries.current_stage', 'passport_entries.stage_status', 'passport_entries.current_return_id', 'passport_entries.return_charge', 'passport_entries.slip_charge', 'passport_entries.return_step']);
        $this->money = ReferenceMoney::of($light->pluck('reference_id')->unique()->map(fn ($id) => (int) $id)->values()->all());
        $this->statuses = $this->statuses($light);
        $onlyCompany = $filters['company_id'] ?? null;
        $paidByCompany = $this->paidByCompany($light->pluck('reference_id')->unique()->values()->all());

        // References with a passport matching every filter (status too).
        $page = Party::query()
            ->whereIn('id', $light->when($wanted, fn (Collection $c, string $s) => $c->filter(fn (PassportEntry $p) => $this->statuses[$p->id] === $s))
                ->pluck('reference_id')->unique()->values())
            ->orderBy('name')
            ->orderBy('id')
            ->paginate($filters['per_page'] ?? 20, ['id', 'code', 'name', 'kind', 'mobile'])
            ->withQueryString();
        $referenceIds = $page->getCollection()->pluck('id')->all();

        // Their passports (every filter but status), for the counts and the lists.
        $passports = (clone $base)
            ->whereIn('passport_entries.reference_id', $referenceIds)
            ->select('passport_entries.*')
            ->with(['company' => fn ($q) => $q->select('id', 'name', 'country_code', 'rate')])
            ->orderBy('passport_entries.entry_no')
            ->get();
        $receipts = $this->receipts($passports->pluck('id')->all());
        // Approved payment moves and refunds per passport, and the clearances (user, 2026-12-10).
        $extras = [
            'moved' => PassportMoney::movedOf($passports->pluck('id')->all()),
            'refunded' => PassportMoney::refundedOf($passports->pluck('id')->all()),
            'clearances' => Clearance::query()->whereIn('id', $passports->pluck('clearance_id')->filter()->unique()->values())->pluck('clearance_no', 'id'),
        ];
        $lines = $this->lineAmounts(fn (QueryBuilder $q) => $q->whereIn('r.party_id', $referenceIds)
            ->when($filters['company_id'] ?? null, fn (QueryBuilder $q, int $id) => $q->where('l.company_id', $id)))
            ->groupBy(fn (object $row) => "{$row->party_id}-{$row->company_id}");
        $partyReceipts = $this->partyReceipts($referenceIds, $filters['company_id'] ?? null);
        $referenceRates = PartyCompanyRate::query()->whereIn('party_id', $referenceIds)->get()
            ->keyBy(fn (PartyCompanyRate $r) => "{$r->party_id}-{$r->company_id}");

        // Each reference's balance: received, refunded, charged (user, 2026-12-31). The whole
        // reference's, also under a company filter: its money is not split by company.
        $balances = PartyBalance::of($referenceIds);

        $data = $page->getCollection()->map(function (Party $reference) use ($passports, $receipts, $extras, $paidByCompany, $onlyCompany, $lines, $partyReceipts, $referenceRates, $wanted, $workflow, $balances) {
            $mine = $passports->where('reference_id', $reference->id);
            $mineRows = $mine->map(fn (PassportEntry $p) => $this->passportRow($p, $receipts, $extras, $workflow));

            $companies = $mine->groupBy('company_id')
                ->map(function (Collection $rows, int|string $companyId) use ($reference, $receipts, $extras, $paidByCompany, $lines, $referenceRates, $wanted, $workflow) {
                    $all = $rows->map(fn (PassportEntry $p) => $this->passportRow($p, $receipts, $extras, $workflow))->values();
                    $listed = $wanted ? $all->where('status', $wanted)->values() : $all;
                    if ($listed->isEmpty()) {
                        return null;
                    }
                    $company = $rows->first()->company;
                    $amounts = self::amounts($lines->get("{$reference->id}-{$companyId}", collect()));
                    // The reference's money that pays for this company's passports.
                    $amounts = [...$amounts, ...Arr::only($paidByCompany["{$reference->id}-{$companyId}"] ?? ['paid_amount' => 0.0, 'pending_amount' => 0.0], ['paid_amount', 'pending_amount'])];
                    $own = $referenceRates->get("{$reference->id}-{$companyId}");

                    return [
                        'company' => [
                            'id' => (int) $companyId,
                            'name' => $company?->name,
                            'country_code' => $company?->country_code,
                        ],
                        'counts' => self::counts($all),
                        // The rates now (passports keep the price they were given).
                        'company_rate' => $company?->rate !== null ? (float) $company->rate : null,
                        'reference_rate' => $own !== null ? (float) $own->rate : null,
                        ...$amounts,
                        ...self::dues($all),
                        'passports' => $listed,
                    ];
                })
                ->filter()
                ->sortBy(fn (array $c) => mb_strtolower((string) $c['company']['name']))
                ->values();

            // Money no passport owes yet (all the reference's companies, so not under one company).
            $advance = $onlyCompany ? 0.0 : round($this->money->advance[$reference->id] ?? 0, 2);
            $advanceWaiting = $onlyCompany ? 0.0 : round(($this->money->advanceAll[$reference->id] ?? 0) - $advance, 2);

            return [
                'reference' => [
                    'id' => $reference->id,
                    'code' => $reference->code,
                    'name' => $reference->name,
                    'type_label' => $reference->kind?->label(),
                    'mobile' => $reference->mobile,
                ],
                'counts' => self::counts($mineRows),
                'paid_amount' => round($companies->sum('paid_amount') + $advance, 2),
                'pending_amount' => round($companies->sum('pending_amount') + $advanceWaiting, 2),
                'advance' => round($advance + $advanceWaiting, 2),
                // Received but not owed yet, as one amount for the reference (user, 2026-12-19:
                // not what an old receipt had split over its returned passports).
                'advance_held' => round($companies->sum(fn (array $c) => $paidByCompany["{$reference->id}-{$c['company']['id']}"]['held'] ?? 0)
                    + $advance + $advanceWaiting, 2),
                'price_total' => round($companies->sum('price_total'), 2),
                'slip_total' => round($companies->sum('slip_total'), 2),
                'slip_count' => (int) $companies->sum('slip_count'),
                'due' => self::sumKnown($companies->pluck('due')),
                'due_now' => self::sumKnown($companies->pluck('due_now')),
                'no_price' => (int) $companies->sum('no_price'),
                'balance' => $balances[$reference->id] ?? null,
                'companies' => $companies,
                // The party's receipts, newest first: one amount each (its company lines added up).
                'receipts' => $partyReceipts->get($reference->id, collect())->values(),
            ];
        });

        if ($request->boolean('brief')) {
            $data = $data->map(fn (array $row) => [
                ...Arr::except($row, ['receipts']),
                'companies' => $row['companies']->map(fn (array $c) => Arr::except($c, ['passports']))->values(),
            ]);
        }

        return response()->json([
            'data' => $data->values()->all(),
            'summary' => $this->summary($base, $light, $paidByCompany, $onlyCompany !== null),
            'filters' => [
                'reference' => $this->filterReference($filters['reference_id'] ?? null),
                'company' => isset($filters['company_id'])
                    ? Company::withTrashed()->select('id', 'name', 'country_code')->find($filters['company_id'])?->only(['id', 'name', 'country_code'])
                    : null,
            ],
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * @param  Collection<int, Collection<int, array<string, mixed>>>  $receipts
     * @param  array{moved: array<int, float>, refunded: array<int, float>, clearances: Collection<int, string>}  $extras
     * @return array<string, mixed>
     */
    private function passportRow(PassportEntry $p, Collection $receipts, array $extras, Workflow $workflow): array
    {
        $list = $receipts->get($p->id, collect())->values();
        $moved = $extras['moved'][$p->id] ?? 0.0;
        $refunded = $extras['refunded'][$p->id] ?? 0.0;
        // Its part of the reference's money: approved, and waiting for approval.
        $paid = round($this->money->approved[$p->id] ?? 0, 2);
        $pending = round(($this->money->all[$p->id] ?? 0) - $paid, 2);
        $price = PassportMoney::cost($p);
        $due = $price === null ? null : round($price - $paid - $pending, 2);
        $owed = $this->steps->dueCost($p);
        $status = $this->statuses[$p->id];

        return [
            'id' => $p->id,
            'entry_no' => $p->entry_no,
            'passport_name' => $p->passport_name,
            'passport_number' => $p->passport_number,
            'stage' => $p->current_return_id !== null ? 'Returned'
                : ($p->current_stage ? $workflow->label($p->current_stage) : null),
            'status' => $status,
            'is_returned' => $p->current_return_id !== null,
            'price' => $p->price !== null ? (float) $p->price : null,
            'price_source' => $p->price_source,
            // A returned passport's cost: its return charge, by the last step it reached.
            'return_charge' => $p->current_return_id !== null ? (float) ($p->return_charge ?? 0) : null,
            // The medical slip charge on top of the price (user, 2026-12-31).
            'slip_charge' => StepCharges::slipOf($p),
            'return_step_label' => $p->current_return_id !== null ? $this->steps->label($p->return_step) : null,
            // Step payments: the last step done, what the done steps cost and what of it is due.
            'step_label' => $this->steps->label($this->steps->reachedOf($p)),
            'owed_now' => $owed,
            'due_now' => $owed === null ? null : round(max(0.0, $owed - $paid - $pending), 2),
            'paid_amount' => $paid,
            'pending_amount' => $pending,
            'moved_amount' => $moved,
            'refunded_amount' => $refunded,
            'cleared' => $p->clearance_id !== null
                ? ['id' => $p->clearance_id, 'clearance_no' => $extras['clearances'][$p->clearance_id] ?? null]
                : null,
            // Negative: paid more than the price (or paid for a returned passport).
            'due' => $due,
            // Marked fully paid for less than its price.
            'short' => in_array($status, ['paid', 'pending'], true) && $due !== null && $due > 0.004,
            'receipts' => $list,
        ];
    }

    /** @return array{id: int, name: string, type: string|null, type_label: string|null}|null */
    private function filterReference(?int $id): ?array
    {
        $party = $id ? Party::query()->find($id, ['id', 'name', 'kind']) : null;

        return $party ? ['id' => $party->id, 'name' => $party->name, 'type' => $party->kind?->value, 'type_label' => $party->kind?->label()] : null;
    }

    /**
     * Passports with a reference, not deleted, matching the filters other than status.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<PassportEntry>
     */
    private function filtered(array $filters): Builder
    {
        $search = trim((string) ($filters['q'] ?? ''));

        return PassportEntry::query()
            ->whereNotNull('passport_entries.reference_id')
            ->when($filters['reference_id'] ?? null, fn (Builder $q, int $id) => $q->where('passport_entries.reference_id', $id))
            ->when($filters['company_id'] ?? null, fn (Builder $q, int $id) => $q->where('passport_entries.company_id', $id))
            // Digits only: the SL, exactly; else the name or passport number.
            ->when($search !== '', fn (Builder $q) => PassportSearch::apply($q, $search));
    }

    /**
     * Status counts over the filtered passports, and the money of their references.
     *
     * @param  Builder<PassportEntry>  $base
     * @param  Collection<int, PassportEntry>  $passports  the filtered passports
     * @param  array<string, array{paid_amount: float, pending_amount: float, held: float}>  $paidByCompany
     * @return array<string, int|float|null>
     */
    private function summary(Builder $base, Collection $passports, array $paidByCompany, bool $oneCompany): array
    {
        $statuses = $passports->countBy(fn (PassportEntry $p) => $this->statuses[$p->id]);
        // The (reference, company) pairs the filtered passports have.
        $pairs = (clone $base)
            ->whereColumn('passport_entries.reference_id', 'r.party_id')
            ->whereColumn('passport_entries.company_id', 'l.company_id')
            ->toBase();
        $amounts = self::amounts($this->lineAmounts(fn (QueryBuilder $q) => $q->whereExists($pairs)));
        $mine = collect($paidByCompany)->only($passports->map(fn (PassportEntry $p) => "{$p->reference_id}-{$p->company_id}")->unique()->all());
        $advance = $oneCompany ? 0.0 : array_sum($this->money->advance);
        $advanceWaiting = $oneCompany ? 0.0 : array_sum($this->money->advanceAll) - $advance;

        $costs = $passports->map(fn (PassportEntry $p) => [
            'cost' => PassportMoney::cost($p),
            'slip' => StepCharges::slipOf($p),
            'owed' => $this->steps->dueCost($p),
            'paid' => $this->money->all[$p->id] ?? 0.0,
            'returned' => $p->current_return_id !== null,
        ]);
        $known = $costs->filter(fn (array $c) => $c['cost'] !== null);
        // Money over the return charge: the party's credit.
        $credit = $known->filter(fn (array $c) => $c['returned'] && $c['paid'] - $c['cost'] > 0.004);

        return [
            'total' => (int) collect(self::STATUSES)->sum(fn (string $s) => (int) ($statuses[$s] ?? 0)),
            ...collect(self::STATUSES)->mapWithKeys(fn (string $s) => [$s => (int) ($statuses[$s] ?? 0)])->all(),
            'returned' => (int) ($statuses[self::RETURNED] ?? 0),
            'returned_paid' => $credit->count(),
            'returned_credit' => round((float) $credit->sum(fn (array $c) => $c['paid'] - $c['cost']), 2),
            ...$amounts,
            'paid_amount' => round((float) $mine->sum('paid_amount') + $advance, 2),
            'pending_amount' => round((float) $mine->sum('pending_amount') + $advanceWaiting, 2),
            'advance' => round($advance + $advanceWaiting, 2),
            // Received but not owed yet: for steps still to do, returned passports and advances.
            'advance_held' => round((float) $mine->sum('held') + $advance + $advanceWaiting, 2),
            // The visa price alone; the MYGRAM slip charges apart (user, 2026-12-31).
            'price_total' => round((float) $known->sum(fn (array $c) => $c['cost'] - $c['slip']), 2),
            'slip_total' => round((float) $costs->sum('slip'), 2),
            'slip_count' => $costs->filter(fn (array $c) => $c['slip'] > 0)->count(),
            'no_price' => $costs->count() - $known->count(),
            'due' => $known->isEmpty() ? null : round((float) $known->sum(fn (array $c) => $c['cost'] - $c['paid']), 2),
            'due_now' => $known->isEmpty() ? null : round((float) $known->sum(fn (array $c) => max(0.0, $c['owed'] - $c['paid'])), 2),
        ];
    }

    /**
     * Per "reference-company": its passports' part of the reference's money (every passport of
     * the company, deleted ones too, whatever the search).
     *
     * @param  list<int>  $referenceIds
     * @return array<string, array{paid_amount: float, pending_amount: float, held: float}>
     */
    private function paidByCompany(array $referenceIds): array
    {
        return PassportEntry::withTrashed()->whereIn('reference_id', $referenceIds)
            ->get(['id', 'reference_id', 'company_id', 'price', 'current_stage', 'stage_status',
                'current_return_id', 'return_charge', 'slip_charge', 'return_step', 'clearance_id', 'deleted_at'])
            ->groupBy(fn (PassportEntry $p) => "{$p->reference_id}-{$p->company_id}")
            ->map(function (Collection $rows) {
                $paid = (float) $rows->sum(fn (PassportEntry $p) => $this->money->approved[$p->id] ?? 0);

                return [
                    'paid_amount' => round($paid, 2),
                    'pending_amount' => round((float) $rows->sum(fn (PassportEntry $p) => $this->money->all[$p->id] ?? 0) - $paid, 2),
                    // Money (waiting too) over what the passports owe now; a cleared one is settled.
                    'held' => round((float) $rows->sum(fn (PassportEntry $p) => max(0.0, ($this->money->all[$p->id] ?? 0.0) - match (true) {
                        $p->clearance_id !== null => (float) PassportMoney::cost($p),
                        $p->trashed() => 0.0,
                        default => (float) $this->steps->dueCost($p),
                    })), 2),
                ];
            })->all();
    }

    /**
     * Receipt line totals per reference, company and approval status.
     *
     * @param  callable(QueryBuilder): mixed  $scope
     * @return Collection<int, object>
     */
    private function lineAmounts(callable $scope): Collection
    {
        $query = DB::table('cash_receipt_lines as l')
            ->join('cash_receipts as r', 'r.id', '=', 'l.cash_receipt_id')
            ->selectRaw('r.party_id, l.company_id, r.status, sum(l.amount) as total, count(*) as receipts')
            ->groupBy('r.party_id', 'l.company_id', 'r.status');
        $scope($query);

        return $query->get();
    }

    /**
     * @param  Collection<int, object>  $rows  rows of lineAmounts()
     * @return array{paid_amount: float, pending_amount: float, receipt_count: int}
     */
    private static function amounts(Collection $rows): array
    {
        $approved = ApprovalStatus::Approved->value;

        return [
            'paid_amount' => round((float) $rows->where('status', $approved)->sum('total'), 2),
            'pending_amount' => round((float) $rows->where('status', '!=', $approved)->sum('total'), 2),
            'receipt_count' => (int) $rows->sum('receipts'),
        ];
    }

    /**
     * A company's price total, how many passports have no price, and the due
     * (its passports' dues).
     *
     * @param  Collection<int, array<string, mixed>>  $passports  rows of passportRow()
     * @return array{price_total: float, slip_total: float, slip_count: int, no_price: int, due: float|null, due_now: float|null}
     */
    private static function dues(Collection $passports): array
    {
        return [
            'price_total' => round((float) $passports->sum(fn (array $p) => $p['is_returned'] ? ($p['return_charge'] ?? 0) : ($p['price'] ?? 0)), 2),
            // The MYGRAM slip charges on top of the price (user, 2026-12-31).
            'slip_total' => round((float) $passports->sum(fn (array $p) => $p['slip_charge'] ?? 0), 2),
            'slip_count' => $passports->filter(fn (array $p) => ($p['slip_charge'] ?? 0) > 0)->count(),
            'no_price' => $passports->filter(fn (array $p) => $p['due'] === null)->count(),
            'due' => self::sumKnown($passports->pluck('due')),
            'due_now' => self::sumKnown($passports->pluck('due_now')),
        ];
    }

    /**
     * The sum of the known values (null when none is known).
     *
     * @param  Collection<int, float|null>  $values
     */
    private static function sumKnown(Collection $values): ?float
    {
        $known = $values->filter(fn ($v) => $v !== null);

        return $known->isEmpty() ? null : round((float) $known->sum(), 2);
    }

    /**
     * Status counts; returned passports are counted apart (not in the total),
     * with how many of them have money on a receipt and how much (the credit).
     *
     * @param  Collection<int, array<string, mixed>>  $rows  rows of passportRow()
     * @return array<string, int|float>
     */
    private static function counts(Collection $rows): array
    {
        $returned = $rows->where('status', self::RETURNED);
        // Money over the return charge: the party's credit, to refund or move.
        $credit = fn (array $p) => $p['paid_amount'] + $p['pending_amount'] - ($p['return_charge'] ?? 0) - ($p['slip_charge'] ?? 0);
        $withMoney = $returned->filter(fn (array $p) => $credit($p) > 0.004);

        return [
            'total' => $rows->count() - $returned->count(),
            ...collect(self::STATUSES)->mapWithKeys(fn (string $s) => [$s => $rows->where('status', $s)->count()])->all(),
            'returned' => $returned->count(),
            'returned_paid' => $withMoney->count(),
            'returned_credit' => round((float) $withMoney->sum($credit), 2),
        ];
    }

    /**
     * Each party's receipts, newest first, with the receipt's amount: its company lines added up
     * (only the filtered company's line when filtered by company). The report shows money per
     * party, not per passport (user, 2026-12-06).
     *
     * @param  list<int>  $partyIds
     * @return Collection<int, Collection<int, array<string, mixed>>>
     */
    private function partyReceipts(array $partyIds, ?int $companyId): Collection
    {
        if ($partyIds === []) {
            return collect();
        }

        return DB::table('cash_receipts as r')
            // Receipts name no company now: the whole receipt (left out when filtered by company).
            ->leftJoin('cash_receipt_lines as l', 'l.cash_receipt_id', '=', 'r.id')
            ->whereIn('r.party_id', $partyIds)
            ->where('r.business_type', BusinessType::Recruitment->value)
            ->where('r.status', '!=', ApprovalStatus::Cancelled->value)
            ->when($companyId, fn (QueryBuilder $q, int $id) => $q->where('l.company_id', $id))
            ->groupBy('r.id', 'r.party_id', 'r.receipt_no', 'r.date', 'r.status', 'r.amount')
            ->orderByDesc('r.date')
            ->orderByDesc('r.id')
            ->selectRaw('r.id, r.party_id, r.receipt_no, r.date, r.status, coalesce(sum(l.amount), r.amount) as amount, coalesce(max(l.is_full_payment), 0) as is_full_payment')
            ->get()
            ->groupBy('party_id')
            ->map(fn (Collection $rows) => $rows->map(fn (object $r) => [
                'id' => (int) $r->id,
                'receipt_no' => $r->receipt_no,
                'date' => $r->date,
                'status' => $r->status,
                'is_full_payment' => (bool) $r->is_full_payment,
                'amount' => round((float) $r->amount, 2),
            ]));
    }

    /**
     * The receipts behind each passport, oldest first, with the passport's share.
     *
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, array<string, mixed>>>
     */
    private function receipts(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return DB::table('cash_receipt_passports as crp')
            ->join('cash_receipts as r', 'r.id', '=', 'crp.cash_receipt_id')
            ->join('cash_receipt_lines as l', 'l.id', '=', 'crp.cash_receipt_line_id')
            ->join('passport_entries as pe', 'pe.id', '=', 'crp.passport_entry_id')
            // Per line: how many passports, their prices' sum and how many have none.
            ->joinSub(PassportPricing::lineStats(), 'lc', 'lc.cash_receipt_line_id', '=', 'l.id')
            ->whereIn('crp.passport_entry_id', $ids)
            ->select('crp.passport_entry_id', 'crp.amount as share', 'r.id', 'r.receipt_no', 'r.date', 'r.status', 'l.amount', 'l.is_full_payment', 'lc.n')
            ->orderBy('r.date')
            ->orderBy('r.id')
            ->get()
            ->groupBy('passport_entry_id')
            ->map(fn (Collection $rows) => $rows->map(fn (object $r) => [
                'id' => (int) $r->id,
                'receipt_no' => $r->receipt_no,
                'date' => $r->date,
                'status' => $r->status,
                'is_full_payment' => (bool) $r->is_full_payment,
                // The company line's amount and how many passports share it.
                'line_amount' => (float) $r->amount,
                'line_passports' => (int) $r->n,
                // This passport's share of the line: equal, none over its due when saved.
                'share' => round((float) $r->share, 2),
            ]));
    }

    /**
     * The payment status of each passport: paid when an approved receipt marked it fully paid or
     * the reference's approved money covers its price; pending while that waits for approval.
     *
     * @param  Collection<int, PassportEntry>  $passports
     * @return array<int, string>
     */
    private function statuses(Collection $passports): array
    {
        // Passports on a line marked full payment: whether an approved receipt did it.
        $full = DB::table('cash_receipt_passports as crp')
            ->join('cash_receipt_lines as l', 'l.id', '=', 'crp.cash_receipt_line_id')
            ->join('cash_receipts as r', 'r.id', '=', 'crp.cash_receipt_id')
            ->where('l.is_full_payment', true)
            ->get(['crp.passport_entry_id', 'r.status'])
            ->groupBy('passport_entry_id')
            ->map(fn (Collection $rows) => $rows->contains('status', ApprovalStatus::Approved->value));

        return $passports->mapWithKeys(function (PassportEntry $p) use ($full) {
            $price = $p->price !== null ? (float) $p->price : null;
            $covers = fn (float $paid) => $price !== null && $paid > 0.004 && $price - $paid <= 0.004;
            $all = $this->money->all[$p->id] ?? 0.0;

            return [$p->id => match (true) {
                $p->current_return_id !== null => self::RETURNED,
                $full->get($p->id) === true, $covers($this->money->approved[$p->id] ?? 0.0) => 'paid',
                $full->has($p->id), $covers($all) => 'pending',
                $all > 0.004 => 'part_paid',
                default => 'unpaid',
            }];
        })->all();
    }
}
