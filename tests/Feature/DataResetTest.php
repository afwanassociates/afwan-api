<?php

use App\Models\CashReceipt;
use App\Models\Company;
use App\Models\MedicalRecord;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\PassportStepRecord;
use App\Models\User;
use App\Services\DataReset;
use App\Services\WorkflowService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

/** Some data in every group, and one scan file. */
function seedEveryGroup(): void
{
    $passport = PassportEntry::factory()->withoutAgent()->create();
    MedicalRecord::factory()->create(['passport_entry_id' => $passport->id]);
    PassportStepRecord::factory()->create(['passport_entry_id' => $passport->id]);
    $party = Party::factory()->create();
    CashReceipt::factory()->create(['party_id' => $party->id]);
    DB::table('party_transactions')->insert([
        'party_id' => $party->id, 'date' => '2026-10-01', 'type' => 'receivable', 'amount' => 100,
        'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('cash_settings')->where('id', 1)->update(['opening_balance' => 5000, 'opening_date' => '2026-10-01']);
    Storage::disk('local')->put("passport-scans/{$passport->id}/scan.jpg", 'scan-bytes');
}

function resetPayload(array $overrides = []): array
{
    return [
        'groups' => ['passports', 'companies', 'transactions', 'accounts'],
        'confirmation' => 'DELETE ALL DATA',
        'password' => 'password',
        ...$overrides,
    ];
}

beforeEach(function () {
    Storage::fake('local');
    Carbon::setTestNow('2026-10-25 14:30:05');
});

afterEach(fn () => Carbon::setTestNow());

describe('delete all data', function () {
    it('is for the super admin only', function (string $role) {
        Sanctum::actingAs(User::factory()->{$role}()->create());

        $this->getJson('/api/super-admin/data-reset')->assertForbidden();
        $this->postJson('/api/super-admin/data-reset', resetPayload())->assertForbidden();
        $this->getJson('/api/super-admin/data-reset/backups/data-backup-2026-10-25-143005.tar.gz')->assertForbidden();
        $this->deleteJson('/api/super-admin/data-reset/backups/data-backup-2026-10-25-143005.tar.gz')->assertForbidden();
    })->with(['admin', 'accountsHead', 'accounts', 'dataEntry']);

    it('shows each group with its row and file counts', function () {
        seedEveryGroup();
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->getJson('/api/super-admin/data-reset')
            ->assertOk()
            ->assertJsonPath('data.confirmation', 'DELETE ALL DATA')
            ->assertJsonPath('data.groups.*.key', ['passports', 'companies', 'transactions', 'accounts'])
            ->assertJsonPath('data.groups.0.rows', 3)
            ->assertJsonPath('data.groups.0.files', 1)
            // A receipt and a ledger line.
            ->assertJsonPath('data.groups.2.rows', 2)
            // Two parties (the passport's reference and the receipt's), a receipt and a ledger line.
            ->assertJsonPath('data.groups.3.rows', 4)
            ->assertJsonPath('data.backups', []);
    });

    it('deletes nothing without the exact words and the right password', function () {
        seedEveryGroup();
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->postJson('/api/super-admin/data-reset', resetPayload(['confirmation' => 'delete all data']))
            ->assertUnprocessable()->assertJsonValidationErrors('confirmation');
        $this->postJson('/api/super-admin/data-reset', resetPayload(['password' => 'wrong']))
            ->assertUnprocessable()->assertJsonValidationErrors(['password' => 'The password is not correct.']);
        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('groups');
        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => ['companies']]))
            ->assertUnprocessable()->assertJsonValidationErrors('groups');
        // Passports name a party as their reference.
        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => ['accounts']]))
            ->assertUnprocessable()->assertJsonValidationErrors('groups');

        expect(PassportEntry::withTrashed()->count())->toBe(1)
            ->and(Party::count())->toBe(2)
            ->and(Storage::disk('local')->allFiles('data-backups'))->toBe([]);
    });

    it('backs up, then deletes every group and keeps users and settings', function () {
        seedEveryGroup();
        $admin = User::factory()->superAdmin()->create(['name' => 'Chief']);
        $usersBefore = User::count();
        Sanctum::actingAs($admin);

        $this->postJson('/api/super-admin/data-reset', resetPayload())
            ->assertOk()
            ->assertJsonPath('data.backup', 'data-backup-2026-10-25-143005.tar.gz')
            ->assertJsonPath('data.files', 1)
            ->assertJsonPath('data.deleted.passport_entries', 1)
            ->assertJsonPath('data.deleted.parties', 2)
            ->assertJsonPath('data.groups.0.rows', 0)
            ->assertJsonPath('data.backups.0.created_by', 'Chief')
            ->assertJsonPath('data.backups.0.groups', ['passports', 'companies', 'transactions', 'accounts'])
            ->assertJsonPath('data.backups.0.files', 1);

        foreach (array_merge(...array_column(DataReset::GROUPS, 'tables')) as $table) {
            expect(DB::table($table)->count())->toBe(0, "{$table} should be empty");
        }
        expect(User::count())->toBe($usersBefore)
            ->and(DB::table('countries')->count())->toBeGreaterThan(0)
            ->and(Storage::disk('local')->allFiles('passport-scans'))->toBe([])
            ->and(DB::table('cash_settings')->where('id', 1)->value('opening_date'))->toBeNull();
    });

    it('can delete passports and accounts and keep companies', function () {
        seedEveryGroup();
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => ['passports', 'accounts']]))
            ->assertOk()
            ->assertJsonPath('data.files', 1);

        expect(Party::count())->toBe(0)
            ->and(CashReceipt::count())->toBe(0)
            ->and(PassportEntry::withTrashed()->count())->toBe(0)
            ->and(Company::count())->toBeGreaterThan(0);
    });

    it('can delete only the accounts transactions and keep parties and passports', function () {
        seedEveryGroup();
        $passport = PassportEntry::first();
        $receipt = CashReceipt::first();
        $lineId = DB::table('cash_receipt_lines')->insertGetId([
            'cash_receipt_id' => $receipt->id, 'company_id' => $passport->company_id, 'amount' => 100,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('cash_receipt_passports')->insert([
            'cash_receipt_id' => $receipt->id, 'cash_receipt_line_id' => $lineId, 'passport_entry_id' => $passport->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => ['transactions']]))
            ->assertOk()
            ->assertJsonPath('data.files', 0)
            ->assertJsonPath('data.deleted.cash_receipts', 1)
            ->assertJsonPath('data.deleted.cash_receipt_passports', 1)
            ->assertJsonPath('data.backups.0.groups', ['transactions']);

        foreach (DataReset::GROUPS['transactions']['tables'] as $table) {
            expect(DB::table($table)->count())->toBe(0, "{$table} should be empty");
        }
        expect(Party::count())->toBe(2)
            ->and(PassportEntry::withTrashed()->count())->toBe(1)
            ->and(PassportEntry::first()->reference_id)->toBe($passport->reference_id)
            ->and(Storage::disk('local')->allFiles('passport-scans'))->toHaveCount(1)
            ->and(DB::table('cash_settings')->where('id', 1)->value('opening_date'))->toBeNull();

        // Its backup puts the transactions back next to the parties that stayed.
        $this->artisan('app:restore-data-backup', ['file' => 'data-backup-2026-10-25-143005.tar.gz', '--force' => true])
            ->assertSuccessful();
        expect(CashReceipt::count())->toBe(1)
            ->and(DB::table('cash_receipt_passports')->count())->toBe(1)
            ->and(DB::table('cash_settings')->where('id', 1)->value('opening_balance'))->toBe('5000.00');
    });

    it('backs up, deletes and restores the expense and owner loan bill copies with the money (user, 2026-12-24)', function () {
        seedEveryGroup();
        Storage::disk('local')->put('expense-bills/aaa.pdf', 'expense-bill');
        Storage::disk('local')->put('owner-loan-bills/bbb.jpg', 'loan-bill');
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        // The page counts them under both money groups; passports count only their scans.
        $groups = collect($this->getJson('/api/super-admin/data-reset')->json('data.groups'))->keyBy('key');
        expect($groups['transactions']['files'])->toBe(2)
            ->and($groups['accounts']['files'])->toBe(2)
            ->and($groups['passports']['files'])->toBe(1)
            ->and($groups['companies']['files'])->toBeNull();

        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => ['transactions']]))
            ->assertOk()
            ->assertJsonPath('data.files', 2)
            ->assertJsonPath('data.backups.0.files', 2);
        expect(Storage::disk('local')->allFiles('expense-bills'))->toBe([])
            ->and(Storage::disk('local')->allFiles('owner-loan-bills'))->toBe([])
            ->and(Storage::disk('local')->allFiles('passport-scans'))->toHaveCount(1);

        $this->artisan('app:restore-data-backup', ['file' => 'data-backup-2026-10-25-143005.tar.gz', '--force' => true])
            ->expectsOutputToContain('Restored 2 file(s)')
            ->assertSuccessful();
        expect(Storage::disk('local')->get('expense-bills/aaa.pdf'))->toBe('expense-bill')
            ->and(Storage::disk('local')->get('owner-loan-bills/bbb.jpg'))->toBe('loan-bill');
    });

    it('turns the references of an old backup into client parties', function () {
        $tables = DataReset::mergeReferences([
            'passport_entries' => [['id' => 1, 'reference_id' => 7], ['id' => 2, 'reference_id' => 3]],
            'references' => [
                ['id' => 7, 'type' => 'agency', 'name' => 'Sea Star', 'phone' => '0171', 'notes' => null, 'is_active' => true, 'deleted_at' => null],
                ['id' => 3, 'type' => 'person', 'name' => 'Karim', 'phone' => null, 'notes' => 'x', 'is_active' => true, 'deleted_at' => '2026-10-01 00:00:00'],
            ],
            'parties' => [['id' => 5, 'type' => 'client', 'sequence' => 2, 'code' => 'PT-0002', 'name' => 'Old']],
        ]);

        expect($tables)->not->toHaveKey('references')
            ->and(array_column($tables['parties'], 'kind', 'id'))->toBe([5 => 'agency', 6 => 'person', 7 => 'agency'])
            ->and(array_column($tables['parties'], 'code', 'id'))->toBe([5 => 'PT-0002', 6 => 'PT-0003', 7 => 'PT-0004'])
            ->and(array_column($tables['parties'], 'is_active', 'id'))->toBe([5 => null, 6 => false, 7 => true])
            ->and(array_column($tables['passport_entries'], 'reference_id', 'id'))->toBe([1 => 7, 2 => 6])
            ->and(array_keys($tables['parties'][0]))->toBe(array_keys($tables['parties'][1]));
    });

    it('numbers the passports of a backup made before the entry number existed', function () {
        expect(DataReset::numberPassports([['id' => 9, 'name' => 'B'], ['id' => 4, 'name' => 'A']]))
            ->toBe([['id' => 4, 'name' => 'A', 'entry_no' => 1], ['id' => 9, 'name' => 'B', 'entry_no' => 2]])
            ->and(DataReset::numberPassports([['id' => 1, 'entry_no' => 5], ['id' => 2, 'entry_no' => null]]))
            ->toBe([['id' => 1, 'entry_no' => 5], ['id' => 2, 'entry_no' => 6]]);
    });

    it('downloads, deletes and restores a backup', function () {
        seedEveryGroup();
        $before = [
            'passport_entries' => DB::table('passport_entries')->orderBy('id')->get()->toArray(),
            'parties' => DB::table('parties')->orderBy('id')->get()->toArray(),
        ];
        Sanctum::actingAs(User::factory()->superAdmin()->create());
        $name = $this->postJson('/api/super-admin/data-reset', resetPayload())->json('data.backup');

        $this->get("/api/super-admin/data-reset/backups/{$name}")
            ->assertOk()
            ->assertDownload($name);
        $this->getJson('/api/super-admin/data-reset/backups/..%2F.env')->assertNotFound();

        $this->artisan('app:restore-data-backup', ['file' => $name, '--force' => true])
            ->expectsOutputToContain('Restored 1 file(s) (passport scans and bill copies).')
            ->assertSuccessful();

        expect(DB::table('passport_entries')->orderBy('id')->get()->toArray())->toEqual($before['passport_entries'])
            ->and(DB::table('parties')->orderBy('id')->get()->toArray())->toEqual($before['parties'])
            ->and(DB::table('cash_settings')->where('id', 1)->value('opening_balance'))->toBe('5000.00')
            ->and(Storage::disk('local')->allFiles('passport-scans'))->toHaveCount(1);

        // Restoring again is refused: the tables are no longer empty.
        $this->artisan('app:restore-data-backup', ['file' => $name, '--force' => true])->assertFailed();

        $this->deleteJson("/api/super-admin/data-reset/backups/{$name}")->assertNoContent();
        $this->getJson('/api/super-admin/data-reset')->assertJsonPath('data.backups', []);
    });
});

