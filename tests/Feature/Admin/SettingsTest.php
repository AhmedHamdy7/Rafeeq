<?php

use App\Domains\Admin\Actions\UpdatePlatformSettingAction;
use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminAction;
use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Admin\Support\SettingsCatalogue;
use App\Domains\Commute\Support\PricingSettings;
use App\Domains\Trip\Support\TripSettings;
use App\Livewire\Admin\Settings;
use Illuminate\Support\Facades\Lang;
use Livewire\Livewire;

/**
 * The SETTINGS page (Phase 13) — the half of standard #11 that was never built: every
 * settings class read `platform_settings` first, and nothing but a console could write it.
 */

/**
 * Every key the code reads through a settings class or `PlatformSetting::value()`.
 *
 * @return list<string>
 */
function settingKeysReadByTheCode(): array
{
    $keys = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../../app', FilesystemIterator::SKIP_DOTS));

    foreach ($files as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }

        $source = (string) file_get_contents($file->getPathname());

        // `self::get('trip.wait_grace_seconds')` and `PlatformSetting::value(\n 'x.y', …)`.
        preg_match_all("/(?:self::get|PlatformSetting::value)\(\s*'([a-z_]+(?:\.[a-z0-9_]+)+)'/", $source, $matches);

        array_push($keys, ...$matches[1]);
    }

    return array_values(array_unique($keys));
}

/**
 * 🔴 The catalogue is the whitelist the page edits, so it must be exactly what the code reads:
 * a missing key is a number nobody can tune; an extra key is a field that changes nothing.
 */
it('lists exactly the settings the code reads', function () {
    $read = settingKeysReadByTheCode();

    expect($read)->not->toBeEmpty();

    expect(array_values(array_diff($read, array_keys(SettingsCatalogue::ENTRIES))))->toBe([],
        'Read by the code but missing from SettingsCatalogue — nobody can tune it.');

    expect(array_values(array_diff(array_keys(SettingsCatalogue::ENTRIES), $read)))->toBe([],
        'In SettingsCatalogue but read by nothing — changing it would change nothing.');
});

it('ships every default inside its own bounds, with wording in both languages', function () {
    foreach (SettingsCatalogue::ENTRIES as $key => $entry) {
        $default = SettingsCatalogue::defaultFor($key);

        expect($default)->not->toBeNull("{$key} has no default in config/rafeeq.php")
            ->and((int) $default >= $entry['min'] && (int) $default <= $entry['max'])
            ->toBeTrue("{$key}'s shipped default {$default} is outside {$entry['min']}–{$entry['max']}");

        foreach (['en', 'ar'] as $locale) {
            expect(Lang::has(SettingsCatalogue::labelKey($key), $locale))->toBeTrue("{$key} has no {$locale} label");
            expect(Lang::has('admin.settings.units.'.$entry['unit'], $locale))->toBeTrue("unit {$entry['unit']} has no {$locale} label");
        }
    }
});

function changeSetting(string $key, string $value, string $reason = 'Drivers report the Ring Road needs longer.')
{
    return Livewire::test(Settings::class)
        ->call('edit', $key)
        ->set('value', $value)
        ->set('reason', $reason)
        ->call('save');
}

it('changes a setting, and the code reads the new value at once', function () {
    $admin = actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    expect(TripSettings::waitGraceSeconds())->toBe(300);

    changeSetting('trip.wait_grace_seconds', '420')->assertHasNoErrors();

    expect(TripSettings::waitGraceSeconds())->toBe(420);

    $audit = AdminAction::query()->where('action', 'settings.update')->sole();

    expect($audit->admin_id)->toBe($admin->id)
        ->and($audit->entity_id)->toBe('trip.wait_grace_seconds')
        ->and($audit->old_value)->toBe(['value' => 300])
        ->and($audit->new_value)->toBe(['value' => 420])
        ->and($audit->reason)->toContain('Ring Road')
        ->and(PlatformSetting::find('trip.wait_grace_seconds')->updated_by)->toBe($admin->id);
});

it('refuses a value outside the bounds', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    // A retention of 9 days instead of 90 — the slip of the keyboard the bounds exist for.
    changeSetting('trip.location_retention_days', '9')->assertHasErrors('value');

    expect(PlatformSetting::find('trip.location_retention_days'))->toBeNull();
});

it('requires a reason', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    changeSetting('trip.wait_grace_seconds', '420', reason: '')->assertHasErrors('reason');
});

it('keeps the Comfort km rate above the Standard one', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    // Standard ships at 7.50 EGP a km; a Comfort rate under it would make the badge a discount.
    changeSetting('pricing.km_rate_comfort_piastres', '700')->assertHasErrors('value');

    expect(PlatformSetting::find('pricing.km_rate_comfort_piastres'))->toBeNull();
});

/**
 * 🔴 The dataset is DERIVED from the catalogue rather than listed by hand.
 *
 * It used to name its two keys literally, and when `auth.pin.length` left the catalogue with the
 * local PIN this test did not fail usefully — it errored with `Undefined array key`, which reads
 * like a broken test rather than a stale list. Worse, the opposite mistake was silent: locking a
 * NEW setting added no coverage until somebody remembered to extend the array.
 *
 * Derived, both directions are automatic — every locked setting is covered the moment it is
 * locked, and an unlocked one cannot linger here.
 */
