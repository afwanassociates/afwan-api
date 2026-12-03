<?php

use App\Models\Company;
use App\Models\Party;
use App\Models\PassportEntry;
use App\Models\User;
use App\Services\PassportReturnService;
use App\Support\PassportSearch;
use Laravel\Sanctum\Sanctum;

/**
 * One passport search everywhere: digits only find that SL (entry no.) and nothing else; any
 * other text searches the name and passport number.
 */
function searchIds(string $search): array
{
    $query = PassportEntry::query();
    PassportSearch::apply($query, $search);

    return $query->pluck('id')->all();
}

it('finds only the passport with that SL when the search is digits only', function () {
    $target = PassportEntry::factory()->create(['passport_name' => 'KARIM', 'passport_number' => 'QWERTYUI']);
    // Its passport number holds the SL's digits: not listed for an SL search.
    $other = PassportEntry::factory()->create(['passport_name' => 'RAHIM', 'passport_number' => "A{$target->entry_no}{$target->entry_no}7"]);

    expect(searchIds((string) $target->entry_no))->toBe([$target->id])
        ->and(searchIds(" {$target->entry_no} "))->toBe([$target->id])
        ->and(searchIds('rahim'))->toBe([$other->id])
        ->and(searchIds('QWERTY'))->toBe([$target->id])
        ->and(searchIds(''))->toHaveCount(2);
});

it('is used by the Returned Passports page', function () {
    $passport = PassportEntry::factory()->create(['passport_number' => 'QWERTYUI']);
    $other = PassportEntry::factory()->create(['passport_number' => "B{$passport->entry_no}{$passport->entry_no}9"]);
    $head = User::factory()->operationHead()->create();
    foreach ([$passport, $other] as $p) {
        app(PassportReturnService::class)->returnPassport($p->fresh(), ['return_date' => '2026-11-11', 'receiver_name' => 'Owner', 'receiver_phone' => '01700000000'], $head);
    }
    Sanctum::actingAs($head);

    expect($this->getJson("/api/reports/returned-passports?q={$passport->entry_no}")->assertOk()->json('data.*.passport.id'))
        ->toBe([$passport->id]);
});

it('is used by the Payment Report', function () {
    $party = Party::factory()->agency()->create();
    $company = Company::factory()->create(['country_code' => 'MY', 'rate' => 20000]);
    [$passport, $other] = PassportEntry::factory()->count(2)->create([
        'reference_id' => $party->id, 'company_id' => $company->id, 'country_code' => 'BD',
    ])->all();
    $other->update(['passport_number' => "C{$passport->entry_no}{$passport->entry_no}5"]);
    Sanctum::actingAs(User::factory()->accountsHead()->create());

    expect($this->getJson("/api/payment-report?q={$passport->entry_no}")->assertOk()->json('data.0.companies.0.passports.*.id'))
        ->toBe([$passport->id]);
});
