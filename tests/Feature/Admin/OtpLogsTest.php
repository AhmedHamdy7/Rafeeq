<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Identity\Enums\OtpStatus;
use App\Domains\Identity\Models\OtpChallenge;
use App\Livewire\Admin\OtpLogs;
use Livewire\Livewire;

/**
 * The sign-in codes report: totals for a period, one number's history, and nothing that would
 * let staff read a code or browse who signs in.
 */
function otpRow(string $phone, OtpStatus $status, array $extra = []): OtpChallenge
{
    return OtpChallenge::factory()->create(['phone_e164' => $phone, 'status' => $status] + $extra);
}

it('counts the codes of the period and how many signed in', function () {
    actingAsAdmin(adminWithRole(AdminRole::Support));
    otpRow('+201112498878', OtpStatus::Verified, ['provider_reference' => 'akedly-ref-1', 'verified_at' => now()]);
    otpRow('+201112498878', OtpStatus::Expired);
    otpRow('+201012345678', OtpStatus::Blocked);
    otpRow('+201012345678', OtpStatus::Verified, ['created_at' => now()->subDays(3)]); // outside 24h

    Livewire::test(OtpLogs::class)
        ->assertViewHas('stats', fn (array $s) => $s['total'] === 3 && $s['verified'] === 1 && $s['rate'] === 33 && $s['blocked'] === 1)
        ->set('range', '7d')
        ->assertViewHas('stats', fn (array $s) => $s['total'] === 4 && $s['verified'] === 2);
});

it('shows one number’s codes when searched by the full number, masked', function () {
    actingAsAdmin(adminWithRole(AdminRole::Support));
    otpRow('+201112498878', OtpStatus::Verified, ['provider_reference' => 'akedly-ref-1', 'verified_at' => now()]);
    otpRow('+201012345678', OtpStatus::Expired);

    Livewire::test(OtpLogs::class)
        ->set('phone', '01112498878')
        ->assertSee('+20 111 *** 8878')
        ->assertSee('akedly-ref-1')
        ->assertDontSee('*** 5678')
        // 🔒 Never the full number.
        ->assertDontSee('+201112498878');
});

it('says so when the search is not a phone number', function () {
    actingAsAdmin(adminWithRole(AdminRole::Support));

    Livewire::test(OtpLogs::class)
        ->set('phone', 'mona')
        ->assertSee(__('admin/otp_logs.bad_phone'));
});

it('is closed to finance, who never field sign-in questions', function () {
    actingAsAdmin(adminWithRole(AdminRole::Finance));

    Livewire::test(OtpLogs::class)->assertForbidden();
});
