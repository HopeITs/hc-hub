<?php

use Modules\Hr\Enums\ContractType as ContractTypeEnum;
use Modules\Hr\Models\Contract;
use Modules\Hr\Models\ContractType;
use Modules\Hr\Models\RenewalJourney;
use Modules\Hr\Support\Journeys\RenewalJourneys;

/*
| A renewal journey asks HR to decide. A contract that renews automatically
| needs no decision, so it opens none (R2-8).
*/

test('a renewal journey opens only for a contract ending soon without automatic renewal', function () {
    $this->travelTo('2026-09-01 21:45:00');
    $annual = ContractType::query()->find(1) ?? ContractType::factory()->create(['id' => 1]);
    $contract = fn (bool $autoRenew): Contract => Contract::factory()->create([
        'contract_type_id' => $annual->id,
        'type' => ContractTypeEnum::FullTime->value,
        'start_date' => '2026-01-01',
        'end_date' => '2026-09-20',
        'is_active' => true,
        'auto_renew' => $autoRenew,
    ]);

    $manual = $contract(false);
    $automatic = $contract(true);
    $journeys = app(RenewalJourneys::class);

    expect($journeys->startDue(today()))->toBe(1)
        ->and($journeys->startForContract($automatic))->toBeNull()
        ->and(RenewalJourney::query()->where('contract_id', $manual->id)->exists())->toBeTrue();
});
