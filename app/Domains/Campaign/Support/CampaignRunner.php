<?php

namespace App\Domains\Campaign\Support;

use App\Domains\Admin\Jobs\DeliverAnnouncement;
use App\Domains\Campaign\Enums\CampaignKind;
use App\Domains\Campaign\Enums\CampaignPurpose;
use App\Domains\Campaign\Enums\CampaignTrigger;
use App\Domains\Campaign\Models\Campaign;
use App\Domains\Campaign\Models\CampaignDelivery;
use App\Domains\Driver\Enums\DriverProfileStatus;
use App\Domains\Identity\Enums\AccountStatus;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationGroup;
use App\Domains\Notification\Models\Notification;
use App\Domains\Notification\Support\NotificationPreferences;
use App\Domains\Notification\Support\Notifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Decides which campaigns are due and sends them (`campaigns:run`, every five minutes).
 *
 * Infrastructure around the existing notifications: it changes no booking, commute or account.
 *
 * Guarantees:
 * - Nobody gets the same run twice: every send is a `campaign_deliveries` row, unique per
 *   (campaign, member, run), written BEFORE the notification — a retry finds it and skips.
 * - Automatic campaigns (recurring and trigger) only send between QUIET_END and QUIET_START,
 *   Cairo time, so nobody is woken at night. A one-off goes at the time staff chose.
 * - Only active accounts; each member's own notification switches still apply (Notifier).
 * - A trigger campaign reaches a member once, ever. A recurring one, once per run day.
 */
final class CampaignRunner
{
    public const string TIMEZONE = 'Africa/Cairo';

    /** Automatic sends only from 09:00 to 21:00, Cairo. */
    public const int QUIET_END = 9;

    public const int QUIET_START = 21;

    /** How many members one trigger pass reaches, so a big first run is spread over passes. */
    public const int TRIGGER_BATCH = 1000;

    /**
     * Runs everything due now. Returns how many members were reached.
     */
    public function runDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $reached = 0;

        foreach (Campaign::query()->where('active', true)->orderBy('created_at')->get() as $campaign) {
            $reached += $this->runIfDue($campaign, $now);
        }

