<?php

use App\Domains\Admin\Enums\AdminRole;
use App\Domains\Admin\Models\AdminAction;
use App\Domains\Campaign\Enums\CampaignKind;
use App\Domains\Campaign\Enums\CampaignTrigger;
use App\Domains\Campaign\Models\Campaign;
use App\Domains\Campaign\Models\CampaignDelivery;
use App\Domains\Campaign\Support\CampaignRunner;
use App\Domains\Identity\Models\Device;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Jobs\DeliverPushNotification;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Models\NotificationPreference;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Livewire\Admin\Campaigns as CampaignsPage;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Campaigns: notifications that send themselves. Who they reach, when, and that nobody gets the
 * same run twice.
 */

/** A Cairo wall-clock moment, as the runner's "now". */
function cairo(string $at): CarbonImmutable
{
    return CarbonImmutable::parse($at, 'Africa/Cairo');
}

function campaignInbox(string $type = 'campaign_service'): int
{
    return Notification::query()->where('type', $type)->where('channel', 'in_app')->count();
}

it('sends a one-off at its time, once, then marks it sent', function () {
    User::factory()->count(3)->create();
    $campaign = Campaign::factory()->create(['scheduled_for' => cairo('2026-11-28 10:00')->utc()]);
    $runner = app(CampaignRunner::class);

    expect($runner->runDue(cairo('2026-11-28 09:59')))->toBe(0);
    expect($runner->runDue(cairo('2026-11-28 10:00')))->toBe(3);
    expect($runner->runDue(cairo('2026-11-28 10:05')))->toBe(0);

    $campaign->refresh();

    expect($campaign->finished_at)->not->toBeNull()
        ->and($campaign->active)->toBeFalse()
        ->and($campaign->sent_count)->toBe(3)
        ->and(campaignInbox())->toBe(3);
});

it('leaves suspended accounts out', function () {
    User::factory()->create();
    User::factory()->create(['account_status' => 'suspended']);
    Campaign::factory()->create();

    expect(app(CampaignRunner::class)->runDue(cairo('2026-11-28 12:00')))->toBe(1);
});

it('runs a recurring campaign on its days at its time, once per day', function () {
    User::factory()->count(2)->create();
    // Thursday (bit 4) at 10:00.
    Campaign::factory()->create(['kind' => CampaignKind::Recurring, 'scheduled_for' => null, 'days_mask' => 1 << 4, 'send_time' => '10:00']);
    $runner = app(CampaignRunner::class);

    expect($runner->runDue(cairo('2026-11-26 09:55')))->toBe(0)   // Thursday, too early
        ->and($runner->runDue(cairo('2026-11-26 10:00')))->toBe(2) // Thursday, on time
        ->and($runner->runDue(cairo('2026-11-26 10:05')))->toBe(0) // already ran today
        ->and($runner->runDue(cairo('2026-11-27 10:00')))->toBe(0) // Friday: not a run day
        ->and($runner->runDue(cairo('2026-12-03 10:00')))->toBe(2); // next Thursday

    expect(CampaignDelivery::query()->count())->toBe(4);
});

it('sends a trigger campaign to each member once, as they come to match', function () {
    $runner = app(CampaignRunner::class);
    $now = cairo('2026-11-28 12:00');

    $old = User::factory()->create(['created_at' => $now->subDays(5)]);
    $new = User::factory()->create(['created_at' => $now->subDay()]);

    Campaign::factory()->create(['kind' => CampaignKind::Trigger, 'scheduled_for' => null, 'trigger' => CampaignTrigger::SignedUpNoBooking, 'trigger_days' => 3]);

    expect($runner->runDue($now))->toBe(1);
    expect(CampaignDelivery::query()->pluck('user_id')->all())->toBe([$old->id]);

    // Two days on, the newer member matches too; the first is not sent to again.
    expect($runner->runDue($now->addDays(2)))->toBe(1);
    expect(CampaignDelivery::query()->where('user_id', $new->id)->exists())->toBeTrue();
    expect($runner->runDue($now->addDays(3)))->toBe(0);
});

it('finds members who have not opened the app', function () {
    $now = cairo('2026-11-28 12:00');
    $quiet = Device::factory()->create(['last_seen_at' => $now->subDays(20)]);
    Device::factory()->create(['last_seen_at' => $now->subDay()]);
    User::factory()->create(); // no phone at all: not "inactive", just never signed in

    Campaign::factory()->create(['kind' => CampaignKind::Trigger, 'scheduled_for' => null, 'trigger' => CampaignTrigger::Inactive, 'trigger_days' => 14]);

    expect(app(CampaignRunner::class)->runDue($now))->toBe(1);
    expect(CampaignDelivery::query()->sole()->user_id)->toBe($quiet->user_id);
});

it('never sends an automatic campaign at night', function () {
    User::factory()->create(['created_at' => now()->subDays(10)]);
    Campaign::factory()->create(['kind' => CampaignKind::Trigger, 'scheduled_for' => null, 'trigger' => CampaignTrigger::SignedUpNoBooking, 'trigger_days' => 3]);

    expect(app(CampaignRunner::class)->runDue(cairo('2026-11-28 23:30')))->toBe(0)
        ->and(app(CampaignRunner::class)->runDue(cairo('2026-11-28 07:00')))->toBe(0);
});

