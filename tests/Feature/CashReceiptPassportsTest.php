<?php

use App\Models\CashReceipt;
use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\User;
use App\Services\PassportReturnService;
use App\Support\PassportPricing;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * @param  array<int, array{company: Company, amount: int|float, passports: list<PassportEntry>, full?: bool}>  $lines
 * @return array<string, mixed>
 */
function passportReceipt(Party $party, array $lines, array $overrides = []): array
{
    return plainPartyReceipt($party, [
        'amount' => array_sum(array_column($lines, 'amount')),
        'companies' => array_map(fn (array $line) => [
            'company_id' => $line['company']->id,
            'amount' => $line['amount'],
            'is_full_payment' => $line['full'] ?? true,
            'passport_ids' => array_map(fn (PassportEntry $p) => $p->id, $line['passports']),
        ], $lines),
        ...$overrides,
    ]);
}

/**
 * @return array<string, mixed>
 */
function plainPartyReceipt(Party $party, array $overrides = []): array
{
    return [
        'date' => '2026-10-10',
        'party_type' => 'client',
        'party_id' => $party->id,
        'receipt_type' => 'cash',
        'business_type' => 'recruitment',
        'country_code' => 'MY',
        'amount' => 2500,
        'payment_method' => 'cash',
        ...$overrides,
    ];
}

