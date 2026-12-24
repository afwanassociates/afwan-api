<?php

use App\Models\CashReceipt;
use App\Models\CashSetting;
use App\Models\Party;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * A starting balance saved before the opening balance became automatic (nobody can set
 * one any more): it still counts.
 */
function setOpening(float $amount, string $date): void
{
    CashSetting::current()->forceFill(['opening_balance' => $amount, 'opening_date' => $date])->save();
}

function receipt(Party $party, float $amount, string $date, string $method = 'cash'): TestResponse
{
    return test()->postJson('/api/accounts/cash-receipts', [
        'date' => $date, 'party_type' => $party->type->value, 'party_id' => $party->id,
        'business_type' => 'recruitment', 'country_code' => 'MY',
        'receipt_type' => 'cash', 'amount' => $amount, 'payment_method' => $method,
        'company_bank_account_id' => $method === 'bank' ? ourBankAccountId() : null,
        'bank_name' => 'Sonali', 'bank_branch' => 'Motijheel', 'bank_account_name' => 'Afwan Associates', 'bank_account_number' => '1234567',
        'mobile_provider' => 'bkash', 'mobile_number' => '01712345678',
    ]);
}

function transfer(string $direction, float $amount, string $date): TestResponse
{
    return test()->postJson('/api/accounts/cash-transfers', [
        'date' => $date, 'direction' => $direction, 'amount' => $amount,
        'bank_name' => ' Dutch  Bangla ', 'bank_branch' => 'Uttara',
        'cheque_no' => 'CHQ-500', 'deposit_slip_no' => 'DS-1001',
        'reference_name' => 'Abdul Karim', 'reference_mobile' => '01711000000', 'reference_nid_passport' => 'A1234567',
    ]);
}

describe('cash opening balance', function () {
    it('cannot be set by anyone: the opening is worked out, and read by the accounts head', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $this->putJson('/api/accounts/cash-settings', ['opening_balance' => 1, 'opening_date' => '2026-10-01'])
            ->assertMethodNotAllowed();
        setOpening(10000, '2026-10-01');

        $this->getJson('/api/finance/summary')->assertOk()
            ->assertJsonPath('data.cash_in_hand', 10000)
            // Today's opening is yesterday's closing (the starting balance, nothing since).
            ->assertJsonPath('data.opening_today', 10000);

        // Accounts users get the opening date only on Cash Management, never the balances.
        Sanctum::actingAs(User::factory()->accounts()->create());
        $this->getJson('/api/accounts/cash-settings')
            ->assertOk()
            ->assertJsonPath('data.opening_date', '2026-10-01')
            ->assertJsonMissingPath('data.opening_balance')
            ->assertJsonMissingPath('data.cash_in_hand')
            ->assertJsonMissingPath('data.total_received');
        // The dashboard's Accounts summary: the accounts team too (Settings → Permissions).
        $this->getJson('/api/finance/summary')->assertOk()->assertJsonPath('data.cash_in_hand', 10000);

        // Admins see the summary on the dashboard, but have no cash pages.
        foreach ([User::factory()->admin()->create(), User::factory()->superAdmin()->create()] as $admin) {
            Sanctum::actingAs($admin);
            $this->getJson('/api/finance/summary')
                ->assertOk()
                ->assertJsonPath('data.cash_in_hand', 10000)
                ->assertJsonPath('data.opening_balance', 10000)
                ->assertJsonMissingPath('data.pending');
            $this->getJson('/api/accounts/cash-settings')->assertForbidden();
        }

        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $this->getJson('/api/accounts/cash-settings')->assertForbidden();
        $this->getJson('/api/finance/summary')->assertForbidden();
        $this->getJson('/api/accounts/cash-book')->assertForbidden();
    });

    it('refuses cash entries before a saved opening date', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $party = Party::factory()->create();
        setOpening(500, '2026-09-01');

        receipt($party, 100, '2026-08-31')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date' => 'Cash entries start on the cash opening date (01-09-2026). Choose that date or later.']);
        // A bank receipt never passes through the cash box, so it may be dated earlier.
        receipt($party, 100, '2026-08-31', 'bank')->assertCreated();
        transfer('withdrawal', 100, '2026-08-31')->assertUnprocessable()->assertJsonValidationErrors('date');
    });

});