it('will not change a locked setting', function (string $key) {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    changeSetting($key, (string) SettingsCatalogue::ENTRIES[$key]['min'])->assertHasErrors('value');

    expect(PlatformSetting::find($key))->toBeNull();
})->with(array_keys(array_filter(
    SettingsCatalogue::ENTRIES,
    fn (array $entry): bool => isset($entry['locked']),
)));

/**
 * PAY-41: the commission moves from 10% in the beta to 15% at launch, from this page. The quote reads
 * the live setting; days already generated keep the figures they were priced with (PAY-44), which
 * ScheduledTripGenerationTest proves.
 */
it('lets staff change the commission, and the next quote uses it', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    expect(PricingSettings::commissionRatePercent())->toBe(20);

    changeSetting('pricing.commission_rate_percent', '15')->assertHasNoErrors();

    expect(PricingSettings::commissionRatePercent())->toBe(15);
});

it('will not write a key that is not in the catalogue', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(Settings::class)
        ->call('edit', 'trip.made_up_setting')
        ->set('value', '5')
        ->set('reason', 'Trying to write something that does not exist.')
        ->call('save')
        ->assertNotFound();

    expect(PlatformSetting::find('trip.made_up_setting'))->toBeNull();
});

/**
 * Removing the row rather than writing the default, so a later change to the shipped default
 * reaches this instance too.
 */
it('resets a setting by removing the override, and audits it', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    changeSetting('trip.wait_grace_seconds', '420');

    Livewire::test(Settings::class)
        ->call('edit', 'trip.wait_grace_seconds', 'reset')
        ->set('reason', 'Back to the default after the trial week.')
        ->call('save')
        ->assertHasNoErrors();

    expect(PlatformSetting::find('trip.wait_grace_seconds'))->toBeNull()
        ->and(TripSettings::waitGraceSeconds())->toBe(300)
        ->and(AdminAction::query()->where('action', 'settings.reset')->sole()->new_value)->toBe(['value' => 300]);
});

it('belongs to the super admin alone', function (AdminRole $role) {
    actingAsAdmin(adminWithRole($role));

    Livewire::test(Settings::class)->assertForbidden();
})->with([AdminRole::Operations, AdminRole::SafetyLead, AdminRole::Verification, AdminRole::Finance, AdminRole::Support]);

/*
 * The page layout: one section on screen, a search across all of them, and "changed only".
 */
it('shows one section at a time and switches between them', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(Settings::class)
        ->assertViewHas('active', 'auth')
        ->assertSee('auth.otp.ttl_seconds')
        ->assertDontSee('trip.wait_grace_seconds')
        ->call('showGroup', 'trip')
        ->assertViewHas('active', 'trip')
        ->assertSee('trip.wait_grace_seconds')
        ->assertDontSee('auth.otp.ttl_seconds')
        // An unknown section changes nothing.
        ->call('showGroup', 'nope')
        ->assertViewHas('active', 'trip');
});

it('searches every section by label or key', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(Settings::class)
        ->set('search', 'wait_grace')
        ->assertSee('trip.wait_grace_seconds')
        ->assertDontSee('auth.otp.ttl_seconds')
        ->set('search', __(SettingsCatalogue::labelKey('auth.otp.ttl_seconds')))
        ->assertSee('auth.otp.ttl_seconds')
        ->set('search', 'no-such-setting-anywhere')
        ->assertSee(__('admin.settings.no_results', ['q' => 'no-such-setting-anywhere']));
});

it('narrows to the settings moved off their default', function () {
    $admin = adminWithRole(AdminRole::SuperAdmin);
    app(UpdatePlatformSettingAction::class)->update('trip.wait_grace_seconds', 420, $admin, 'Drivers report the Ring Road needs longer.');
    actingAsAdmin($admin);

    Livewire::test(Settings::class)
        ->call('showGroup', 'trip')
        ->set('changedOnly', true)
        ->assertSee('trip.wait_grace_seconds')
        ->assertDontSee('trip.arrival_radius_meters')
        ->assertViewHas('counts', fn (array $counts) => $counts['trip']['changed'] === 1);
});

it('opens the section of the setting being changed', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(Settings::class)
        ->call('edit', 'trip.wait_grace_seconds')
        ->assertViewHas('active', 'trip')
        ->assertSee(__('admin.settings.new_value'));
});

it('lets staff choose how the sign-in code is delivered, from the fixed choices only', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    // On automatic until somebody chooses.
    Livewire::test(Settings::class)->call('edit', 'auth.otp.channel')->assertSet('value', 'auto');

    changeSetting('auth.otp.channel', 'sms', 'Members asked for SMS, not WhatsApp.')->assertHasNoErrors();
    expect(SettingsCatalogue::text('auth.otp.channel'))->toBe('sms');

    changeSetting('auth.otp.channel', 'pigeon', 'Trying a channel that does not exist.')->assertHasErrors('value');
    expect(SettingsCatalogue::text('auth.otp.channel'))->toBe('sms');
});
