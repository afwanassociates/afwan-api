<?php

use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\User;
use App\Services\PassportReturnService;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Settling a party's passports (user, 2026-12-10): moving paid money between its passports,
 * what a returned passport still owes (its done steps) and refunds, and clearances (Flight
 * done or returned). The reference has no step amounts here: the whole price is due at once.
 */
describe('party settlement', function () {
    beforeEach(function () {
        $this->staff = User::factory()->accounts()->create();
        $this->head = User::factory()->accountsHead()->create();
        Sanctum::actingAs($this->staff);
        $this->party = Party::factory()->agency()->create();
        $this->company = Company::factory()->create(['name' => 'Al Noor', 'country_code' => 'MY', 'rate' => 30000]);
        // A and B have flown; C and D are at calling.
        $make = function (string $stage) {
            $passport = PassportEntry::factory()->create([
                'reference_id' => $this->party->id, 'company_id' => $this->company->id, 'country_code' => 'BD',
            ]);
            DB::table('passport_entries')->where('id', $passport->id)->update(['current_stage' => $stage, 'stage_status' => 'waiting']);

            return $passport->fresh();
        };
        $this->a = $make('completed');
        $this->b = $make('completed');
        $this->c = $make('calling');
        $this->d = $make('calling');

        // One receipt of 80,000 for the four: A and B in full, C 20,000, D nothing (oldest first).
        $receiptId = $this->postJson('/api/accounts/cash-receipts', [
            'date' => '2026-12-01', 'party_type' => 'client', 'party_id' => $this->party->id, 'receipt_type' => 'cash',
            'business_type' => 'recruitment', 'country_code' => 'MY', 'amount' => 80000, 'payment_method' => 'cash', ...cashReceiver(),
            'companies' => [['company_id' => $this->company->id, 'amount' => 80000, 'is_full_payment' => false,
                'passport_ids' => [$this->a->id, $this->b->id, $this->c->id, $this->d->id]]],
        ])->assertCreated()->json('data.id');
        $this->approve = function (string $type, int $id, ?User $by = null) {
            Sanctum::actingAs($by ?? $this->head);
            $response = $this->postJson("/api/accounts/approvals/{$type}/{$id}/approve");
            Sanctum::actingAs($this->staff);

            return $response;
        };
        ($this->approve)('cash-receipts', $receiptId)->assertOk();
        $this->row = fn (array $passports, PassportEntry $p) => collect($passports)->firstWhere('id', $p->id);
    });

    it('lists the party\'s passports with what each may give, take and whether it can be cleared', function () {
        $passports = $this->getJson("/api/accounts/parties/{$this->party->id}/settlement")->assertOk()->json('passports');

        $a = ($this->row)($passports, $this->a);
        expect($a['is_done'])->toBeTrue()
            ->and($a['stage_label'])->toBe('Flight done')
            ->and($a['paid'])->toEqual(30000)
            ->and($a['balance'])->toEqual(0)
            ->and($a['can_give'])->toEqual(30000)
            ->and($a['can_take'])->toEqual(0)
            ->and($a['clear_state'])->toBe('ready');
        $c = ($this->row)($passports, $this->c);
        expect($c['is_done'])->toBeFalse()
            ->and($c['paid'])->toEqual(20000)
            ->and($c['can_take'])->toEqual(10000)
            ->and($c['clear_state'])->toBe('blocked')
            ->and($c['clear_blocked'])->toBe('Flight is not done yet.');
    });

    it('moves paid money between passports once approved, the receipt and the ledger unchanged', function () {
        $id = $this->postJson("/api/accounts/parties/{$this->party->id}/payment-moves", [
            'date' => '2026-12-10',
            'lines' => [
                ['passport_entry_id' => $this->d->id, 'amount' => 10000],
                ['passport_entry_id' => $this->c->id, 'amount' => -10000],
            ],
        ])->assertCreated()->assertJsonPath('data.move_no', 'PM-2026-0001')->assertJsonPath('data.status', 'pending')->json('data.id');

        // Pending: nothing changes yet.
        $report = fn () => collect($this->getJson('/api/payment-report?reference_id='.$this->party->id)->json('data.0.companies.0.passports'));
        Sanctum::actingAs($this->head);
        expect($report()->firstWhere('id', $this->d->id)['status'])->toBe('unpaid');
        $this->getJson('/api/accounts/approvals')->assertJsonFragment(['kind' => 'Payment move', 'reference' => 'PM-2026-0001']);
        Sanctum::actingAs($this->staff);

        ($this->approve)('payment-moves', $id)->assertOk();

        Sanctum::actingAs($this->head);
        $rows = $report();
        expect($rows->firstWhere('id', $this->d->id))->toMatchArray(['status' => 'part_paid', 'paid_amount' => 10000.0, 'moved_amount' => 10000.0, 'due' => 20000.0])
            ->and($rows->firstWhere('id', $this->c->id))->toMatchArray(['status' => 'part_paid', 'paid_amount' => 10000.0, 'moved_amount' => -10000.0, 'due' => 20000.0]);
        // The receipt still has its 80,000; the party still owes 40,000.
        expect((float) DB::table('cash_receipts')->sum('amount'))->toEqual(80000.0);
        expect(DB::table('passport_activities')->where('passport_entry_id', $this->d->id)->where('action', 'payment_move')->exists())->toBeTrue();
    });

    it('refuses a move that does not add up or takes more than a passport may give', function () {
        $url = "/api/accounts/parties/{$this->party->id}/payment-moves";
        $this->postJson($url, ['date' => '2026-12-10', 'lines' => [
            ['passport_entry_id' => $this->d->id, 'amount' => 10000],
            ['passport_entry_id' => $this->c->id, 'amount' => -5000],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'must equal']);
        $this->postJson($url, ['date' => '2026-12-10', 'lines' => [
            ['passport_entry_id' => $this->c->id, 'amount' => -25000],
            ['passport_entry_id' => $this->d->id, 'amount' => 25000],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'can give at most ৳20,000.00']);
        $this->postJson($url, ['date' => '2026-12-10', 'lines' => [
            ['passport_entry_id' => $this->c->id, 'amount' => 15000],
            ['passport_entry_id' => $this->a->id, 'amount' => -15000],
        ]])->assertUnprocessable()->assertJsonValidationErrors(['lines' => 'owes only']);
    });

    it('clears passports with a move in one go, then locks them until the super admin cancels', function () {
        // C has flown too: it owes 10,000, moved from B.
        DB::table('passport_entries')->where('id', $this->c->id)->update(['current_stage' => 'completed']);
        $id = $this->postJson("/api/accounts/parties/{$this->party->id}/clearances", [
            'date' => '2026-12-10',
            'passport_ids' => [$this->a->id, $this->c->id],
            'moves' => [
                ['passport_entry_id' => $this->c->id, 'amount' => 10000],
                ['passport_entry_id' => $this->b->id, 'amount' => -10000],
            ],
        ])->assertCreated()->assertJsonPath('data.clearance_no', 'CL-2026-0001')->json('data.id');

        // One approval: the clearance (its move is not in the queue on its own).
        Sanctum::actingAs($this->head);
        $kinds = collect($this->getJson('/api/accounts/approvals')->json('data'))->pluck('kind');
        expect($kinds)->toContain('Party clearance')->not->toContain('Payment move');
        Sanctum::actingAs($this->staff);
        ($this->approve)('clearances', $id)->assertOk();

        expect($this->a->fresh()->clearance_id)->toBe($id);
        $letter = $this->getJson("/api/accounts/clearances/{$id}")->assertOk()->json('data');
        expect($letter['status'])->toBe('approved')
            ->and($letter['move']['status'])->toBe('approved')
            ->and(collect($letter['passports'])->firstWhere('id', $this->a->id))->toMatchArray(['price' => 30000.0, 'paid' => 30000.0, 'refunded' => 0.0]);

        // Locked: the receipt behind it cannot be edited or cancelled, nothing more is moved.
        $passports = $this->getJson("/api/accounts/parties/{$this->party->id}/settlement")->json('passports');
        expect(($this->row)($passports, $this->a)['clear_state'])->toBe('blocked')
            ->and(($this->row)($passports, $this->a)['can_give'])->toEqual(0);
        $receipt = DB::table('cash_receipts')->first();
        $this->postJson('/api/accounts/edit-requests', ['type' => 'cash-receipts', 'id' => $receipt->id, 'reason' => 'Fix', 'kind' => 'cancel'])
            ->assertUnprocessable()->assertJsonValidationErrors(['reason' => 'is cleared on CL-2026-0001']);

        // Only the super admin cancels it; then the passports are free and the move stops counting.
        $this->postJson("/api/accounts/approvals/clearances/{$id}/cancel", ['reason' => 'Wrong'])->assertForbidden();
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/accounts/approvals/clearances/{$id}/cancel", ['reason' => 'Wrong'])->assertOk()->assertJsonPath('data.status', 'cancelled');
        expect($this->a->fresh()->clearance_id)->toBeNull();
        expect(DB::table('payment_moves')->value('status'))->toBe('cancelled');
    });

    it('refuses to clear a passport that still owes or is not done', function () {
        $url = "/api/accounts/parties/{$this->party->id}/clearances";
        DB::table('passport_entries')->where('id', $this->c->id)->update(['current_stage' => 'completed']);
        $this->postJson($url, ['date' => '2026-12-10', 'passport_ids' => [$this->c->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['passport_ids' => 'still owes ৳10,000.00']);
        $this->postJson($url, ['date' => '2026-12-10', 'passport_ids' => [$this->d->id]])
            ->assertUnprocessable()->assertJsonValidationErrors(['passport_ids' => 'Flight is not done yet']);
    });

    it('charges a returned passport the steps it had done, refunds the extra and clears it', function () {
        // 20,000 more, for D.
        $more = $this->postJson('/api/accounts/cash-receipts', [
            'date' => '2026-12-02', 'party_type' => 'client', 'party_id' => $this->party->id, 'receipt_type' => 'cash',
            'business_type' => 'recruitment', 'country_code' => 'MY', 'amount' => 20000, 'payment_method' => 'cash',
            'companies' => [['company_id' => $this->company->id, 'amount' => 20000, 'is_full_payment' => false, 'passport_ids' => [$this->d->id]]],
        ])->assertCreated()->json('data.id');
        ($this->approve)('cash-receipts', $more)->assertOk();
        // The accounts head gives the reference step amounts: Fit 5,000, Calling 8,000.
        Sanctum::actingAs($this->head);
        $this->putJson('/api/payment-report/step-rates', [
            'party_id' => $this->party->id,
            'steps' => ['medical' => 5000, 'calling' => 8000, 'visa' => 0],
        ])->assertOk();

        // D (at visa: fit and calling done) is returned: it now costs 13,000 and has 7,000 too much.
        DB::table('passport_entries')->where('id', $this->d->id)->update(['current_stage' => 'visa']);
        app(PassportReturnService::class)->returnPassport($this->d->fresh(), ['return_date' => '2026-12-05', 'receiver_name' => 'Owner', 'receiver_phone' => '01700000000'], User::factory()->operationHead()->create());
        expect($this->d->fresh())->return_step->toBe('calling')->return_charge->toEqual('13000.00');
        expect((float) DB::table('party_transactions')->where('passport_entry_id', $this->d->id)->sum('amount'))->toEqual(13000.0);

        $report = collect($this->getJson('/api/payment-report?reference_id='.$this->party->id)->json('data.0.companies.0.passports'));
        expect($report->firstWhere('id', $this->d->id))->toMatchArray(['status' => 'returned', 'return_charge' => 13000.0, 'return_step_label' => 'Calling / Work Permit done', 'due' => -7000.0]);

        // Refund 7,000 for it (a cash payment to the party), approved.
        Sanctum::actingAs($this->staff);
        $refund = [
            'date' => '2026-12-06', 'payee_type' => 'client', 'party_id' => $this->party->id, 'payment_type' => 'refund',
            'amount' => 7000, 'payment_method' => 'cash', ...cashReceiver(), 'refund_passports' => [['passport_entry_id' => $this->d->id, 'amount' => 8000]],
        ];
        $this->postJson('/api/accounts/cash-payments', $refund)->assertUnprocessable()->assertJsonValidationErrors(['refund_passports']);
        $refund['refund_passports'][0]['amount'] = 7000;
        $paymentId = $this->postJson('/api/accounts/cash-payments', $refund)->assertCreated()
            ->assertJsonPath('data.refund_passports.0.amount', 7000)->json('data.id');
        ($this->approve)('cash-payments', $paymentId)->assertOk();

        $d = ($this->row)($this->getJson("/api/accounts/parties/{$this->party->id}/settlement")->json('passports'), $this->d);
        expect($d)->toMatchArray(['is_returned' => true, 'balance' => 0.0, 'refunded' => 7000.0, 'clear_state' => 'ready']);

        $id = $this->postJson("/api/accounts/parties/{$this->party->id}/clearances", ['date' => '2026-12-10', 'passport_ids' => [$this->d->id]])->assertCreated()->json('data.id');
        ($this->approve)('clearances', $id)->assertOk();
        expect(collect($this->getJson("/api/accounts/clearances/{$id}")->json('data.passports'))->first())
            ->toMatchArray(['kind' => 'returned', 'stage_label' => 'Returned · Calling / Work Permit done', 'price' => 13000.0, 'paid' => 20000.0, 'refunded' => 7000.0]);
    });
});
