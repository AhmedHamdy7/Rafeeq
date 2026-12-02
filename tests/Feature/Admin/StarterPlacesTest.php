<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminAction;
use App\Domains\Geo\Models\StarterPlace;
use App\Livewire\Admin\StarterPlaces;
use Livewire\Livewire;

it('lists the starter places in their order', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(StarterPlaces::class)
        ->assertSeeInOrder(['Smart Village', 'Fifth Settlement', 'Cairo University', 'Downtown']);

    $this->get(route('admin.starter-places'))->assertOk();
});

it('adds a starter place after the last one and audits it', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(StarterPlaces::class)
        ->call('create')
        ->assertSet('sortOrder', '5')
        ->set('label', 'Maadi')
        ->set('labelAr', 'المعادي')
        ->set('areaLabel', 'Cairo')
        ->set('lat', '29.9602')
        ->set('lng', '31.2569')
        ->call('save')
        ->assertHasNoErrors();

    $place = StarterPlace::query()->where('label', 'Maadi')->sole();

    expect($place->label_ar)->toBe('المعادي')
        ->and($place->area_label_ar)->toBeNull()
        ->and($place->sort_order)->toBe(5)
        ->and($place->active)->toBeTrue()
        ->and(AdminAction::query()->where('action', 'starter_place.create')->count())->toBe(1);
});

it('refuses a place without a name or with a point off the globe', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(StarterPlaces::class)
        ->call('create')
        ->set('lat', '95')
        ->set('lng', '31.3')
        ->call('save')
        ->assertHasErrors(['label', 'lat']);
});

it('edits, switches off and deletes a starter place', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));
    $place = StarterPlace::query()->where('label', 'Downtown')->sole();

    Livewire::test(StarterPlaces::class)
        ->call('edit', $place->id)
        ->assertSet('label', 'Downtown')
        ->set('label', 'Tahrir')
        ->set('active', false)
        ->call('save')
        ->assertHasNoErrors()
        ->call('confirmDelete', $place->id)
        ->call('delete');

    expect(StarterPlace::query()->find($place->id))->toBeNull()
        ->and(AdminAction::query()->where('action', 'starter_place.update')->sole()->old_value['label'])->toBe('Downtown')
        ->and(AdminAction::query()->where('action', 'starter_place.delete')->count())->toBe(1);
});

it('keeps the page from admins who cannot manage settings', function () {
    actingAsAdmin(adminWithRole(AdminRole::Support));

    $this->get(route('admin.starter-places'))->assertForbidden();
});
