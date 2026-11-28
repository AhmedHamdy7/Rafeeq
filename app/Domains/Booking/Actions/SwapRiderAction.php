<?php

namespace App\Domains\Booking\Actions;

use App\Domains\Booking\Enums\CommuteSwapStatus;
use App\Domains\Booking\Enums\SeatOfferScope;
use App\Domains\Booking\Models\CommuteSwap;
use App\Domains\Booking\Models\SeatRequest;
use App\Domains\Booking\Support\SwapPlan;
use App\Domains\Booking\Support\WaitingList;
use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Support\CardChanges;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Group\Enums\GroupMemberRole;
use App\Domains\Group\Enums\GroupMemberStatus;
use App\Domains\Group\Models\GroupMember;
use App\Domains\Identity\Models\User;
use App\Domains\Notification\Enums\NotificationType;
use App\Domains\Notification\Support\Notifier;
use App\Domains\Payment\Support\FeeSettings;
use App\Domains\Shared\Enums\Weekday;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Undo\Enums\UndoableAction;
use App\Domains\Undo\Models\UndoToken;
use App\Domains\Undo\Support\Undo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final readonly class SwapRiderAction
{
    /**
     * @param  array{inSeatRequestId: string, outMembershipId: string, scope: string, weekday?: string|null, date?: string|null, reason?: string|null}  $input
     */
    public function preview(CommuteOffer $commute, array $input): SwapPlan
    {
        [, $out, $scope, $weekday, $date] = $this->parties($commute, $input);

        return SwapPlan::for((string) $commute->getKey(), (string) $out->user_id, $scope, $weekday, $date);
    }

    /**
     * @param  array{inSeatRequestId: string, outMembershipId: string, scope: string, weekday?: string|null, date?: string|null, reason: string}  $input
     * @return array{0: CommuteSwap, 1: UndoToken}
     */
    public function execute(CommuteOffer $commute, User $driver, array $input): array
    {
        [$in, $out, $scope, $weekday, $date] = $this->parties($commute, $input);

        $plan = SwapPlan::for((string) $commute->getKey(), (string) $out->user_id, $scope, $weekday, $date);
        $plan->assertAllowed();

        return DB::transaction(fn (): array => Undo::run($driver, UndoableAction::CommuteSwap, function () use ($commute, $driver, $input, $in, $out, $scope, $weekday, $plan): array {
            $appliesAt = CarbonImmutable::parse($plan->first->scheduledTrip->departure_at)
                ->subHours(FeeSettings::driverCancelFreeHours())
                ->max(CarbonImmutable::now()->addSeconds(Undo::seconds()));

            $swap = new CommuteSwap;
            $swap->forceFill([
                'id' => (string) Str::ulid(),
                'commute_offer_id' => $commute->getKey(),
                'in_seat_request_id' => $in->getKey(),
                'out_membership_id' => $out->getKey(),
                'out_user_id' => $out->user_id,
                'scope' => $scope->value,
                'weekday' => $weekday->value,
                'date' => $plan->startsDate(),
                'reason' => (string) $input['reason'],
                'status' => CommuteSwapStatus::Scheduled->value,
                'applies_at' => $appliesAt,
                'created_by' => $driver->id,
            ])->save();

            $out->loadMissing('user');

            if ($out->user !== null) {
                Notifier::send($out->user, NotificationType::SeatSwappedOut, [
                    'name' => $driver->public_first_name,
                    'date' => CarbonImmutable::parse($plan->startsDate())->toFormattedDateString(),
                ], [
                    'commuteId' => (string) $commute->getKey(),
                    'bookingId' => (string) $plan->first->getKey(),
                    'scope' => $scope->value,
                    'weekday' => $weekday->value,
                    'date' => $plan->startsDate(),
                ], dedupeKey: "seat_swapped_out:{$swap->getKey()}");
            }

            $changes = new CardChanges;

            foreach ($plan->bookings as $booking) {
                $changes->add((string) $out->user_id, CardKind::Booking, (string) $booking->getKey())
                    ->add((string) $driver->id, CardKind::Booking, (string) $booking->getKey());
            }

            $changes->add((string) $in->passenger_user_id, CardKind::SeatRequest, (string) $in->getKey())->flush();

            return [$swap, ['swapId' => (string) $swap->getKey()]];
        }));
    }

    /**
     * @return array{0: SeatRequest, 1: GroupMember, 2: SeatOfferScope, 3: Weekday, 4: CarbonImmutable|null}
     */
    private function parties(CommuteOffer $commute, array $input): array
    {
        $scope = SeatOfferScope::from((string) $input['scope']);
        $date = isset($input['date']) ? CarbonImmutable::parse((string) $input['date'])->startOfDay() : null;
        $weekday = $scope === SeatOfferScope::OneDate && $date !== null
            ? Weekday::of($date)
            : Weekday::from((string) $input['weekday']);

        $out = GroupMember::query()
            ->whereKey($input['outMembershipId'])
            ->whereIn('commute_group_id', $commute->group()->select('id'))
            ->where('status', GroupMemberStatus::Active->value)
            ->where('role', '!=', GroupMemberRole::Driver->value)
            ->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        $in = SeatRequest::query()
            ->whereKey($input['inSeatRequestId'])
            ->where('commute_offer_id', $commute->getKey())
            ->where('passenger_user_id', '!=', $out->user_id)
            ->with('waitlistEntries')
            ->first();

        if ($in === null
            || ! in_array($in->status, WaitingList::LIVE_STATUSES, true)
            || ! in_array($weekday, WaitingList::weekdays($in), true)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return [$in, $out, $scope, $weekday, $date];
    }
}
