<?php

use App\Models\Company;
use App\Models\Party;
use App\Models\PassportAgentAssignment;
use App\Models\PassportEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * A passport of the reference at a stored workflow position (the report reads
 * only current_stage and stage_status).
 */
function referencePassport(Party $reference, string $stage, string $status = 'waiting', ?Company $company = null): PassportEntry
{
    $passport = PassportEntry::factory()->create([
        'reference_id' => $reference->id,
        ...($company ? ['company_id' => $company->id] : []),
    ]);
    PassportEntry::withTrashed()->whereKey($passport->id)->toBase()->update(['current_stage' => $stage, 'stage_status' => $status]);

    return $passport->fresh();
}

describe('reference report', function () {
    beforeEach(function () {
        $this->karim = Party::factory()->person()->create(['name' => 'Abdul Karim', 'mobile' => '01711-000000']);
        // A fixed mobile: a random 017… one sometimes contains "0171" and matches the phone search.
        $this->star = Party::factory()->agency()->create(['name' => 'Sea Star Overseas', 'mobile' => '01899-000000']);
        // No passports: left out of the report.
        $this->idle = Party::factory()->person()->create(['name' => 'Zahid Hasan']);
        $this->gulf = Company::factory()->create(['name' => 'Gulf Star']);

        // No medical slip yet: one waiting for an agent (Left over), one with its agent approved.
        $waiting = referencePassport($this->karim, 'passport', 'not_started');
        PassportAgentAssignment::query()->where('passport_entry_id', $waiting->id)->delete();
        referencePassport($this->karim, 'passport', 'not_started');
        referencePassport($this->karim, 'medical', 'unfit');
        referencePassport($this->karim, 'visa', 'waiting', $this->gulf);
        referencePassport($this->karim, 'completed', 'waiting', $this->gulf);
        referencePassport($this->star, 'medical', 'pending');
        // Deleted passports are left out.
        referencePassport($this->star, 'calling', 'waiting')->delete();
    });

    it('lists one row per reference, each passport counted once where it is now, no quota or balance', function () {
        Sanctum::actingAs(User::factory()->dataEntry()->create());

        $response = $this->getJson('/api/reports/reference-report')->assertOk();

        expect($response->json('data.*.name'))->toBe(['Abdul Karim', 'Sea Star Overseas'])
            ->and($response->json('data.0'))->toMatchArray([
                'id' => $this->karim->id,
                'type' => 'person',
                'type_label' => 'Person',
                'phone' => '01711-000000',
                'is_active' => true,
                'total' => 5,
                'not_started' => 1,
                'ready_for_medical' => 1,
                'medical_pending' => 0,
                'medical_unfit' => 1,
                // Visa stage: Calling done, waiting for Visa; completed: flown.
                'medical_fit' => 0,
                'calling_done' => 1,
                'visa_done' => 0,
                'flight_done' => 1,
                'returned' => 0,
                // Medical pending to flight done: Calling done + flight done (not the Left over
                // or Ready for medical).
                'in_process' => 2,
            ])
            ->and($response->json('data.0'))->not->toHaveKeys(['quota', 'balance'])
            ->and($response->json('data.1'))->toMatchArray(['total' => 1, 'medical_pending' => 1, 'calling_done' => 0])
            ->and($response->json('totals'))->toMatchArray(['total' => 6, 'not_started' => 1, 'ready_for_medical' => 1, 'medical_unfit' => 1, 'in_process' => 3])
            ->and($response->json('totals'))->not->toHaveKeys(['quota', 'balance'])
            ->and($response->json('meta.total'))->toBe(2);
    });

    it('counts a returned passport only as returned, so the places add up to the total', function () {
        $returned = referencePassport($this->star, 'medical', 'fit');
        referencePassport($this->star, 'calling', 'waiting');
        $returnId = DB::table('passport_returns')->insertGetId([
            'passport_entry_id' => $returned->id, 'return_date' => '2026-12-01', 'receiver_name' => 'Owner',
            'receiver_phone' => '01700-000000', 'stage' => 'medical', 'stage_status' => 'fit',
            'returned_by' => User::factory()->create()->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        PassportEntry::query()->whereKey($returned->id)->toBase()->update(['current_return_id' => $returnId]);

        Sanctum::actingAs(User::factory()->accounts()->create());
        $row = $this->getJson("/api/reports/reference-report?reference_id={$this->star->id}")->assertOk()->json('data.0');

        expect($row)->toMatchArray([
            'total' => 3, 'medical_pending' => 1, 'medical_fit' => 1, 'calling_done' => 0, 'returned' => 1, 'in_process' => 2,
        ]);
        $places = ['not_started', 'ready_for_medical', 'medical_pending', 'medical_unfit', 'medical_fit', 'calling_done', 'visa_done', 'bmet_done', 'flight_done', 'returned'];
        expect(collect($places)->sum(fn (string $key) => $row[$key]))->toBe($row['total']);
        $moving = ['medical_pending', 'medical_fit', 'calling_done', 'visa_done', 'bmet_done', 'flight_done'];
        expect(collect($moving)->sum(fn (string $key) => $row[$key]))->toBe($row['in_process']);
    });

    it('lists a reference\'s passports company-wise, with each company\'s count', function () {
        $other = Company::factory()->create(['name' => 'Alpha Works']);
        referencePassport($this->karim, 'medical', 'pending', $other);
        Sanctum::actingAs(User::factory()->accounts()->create());

        $response = $this->getJson("/api/reports/reference-report/{$this->karim->id}/passports?per_page=2")->assertOk();
        $names = collect($response->json('data'))->pluck('company.name');
        expect($response->json('group_by'))->toBe('company');
        $counts = collect($response->json('group_counts'))->pluck('count', 'id');

        // Alpha Works first (A–Z), then its neighbours; every company's count over all pages.
        expect($names->first())->toBe('Alpha Works')
            ->and($counts[$other->id])->toBe(1)
            ->and($counts[$this->gulf->id])->toBe(2)
            ->and($counts->sum())->toBe(6);
    });

    it('lists the passports behind a number: one column, one company, or every reference', function () {
        Sanctum::actingAs(User::factory()->accounts()->create());
        $url = "/api/reports/reference-report/{$this->karim->id}/passports";

        $this->getJson("{$url}?place=not_started")->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("{$url}?place=ready_for_medical")->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson("{$url}?place=medical_unfit")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);
        $this->getJson("{$url}?place=in_process")->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("{$url}?place=in_process&company_id={$this->gulf->id}")->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson("{$url}?company_id={$this->gulf->id}&per_page=1")->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2);
        $this->getJson("{$url}?place=bogus")->assertUnprocessable()->assertJsonValidationErrors('place');

        // The totals row: every reference (the deleted passport left out), or one type.
        $this->getJson('/api/reports/reference-report/passports?place=medical_pending')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.reference.name', 'Sea Star Overseas');
        $this->getJson('/api/reports/reference-report/passports')->assertOk()->assertJsonPath('meta.total', 6);
        $this->getJson('/api/reports/reference-report/passports?type=person')->assertOk()->assertJsonPath('meta.total', 5);
    });

    it('filters by search, type and reference, and sorts', function () {
        Sanctum::actingAs(User::factory()->accounts()->create());

        expect($this->getJson('/api/reports/reference-report?search=0171')->json('data.*.name'))->toBe(['Abdul Karim'])
            ->and($this->getJson('/api/reports/reference-report?type=agency')->json('data.*.name'))->toBe(['Sea Star Overseas'])
            ->and($this->getJson("/api/reports/reference-report?reference_id={$this->star->id}")->json('data.*.name'))->toBe(['Sea Star Overseas'])
            ->and($this->getJson('/api/reports/reference-report?sort=-total')->json('data.*.name'))->toBe(['Abdul Karim', 'Sea Star Overseas'])
            ->and($this->getJson('/api/reports/reference-report?sort=-type')->json('data.*.name'))->toBe(['Abdul Karim', 'Sea Star Overseas'])
            ->and($this->getJson('/api/reports/reference-report?search=zahid')->json('data'))->toBe([]);

        $this->getJson('/api/reports/reference-report?sort=balance')->assertUnprocessable()->assertJsonValidationErrors('sort');
        $this->getJson('/api/reports/reference-report?sort=quota')->assertUnprocessable()->assertJsonValidationErrors('sort');
    });

    it('counts only one company\'s passports with the company filter, and names the filters', function () {
        Sanctum::actingAs(User::factory()->accountsHead()->create());

        $this->getJson("/api/reports/reference-report?company_id={$this->gulf->id}&reference_id={$this->karim->id}")
            ->assertOk()
            ->assertJsonPath('data.*.name', ['Abdul Karim'])
            ->assertJsonPath('data.0.total', 2)
            ->assertJsonPath('totals.total', 2)
            ->assertJsonPath('filters.company.name', 'Gulf Star')
            ->assertJsonPath('filters.reference.name', 'Abdul Karim');
    });

    it('lists a reference\'s passports, newest first', function () {
        Sanctum::actingAs(User::factory()->admin()->create());

        $this->getJson("/api/reports/reference-report/{$this->karim->id}/passports")
            ->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('data.0.reference.id', $this->karim->id)
            ->assertJsonStructure(['data' => [['latest_status', 'can_edit_passport', 'workflow']], 'meta']);
    });

    it('exports the report and a reference\'s passports as CSV', function () {
        Sanctum::actingAs(User::factory()->superAdmin()->create());

        $csv = $this->get('/api/reports/reference-report?export=csv')->assertOk()->streamedContent();
        $lines = array_map('str_getcsv', explode("\n", trim(substr($csv, 3))));

        expect(array_slice($lines[0], 0, 4))->toBe(['ID', 'Reference', 'Phone', 'Total'])
            ->and(array_slice($lines[0], -3))->toBe(['In process', 'Returned', 'Unfit'])
            ->and($lines[0])->not->toContain('Balance')
            ->and($lines[0])->not->toContain('Type')
            ->and($lines[1][1])->toBe('Abdul Karim')
            ->and(end($lines)[0])->toBe('Total');

        $this->get("/api/reports/reference-report/{$this->karim->id}/passports?export=csv")
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
    });

    it('is open to every staff role', function (string $role) {
        Sanctum::actingAs(User::factory()->{$role}()->create());

        $this->getJson('/api/reports/reference-report')->assertOk();
        $this->getJson("/api/reports/reference-report/{$this->karim->id}/passports")->assertOk();
    })->with(['dataEntry', 'operationHead', 'accounts', 'accountsHead', 'admin', 'superAdmin']);

    it('rejects guests', function () {
        $this->getJson('/api/reports/reference-report')->assertUnauthorized();
    });
});