describe('cash transfers', function () {
    it('deposits cash to a bank and withdraws it, numbered per year', function () {
        Sanctum::actingAs(User::factory()->accounts()->create());
        // Money in the bank to withdraw (a bank receipt is not cash in hand).
        fundAccount(2000);

        transfer('deposit', 1, '2026-10-02')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount' => 'Not enough cash in hand: the balance would be −৳1.00 on 02-10-2026.']);

        transfer('withdrawal', 2000, '2026-10-02')
            ->assertCreated()
            ->assertJsonPath('data.transfer_no', 'CT-2026-0001')
            ->assertJsonPath('data.bank_name', 'Dutch Bangla')
            ->assertJsonPath('data.direction_label', 'Cash withdrawn from bank');
        // The withdrawal is pending, so its cash is not in hand yet.
        transfer('deposit', 1500, '2026-10-03')->assertUnprocessable()->assertJsonValidationErrors('amount');
        approveAllAccountsEntries();
        $id = transfer('deposit', 1500, '2026-10-03')->assertCreated()->json('data.id');
        approveAllAccountsEntries();

        $this->getJson('/api/accounts/cash-transfers')
            ->assertOk()
            ->assertJsonPath('meta.totals', ['count' => 2, 'deposit' => 1500, 'withdrawal' => 2000]);
        $this->getJson('/api/accounts/cash-transfers?direction=deposit&q=uttara')->assertJsonPath('data.*.id', [$id]);

        // Approved: locked.
        $this->putJson("/api/accounts/cash-transfers/{$id}", ['date' => '2026-10-03', 'direction' => 'deposit', 'amount' => 2000, 'bank_name' => 'DBBL', 'bank_branch' => 'Uttara', 'deposit_slip_no' => 'DS-9', 'reference_name' => 'Karim', 'reference_mobile' => '01711000000', 'reference_nid_passport' => 'A1'])
            ->assertForbidden();
        $this->deleteJson("/api/accounts/cash-transfers/{$id}")->assertForbidden();
        $this->postJson('/api/accounts/cash-transfers', [])->assertUnprocessable()
            ->assertJsonValidationErrors(['date', 'direction', 'amount', 'bank_name', 'bank_branch']);
    });

    it('needs the deposit slip and depositor for a deposit', function () {
        Sanctum::actingAs(User::factory()->accounts()->create());
        fundAccount(5000);
        transfer('withdrawal', 5000, '2026-10-01')->assertCreated()
            // A withdrawal keeps its cheque number and who withdrew it, no deposit details.
            ->assertJsonPath('data.cheque_no', 'CHQ-500')
            ->assertJsonPath('data.reference_name', 'Abdul Karim')
            ->assertJsonPath('data.reference_mobile', '01711000000')
            ->assertJsonPath('data.reference_nid_passport', 'A1234567')
            ->assertJsonPath('data.deposit_slip_no', null);
        approveAllAccountsEntries();

        $deposit = ['date' => '2026-10-02', 'direction' => 'deposit', 'amount' => 1000, 'bank_name' => 'DBBL', 'bank_branch' => 'Uttara'];
        $this->postJson('/api/accounts/cash-transfers', $deposit)
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'deposit_slip_no' => 'Enter the deposit slip number.',
                'reference_name' => 'Enter the depositor\'s name.',
                'reference_mobile' => 'Enter the depositor\'s mobile number.',
                'reference_nid_passport' => 'Enter the depositor\'s NID or passport number.',
            ]);
        $this->postJson('/api/accounts/cash-transfers', [...$deposit, 'deposit_slip_no' => 'DS-1', 'reference_mobile' => 'abc'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reference_mobile']);

        $this->postJson('/api/accounts/cash-transfers', [
            ...$deposit, 'deposit_slip_no' => ' DS  2231 ',
            'reference_name' => ' Abdul  Karim ', 'reference_mobile' => '01711-000000', 'reference_nid_passport' => ' a1234 567 ',
        ])
            ->assertCreated()
            ->assertJsonPath('data.deposit_slip_no', 'DS 2231')
            ->assertJsonMissingPath('data.transaction_type')
            ->assertJsonPath('data.reference_name', 'Abdul Karim')
            ->assertJsonPath('data.reference_mobile', '01711-000000')
            ->assertJsonPath('data.reference_nid_passport', 'A1234567')
            // A deposit keeps no cheque number.
            ->assertJsonPath('data.cheque_no', null);
        $this->getJson('/api/accounts/cash-transfers?q=2231')->assertJsonPath('meta.total', 1);

        $this->postJson('/api/accounts/cash-transfers', [...$deposit, 'direction' => 'withdrawal', 'cheque_no' => ' '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'cheque_no' => 'Enter the cheque number.',
                'reference_name' => 'Enter the withdrawer\'s name.',
                'reference_mobile' => 'Enter the withdrawer\'s mobile number.',
                'reference_nid_passport' => 'Enter the withdrawer\'s NID or passport number.',
            ]);
        $this->getJson('/api/accounts/cash-transfers?q=CHQ-500')->assertJsonPath('meta.total', 1);
    });

    it('moves cash in to and out of a mobile banking wallet', function () {
        Sanctum::actingAs(User::factory()->accounts()->create());
        fundAccount(5000);
        transfer('withdrawal', 5000, '2026-10-01')->assertCreated();
        approveAllAccountsEntries();
        $mobile = fn (string $direction, float $amount, array $more = []) => $this->postJson('/api/accounts/cash-transfers', [
            'date' => '2026-10-02', 'direction' => $direction, 'channel' => 'mobile_banking', 'amount' => $amount,
            'mobile_provider' => 'bkash', 'mobile_number' => '+880 1712-345678',
            'reference_name' => 'Abdul Karim', 'reference_mobile' => '01711000000',
            // Bank details are dropped for mobile banking.
            'bank_name' => 'Ignored', 'cheque_no' => 'X', 'deposit_slip_no' => 'X',
            ...$more,
        ]);

        // A wallet needs the service and number; no bank, slip or NID.
        $this->postJson('/api/accounts/cash-transfers', ['date' => '2026-10-02', 'direction' => 'deposit', 'channel' => 'mobile_banking', 'amount' => 100, 'reference_name' => 'K', 'reference_mobile' => '01711000000'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['mobile_provider', 'mobile_number'])
            ->assertJsonMissingValidationErrors(['bank_name', 'bank_branch', 'deposit_slip_no', 'reference_nid_passport']);
        // Cash in needs the cash in hand, like a bank deposit.
        $mobile('deposit', 9000)->assertUnprocessable()->assertJsonValidationErrors('amount');

        $mobile('deposit', 3000)
            ->assertCreated()
            ->assertJsonPath('data.channel', 'mobile_banking')
            ->assertJsonPath('data.direction_label', 'Cash in to mobile banking')
            ->assertJsonPath('data.mobile_provider_label', 'bKash')
            ->assertJsonPath('data.mobile_number', '01712345678')
            ->assertJsonPath('data.bank_name', null)
            ->assertJsonPath('data.deposit_slip_no', null);
        // Cash out needs the money in the wallet: the cash in is still pending.
        $mobile('withdrawal', 1000)->assertUnprocessable()->assertJsonValidationErrors([
            'amount' => 'Not enough money in mobile banking: the mobile banking balance would be −৳1,000.00 on 02-10-2026.',
        ]);
        approveAllAccountsEntries();
        $mobile('withdrawal', 1000)->assertCreated()->assertJsonPath('data.direction_label', 'Cash out from mobile banking');
        approveAllAccountsEntries();
        // 2000 left in the wallet.
        $mobile('withdrawal', 2001)->assertUnprocessable()->assertJsonValidationErrors('amount');

        // Cash 5000 − 3000 + 1000; the wallet 3000 − 1000; the bank's 5000 was withdrawn.
        financeSummary()
            ->assertJsonPath('data.cash_in_hand', 3000)
            ->assertJsonPath('data.mobile_banking_balance', 2000)
            ->assertJsonPath('data.bank_balance', 0)
            ->assertJsonPath('data.total_received', 5000)
            ->assertJsonPath('data.total_paid', 0);
        $this->getJson('/api/accounts/cash-book?from=2026-10-02&to=2026-10-02')
            ->assertJsonPath('days.0.lines.*.particulars', ['Deposited to bKash 01712345678', 'Withdrawn from bKash 01712345678']);
        $this->getJson('/api/accounts/cash-transfers?q=01712345678')->assertJsonCount(2, 'data');
    });

    it('never returns an approved withdrawal or receipt, so spent cash stays counted', function () {
        Sanctum::actingAs($head = User::factory()->accountsHead()->create());
        $party = Party::factory()->create();
        fundAccount(1000);
        $withdrawal = transfer('withdrawal', 1000, '2026-10-01')->json('data.id');
        $receiptId = receipt($party, 500, '2026-10-02')->json('data.id');
        approveAllAccountsEntries();
        transfer('deposit', 1200, '2026-10-03')->assertCreated();
        approveAllAccountsEntries();

        // Approved entries are corrected through edit requests, never returned.
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->postJson("/api/accounts/approvals/cash-transfers/{$withdrawal}/return", ['reason' => 'Wrong bank'])->assertForbidden();
        $this->postJson("/api/accounts/approvals/cash-receipts/{$receiptId}/return", ['reason' => 'Wrong party'])->assertForbidden();

        Sanctum::actingAs($head);
        financeSummary('/api/accounts/cash-settings')
            ->assertJsonPath('data.cash_in_hand', 300)
            ->assertJsonPath('data.pending', ['count' => 0, 'in' => 0, 'out' => 0]);
    });
});

describe('cash book', function () {
    it("opens each day with the previous day's closing balances, worked out automatically", function () {
        Carbon::setTestNow(Carbon::parse('2026-10-06 10:00', 'Asia/Dhaka')->utc());
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $party = Party::factory()->create();
        setOpening(1000, '2026-10-01');

        receipt($party, 500, '2026-10-05')->assertCreated();
        // Today's receipt does not change today's opening; yesterday's bank receipt does.
        receipt($party, 200, '2026-10-06')->assertCreated();
        receipt($party, 9000, '2026-10-05', 'bank')->assertCreated();
        receipt($party, 300, '2026-10-05', 'mobile_banking')->assertCreated();
        approveAllAccountsEntries();

        // Today's opening: yesterday's closing cash in hand (1,500) + bank (9,000) + mobile banking (300).
        financeSummary()
            ->assertJsonPath('data.opening_balance', 1000)
            ->assertJsonPath('data.opening_today', 10800)
            ->assertJsonPath('data.cash_in_hand', 1700);
        // The cash book itself is cash in hand only.
        $this->getJson('/api/accounts/cash-book?from=2026-10-06&to=2026-10-06')
            ->assertJsonPath('days.0.opening', 1500);
    });

    it('shows each day with its opening, entries, running balance and closing', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $party = Party::factory()->create(['name' => 'Karim', 'code' => null]);
        setOpening(1000, '2026-10-01');

        receipt($party, 500, '2026-10-01')->assertCreated();
        receipt($party, 9999, '2026-10-01', 'bank')->assertCreated();
        $this->postJson('/api/accounts/cash-payments', [
            'date' => '2026-10-02', 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense',
            'expense_category' => 'office_rent', 'purpose' => 'October rent', 'bill_no' => 'R-17', 'amount' => 300, 'payment_method' => 'cash', ...cashReceiver(),
        ])->assertCreated();
        transfer('deposit', 700, '2026-10-02')->assertCreated();
        // The bank money is still pending, so nothing can be withdrawn from it yet.
        transfer('withdrawal', 250, '2026-10-04')->assertUnprocessable()->assertJsonValidationErrors([
            'amount' => 'Not enough money in the bank: the bank balance would be −৳250.00 on 04-10-2026.',
        ]);

        // Nothing is in the book until approved.
        $this->getJson('/api/accounts/cash-book')->assertJsonPath('days', [])->assertJsonPath('closing_balance', 1000);
        // The bank receipt is not cash in hand: it is left out.
        $this->getJson('/api/accounts/cash-settings')->assertJsonPath('data.pending', ['count' => 3, 'in' => 500, 'out' => 1000]);
        approveAllAccountsEntries();
        transfer('withdrawal', 250, '2026-10-04')->assertCreated();
        approveAllAccountsEntries();

        $this->getJson('/api/accounts/cash-book')
            ->assertOk()
            ->assertJsonPath('opening_balance', 1000)
            ->assertJsonPath('days.*.date', ['2026-10-01', '2026-10-02', '2026-10-04'])
            ->assertJsonPath('days.*.opening', [1000, 1500, 500])
            ->assertJsonPath('days.*.closing', [1500, 500, 750])
            ->assertJsonPath('days.0.lines.0.reference', 'CR-2026-0001')
            ->assertJsonPath('days.0.lines.0.particulars', "Received from Karim ({$party->code})")
            ->assertJsonCount(1, 'days.0.lines')
            ->assertJsonPath('days.1.lines.*.kind', ['payment', 'transfer'])
            ->assertJsonPath('days.1.lines.*.balance', [1200, 500])
            ->assertJsonPath('days.1.lines.0.detail', 'Office rent · October rent · Bill no. R-17')
            ->assertJsonPath('days.1.lines.1.particulars', 'Deposited to Dutch Bangla, Uttara')
            ->assertJsonPath('days.1.in', 0)
            ->assertJsonPath('days.1.out', 1000)
            ->assertJsonPath('totals', ['in' => 750, 'out' => 1000])
            ->assertJsonPath('closing_balance', 750);

        // The bank receipt and the deposit are in the bank; the withdrawal came out of it.
        financeSummary()
            ->assertJsonPath('data.total_received', 500 + 9999)
            ->assertJsonPath('data.total_paid', 300)
            ->assertJsonPath('data.cash_in_hand', 750)
            ->assertJsonPath('data.bank_balance', 9999 + 700 - 250)
            ->assertJsonPath('data.mobile_banking_balance', 0);

        // From a date: earlier days are brought forward.
        $this->getJson('/api/accounts/cash-book?from=2026-10-02&to=2026-10-03')
            ->assertOk()
            ->assertJsonPath('opening_balance', 1500)
            ->assertJsonPath('days.*.date', ['2026-10-02'])
            ->assertJsonPath('closing_balance', 500);

        $this->getJson('/api/accounts/cash-book?from=2026-10-05&to=2026-10-01')->assertUnprocessable();
    });

    it('keeps a bank book and a mobile banking book the same way, each starting at zero', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $party = Party::factory()->create(['name' => 'Karim', 'code' => null]);
        setOpening(5000, '2026-10-01');

        receipt($party, 9000, '2026-10-01', 'bank')->assertCreated();
        receipt($party, 800, '2026-10-01', 'mobile_banking')->assertCreated();
        receipt($party, 100, '2026-10-01')->assertCreated();
        transfer('deposit', 2000, '2026-10-02')->assertCreated();
        // The bank pays out only approved money.
        approveAllAccountsEntries();
        $this->postJson('/api/accounts/cash-payments', [
            'date' => '2026-10-03', 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense',
            'expense_category' => 'office_rent', 'purpose' => 'October rent', 'amount' => 3000, 'payment_method' => 'bank', 'company_bank_account_id' => ourBankAccountId(),
            'bank_name' => 'Sonali', 'bank_branch' => 'Motijheel', 'bank_account_name' => 'Landlord', 'bank_account_number' => '999',
        ])->assertCreated();
        transfer('withdrawal', 500, '2026-10-04')->assertCreated();
        approveAllAccountsEntries();

        // Bank: 9000 received, 2000 deposited, 3000 paid, 500 withdrawn.
        $this->getJson('/api/accounts/cash-book?book=bank')
            ->assertOk()
            ->assertJsonPath('book', 'bank')
            ->assertJsonPath('opening_balance', 0)
            ->assertJsonPath('days.*.date', ['2026-10-01', '2026-10-02', '2026-10-03', '2026-10-04'])
            ->assertJsonPath('days.*.closing', [9000, 11000, 8000, 7500])
            ->assertJsonPath('days.0.lines.0.particulars', "Received from Karim ({$party->code})")
            // The bank once: on the account line (our account: bank, branch and number), not in the detail.
            // No receipt type "Cash" on the line: it read like the payment method.
            ->assertJsonPath('days.0.lines.0.detail', null)
            ->assertJsonPath('days.0.lines.0.account', 'Bank A/C: Dutch-Bangla Bank, Motijheel · 1001001001')
            ->assertJsonPath('days.2.lines.0.account', 'Bank A/C: Dutch-Bangla Bank, Motijheel · 1001001001')
            ->assertJsonMissingPath('days.1.lines.0.account')
            ->assertJsonPath('days.1.lines.0.particulars', 'Deposited from cash in hand')
            ->assertJsonPath('days.1.lines.0.in', 2000)
            ->assertJsonPath('days.2.lines.0.out', 3000)
            ->assertJsonPath('days.3.lines.0.particulars', 'Withdrawn to cash in hand')
            ->assertJsonPath('totals', ['in' => 11000, 'out' => 3500])
            ->assertJsonPath('closing_balance', 7500);
        financeSummary()->assertJsonPath('data.bank_balance', 7500)->assertJsonPath('data.mobile_banking_balance', 800);

        // From a date: the bank balance before it is brought forward.
        $this->getJson('/api/accounts/cash-book?book=bank&from=2026-10-03')
            ->assertJsonPath('opening_balance', 11000)
            ->assertJsonPath('closing_balance', 7500);

        // An older entry with no account of ours picked: the bank and number typed on it.
        DB::table('cash_receipts')->where('payment_method', 'bank')->update(['company_bank_account_id' => null, 'bank_account_number' => '1471']);
        $this->getJson('/api/accounts/cash-book?book=bank')->assertJsonPath('days.0.lines.0.account', 'Bank A/C: Sonali, Motijheel · 1471');

        $this->getJson('/api/accounts/cash-book?book=mobile_banking')
            ->assertJsonPath('book', 'mobile_banking')
            ->assertJsonPath('opening_balance', 0)
            ->assertJsonCount(1, 'days')
            ->assertJsonPath('days.0.lines.0.detail', 'bKash, 01712345678')
            ->assertJsonMissingPath('days.0.lines.0.account')
            ->assertJsonPath('closing_balance', 800);

        // The hand cash book is unchanged: the default.
        $this->getJson('/api/accounts/cash-book')->assertJsonPath('book', 'cash')->assertJsonPath('closing_balance', 5000 + 100 - 2000 + 500);
        $this->getJson('/api/accounts/cash-book?book=cheque')->assertUnprocessable();

        // All together: cash 3600 + bank 7500 + mobile 800. Deposits and withdrawals only move
        // money between them: contra lines, nothing in or out.
        // Every book shows the bank account of a bank entry, not of a cash one.
        $this->getJson('/api/accounts/cash-book?book=all')
            ->assertJsonFragment(['account' => 'Bank A/C: Dutch-Bangla Bank, Motijheel · 1001001001'])
            ->assertJsonFragment(['account' => 'Bank A/C: Sonali, Motijheel · 1471']);
        $this->getJson('/api/accounts/cash-book?book=all')
            ->assertOk()
            ->assertJsonPath('book', 'all')
            ->assertJsonPath('opening_balance', 5000)
            ->assertJsonPath('days.0.lines.*.via', ['Bank', 'Mobile banking', 'Cash in hand'])
            ->assertJsonPath('days.1.lines.0.via', 'Cash in hand → Bank')
            ->assertJsonPath('days.1.lines.0.contra', 2000)
            ->assertJsonPath('days.1.lines.0.in', 0)
            ->assertJsonPath('days.1.lines.0.out', 0)
            ->assertJsonPath('days.1.closing', 14900)
            ->assertJsonPath('days.3.lines.0.particulars', 'Withdrawn from bank to cash in hand')
            ->assertJsonPath('totals', ['in' => 9900, 'out' => 3000])
            ->assertJsonPath('closing_balance', 11900);
        $this->getJson('/api/accounts/cash-book?book=all&from=2026-10-03')
            ->assertJsonPath('opening_balance', 3100 + 11000 + 800)
            ->assertJsonPath('closing_balance', 11900);
    });
});

