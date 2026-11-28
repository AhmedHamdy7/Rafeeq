<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Support\Navigation;

it('opens Horizon on the dashboard for staff who maintain the system', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    test()->get('/admin/horizon')->assertOk();
});

it('keeps Horizon from staff without the system permission, and from the signed out', function () {
    test()->get('/admin/horizon')->assertRedirect();

    actingAsAdmin(adminWithRole(AdminRole::Support));

    test()->get('/admin/horizon')->assertForbidden();
});

it('lists Horizon and Pulse in the dashboard menu next to System', function () {
    $keys = collect(Navigation::for(adminWithRole(AdminRole::SuperAdmin)))
        ->flatMap(fn (array $group): array => array_column($group['items'], 'key'))
        ->all();

    expect($keys)->toContain('system', 'queues')
        ->and(config('pulse.path'))->toBe('admin/pulse')
        ->and(config('pulse.middleware'))->toContain('auth:admin', 'admin.mfa')
        ->and(config('horizon.path'))->toBe('admin/horizon')
        ->and(array_keys(config('horizon.defaults')))->toBe(['outbox', 'workers'])
        ->and(config('horizon.defaults.outbox.queue'))->toBe(['high']);
});
