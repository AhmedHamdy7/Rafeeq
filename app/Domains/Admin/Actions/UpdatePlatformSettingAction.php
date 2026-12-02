<?php

namespace App\Domains\Admin\Actions;

use App\Domains\Admin\Models\AdminUser;
use App\Domains\Admin\Models\PlatformSetting;
use App\Domains\Admin\Support\AdminActionLog;
use App\Domains\Admin\Support\SettingsCatalogue;
use App\Domains\Admin\Support\SettingsLadders;
use App\Domains\Commute\Jobs\RepriceFutureTrips;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * Changing one of the platform's tunable numbers from the dashboard (Chapter 12, SETTINGS).
 *
 * This is the half of binding standard #11 ("no magic number in the code — every number in
 * platform_settings") that was never built: every settings class already read
 * `platform_settings` first, and nothing but a console could write it.
 *
 * Every change and every reset is audited with a reason and the value before and after,
 * because these numbers move what members experience — how long an OTP lives, how long a
 * driver waits, how long a GPS trail is kept — and "who changed the wait time, and why" is
 * a question somebody will ask.
 *
 * The page validates too; this re-validates, because the catalogue's bounds are the rule
 * and a Livewire action is a request the browser can shape however it likes.
 */
final readonly class UpdatePlatformSettingAction
{
    /**
     * Pairs that must stay in order, checked against the value the OTHER key will have.
     * A Comfort km rate below the Standard one would make the badge a discount (PAY-42).
     */
    private const array ORDERED_PAIRS = [
        ['pricing.km_rate_standard_piastres', 'pricing.km_rate_comfort_piastres'],
        ['profile.full_name_min_length', 'profile.full_name_max_length'],
    ];

    private const array REPRICING_KEYS = ['pricing.commission_rate_percent', 'pricing.min_commission_piastres'];

    public function update(string $key, int $value, AdminUser $admin, string $reason): void
    {
        $entry = $this->editable($key);

        if ($value < $entry['min'] || $value > $entry['max']) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                'value' => [__('admin.settings.out_of_range', ['min' => $entry['min'], 'max' => $entry['max']])],
            ]);
        }

        $this->assertStaysInOrder($key, $value);

        DB::transaction(function () use ($key, $value, $admin, $reason): void {
            $before = $this->current($key);

            $setting = PlatformSetting::query()->find($key) ?? new PlatformSetting(['setting_key' => $key]);
            $setting->setting_value = $value;
            $setting->value_type = 'integer';
            $setting->updated_by = $admin->id;
            $setting->save();

            AdminActionLog::record($admin, 'settings.update', $setting,
                before: ['value' => $before],
                after: ['value' => $value],
                reason: $reason,
            );
        });

        $this->repriceIfCommission($key);
    }

    private function repriceIfCommission(string $key): void
    {
        if (in_array($key, self::REPRICING_KEYS, true)) {
            RepriceFutureTrips::dispatch()->afterCommit();
        }
    }

    /**
     * Back to the shipped default: the row is removed, so the code reads `config/rafeeq.php`
     * again — and a later change to that default reaches this instance, which an override
     * that merely equals today's default would not.
     */
    public function updateText(string $key, string $value, AdminUser $admin, string $reason): void
    {
        $entry = SettingsCatalogue::textEntry($key) ?? throw DomainException::of(ErrorCode::NotFound);

        if (($entry['required'] ?? false) && trim($value) === '') {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: ['value' => [__('admin.settings.required_text')]]);
        }

        // A setting with a fixed list of choices takes only those.
        if (isset($entry['options']) && ! in_array($value, $entry['options'], true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: ['value' => [__('validation.in', ['attribute' => __('admin.settings.value')])]]);
        }

        DB::transaction(function () use ($key, $value, $admin, $reason): void {
            $before = PlatformSetting::value($key);

            $setting = PlatformSetting::query()->find($key) ?? new PlatformSetting(['setting_key' => $key]);
            $setting->setting_value = $value;
            $setting->value_type = 'string';
            $setting->updated_by = $admin->id;
            $setting->save();

            AdminActionLog::record($admin, 'settings.update', $setting,
                before: ['value' => $before],
                after: ['value' => $value],
                reason: $reason,
            );
        });
    }

    public function reset(string $key, AdminUser $admin, string $reason): void
    {
        if ((SettingsCatalogue::textEntry($key)['required'] ?? false) === true) {
            throw DomainException::of(ErrorCode::ValidationFailed, fields: ['value' => [__('admin.settings.required_text')]]);
        }
        if (SettingsCatalogue::textEntry($key) === null) {
            $this->editable($key);
        }

        $setting = PlatformSetting::query()->find($key);

        if ($setting === null) {
            return;
        }

        if (SettingsCatalogue::textEntry($key) === null) {
            $this->assertStaysInOrder($key, (int) SettingsCatalogue::defaultFor($key));
        }

        DB::transaction(function () use ($setting, $key, $admin, $reason): void {
            $before = $setting->setting_value;

            $setting->delete();

            AdminActionLog::record($admin, 'settings.reset', $setting,
                before: ['value' => $before],
                after: ['value' => SettingsCatalogue::defaultFor($key)],
                reason: $reason,
            );
        });

        $this->repriceIfCommission($key);
    }

    /**
     * @return array{group: string, min: int, max: int, unit: string, locked?: string}
     */
    private function editable(string $key): array
    {
        $entry = SettingsCatalogue::entry($key);

        // Not in the catalogue: a key nothing reads, or one somebody typed. Either way, no.
        if ($entry === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if (isset($entry['locked'])) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $entry;
    }

    /**
     * F02 · a whole fee ladder at once: every rung within its bounds, none below the rung before
     * it, all written together or none. Each rung that changed gets its own audit row, with the
     * same reason, as if it had been edited on its own.
     *
     * @param  array<string, int>  $values  rung label => percent, as SettingsLadders::LADDERS names them
     */
    public function updateLadder(string $ladder, array $values, AdminUser $admin, string $reason): void
    {
        $rungs = SettingsLadders::ladder($ladder) ?? throw DomainException::of(ErrorCode::NotFound);

        $previous = null;

        foreach ($rungs as $rung => $key) {
            $entry = $this->editable($key);
            $value = (int) ($values[$rung] ?? $this->current($key));

            if ($value < $entry['min'] || $value > $entry['max']) {
                throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                    "ladder.{$rung}" => [__('admin.settings.out_of_range', ['min' => $entry['min'], 'max' => $entry['max']])],
                ]);
            }

            if ($previous !== null && $value < $previous) {
                throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                    "ladder.{$rung}" => [__('admin.settings.ladder_goes_down')],
                ]);
            }

            $previous = $value;
        }

        DB::transaction(function () use ($rungs, $values, $admin, $reason): void {
            foreach ($rungs as $rung => $key) {
                $value = (int) ($values[$rung] ?? $this->current($key));

                if ($value !== (int) $this->current($key)) {
                    $this->update($key, $value, $admin, $reason);
                }
            }
        });
    }

    private function assertStaysInOrder(string $key, int $value): void
    {
        foreach (self::ORDERED_PAIRS as [$low, $high]) {
            $ordered = match ($key) {
                $low => $value < (int) $this->current($high),
                $high => (int) $this->current($low) < $value,
                default => true,
            };

            if (! $ordered) {
                throw DomainException::of(ErrorCode::ValidationFailed, fields: [
                    'value' => [__('admin.settings.out_of_order', [
                        'low' => $low,
                        'high' => $high,
                    ])],
                ]);
            }
        }
    }

    private function current(string $key): mixed
    {
        return PlatformSetting::value($key, SettingsCatalogue::defaultFor($key));
    }
}
