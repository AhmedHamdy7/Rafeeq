<?php

use App\Domains\Booking\Models\Booking;
use App\Domains\Commute\Models\ScheduledTrip;
use App\Domains\Driver\Models\Vehicle;
use App\Domains\Identity\Models\User;
use App\Domains\Identity\Models\UserStat;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Outbox\Enums\OutboxEventType;
use App\Domains\Outbox\Models\OutboxEvent;
use App\Domains\Rating\Actions\RevealRatingsAction;
use App\Domains\Rating\Models\Rating;
use App\Domains\Rating\Support\ReviewDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('documents');

    $this->driverToken = approvedDriver(phone: '01012345678', devicePublicId: 'driver-1');
    $this->commuteId = readyCommute($this->driverToken, Vehicle::sole()->id);

    test()->withToken($this->driverToken)
        ->postJson("/api/v1/commutes/{$this->commuteId}/publish")->assertOk();

    $this->tripId = ScheduledTrip::query()->orderBy('trip_date')->first()->id;

    $this->paxToken = verifiedPassenger('01112223344');

    $this->bookingId = approveSeat($this->driverToken, requestSeat($this->paxToken, $this->commuteId, [
        'scheduledTripId' => $this->tripId,
    ])->assertStatus(201)->json('data.id'));

    $this->driverId = Booking::sole()->driver_profile_id;
    $this->paxId = Booking::sole()->passenger_user_id;

    User::query()->whereKey($this->paxId)->update(['full_name' => 'نور أحمد سالم', 'public_first_name' => 'نور']);
    User::query()->whereKey($this->driverId)->update(['full_name' => 'منى خالد حسن', 'public_first_name' => 'منى']);
});

function rateDriverWithTags(): void
{
    bothRated(
        test()->driverToken,
        test()->paxToken,
        test()->tripId,
        test()->bookingId,
        passengerPayload: ['stars' => 4, 'comment' => 'كويسة', 'tags' => ['on_time', 'quiet']],
    );
}

function ratingReceivedEvents(): int
{
    return OutboxEvent::query()
        ->where('type', OutboxEventType::Notification->value)
        ->where('dedupe_key', 'like', 'rating_received:%')
        ->count();
}

it('returns each review item in the new shape, with the summary from user_stats', function () {
    rateDriverWithTags();

    $response = test()->withToken($this->paxToken)
        ->getJson("/api/v1/commutes/{$this->commuteId}/reviews")
        ->assertOk();

    $item = $response->json('data.0');

    expect(array_keys($item))->toContain('id', 'stars', 'comment', 'tags', 'reviewerFirstName', 'createdAt', 'relativeDate', 'canReport')
        ->and($item['reviewerFirstName'])->toBe('نور')
        ->and($item['relativeDate'])->toBe('this_week')
        ->and($item['canReport'])->toBeFalse()
        ->and($item['tags'])->toEqualCanonicalizing(['on_time', 'quiet'])
        ->and($response->getContent())->not->toContain('سالم');

    $summary = $response->json('meta.summary');

    expect($summary['average'])->toEqual(4)
        ->and($summary['count'])->toBe(1)
        ->and(array_column($summary['tags'], 'key'))->toBe(['on_time', 'safe_driving', 'clean_car', 'friendly', 'quiet'])
        ->and(array_column($summary['tags'], 'count', 'key'))->toBe([
            'on_time' => 1, 'safe_driving' => 0, 'clean_car' => 0, 'friendly' => 0, 'quiet' => 1,
        ])
        ->and($summary['tags'][0]['label'])->toBeString()->not->toBeEmpty();
});