describe('passport step lines after a money-only reset', function () {
    it('puts back each fit passport\'s step line, and a restore still works', function () {
        $priced = PassportEntry::factory()->withoutAgent()->create(['created_at' => '2026-09-15 20:30:00']);
        DB::table('passport_entries')->where('id', $priced->id)->update(['price' => 45000, 'price_source' => 'company']);
        MedicalRecord::factory()->create(['passport_entry_id' => $priced->id, 'result' => 'fit', 'medical_date' => '2026-09-16']);
        app(WorkflowService::class)->recompute($priced->fresh());
        $unpriced = PassportEntry::factory()->withoutAgent()->create();
        $handEntered = DB::table('party_transactions')->insertGetId([
            'party_id' => $priced->reference_id, 'date' => '2026-10-01', 'type' => 'receivable', 'amount' => 100,
            'status' => 'approved', 'created_at' => now(), 'updated_at' => now(),
        ]);
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $this->postJson('/api/super-admin/data-reset', resetPayload(['groups' => ['transactions']]))
            ->assertOk()
            ->assertJsonPath('data.deleted.passport_price_lines_rebuilt', 1);

        // The hand-entered line is gone; the passport's price line is back (dated its medical).
        $lines = DB::table('party_transactions')->get();
        expect($lines)->toHaveCount(1)
            ->and($lines[0]->passport_entry_id)->toBe($priced->id)
            ->and((float) $lines[0]->amount)->toBe(45000.0)
            ->and(substr((string) $lines[0]->date, 0, 10))->toBe('2026-09-16')
            ->and(DB::table('party_transactions')->where('passport_entry_id', $unpriced->id)->exists())->toBeFalse();

        // Restoring the backup replaces the price line with the backup's own (one line per passport).
        $this->artisan('app:restore-data-backup', ['file' => 'data-backup-2026-10-25-143005.tar.gz', '--force' => true])
            ->assertSuccessful();
        expect(DB::table('party_transactions')->where('passport_entry_id', $priced->id)->count())->toBe(1)
            ->and(DB::table('party_transactions')->where('id', $handEntered)->exists())->toBeTrue();
    });
});