it('obeys the member’s switches: marketing only reaches those who turned it on', function () {
    User::factory()->count(2)->create();
    Campaign::factory()->create(['purpose' => 'marketing']);

    app(CampaignRunner::class)->runDue(cairo('2026-11-28 12:00'));

    // Marketing is off by default, so nobody's inbox gets it, though the run is recorded.
    expect(campaignInbox('campaign_marketing'))->toBe(0)
        ->and(CampaignDelivery::query()->count())->toBe(2);
});

it('is scheduled every five minutes', function () {
    $event = collect(app(Schedule::class)->events())->first(fn ($e) => str_contains((string) $e->command, 'campaigns:run'));

    expect($event)->not->toBeNull()->and($event->expression)->toBe('*/5 * * * *');
});

// ---- The dashboard page ---------------------------------------------------------------------

it('creates a recurring campaign from the page, audited', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));

    Livewire::test(CampaignsPage::class)
        ->set('composing', true)
        ->set('name', 'Thursday booking reminder')
        ->set('kind', 'recurring')
        ->set('days', ['0', '4'])
        ->set('sendTime', '18:30')
        ->set('titleAr', 'احجز رحلات الأسبوع')
        ->set('titleEn', 'Book next week')
        ->set('bodyAr', 'المقاعد بتخلص بسرعة.')
        ->set('bodyEn', 'Seats go fast.')
        ->set('link', 'trips')
        ->call('save')
        ->assertHasNoErrors();

    $campaign = Campaign::query()->sole();

    expect($campaign->kind)->toBe(CampaignKind::Recurring)
        ->and($campaign->days_mask)->toBe((1 << 0) | (1 << 4))
        ->and($campaign->send_time)->toBe('18:30')
        ->and(AdminAction::query()->where('action', 'campaign.create')->exists())->toBeTrue();
});

it('pauses and resumes, and only deletes a campaign that reached nobody', function () {
    actingAsAdmin(adminWithRole(AdminRole::SuperAdmin));
    $sent = Campaign::factory()->create(['kind' => CampaignKind::Recurring, 'days_mask' => 1, 'send_time' => '10:00']);
    $sent->forceFill(['sent_count' => 5])->save();

    Livewire::test(CampaignsPage::class)
        ->call('toggle', $sent->id)
        ->call('delete', $sent->id)
        ->assertStatus(409);

    expect($sent->refresh()->active)->toBeFalse();

    $fresh = Campaign::factory()->create(['active' => false]);
    Livewire::test(CampaignsPage::class)->call('delete', $fresh->id);

    expect(Campaign::query()->whereKey($fresh->id)->exists())->toBeFalse();
});

it('belongs to the super admin', function (AdminRole $role) {
    actingAsAdmin(adminWithRole($role));

    Livewire::test(CampaignsPage::class)->assertForbidden();
})->with([AdminRole::Operations, AdminRole::Support, AdminRole::Finance]);

it('alerts phones with a service campaign unless she turned reminders off', function () {
    Queue::fake([DeliverPushNotification::class]);
    $willing = Device::factory()->create(['push_token' => 'token-willing'])->user;
    $unwilling = Device::factory()->create(['push_token' => 'token-unwilling'])->user;
    NotificationPreference::query()->create(['user_id' => $unwilling->id, 'group_key' => 'reminders', 'enabled' => false]);
    Campaign::factory()->create();

    app(CampaignRunner::class)->runDue(cairo('2026-11-28 12:00'));

    expect(Notification::query()->where('type', 'campaign_service')->where('channel', 'push')->pluck('user_id')->all())->toBe([$willing->id])
        ->and(campaignInbox())->toBe(2);
});

it('sends a marketing campaign to those who turned news on', function () {
    Queue::fake([DeliverPushNotification::class]);
    $user = Device::factory()->create(['push_token' => 'token-news'])->user;
    NotificationPreference::query()->create(['user_id' => $user->id, 'group_key' => 'news', 'enabled' => true]);
    Campaign::factory()->create(['purpose' => 'marketing']);

    app(CampaignRunner::class)->runDue(cairo('2026-11-28 12:00'));

    expect(campaignInbox('campaign_marketing'))->toBe(1)
        ->and(Notification::query()->where('type', 'campaign_marketing')->where('channel', 'push')->count())->toBe(1);
});

it('links each delivery to its inbox row through the outbox, so reads are counted', function () {
    User::factory()->create();
    $campaign = Campaign::factory()->create();

    app(CampaignRunner::class)->runDue(cairo('2026-11-28 12:00'));

    $delivery = CampaignDelivery::query()->sole();

    expect($delivery->notification_id)->toBe(Notification::query()->where('type', 'campaign_service')->sole()->id)
        ->and(OutboxEvent::query()->where('dedupe_key', "campaign:{$delivery->id}")->exists())->toBeTrue()
        ->and($campaign->refresh()->sent_count)->toBe(1);
});
