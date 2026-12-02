<?php

use App\Domains\Admin\Models\PlatformSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

it('caches its value indefinitely and invalidates on write', function () {
    $setting = PlatformSetting::factory()->create(['setting_key' => 'trip.grace_period_seconds', 'setting_value' => 300]);

    expect(PlatformSetting::value('trip.grace_period_seconds'))->toBe(300)
        ->and(Cache::has('platform_settings.v2.trip.grace_period_seconds'))->toBeTrue();

    $setting->update(['setting_value' => 900]);

    expect(PlatformSetting::value('trip.grace_period_seconds'))->toBe(900);
});

it('falls back to the given default when the key is missing', function () {
    expect(PlatformSetting::value('does.not.exist', 42))->toBe(42);
});

it('never caches one caller default and serves it to another', function () {
    // Caching the fallback would freeze the first caller's value forever.
    expect(PlatformSetting::value('missing.key', 42))->toBe(42)
        ->and(PlatformSetting::value('missing.key', 99))->toBe(99)
        ->and(PlatformSetting::value('missing.key'))->toBeNull();
});

it('stops serving the default once the setting actually exists', function () {
    expect(PlatformSetting::value('later.key', 'fallback'))->toBe('fallback');

    PlatformSetting::factory()->create(['setting_key' => 'later.key', 'setting_value' => 'real']);

    expect(PlatformSetting::value('later.key', 'fallback'))->toBe('real');
});

it('reads a missing setting from the database once', function () {
    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        if (str_contains($query->sql, 'platform_settings')) {
            $reads++;
        }
    });

    PlatformSetting::value('never.saved', 1);
    PlatformSetting::value('never.saved', 2);

    expect($reads)->toBe(1)
        ->and(PlatformSetting::value('never.saved', 3))->toBe(3);
});

it('serves a setting saved after it was read as missing', function () {
    expect(PlatformSetting::value('saved.later', 'fallback'))->toBe('fallback');

    PlatformSetting::factory()->create(['setting_key' => 'saved.later', 'setting_value' => 'stored']);

    expect(PlatformSetting::value('saved.later', 'fallback'))->toBe('stored');
});
