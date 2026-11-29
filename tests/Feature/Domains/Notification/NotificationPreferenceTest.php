<?php

use App\Domains\Notification\Enums\NotificationGroup;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Models\NotificationPreference;
use Illuminate\Database\QueryException;

it('rejects a duplicate preference row for the same user and group', function () {
    $preference = NotificationPreference::factory()->create();

    NotificationPreference::factory()->create([
        'user_id' => $preference->user_id,
        'group_key' => $preference->group_key,
    ]);
})->throws(QueryException::class);

it('maps every type to one group and locks the must-haves (A-08)', function () {
    foreach (NotificationType::cases() as $type) {
        expect($type->group())->toBeInstanceOf(NotificationGroup::class);
    }

    expect(NotificationType::LeaveNow->group())->toBe(NotificationGroup::RideDay)
        ->and(NotificationType::EveningCheck->group())->toBe(NotificationGroup::EveningBefore)
        ->and(NotificationType::DriveTomorrow->group())->toBe(NotificationGroup::EveningBefore)
        ->and(NotificationType::PickupSuggested->group())->toBe(NotificationGroup::DriverAnswers)
        ->and(NotificationType::MatchFound->group())->toBe(NotificationGroup::WatchedRoutes)
        ->and(NotificationType::UnpaidReported->group())->toBe(NotificationGroup::FeesWarnings)
        ->and(NotificationType::Announcement->group())->toBe(NotificationGroup::News)
        ->and(NotificationType::SeatRequested->group())->toBe(NotificationGroup::NewRequests)
        ->and(NotificationType::TimeChangeAnswered->group())->toBe(NotificationGroup::RidersAnswers)
        ->and(NotificationType::LeaveNowDriver->group())->toBe(NotificationGroup::DriveDay)
        ->and(NotificationType::DebtOverdue->group())->toBe(NotificationGroup::YugoFee)
        ->and(NotificationType::DriverItemExpiring->group())->toBe(NotificationGroup::Papers)
        ->and(NotificationType::SeatRequestSent->group()->pushes())->toBeFalse()
        ->and(NotificationType::TripRidersNeedNearYou->group()->pushes())->toBeFalse()
        ->and(NotificationGroup::RideDay->isLocked())->toBeTrue()
        ->and(NotificationGroup::News->startsOn())->toBeFalse();
});
