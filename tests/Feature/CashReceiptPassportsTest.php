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
            ->assertJsonPath('data.0.counts', ['total' => 3, 'paid' => 0, 'pending' => 0, 'part_paid' => 2, 'unpaid' => 1])
            ->assertJsonPath('data.0.passports.0.status', 'part_paid')
            ->assertJsonPath('data.0.passports.0.can_tick', true);

        // A new receipt must include both part-paid passports until they are paid off.
        $part([$this->noor[0]], false)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companies' => "Part-paid passports are included on every receipt until they are paid off: tick #{$this->noor[1]->entry_no}."]);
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
            ->assertJsonPath('data.0.counts', ['total' => 1, 'paid' => 0, 'pending' => 0, 'part_paid' => 0, 'unpaid' => 1]);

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

    it('splits a company amount equally over its ticked passports, none over its due', function () {
        // #0 part paid 15,000 of 20,000 (due 5,000); then 20,000 for #0 and #1 together.
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 15000, 'passports' => [$this->noor[0]], 'full' => false],
        ]))->assertCreated();
        $id = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 20000, 'passports' => [$this->noor[0], $this->noor[1]], 'full' => false],
        ]))->assertCreated()->json('data.id');

        // Equal would be 10,000 each: #0 takes only its 5,000 due, #1 the other 15,000.
        $shares = DB::table('cash_receipt_passports')->where('cash_receipt_id', $id)->pluck('amount', 'passport_entry_id');
        expect((float) $shares[$this->noor[0]->id])->toBe(5000.0)
            ->and((float) $shares[$this->noor[1]->id])->toBe(15000.0);
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.due', 0)
            ->assertJsonPath('data.0.passports.1.due', 5000);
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

    it('includes part-paid passports on every new receipt until they are paid off', function () {
        $id = $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 5000, 'passports' => [$this->noor[0]], 'full' => false],
        ]))->assertCreated()->json('data.id');

        // On a new receipt it comes ticked and locked; editing its own receipt leaves it free.
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY")
            ->assertJsonPath('data.0.passports.0.must_include', true)
            ->assertJsonPath('data.0.passports.1.must_include', false);
        $this->getJson("/api/accounts/parties/{$this->party->id}/passports?country_code=MY&receipt_id={$id}")
            ->assertJsonPath('data.0.passports.0.must_include', false);

        // Not even general money or another company leaves it out.
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 1000]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['companies' => "tick #{$this->noor[0]->entry_no}."]);
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->gulf, 'amount' => 20000, 'passports' => [$this->star[0]]],
        ]))->assertUnprocessable();
        $this->postJson('/api/accounts/cash-receipts', passportReceipt($this->party, [
            ['company' => $this->alNoor, 'amount' => 15000, 'passports' => [$this->noor[0]], 'full' => true],
            ['company' => $this->gulf, 'amount' => 20000, 'passports' => [$this->star[0]]],
        ]))->assertCreated();

        // Paid off now: free again.
        $this->postJson('/api/accounts/cash-receipts', plainPartyReceipt($this->party, ['amount' => 1000]))->assertCreated();
    });

    it('splits in cents, the rounding to the passports with most left, and no limit without a price', function () {
        expect(PassportPricing::split(1000, [1 => null, 2 => null, 3 => null]))->toBe([1 => 333.33, 2 => 333.33, 3 => 333.34])
            ->and(PassportPricing::split(600000, [108 => 100000.0, 330 => 650000.0]))->toBe([108 => 100000.0, 330 => 500000.0])
            ->and(PassportPricing::split(30, [1 => 5.0, 2 => 5.0, 3 => null]))->toBe([1 => 5.0, 2 => 5.0, 3 => 20.0]);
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
