<?php

declare(strict_types=1);

use App\Enums\Beneficiary\Type;
use App\Filament\Resources\Beneficiaries\Pages\ListInterventions;
use App\Models\Beneficiary;
use App\Models\Intervention;
use App\Models\Intervention\InterventionableCase;
use App\Models\Intervention\InterventionableIndividualService;
use App\Models\User;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $nurse = User::factory()->nurse()->create();

    $this->actingAs($nurse);

    $this->travelTo(now()->subMonth());

    $this->beneficiary = Beneficiary::factory()->create([
        'nurse_id' => $nurse->id,
        'type' => Type::REGULAR,
    ]);

    $this->travelBack();
});

function addIndividualService(Beneficiary $beneficiary, string $at, ?Intervention $case = null): Intervention
{
    test()->travelTo(now()->parse($at));

    $intervention = InterventionableIndividualService::factory()
        ->has(Intervention::factory()->for($beneficiary)->state(['parent_id' => $case?->id]), 'intervention')
        ->create()
        ->intervention;

    test()->travelBack();

    return $intervention;
}

function addCase(Beneficiary $beneficiary, string $at): Intervention
{
    test()->travelTo(now()->parse($at));

    $intervention = InterventionableCase::factory()
        ->has(Intervention::factory()->for($beneficiary), 'intervention')
        ->create()
        ->intervention;

    test()->travelBack();

    return $intervention;
}

it('sorts interventions by the most recently added service', function () {
    $case = addCase($this->beneficiary, '-10 days');
    $service = addIndividualService($this->beneficiary, '-2 days');
    addIndividualService($this->beneficiary, '-1 day', $case);

    livewire(ListInterventions::class, ['record' => $this->beneficiary->getRouteKey()])
        ->assertCanSeeTableRecords([$case, $service], inOrder: true);
});

it('shows when the last service was added', function () {
    $case = addCase($this->beneficiary, '2026-01-10 08:00:00');
    addIndividualService($this->beneficiary, '2026-01-12 11:15:00', $case);
    addIndividualService($this->beneficiary, '2026-01-20 14:45:00', $case);
    $service = addIndividualService($this->beneficiary, '2026-01-15 09:30:00');
    $emptyCase = addCase($this->beneficiary, '2026-01-25 10:00:00');

    livewire(ListInterventions::class, ['record' => $this->beneficiary->getRouteKey()])
        ->assertTableColumnStateSet('last_service_added_at', '2026-01-20 14:45:00', $case)
        ->assertTableColumnStateSet('last_service_added_at', '2026-01-15 09:30:00', $service)
        ->assertTableColumnStateSet('last_service_added_at', null, $emptyCase);
});
