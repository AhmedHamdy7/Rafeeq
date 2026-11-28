<?php

namespace App\Domains\Notification\Support;

use App\Domains\Booking\Models\Booking;
use App\Domains\Card\Support\UserState;
use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationChannel;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Jobs\DeliverPushNotification;
use App\Domains\Notification\Models\Notification;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Support\Outbox;

/**
 * 🔒 The one way the platform tells a member something (Chapter 11).
 *
 * Every producer — an operator picking up an SOS, a driver approving a seat — calls this and
 * nothing else, so three rules hold everywhere at once:
 *
 * 1. **An outbox row is recorded in the caller's transaction** (0.3 of the 2026-11-28 brief); the
 *    publisher writes the inbox row and queues the push after commit. If the approval rolls back, so
 *    does "your seat is approved". A message about something that did not happen is worse than
 *    no message.
 * 2. **The push goes AFTER commit**, on the queue (`afterCommit`). A phone buzzing for an
 *    approval the database then refused is the same lie, told louder. And a slow push service
 *    must never hold a seat lock.
 * 3. **The words are rendered in the recipient's language, not the caller's.** The driver who
 *    approves in English does not decide that the passenger reads English.
 *
 * `quiet` sends to the inbox only, never to the phone. It exists for one case and matters
 * there: a discreet SOS. A notification that makes the phone buzz in a car with the person she
 * raised it about is the one thing the silent alert promised would not happen.
 *
 * Notifying never fails the action it reports on. A member's seat is approved whether or not a
 * phone could be reached.
 */
final class Notifier
{
    /**
     * B10 of 2026-11-23: every notification about a commute or a day says which way it runs, so the
     * inbox row can carry the Going / Return tag.
     *
     * @param  array<string, string>  $data
     * @return array<string, string>
     */
    private static function withDirection(array $data): array
    {
        if (isset($data['direction'])) {
            return $data;
        }

        $direction = null;

        if (isset($data['commuteId'])) {
            $direction = CommuteOffer::query()->whereKey($data['commuteId'])->value('direction');
        } elseif (isset($data['scheduledTripId']) || isset($data['tripId'])) {
            $direction = CommuteOffer::query()
                ->whereIn('id', ScheduledTrip::query()->whereKey($data['scheduledTripId'] ?? $data['tripId'])->select('commute_offer_id'))
                ->value('direction');
        } elseif (isset($data['bookingId'])) {
            $direction = CommuteOffer::query()
                ->whereIn('id', ScheduledTrip::query()
                    ->whereIn('id', Booking::query()->whereKey($data['bookingId'])->select('scheduled_trip_id'))
                    ->select('commute_offer_id'))
                ->value('direction');
        }

        if ($direction instanceof CommuteDirection) {
            $direction = $direction->value;
        }

        return $direction === null ? $data : [...$data, 'direction' => (string) $direction];
    }

    /**
     * @param  array<string, string|int>  $params
     * @param  array<string, string>  $data
     */
    public static function send(User $user, NotificationType $type, array $params = [], array $data = [], bool $quiet = false, ?string $wording = null, ?string $dedupeKey = null): void
    {
        Outbox::record(
            OutboxEventType::Notification,
            Outbox::userChannel((string) $user->id),
            [
                'userId' => (string) $user->id,
                'notificationType' => $type->value,
                'params' => $params,
                'data' => array_map('strval', $data),
                'quiet' => $quiet,
                'wording' => $wording,
            ],
            $dedupeKey,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function deliver(array $payload): ?Notification
    {
        $user = User::query()->find($payload['userId'] ?? null);
        $type = NotificationType::tryFrom((string) ($payload['notificationType'] ?? ''));

        if ($user === null || $type === null) {
            return null;
        }

        return self::deliverTo(
            $user,
            $type,
            (array) ($payload['params'] ?? []),
            (array) ($payload['data'] ?? []),
            (bool) ($payload['quiet'] ?? false),
            isset($payload['wording']) ? (string) $payload['wording'] : null,
        );
    }

    /**
     * @param  array<string, string|int>  $params
     * @param  array<string, string>  $data
     */
    public static function deliverTo(User $user, NotificationType $type, array $params = [], array $data = [], bool $quiet = false, ?string $wording = null): ?Notification
    {
        $category = $type->category();
        $locale = $user->preferred_language ?: config('app.locale');
        $key = $wording ?? $type->value;

        $title = __("notifications.{$key}.title", $params, $locale);
        $body = __("notifications.{$key}.body", $params, $locale);
        $data = array_map('strval', $data);
        $data = self::withDirection($data);

        $inbox = null;

        if (NotificationPreferences::allows($user, $category, NotificationChannel::InApp)) {
            $inbox = self::row($user, $type, NotificationChannel::InApp, $title, $body, $data);
            $inbox->forceFill(['sent_at' => now()])->save();
            UserState::bump([(string) $user->id]);
        }

        if (! $quiet && NotificationPreferences::allows($user, $category, NotificationChannel::Push)) {
            $devices = $user->devices()
                ->whereNull('revoked_at')
                ->whereNotNull('push_token')
                ->get(['id']);

            foreach ($devices as $device) {
                $push = self::row($user, $type, NotificationChannel::Push, $title, $body, $data);

                DeliverPushNotification::dispatch($push->id, $device->id, $inbox?->id)->afterCommit();
            }
        }

        return $inbox;
    }

    /**
     * @param  array<string, string>  $data
     */
    private static function row(User $user, NotificationType $type, NotificationChannel $channel, string $title, string $body, array $data): Notification
    {
        return Notification::query()->create([
            'user_id' => $user->id,
            'type' => $type->value,
            'title' => $title,
            'body' => $body,
            'data' => $data,
            'channel' => $channel->value,
            'category' => $type->category()->value,
        ]);
    }
}