describe('payment report summary', function () {
    it('gives received, paid and remaining by cash, bank and mobile banking, the same as the cash books', function () {
        $head = User::factory()->accountsHead()->create();
        Sanctum::actingAs($head);
        $party = Party::factory()->create();
        setOpening(5000, '2026-09-01');
        receipt($party, 1000, '2026-09-20')->assertCreated();
        receipt($party, 4000, '2026-10-02')->assertCreated();
        receipt($party, 9000, '2026-10-02', 'bank')->assertCreated();
        receipt($party, 800, '2026-10-03', 'mobile_banking')->assertCreated();
        transfer('deposit', 2000, '2026-10-04')->assertCreated();
        // The bank must hold the money before it is withdrawn.
        foreach (['cash_receipts', 'cash_transfers'] as $table) {
            DB::table($table)->update(['status' => 'approved']);
        }
        transfer('withdrawal', 500, '2026-10-05')->assertCreated();
        receipt($party, 70, '2026-11-01')->assertCreated();
        foreach ([['cash', 300], ['bank', 1100]] as $i => [$method, $amount]) {
            DB::table('cash_payments')->insert([
                'year' => 2026, 'sequence' => 900 + $i, 'payment_no' => "T-{$method}", 'payee_type' => 'other', 'date' => '2026-10-06', 'amount' => $amount, 'payment_method' => $method,
                'payment_type' => 'expense', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        foreach (['cash_receipts', 'cash_transfers'] as $table) {
            DB::table($table)->update(['status' => 'approved']);
        }
        // Waiting for approval: never counted.
        receipt($party, 12345, '2026-10-07')->assertCreated();
        DB::table('cash_receipts')->where('amount', 12345)->update(['status' => 'pending']);

        $data = $this->getJson('/api/payment-report/summary?from=2026-10-01&to=2026-10-31')->assertOk()->json('data');
        expect($data['cash'])->toEqual(['opening' => 6000, 'received' => 4000, 'paid' => 300, 'transfers' => -1500, 'remaining' => 8200])
            ->and($data['bank'])->toEqual(['opening' => 0, 'received' => 9000, 'paid' => 1100, 'transfers' => 1500, 'remaining' => 9400])
            // Mobile banking apart from the bank (user, 2026-12-19).
            ->and($data['mobile_banking'])->toEqual(['opening' => 0, 'received' => 800, 'paid' => 0, 'transfers' => 0, 'remaining' => 800])
            ->and($data['total'])->toEqual(['opening' => 6000, 'received' => 13800, 'paid' => 1400, 'transfers' => 0, 'remaining' => 18400]);

        // The same closing as the books, for a range, one end only, and all dates.
        foreach (['from=2026-10-01&to=2026-10-31', 'from=2026-10-04', 'to=2026-10-04', ''] as $range) {
            $data = $this->getJson("/api/payment-report/summary?{$range}")->assertOk()->json('data');
            $closing = fn (string $book) => $this->getJson("/api/accounts/cash-book?book={$book}&{$range}")->json('closing_balance');
            expect($data['cash']['remaining'])->toEqual($closing('cash'))
                ->and($data['bank']['remaining'])->toEqual($closing('bank'))
                ->and($data['mobile_banking']['remaining'])->toEqual($closing('mobile_banking'))
                ->and($data['total']['remaining'])->toEqual($closing('all'));
        }
    });

    it('refuses a range that ends before it starts, and roles without the Payment Report', function () {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/payment-report/summary')->assertOk();
        $this->getJson('/api/payment-report/summary?from=2026-10-05&to=2026-10-01')->assertUnprocessable();

        foreach ([User::factory()->accounts()->create(), User::factory()->dataEntry()->create()] as $user) {
            Sanctum::actingAs($user);
            $this->getJson('/api/payment-report/summary')->assertForbidden();
        }
    });
});

describe('dashboard charts', function () {
    it('gives money in and out for each of the last 12 months, and the money left at each month end', function () {
        Carbon::setTestNow('2026-12-21 10:00:00');
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $party = Party::factory()->create();
        setOpening(5000, '2025-11-01');
        // Before the 12 months: counted only in the money left.
        receipt($party, 1000, '2025-12-15')->assertCreated();
        receipt($party, 4000, '2026-10-02')->assertCreated();
        receipt($party, 9000, '2026-10-02', 'bank')->assertCreated();
        receipt($party, 70, '2026-12-01')->assertCreated();
        DB::table('cash_receipts')->update(['status' => 'approved']);
        // A deposit only moves money: not in, not out.
        transfer('deposit', 2000, '2026-10-04')->assertCreated();
        DB::table('cash_transfers')->update(['status' => 'approved']);
        DB::table('cash_payments')->insert([
            'year' => 2026, 'sequence' => 900, 'payment_no' => 'T-1', 'payee_type' => 'other', 'date' => '2026-11-06', 'amount' => 300, 'payment_method' => 'cash',
            'payment_type' => 'expense', 'expense_category' => 'office_rent', 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        // Waiting for approval: never counted.
        receipt($party, 12345, '2026-11-07')->assertCreated();
        DB::table('cash_receipts')->where('amount', 12345)->update(['status' => 'pending']);

        $months = $this->getJson('/api/finance/monthly')->assertOk()->json('data');

        expect($months)->toHaveCount(12)
            ->and($months[0])->toEqual(['month' => '2026-01', 'in' => 0, 'out' => 0, 'balance' => 6000])
            ->and(array_slice($months, 9))->toEqual([
                ['month' => '2026-10', 'in' => 13000, 'out' => 0, 'balance' => 19000],
                ['month' => '2026-11', 'in' => 0, 'out' => 300, 'balance' => 18700],
                ['month' => '2026-12', 'in' => 70, 'out' => 0, 'balance' => 18770],
            ])
            // The last month ends with the same money as the books today.
            ->and(end($months)['balance'])->toEqual($this->getJson('/api/accounts/cash-book?book=all')->json('closing_balance'));
        Carbon::setTestNow();
    });

    it('gives expenses by type in a range, biggest first, and only to who sees the accounts summary', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        foreach ([['2026-11-06', 'office_rent', 300], ['2026-12-02', 'salary', 500], ['2026-12-03', 'office_rent', 200], ['2026-12-04', 'stationery', 50]] as $i => [$date, $type, $amount]) {
            DB::table('cash_payments')->insert([
                'year' => 2026, 'sequence' => 900 + $i, 'payment_no' => "T-{$i}", 'payee_type' => 'other', 'date' => $date, 'amount' => $amount, 'payment_method' => 'cash', 'received_by_name' => 'Landlord',
                'payment_type' => 'expense', 'expense_category' => $type, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->getJson('/api/finance/expenses?from=2026-12-01&to=2026-12-31')->assertOk()
            ->assertJsonPath('data.amount', 750)
            ->assertJsonPath('data.by_category.0.category', 'salary')
            ->assertJsonPath('data.by_category.0.amount', 500)
            ->assertJsonPath('data.by_category.1.category', 'office_rent')
            ->assertJsonPath('data.by_category.1.amount', 200)
            ->assertJsonPath('data.by_category.2.amount', 50);
        $this->getJson('/api/finance/expenses')->assertOk()->assertJsonPath('data.amount', 1050)
            ->assertJsonPath('data.by_category.0.amount', 500);
        $this->getJson('/api/finance/expenses?from=2026-12-05&to=2026-12-01')->assertUnprocessable();

        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $this->getJson('/api/finance/monthly')->assertForbidden();
        $this->getJson('/api/finance/expenses')->assertForbidden();
    });
});

describe('receipt and payment account', function () {
    /** One approved payment, straight into the table. */
    function approvedPayment(string $type, float $amount, string $date, ?string $category = null, string $method = 'cash', array $extra = []): void
    {
        static $sequence = 700;
        $sequence++;
        DB::table('cash_payments')->insert([
            'year' => 2026, 'sequence' => $sequence, 'payment_no' => "T-{$sequence}", 'date' => $date, 'amount' => $amount, 'payment_method' => $method,
            'payee_type' => match ($type) {
                'refund' => 'client', 'malaysia_agent_payment' => 'malaysia_agent', 'agent_payment' => 'agent', default => 'other',
            },
            'payment_type' => $type, 'expense_category' => $category, 'status' => 'approved', 'created_at' => now(), 'updated_at' => now(), ...$extra,
        ]);
    }

    it('gives opening, receipts, payments by head with their entries, and closing, like the monthly sheet', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        $party = Party::factory()->create(['name' => 'Al Arabia']);
        setOpening(5000, '2026-09-01');
        receipt($party, 1000, '2026-10-20')->assertCreated();
        receipt($party, 40000, '2026-11-11')->assertCreated();
        receipt($party, 9000, '2026-11-24', 'bank')->assertCreated();
        // Waiting for approval: never counted.
        receipt($party, 12345, '2026-11-25')->assertCreated();
        DB::table('cash_receipts')->where('amount', '<>', 12345)->update(['status' => 'approved']);
        // "Refund to Party" is an expense type here: refunds go under it, not a second head.
        DB::table('expense_types')->insert(['key' => 'refund_to_party', 'label' => 'Refund to Party', 'is_active' => true, 'sort_order' => 500, 'created_at' => now(), 'updated_at' => now()]);
        // An inactive type with nothing in the month is left out.
        DB::table('expense_types')->insert(['key' => 'old_head', 'label' => 'Old head', 'is_active' => false, 'sort_order' => 510, 'created_at' => now(), 'updated_at' => now()]);
        approvedPayment('expense', 300, '2026-10-30', 'office_rent');
        approvedPayment('expense', 3000, '2026-11-02', 'office_rent', extra: ['payee_name' => 'Gulshan office', 'purpose' => 'Rent September', 'bill_no' => 'R9']);
        approvedPayment('expense', 120, '2026-11-09', 'tea_entertainment');
        approvedPayment('expense', 80, '2026-11-12', 'tea_entertainment');
        approvedPayment('refund', 700, '2026-11-26', extra: ['party_id' => $party->id]);
        approvedPayment('malaysia_agent_payment', 20000, '2026-11-15');
        approvedPayment('agent_payment', 2000, '2026-11-25', method: 'bank');
        // A deposit only moves money: not a receipt, not a payment.
        transfer('deposit', 1000, '2026-11-05')->assertCreated();
        DB::table('cash_transfers')->update(['status' => 'approved']);

        $data = $this->getJson('/api/payment-report/receipt-payment?from=2026-11-01&to=2026-11-30')->assertOk()->json('data');

        // Opening 5,000 + 1,000 − 300; receipts 49,000; payments 25,900; closing 28,800.
        expect($data['opening']['total'])->toEqual(5700)
            ->and($data['receipts']['amount'])->toEqual(49000)
            ->and(array_column($data['receipts']['entries'], 'amount'))->toEqual([40000, 9000])
            ->and($data['receipts']['entries'][0]['particulars'])->toStartWith('Received from Al Arabia')
            ->and($data['payments']['amount'])->toEqual(25900)
            ->and($data['closing']['total'])->toEqual(28800)
            ->and($data['closing']['cash'] + $data['closing']['bank'] + $data['closing']['mobile_banking'])->toEqual(28800);

        $heads = collect($data['payments']['heads'])->keyBy('label');
        // In list order, numbered from 2 (note 1 is the receipts); empty active heads too.
        expect($data['payments']['heads'][0])->toMatchArray(['note' => 2, 'label' => 'Office rent', 'amount' => 3000])
            ->and($heads['Office rent']['entries'][0]['particulars'])->toBe('Paid to Gulshan office · Rent September · Bill no. R9')
            ->and($heads['Tea & entertainment']['amount'])->toEqual(200)
            ->and($heads['Courier & postage']['amount'])->toEqual(0)
            ->and($heads['Refund to Party']['amount'])->toEqual(700)
            ->and($heads['Refund to Party']['entries'][0]['particulars'])->toStartWith('Paid to Al Arabia')
            ->and($heads['Transfer to Malaysia Visa Purpose']['amount'])->toEqual(22000)
            ->and($heads['Owner loans']['amount'])->toEqual(0)
            ->and($heads->has('Old head'))->toBeFalse()
            ->and($heads->where('label', 'Refund to Party'))->toHaveCount(1)
            ->and($heads->sum('amount'))->toEqual(25900);
    });

    it('refuses roles without the Payment Report and a range that ends before it starts', function () {
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $this->getJson('/api/payment-report/receipt-payment')->assertOk();
        $this->getJson('/api/payment-report/receipt-payment?from=2026-11-05&to=2026-11-01')->assertUnprocessable();

        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $this->getJson('/api/payment-report/receipt-payment')->assertForbidden();
    });
});

describe('cash management summary (user, 2026-12-24)', function () {
    it('counts each kind of receipt by status in the period, and gives the money today, to the accounts team', function () {
        CashReceipt::factory()->create(['date' => '2026-10-02', 'amount' => 500, 'status' => 'approved']);
        CashReceipt::factory()->create(['date' => '2026-10-03', 'amount' => 700, 'status' => 'approved']);
        CashReceipt::factory()->create(['date' => '2026-10-03', 'amount' => 90, 'status' => 'pending']);
        CashReceipt::factory()->create(['date' => '2026-10-04', 'amount' => 40, 'status' => 'rejected']);
        CashReceipt::factory()->create(['date' => '2026-10-04', 'amount' => 999, 'status' => 'cancelled']);
        CashReceipt::factory()->create(['date' => '2026-11-01', 'amount' => 300, 'status' => 'approved']);
        Sanctum::actingAs(User::factory()->accountsHead()->create());
        foreach ([['2026-10-03', 200], ['2026-11-02', 100]] as [$date, $amount]) {
            $this->postJson('/api/accounts/cash-payments', [
                'date' => $date, 'payee_type' => 'other', 'payee_name' => 'Landlord', 'payment_type' => 'expense',
                'expense_category' => 'office_rent', 'purpose' => 'Rent', 'amount' => $amount, 'payment_method' => 'cash', 'received_by_name' => 'Landlord',
            ])->assertCreated();
        }
        DB::table('cash_payments')->update(['status' => 'approved', 'approved_at' => now()]);
        Sanctum::actingAs(User::factory()->accounts()->create());

        $this->getJson('/api/accounts/cash-summary')
            ->assertOk()
            ->assertJsonPath('data.receipts.approved', ['count' => 3, 'amount' => 1500])
            ->assertJsonPath('data.receipts.pending', ['count' => 1, 'amount' => 90])
            ->assertJsonPath('data.receipts.returned', ['count' => 1, 'amount' => 40])
            ->assertJsonPath('data.payments.approved', ['count' => 2, 'amount' => 300])
            // What the approved payments were for: they add up to the approved amount.
            ->assertJsonPath('data.payments_breakdown.expenses', 300)
            ->assertJsonPath('data.payments_breakdown.refunds', 0)
            ->assertJsonPath('data.transfers.pending.count', 0)
            ->assertJsonPath('data.money.total_received', 1500);

        $this->getJson('/api/accounts/cash-summary?from=2026-10-01&to=2026-10-31')
            ->assertJsonPath('data.from', '2026-10-01')
            ->assertJsonPath('data.receipts.approved', ['count' => 2, 'amount' => 1200])
            ->assertJsonPath('data.payments_breakdown.expenses', 200);
        $this->getJson('/api/accounts/cash-summary?from=2026-10-31&to=2026-10-01')->assertJsonValidationErrors('to');

        Sanctum::actingAs(User::factory()->dataEntry()->create());
        $this->getJson('/api/accounts/cash-summary')->assertForbidden();
    });
});