it('reads the summary from user_stats, not from the ratings', function () {
    rateDriverWithTags();

    setUserStat($this->driverId, [
        'avg_rating_as_driver' => 3.5,
        'rating_count_as_driver' => 40,
        'tag_counts_as_driver' => json_encode(['on_time' => 30, 'safe_driving' => 0, 'clean_car' => 2, 'friendly' => 0, 'quiet' => 0]),
    ]);

    $summary = test()->withToken($this->driverToken)
        ->getJson('/api/v1/ratings/about-me?subject=driver')
        ->assertOk()->json('meta.summary');

    expect($summary['average'])->toEqual(3.5)
        ->and($summary['count'])->toBe(40)
        ->and($summary['tags'][0])->toBe(['key' => 'on_time', 'label' => 'On time', 'count' => 30]);
});

it('stores the tag counts on reveal, both ways', function () {
    bothRated(
        $this->driverToken,
        $this->paxToken,
        $this->tripId,
        $this->bookingId,
        passengerPayload: ['stars' => 5, 'tags' => ['safe_driving', 'clean_car']],
    );

    $driverStats = UserStat::query()->whereKey($this->driverId)->sole();

    expect($driverStats->tag_counts_as_driver)->toEqual([
        'on_time' => 0, 'safe_driving' => 1, 'clean_car' => 1, 'friendly' => 0, 'quiet' => 0,
    ]);

    $about = test()->withToken($this->paxToken)
        ->getJson('/api/v1/ratings/about-me?subject=passenger')
        ->assertOk();

    expect($about->json('data.0.reviewerFirstName'))->toBe('منى')
        ->and($about->json('data.0.canReport'))->toBeTrue()
        ->and($about->json('meta.summary.count'))->toBe(1)
        ->and(array_column($about->json('meta.summary.tags'), 'key'))->toBe(['on_time', 'ready_at_pickup', 'friendly', 'quiet']);
});

it('never moves the average or the tag counts with a hidden rating', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    rateBooking($this->paxToken, $this->bookingId, ['stars' => 1, 'tags' => ['on_time']])->assertStatus(201);

    $stats = UserStat::query()->whereKey($this->driverId)->first();

    expect($stats?->avg_rating_as_driver)->toBeNull()
        ->and($stats?->rating_count_as_driver ?? 0)->toBe(0)
        ->and($stats?->tag_counts_as_driver['on_time'] ?? 0)->toBe(0);

    $summary = test()->withToken($this->driverToken)
        ->getJson('/api/v1/ratings/about-me?subject=driver')
        ->assertOk()->json('meta.summary');

    expect($summary['average'])->toBeNull()
        ->and($summary['count'])->toBe(0)
        ->and(array_sum(array_column($summary['tags'], 'count')))->toBe(0);
});

it('stops offering a report once the subject has reported', function () {
    rateDriverWithTags();

    $id = test()->withToken($this->driverToken)->getJson('/api/v1/ratings/about-me')
        ->assertOk()->json('data.0.id');

    test()->withToken($this->driverToken)->postJson("/api/v1/ratings/{$id}/report", [])->assertStatus(201);

    expect(test()->withToken($this->driverToken)->getJson('/api/v1/ratings/about-me')
        ->assertOk()->json('data.0.canReport'))->toBeFalse();
});

it('filters what was said about me by subject', function () {
    rateDriverWithTags();

    expect(test()->withToken($this->driverToken)->getJson('/api/v1/ratings/about-me?subject=passenger')
        ->assertOk()->json('data'))->toBe([])
        ->and(test()->withToken($this->driverToken)->getJson('/api/v1/ratings/about-me?subject=driver')
            ->assertOk()->json('data'))->toHaveCount(1);

    test()->withToken($this->driverToken)->getJson('/api/v1/ratings/about-me?subject=both')->assertStatus(422);
});

