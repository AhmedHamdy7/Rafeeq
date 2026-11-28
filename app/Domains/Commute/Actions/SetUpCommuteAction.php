<?php

namespace App\Domains\Commute\Actions;

use App\Domains\Commute\Enums\CommuteDirection;
use App\Domains\Commute\Enums\CommuteLocationType;
use App\Domains\Commute\Enums\CommuteOfferStatus;
use App\Domains\Commute\Models\CommuteOffer;
use App\Domains\Shared\Exceptions\DomainException;
use App\Domains\Shared\Support\ErrorCode;
use App\Domains\Shared\ValueObjects\DaysMask;
use Illuminate\Support\Facades\DB;

final readonly class SetUpCommuteAction
{
    public const array KEYS = ['daysMask', 'going', 'return', 'seats'];

    public const array WEEKDAYS = [
        'sat' => DaysMask::SATURDAY,
        'sun' => DaysMask::SUNDAY,
        'mon' => DaysMask::MONDAY,
        'tue' => DaysMask::TUESDAY,
        'wed' => DaysMask::WEDNESDAY,
        'thu' => DaysMask::THURSDAY,
        'fri' => DaysMask::FRIDAY,
    ];

    public function __construct(
        private SaveCommuteScheduleAction $schedule,
        private DuplicateCommuteOfferAction $duplicate,
        private ChangeCommuteStatusAction $status,
    ) {}

    public static function wants(array $input): bool
    {
        return array_intersect(self::KEYS, array_keys($input)) !== [];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function execute(CommuteOffer $going, array $input): CommuteOffer
    {
        CommuteState::assertEditable($going);

        if ($going->direction !== CommuteDirection::Going) {
            throw DomainException::of(ErrorCode::CommuteNotGoing, fields: ['direction' => $going->direction->value]);
        }

        return DB::transaction(function () use ($going, $input): CommuteOffer {
            if (isset($input['seats'])) {
                $seats = CreateCommuteOfferAction::draftSeats($going->vehicle, (int) $input['seats']);
                $going->forceFill(['seats_total' => $seats])->save();
                $going->returnCommute()->first()?->forceFill(['seats_total' => $seats])->save();
            }

            $daysMask = (int) ($input['daysMask'] ?? $going->schedule()->value('days_mask') ?? 0);

            if (isset($input['going'])) {
                $this->schedule->execute($going, [
                    'daysMask' => $daysMask,
                    'promisedArrivalTime' => self::time($input['going']['arriveByLocal']),
                    'perDay' => self::perDay($input['going']['perDay'] ?? [], 'promisedArrivalTime'),
                ]);
            }

            if (array_key_exists('return', $input)) {
                $this->setUpReturn($going->refresh(), (array) $input['return'], $daysMask);
            }

            return $going->refresh();
        });
    }

    private function setUpReturn(CommuteOffer $going, array $return, int $daysMask): void
    {
        $linked = $going->returnCommute()->first();

        if (! (bool) ($return['enabled'] ?? false)) {
            if ($linked !== null && $linked->status === CommuteOfferStatus::Draft) {
                $this->status->archive($linked, 'return_turned_off');
            }

            return;
        }

        $locations = $going->locations()->pluck('type');

        if (! $locations->contains(CommuteLocationType::Origin) || ! $locations->contains(CommuteLocationType::Destination)) {
            throw DomainException::of(ErrorCode::CommuteIncomplete, fields: ['missing' => ['route']]);
        }

        if ($linked === null) {
            $linked = $this->duplicate->linkedReturnDraft($going);
        } elseif ($linked->status === CommuteOfferStatus::Draft) {
            $this->duplicate->mirrorRoute($going, $linked);
        }

        if ($linked->status === CommuteOfferStatus::Draft && isset($return['leaveAtLocal'])) {
            $this->schedule->execute($linked->refresh(), [
                'daysMask' => $daysMask,
                'promisedDepartureTime' => self::time($return['leaveAtLocal']),
                'perDay' => self::perDay($return['perDay'] ?? [], 'promisedDepartureTime'),
            ]);
        }
    }

    private static function time(string $local): string
    {
        return strlen($local) === 5 ? $local.':00' : $local;
    }

    /**
     * @param  array<string, string>  $perDay
     * @return array<int, array<string, string>>
     */
    private static function perDay(array $perDay, string $field): array
    {
        $days = [];

        foreach ($perDay as $weekday => $time) {
            if (isset(self::WEEKDAYS[$weekday])) {
                $days[self::WEEKDAYS[$weekday]] = [$field => self::time((string) $time)];
            }
        }

        return $days;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public static function validation(): array
    {
        $weekdays = implode(',', array_keys(self::WEEKDAYS));

        return [
            'daysMask' => ['sometimes', 'integer', 'min:1', 'max:127'],
            'seats' => ['sometimes', 'integer', 'min:1', 'max:7'],
            'going' => ['sometimes', 'array:arriveByLocal,perDay'],
            'going.arriveByLocal' => ['required_with:going', 'date_format:H:i'],
            'going.perDay' => ['sometimes', 'array:'.$weekdays],
            'going.perDay.*' => ['date_format:H:i'],
            'return' => ['sometimes', 'array:enabled,leaveAtLocal,perDay'],
            'return.enabled' => ['required_with:return', 'boolean'],
            'return.leaveAtLocal' => ['sometimes', 'date_format:H:i'],
            'return.perDay' => ['sometimes', 'array:'.$weekdays],
            'return.perDay.*' => ['date_format:H:i'],
        ];
    }
}