        return $reached;
    }

    public function runIfDue(Campaign $campaign, CarbonImmutable $now): int
    {
        return match ($campaign->kind) {
            CampaignKind::Once => $this->runOnce($campaign, $now),
            CampaignKind::Recurring => $this->runRecurring($campaign, $now),
            CampaignKind::Trigger => $this->runTrigger($campaign, $now),
        };
    }

    private function runOnce(Campaign $campaign, CarbonImmutable $now): int
    {
        if ($campaign->finished_at !== null || ($campaign->scheduled_for !== null && $campaign->scheduled_for->gt($now))) {
            return 0;
        }

        $reached = $this->deliver($campaign, $this->audience($campaign), 'once');

        $campaign->forceFill(['finished_at' => $now, 'active' => false, 'last_run_at' => $now])->save();

        return $reached;
    }

    private function runRecurring(Campaign $campaign, CarbonImmutable $now): int
    {
        $local = $now->setTimezone(self::TIMEZONE);

        if (! $campaign->runsOn($local->dayOfWeek) || ! self::withinSendingHours($now)) {
            return 0;
        }

        [$hour, $minute] = array_map('intval', explode(':', (string) ($campaign->send_time ?: '10:00')));
        $slot = $local->setTime($hour, $minute);

        // Today's slot has not come yet, or this campaign already ran for it.
        if ($local->lt($slot) || ($campaign->last_run_at !== null && $campaign->last_run_at->gte($slot))) {
            return 0;
        }

        $reached = $this->deliver($campaign, $this->audience($campaign), $local->toDateString());

        $campaign->forceFill(['last_run_at' => $now])->save();

        return $reached;
    }

    private function runTrigger(Campaign $campaign, CarbonImmutable $now): int
    {
        if (! self::withinSendingHours($now) || $campaign->trigger === null) {
            return 0;
        }

        $eligible = $this->audience($campaign)
            ->tap(fn (Builder $query) => $this->applyTrigger($query, $campaign->trigger, max(1, (int) $campaign->trigger_days), $now))
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('campaign_deliveries')
                ->whereColumn('campaign_deliveries.user_id', 'users.id')
                ->where('campaign_deliveries.campaign_id', $campaign->id))
            ->limit(self::TRIGGER_BATCH);

        $reached = $this->deliver($campaign, $eligible, 'trigger');

        $campaign->forceFill(['last_run_at' => $now])->save();

        return $reached;
    }

    /**
     * Members in the campaign's audience with an active account.
     *
     * @return Builder<User>
     */
    public function audience(Campaign $campaign): Builder
    {
        return DeliverAnnouncement::audience($campaign->audience)
            ->where('account_status', AccountStatus::Active->value);
    }

    /**
     * How many members the campaign would reach if it ran now (the dashboard's estimate).
     * Notification switches are not counted here: the member's settings still apply at send time.
     */
    public function estimate(Campaign $campaign, ?CarbonImmutable $now = null): int
    {
        $query = $this->audience($campaign);

        if ($campaign->kind === CampaignKind::Trigger && $campaign->trigger !== null) {
            $this->applyTrigger($query, $campaign->trigger, max(1, (int) $campaign->trigger_days), $now ?? CarbonImmutable::now());
        }

        return $query->count();
    }

    public function applyTrigger(Builder $query, CampaignTrigger $trigger, int $days, CarbonImmutable $now): void
    {
        $cutoff = $now->subDays($days);

        match ($trigger) {
            CampaignTrigger::SignedUpNoBooking => $query
                ->where('users.created_at', '<=', $cutoff)
                ->whereDoesntHave('bookings'),

            CampaignTrigger::Inactive => $query
                ->whereHas('devices', fn (Builder $d) => $d->whereNull('revoked_at'))
                ->whereDoesntHave('devices', fn (Builder $d) => $d->whereNull('revoked_at')->where('last_seen_at', '>=', $cutoff)),

            CampaignTrigger::DriverNoCommute => $query
                ->whereHas('driverProfile', fn (Builder $p) => $p
                    ->where('status', DriverProfileStatus::Approved->value)
                    ->whereRaw('COALESCE(verified_at, updated_at) <= ?', [$cutoff]))
                ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('commute_offers')
                    ->whereColumn('commute_offers.driver_profile_id', 'users.id')
                    ->where('commute_offers.status', '!=', 'draft')),
        };
    }

    public static function withinSendingHours(CarbonImmutable $now): bool
    {
        $hour = $now->setTimezone(self::TIMEZONE)->hour;

        return $hour >= self::QUIET_END && $hour < self::QUIET_START;
    }

    /**
     * Sends to everyone in `$users` not already reached by this run.
     *
     * @param  Builder<User>  $users
     */
    private function deliver(Campaign $campaign, Builder $users, string $runKey): int
    {
        $reached = 0;
        $type = $campaign->purpose->notificationType();

        // Ids first (a trigger pass carries a LIMIT, which chunking would ignore), then the
        // members themselves 500 at a time, so a whole-platform campaign never sits in memory.
        $ids = $users->orderBy('users.id')->pluck('users.id')->all();

        foreach (array_chunk($ids, 500) as $chunk) {
            User::query()->whereKey($chunk)->orderBy('id')->get()->each(function (User $user) use ($campaign, $runKey, $type, &$reached): void {
                // Claim first: the unique index turns a second attempt into a no-op.
                try {
                    DB::transaction(function () use ($campaign, $user, $runKey, $type): void {
                        $wanted = $campaign->purpose !== CampaignPurpose::Marketing
                            || NotificationPreferences::enabled($user, NotificationGroup::News);

                        $delivery = CampaignDelivery::query()->create([
                            'campaign_id' => $campaign->id,
                            'user_id' => $user->id,
                            'run_key' => $runKey,
                            'notification_id' => $wanted ? (new Notification)->newUniqueId() : null,
                        ]);

                        if (! $wanted) {
                            return;
                        }

                        $arabic = ($user->preferred_language ?: config('app.locale')) === 'ar';

                        Notifier::send($user, $type, params: [
                            'title' => $arabic ? $campaign->title_ar : $campaign->title_en,
                            'body' => $arabic ? $campaign->body_ar : $campaign->body_en,
                        ], data: array_filter([
                            'campaignId' => (string) $campaign->id,
                            'link' => (string) $campaign->link,
                        ]), quiet: ! $campaign->push, dedupeKey: "campaign:{$delivery->id}", inboxId: $delivery->notification_id);
                    });
                } catch (UniqueConstraintViolationException) {
                    return;
                }

                $reached++;
            });
        }

        if ($reached > 0) {
            $campaign->increment('sent_count', $reached);
        }

        return $reached;
    }
}
