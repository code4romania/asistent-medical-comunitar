<?php

declare(strict_types=1);

use App\Enums\Beneficiary\Type;
use App\Filament\Resources\Beneficiaries\Pages\ListBeneficiaries;
use App\Models\Beneficiary;
use App\Models\Intervention;
use App\Models\Intervention\InterventionableIndividualService;
use App\Models\User;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->nurse = User::factory()->nurse()->create();

    $this->actingAs($this->nurse);
});

function createBeneficiary(User $nurse, Type $type, string $at): Beneficiary
{
    test()->travelTo(now()->parse($at));

    $beneficiary = Beneficiary::factory()->create([
        'nurse_id' => $nurse->id,
        'type' => $type,
    ]);

    test()->travelBack();

    return $beneficiary;
}

it('sorts beneficiaries by the most recently added service', function () {
    $first = createBeneficiary($this->nurse, Type::REGULAR, '-3 days');
    $second = createBeneficiary($this->nurse, Type::REGULAR, '-1 day');
    $third = createBeneficiary($this->nurse, Type::OCASIONAL, '-2 days');

    InterventionableIndividualService::factory()
        ->has(Intervention::factory()->for($first), 'intervention')
        ->create();

    livewire(ListBeneficiaries::class)
        ->assertCanSeeTableRecords([$first, $second, $third], inOrder: true);
});

it('shows when the last service was added', function () {
    $beneficiary = createBeneficiary($this->nurse, Type::REGULAR, '2026-01-15 10:30:00');

    $this->travelTo('2026-02-01 09:00:00');

    InterventionableIndividualService::factory()
        ->has(Intervention::factory()->for($beneficiary), 'intervention')
        ->create();

    livewire(ListBeneficiaries::class)
        ->assertTableColumnStateSet('last_service_added_at', '2026-02-01 09:00:00', $beneficiary);
});