it('dates a review this week, last week, or by month, in Cairo time', function () {
    $now = CarbonImmutable::parse('2026-11-25 12:00', 'Africa/Cairo');

    expect(ReviewDate::relative(CarbonImmutable::parse('2026-11-22 08:00', 'Africa/Cairo'), $now))->toBe('this_week')
        ->and(ReviewDate::relative(CarbonImmutable::parse('2026-11-20 23:30', 'Africa/Cairo'), $now))->toBe('last_week')
        ->and(ReviewDate::relative(CarbonImmutable::parse('2026-11-13 23:59', 'Africa/Cairo'), $now))->toBe('2026-11')
        ->and(ReviewDate::relative(CarbonImmutable::parse('2026-11-21 22:30', 'UTC'), $now))->toBe('this_week');

    rateDriverWithTags();

    Rating::query()->where('direction', 'passenger_to_driver')->update(['created_at' => now()->subDays(40)]);

    expect(test()->withToken($this->paxToken)->getJson("/api/v1/commutes/{$this->commuteId}/reviews")
        ->assertOk()->json('data.0.relativeDate'))->toBe(now()->subDays(40)->setTimezone('Africa/Cairo')->format('Y-m'));
});

it('lists the tags to offer for each subject, localized', function () {
    $driver = test()->withToken($this->paxToken)
        ->getJson('/api/v1/ratings/tags?subject=driver', ['Accept-Language' => 'en'])
        ->assertOk()->json('data');

    expect($driver)->toBe([
        ['key' => 'on_time', 'label' => 'On time'],
        ['key' => 'safe_driving', 'label' => 'Safe driving'],
        ['key' => 'clean_car', 'label' => 'Clean car'],
        ['key' => 'friendly', 'label' => 'Friendly'],
        ['key' => 'quiet', 'label' => 'Quiet'],
    ]);

    $passenger = test()->withToken($this->driverToken)
        ->getJson('/api/v1/ratings/tags?subject=passenger', ['Accept-Language' => 'ar'])
        ->assertOk()->json('data');

    expect(array_column($passenger, 'key'))->toBe(['on_time', 'ready_at_pickup', 'friendly', 'quiet'])
        ->and($passenger[0]['label'])->toBe('في الميعاد');

    test()->withToken($this->paxToken)->getJson('/api/v1/ratings/tags')->assertStatus(422);
    test()->withToken($this->paxToken)->getJson('/api/v1/ratings/tags?subject=car')->assertStatus(422);
    test()->withoutToken()->getJson('/api/v1/ratings/tags?subject=driver')->assertStatus(401);
});

it('refuses a tag that does not fit who is being rated', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    rateBooking($this->driverToken, $this->bookingId, ['stars' => 5, 'tags' => ['clean_car']])
        ->assertStatus(422)
        ->assertJsonPath('error.code', 'VALIDATION_FAILED');

    rateBooking($this->paxToken, $this->bookingId, ['stars' => 5, 'tags' => ['ready_at_pickup']])
        ->assertStatus(422);

    rateBooking($this->driverToken, $this->bookingId, ['stars' => 5, 'tags' => ['ready_at_pickup', 'quiet']])
        ->assertStatus(201);
});

it('tells the driver once when a rating about him is revealed', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    rateBooking($this->paxToken, $this->bookingId, ['stars' => 5])->assertStatus(201);

    expect(ratingReceivedEvents())->toBe(0);

    rateBooking($this->driverToken, $this->bookingId, ['stars' => 5])->assertStatus(201);

    $ratingId = Rating::query()->where('direction', 'passenger_to_driver')->sole()->id;

    $event = OutboxEvent::query()->where('dedupe_key', "rating_received:{$ratingId}")->sole();

    expect($event->payload['notificationType'])->toBe(NotificationType::RatingReceived->value)
        ->and($event->payload['userId'])->toBe($this->driverId)
        ->and(ratingReceivedEvents())->toBe(1);

    app(RevealRatingsAction::class)->pair(Booking::sole());
    app(RevealRatingsAction::class)->due();

    expect(ratingReceivedEvents())->toBe(1);
});

it('tells the driver when the window reveals a one-sided rating', function () {
    journeyCompleted($this->driverToken, $this->tripId);

    rateBooking($this->paxToken, $this->bookingId, ['stars' => 3])->assertStatus(201);

    $this->travel(30)->days();

    app(RevealRatingsAction::class)->due();

    expect(ratingReceivedEvents())->toBe(1);
});