describe('cash receipts paying for passports', function () {
    beforeEach(function () {
        // The companies have a standard rate: cash is received only against priced passports.
        Sanctum::actingAs(User::factory()->accounts()->create());
        $this->party = Party::factory()->agency()->create();
        $this->alNoor = Company::factory()->create(['name' => 'Al Noor', 'country_code' => 'MY', 'rate' => 20000]);
        $this->gulf = Company::factory()->create(['name' => 'Gulf Star', 'country_code' => 'MY', 'rate' => 20000]);
        $this->riyadh = Company::factory()->create(['name' => 'Riyadh Co', 'country_code' => 'SA', 'rate' => 20000]);
        $make = fn (Company $company, int $count, array $state = []) => PassportEntry::factory()->count($count)->create([
            'reference_id' => $this->party->id, 'company_id' => $company->id, 'country_code' => 'BD', ...$state,
        ])->all();
        $this->noor = $make($this->alNoor, 3);
        $this->star = $make($this->gulf, 2);
        $this->make = $make;
    });

    it('lists the party\'s passports by company, all unpaid at first', function () {
        // Bangladeshi passports going to Malaysia: the destination is the company's country.
        ($this->make)($this->riyadh, 1);
        ($this->make)($this->alNoor, 1, ['deleted_at' => now()]);
        PassportEntry::factory()->create(['company_id' => $this->alNoor->id]);

        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertOk()
            ->assertJsonPath('data.0.company.name', 'Al Noor')
            ->assertJsonPath('data.0.company.country_code', 'MY')
            ->assertJsonPath('data.0.counts', ['total' => 3, 'paid' => 0, 'pending' => 0, 'part_paid' => 0, 'unpaid' => 3])
            ->assertJsonPath('data.1.company.name', 'Gulf Star')
            ->assertJsonPath('meta.counts.total', 5);

        // Without a country: every country.
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports")->assertJsonPath('meta.counts.total', 6);
    });

    it('records the companies and passports a receipt pays, pending until approved, then paid', function () {
        $response = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 40000, 'passports' => [$this->noor[0], $this->noor[1]]],
            ['company' => $this->gulf, 'amount' => 20000, 'passports' => [$this->star[0]]],
        ]))
            ->assertCreated()
            ->assertJsonPath('data.amount', 60000)
            ->assertJsonPath('data.passport_count', 3)
            ->assertJsonPath('data.companies.0.company_name', 'Al Noor')
            ->assertJsonPath('data.companies.0.amount', 40000)
            ->assertJsonCount(2, 'data.companies.0.passports');
        $receiptNo = $response->json('data.receipt_no');

        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.counts', ['total' => 3, 'paid' => 0, 'pending' => 2, 'part_paid' => 0, 'unpaid' => 1])
            ->assertJsonPath('data.0.passports.0.receipts.0.receipt_no', $receiptNo)
            ->assertJsonPath('data.0.passports.0.can_tick', false);

        approveAllAccountsEntries();
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('meta.counts', ['total' => 5, 'paid' => 3, 'pending' => 0, 'part_paid' => 0, 'unpaid' => 2]);
        // The ledger still gets one payment for the whole amount.
        expect($this->party->transactions()->whereNotNull('cash_receipt_id')->sole()->amount)->toBe('60000.00');
    });

    it('lets a passport be paid in parts over several receipts until a full payment', function () {
        $part = fn (array $passports, bool $full) => $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 5000, 'passports' => $passports, 'full' => $full],
        ]));

        $first = $part([$this->noor[0], $this->noor[1]], false)
            ->assertCreated()
            ->assertJsonPath('data.companies.0.is_full_payment', false)
            ->json('data.receipt_no');
        approveAllAccountsEntries();
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            // The money goes to the first passport (no equal split).
            ->assertJsonPath('data.0.counts', ['total' => 3, 'paid' => 0, 'pending' => 0, 'part_paid' => 1, 'unpaid' => 2])
            ->assertJsonPath('data.0.passports.0.status', 'part_paid');

        // A second part, then the rest as a full payment.
        $part([$this->noor[0], $this->noor[1]], false)->assertCreated();
        $last = $part([$this->noor[0], $this->noor[1]], true)->assertCreated()->json('data.receipt_no');
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.status', 'pending')
            ->assertJsonCount(3, 'data.0.passports.0.receipts')
            ->assertJsonPath('data.0.passports.0.receipts.0.receipt_no', $first)
            ->assertJsonPath('data.0.passports.0.can_tick', false);
        approveAllAccountsEntries();
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.status', 'paid')
            ->assertJsonPath('data.0.passports.1.status', 'paid');

        // Paid off: no more receipts for it, part or full.
        $part([$this->noor[0]], false)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companies.0.passport_ids' => "Passport #{$this->noor[0]->entry_no} is already fully paid on {$last}."]);
    });

    it('needs the amounts to add up to the receipt amount', function () {
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 40000, 'passports' => [$this->noor[0]]],
        ], ['amount' => 45000]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => 'The amount must equal the total of the companies (40,000.00).']);
    });

    it('refuses passports that are paid already, of another party, company or country, or deleted', function () {
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 100, 'passports' => [$this->noor[0]]],
        ]))->assertCreated();
        $receiptNo = CashReceipt::query()->sole()->receipt_no;

        $other = PassportEntry::factory()->create(['company_id' => $this->alNoor->id]);
        [$saudi] = ($this->make)($this->riyadh, 1);
        [$deleted] = ($this->make)($this->alNoor, 1, ['deleted_at' => now()]);

        $cases = [
            [$this->noor[0], "Passport #{$this->noor[0]->entry_no} is already fully paid on {$receiptNo}."],
            [$other, "Passport #{$other->entry_no} is not this party's."],
            [$this->star[0], "Passport #{$this->star[0]->entry_no} is not for this company."],
            // A Saudi company's passport on a Malaysia receipt.
            [$saudi, "Passport #{$saudi->entry_no} is for another country.", $this->riyadh],
            [$deleted, "Passport #{$deleted->entry_no} was deleted."],
        ];
        foreach ($cases as $case) {
            [$passport, $message] = $case;
            $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
                ['company' => $case[2] ?? $this->alNoor, 'amount' => 100, 'passports' => [$passport]],
            ]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['companies.0.passport_ids' => $message]);
        }

        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 100, 'passports' => []],
        ]))->assertJsonValidationErrors(['companies.0.passport_ids' => 'Tick at least one passport.']);
    });

    it('takes passports only for a party\'s recruitment cash', function () {
        $lines = [['company' => $this->alNoor, 'amount' => 100, 'passports' => [$this->noor[0]]]];

        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, $lines, ['business_type' => 'land']))
            ->assertJsonValidationErrors(['companies' => 'Only a party\'s recruitment cash pays for passports.']);
        // An empty list is fine everywhere, and a receipt without passports still works.
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['companies' => []]))
            ->assertCreated()
            ->assertJsonPath('data.passport_count', 0);
    });

    it('replaces the passports when the receipt is edited and frees them when it is deleted', function () {
        $id = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 300, 'passports' => [$this->noor[0], $this->noor[1]]],
        ]))->json('data.id');

        // Editing: its own passports are its own (ticked) and may be kept.
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY&receipt_id={$id}")
            ->assertJsonPath('data.0.passports.0.on_this_receipt', true)
            ->assertJsonPath('data.0.passports.2.on_this_receipt', false);

        $this->putJson("/api/accounts/cash-receipts/{$id}", passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 200, 'passports' => [$this->noor[1], $this->noor[2]]],
            ['company' => $this->gulf, 'amount' => 100, 'passports' => [$this->star[1]]],
        ]))
            ->assertOk()
            ->assertJsonPath('data.passport_count', 3)
            ->assertJsonPath('data.companies.1.company_name', 'Gulf Star');
        expect(DB::table('cash_receipt_passports')->pluck('passport_entry_id')->sort()->values()->all())
            ->toBe(collect([$this->noor[1]->id, $this->noor[2]->id, $this->star[1]->id])->sort()->values()->all());

        $this->deleteJson("/api/accounts/cash-receipts/{$id}")->assertNoContent();
        expect(DB::table('cash_receipt_passports')->count())->toBe(0)
            ->and(DB::table('cash_receipt_lines')->count())->toBe(0);
    });

    it('lists returned passports for information only: not counted, not tickable, refused on a new receipt', function () {
        makeFit($this->noor[2]);
        // A part payment for the first passport, then the first two go back to their owners.
        $id = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 5000, 'passports' => [$this->noor[0]], 'full' => false],
        ]))->assertCreated()->json('data.id');
        $returns = app(PassportReturnService::class);
        $head = User::factory()->operationHead()->create();
        foreach ([$this->noor[0], $this->noor[1]] as $p) {
            $returns->returnPassport($p->fresh(), ['return_date' => '2026-11-11', 'receiver_name' => 'Owner', 'receiver_phone' => '01700000000'], $head);
        }

        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.1.is_returned', true)
            ->assertJsonPath('data.0.passports.1.stage', 'Returned')
            ->assertJsonPath('data.0.passports.1.can_tick', false)
            ->assertJsonPath('data.0.passports.2.is_returned', false)
            ->assertJsonPath('data.0.passports.2.can_tick', true)
            ->assertJsonPath('data.0.counts', ['total' => 1, 'paid' => 0, 'pending' => 0, 'part_paid' => 1, 'unpaid' => 0]);

        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 20000, 'passports' => [$this->noor[1]]],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companies.0.passport_ids' => "Passport #{$this->noor[1]->entry_no} was returned"]);

        // The receipt that already pays a returned passport keeps it when edited.
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY&receipt_id={$id}")
            ->assertJsonPath('data.0.passports.0.on_this_receipt', true)
            ->assertJsonPath('data.0.passports.0.can_tick', true);
        // It may keep what it paid toward it (the party's credit, to refund or move), not add to it.
        $this->putJson("/api/accounts/cash-receipts/{$id}", passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 6000, 'passports' => [$this->noor[0]], 'full' => false],
        ]))->assertUnprocessable()->assertJsonValidationErrors(['companies.0.amount']);
        $this->putJson("/api/accounts/cash-receipts/{$id}", passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 5000, 'passports' => [$this->noor[0]], 'full' => false],
        ]))->assertOk();
    });

    it('pays what the reference owes, oldest first, never split equally, the rest an advance', function () {
        makeFit($this->noor[1], $this->star[0]);
        $owes = fn (): array => collect($this->getJson("/api/accounts/parties/{$this->party->id}/passports")->json('data'))
            ->flatMap(fn (array $g) => $g['passports'])->mapWithKeys(fn (array $p) => [$p['id'] => (float) $p['due']])->all();
        // Fit passports owe their whole price (no step amounts); the others nothing yet.
        expect($owes())->toMatchArray([$this->noor[0]->id => 0.0, $this->noor[1]->id => 20000.0, $this->star[0]->id => 20000.0]);

        // 25,000 for the party, no passport named: the first is paid, the next gets the rest.
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 25000]))->assertCreated()->assertJsonPath('data.passport_count', 0);
        expect($owes())->toMatchArray([$this->noor[1]->id => 0.0, $this->star[0]->id => 15000.0]);

        // More than is due is taken: what is left is the advance, used once another is fit.
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 27000]))->assertCreated();
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports")->assertJsonPath('meta.advance', 12000);
        makeFit($this->noor[2]);
        // 52,000 received, 60,000 owed now: the newest of the three still owes 8,000.
        expect($owes())->toMatchArray([$this->noor[1]->id => 0.0, $this->noor[2]->id => 0.0, $this->star[0]->id => 8000.0]);
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports")->assertJsonPath('meta.advance', 0);
    });

    it('uses money an older receipt put on a passport that owes nothing for the others', function () {
        // The real case (MATIN IHC): one receipt over passports of which only some became fit.
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 60000, 'passports' => $this->noor, 'full' => false],
        ]))->assertCreated();
        DB::table('cash_receipt_passports')->update(['amount' => 20000]);
        approveAllAccountsEntries();
        makeFit($this->noor[1], $this->star[0], $this->star[1]);

        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $rows = collect($this->getJson('/api/payment-report/steps')->assertOk()->json('data'))->keyBy('company.name');
        expect((float) $rows['Al Noor']['paid'])->toBe(20000.0)
            ->and((float) $rows['Al Noor']['due'])->toBe(0.0)
            ->and((float) $rows['Gulf Star']['paid'])->toBe(40000.0)
            ->and((float) $rows['Gulf Star']['due'])->toBe(0.0);
        // The ledger agrees: 60,000 charged, 60,000 received.
        $this->getJson("/api/accounts/parties/{$this->party->id}/ledger")->assertJsonPath('closing_balance', 0);
    });

    it('leaves no trace of an old equal split: whole steps, the oldest passport first, whatever the company', function () {
        // The real case (Bangla Tour and Travels): old receipts split over every passport.
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 18000, 'passports' => $this->noor, 'full' => false],
            ['company' => $this->gulf, 'amount' => 12000, 'passports' => $this->star, 'full' => false],
        ]))->assertCreated();
        DB::table('cash_receipt_passports')->update(['amount' => 6000]);
        approveAllAccountsEntries();
        makeFit(...$this->noor, ...$this->star);

        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $paid = collect($this->getJson('/api/payment-report?reference_id='.$this->party->id)->json('data.0.companies'))
            ->flatMap(fn (array $c) => $c['passports'])->mapWithKeys(fn (array $p) => [$p['id'] => (float) $p['paid_amount']]);
        expect($paid->all())->toEqual([
            $this->noor[0]->id => 20000.0, $this->noor[1]->id => 10000.0, $this->noor[2]->id => 0.0,
            $this->star[0]->id => 0.0, $this->star[1]->id => 0.0,
        ]);
    });

    it('shows on the payment report what is due now and the money held apart', function () {
        // One passport fit (20,000); 25,000 received: 5,000 nobody owes yet.
        makeFit($this->noor[0]);
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 25000]))->assertCreated();
        approveAllAccountsEntries();
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $summary = fn () => $this->getJson('/api/payment-report?reference_id='.$this->party->id)->assertOk()->json('summary');
        expect($summary())->due_now->toEqual(0)->advance_held->toEqual(5000)->paid_amount->toEqual(25000);
        // The reference's own row says the same.
        expect($this->getJson('/api/payment-report?reference_id='.$this->party->id)->json('data.0.advance_held'))->toEqual(5000);

        // The next passport becomes fit: the money held pays for it first.
        makeFit($this->noor[1]);
        expect($summary())->due_now->toEqual(15000)->advance_held->toEqual(0);
    });

    it('takes a refund without passports back from what the money had paid', function () {
        makeFit($this->noor[0]);
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 25000]))->assertCreated();
        approveAllAccountsEntries();
        $this->postJson('/api/accounts/cash-payments', [
            'date' => '2026-12-19', 'payee_type' => 'client', 'party_id' => $this->party->id, 'payment_type' => 'refund',
            'amount' => 8000, 'payment_method' => 'cash', ...cashReceiver(),
        ])->assertCreated();
        // 5,000 of advance, then 3,000 of the passport's.
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.due', 3000)
            ->assertJsonPath('meta.advance', 0);
    });

    it('marks a passport paid once part payments cover its price, pending until approved', function () {
        // 20,000 price, paid in two parts with no receipt marked full.
        foreach ([12000, 8000] as $amount) {
            $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
                ['company' => $this->alNoor, 'amount' => $amount, 'passports' => [$this->noor[0]], 'full' => false],
            ]))->assertCreated();
        }
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.status', 'pending')
            ->assertJsonPath('data.0.passports.0.due', 0)
            ->assertJsonPath('data.0.passports.0.can_tick', false);
        // Settled: no more money for it, and new receipts do not ask for it.
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 1000, 'passports' => [$this->noor[0]], 'full' => true],
        ]))->assertJsonValidationErrors(['companies.0.passport_ids' => "Passport #{$this->noor[0]->entry_no} is already fully paid."]);
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 1000]))->assertCreated();

        approveAllAccountsEntries();
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.status', 'paid');
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->getJson("/api/payment-report?reference_id={$this->party->id}")
            ->assertJsonPath('summary.paid', 1)
            ->assertJsonPath('summary.part_paid', 0);
    });

    it('refuses a part payment over what the ticked passports owe', function () {
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 45000, 'passports' => [$this->noor[0], $this->noor[1]], 'full' => false],
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companies.0.amount' => 'More than the ticked passports owe (৳ 40,000.00). Save the rest without passports.']);
    });

    it('keeps the passports of an older receipt edited without them, until its amount changes', function () {
        $id = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 5000, 'passports' => [$this->noor[0]], 'full' => false],
        ]))->assertCreated()->json('data.id');

        $this->putJson("/api/accounts/cash-receipts/{$id}", plainPartyReceipt($this->party, ['amount' => 5000, 'note' => 'Corrected']))
            ->assertOk()->assertJsonPath('data.passport_count', 1);
        $this->putJson("/api/accounts/cash-receipts/{$id}", plainPartyReceipt($this->party, ['amount' => 6000]))
            ->assertOk()->assertJsonPath('data.passport_count', 0);
    });

    it('fills passports in order, each up to what is left on it, no limit without a price', function () {
        expect(PassportPricing::fill(600000, [108 => 100000.0, 330 => 650000.0]))->toBe([108 => 100000.0, 330 => 500000.0])
            ->and(PassportPricing::fill(30, [1 => 5.0, 2 => 5.0, 3 => null]))->toBe([1 => 5.0, 2 => 5.0, 3 => 20.0]);
    });

    it('fills the shares of receipts restored from an older backup as they showed then', function () {
        $prices = [$this->noor[0]->id => 30000, $this->noor[1]->id => 10000];
        foreach ($prices as $pid => $price) {
            DB::table('passport_entries')->where('id', $pid)->update(['price' => $price]);
        }
        $id = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 20000, 'passports' => [$this->noor[0], $this->noor[1]], 'full' => false],
        ]))->assertCreated()->json('data.id');
        DB::table('cash_receipt_passports')->where('cash_receipt_id', $id)->update(['amount' => null]);

        expect(PassportPricing::fillMissingShares())->toBe(1);
        // By price, as before shares were kept: 30:10.
        $shares = DB::table('cash_receipt_passports')->where('cash_receipt_id', $id)->pluck('amount', 'passport_entry_id');
        expect((float) $shares[$this->noor[0]->id])->toBe(15000.0)
            ->and((float) $shares[$this->noor[1]->id])->toBe(5000.0);
    });

    it('keeps the passports to the accounts team', function () {
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $this->getJson("/api/accounts/parties/{$this->party->id}/passports")->assertForbidden();
    });
});
