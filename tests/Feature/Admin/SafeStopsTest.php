<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminAction;
use App\Domains\Geo\Models\SafeStop;
use App\Livewire\Admin\SafeStops;
use Livewire\Livewire;

it('lists safe stops and finds them by name', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));
    SafeStop::factory()->create(['label' => 'Ring Road · Exit 12']);
    SafeStop::factory()->create(['label' => 'Rehab Gate 6', 'label_ar' => 'بوابة الرحاب ٦']);

    Livewire::test(SafeStops::class)
        ->assertSee('Ring Road · Exit 12')
        ->assertSee('Rehab Gate 6')
        ->set('search', 'Exit')
        ->assertSee('Ring Road · Exit 12')
        ->assertDontSee('Rehab Gate 6')
        ->set('search', 'الرحاب')
        ->assertSee('Rehab Gate 6');

    $this->get(route('admin.safe-stops'))->assertOk();
});

it('adds a safe stop with its point and audits it', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(SafeStops::class)
        ->call('create')
        ->set('label', 'Ring Road · Exit 12')
        ->set('labelAr', 'الدائري · مخرج ١٢')
        ->set('lat', '30.0624')
        ->set('lng', '31.3614')
        ->call('save')
        ->assertHasNoErrors();

    $stop = SafeStop::sole();

    expect($stop->label)->toBe('Ring Road · Exit 12')
        ->and((float) $stop->lat)->toBe(30.0624)
        ->and($stop->point->lng)->toEqualWithDelta(31.3614, 0.00001)
        ->and($stop->active)->toBeTrue()
        ->and(AdminAction::query()->where('action', 'safe_stop.create')->count())->toBe(1);
});

it('refuses a stop without a name, with a point off the globe or an unknown place', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(SafeStops::class)
        ->call('create')
        ->set('lat', '95')
        ->set('lng', '31.3')
        ->set('placeId', '01JUNKNOWNPLACE00000000000')
        ->call('save')
        ->assertHasErrors(['label', 'lat', 'placeId']);

    expect(SafeStop::query()->count())->toBe(0);
});

it('edits a safe stop and switches it off', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));
    $stop = SafeStop::factory()->create(['label' => 'Old name']);

    Livewire::test(SafeStops::class)
        ->call('edit', $stop->id)
        ->assertSet('label', 'Old name')
        ->set('label', 'Ring Road · Exit 13')
        ->set('lat', '30.07')
        ->set('active', false)
        ->call('save')
        ->assertHasNoErrors();

    $stop->refresh();

    expect($stop->label)->toBe('Ring Road · Exit 13')
        ->and((float) $stop->lat)->toBe(30.07)
        ->and($stop->active)->toBeFalse()
        ->and(AdminAction::query()->where('action', 'safe_stop.update')->sole()->old_value['label'])->toBe('Old name');
});

it('deletes a safe stop after a confirm, and audits it', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));
    $stop = SafeStop::factory()->create();

    Livewire::test(SafeStops::class)
        ->call('confirmDelete', $stop->id)
        ->call('delete')
        ->assertHasNoErrors();

    expect(SafeStop::query()->count())->toBe(0)
        ->and(AdminAction::query()->where('action', 'safe_stop.delete')->count())->toBe(1);
});

it('belongs to staff who manage settings', function (AdminRole $role) {
    actingAsAdmin(adminWithRole($role));

    Livewire::test(SafeStops::class)->assertForbidden();
    $this->get(route('admin.safe-stops'))->assertForbidden();
})->with([AdminRole::Operations, AdminRole::SafetyLead, AdminRole::Verification, AdminRole::Finance, AdminRole::Support]);
