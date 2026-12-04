<?php

namespace App\Domains\Card\Support;

use App\Domains\Card\Enums\CardKind;
use App\Domains\Card\Enums\CardTag;
use App\Domains\Card\Enums\DriverCardReason;
use App\Domains\Card\Enums\PassengerCardReason;
use App\Domains\Card\ValueObjects\HomeCandidate;
use App\Domains\Card\ValueObjects\HomePick;

final class HomePriority
{
    public const string LABEL_TODAY = 'today';

    public const string LABEL_UP_NEXT = 'up_next';

    public const string LABEL_NOW = 'now';

    public const string LABEL_NEEDS_YOU = 'needs_you';

    public const string LABEL_WAITING = 'waiting';

    public const string LABEL_PAUSED = 'paused';

    public const string LABEL_STOPPED = 'stopped';

    /**
     * @param  list<HomeCandidate>  $candidates
     */
    public static function forPassenger(array $candidates): ?HomePick
    {
        $shown = array_values(array_filter($candidates, fn (HomeCandidate $c): bool => $c->card->priority < CardPriority::DONE));
        $top = self::first($shown);

        if ($top === null) {
            return null;
        }

        $label = $top->card->tag === CardTag::Live || $top->card->reason === PassengerCardReason::Today
            ? self::LABEL_TODAY
            : self::LABEL_UP_NEXT;

        return new HomePick($label, count($shown), $top, self::stack($shown));
    }

    /**
     * @param  list<HomeCandidate>  $shown
     * @return array{avatars: list<array{firstName: ?string, badge: ?string}>, counts: array{needsYou: int, waiting: int, accepted: int}, top: array<string, mixed>}|null
     */
    public static function stack(array $shown): ?array
    {
        $answers = array_values(array_filter($shown, fn (HomeCandidate $c): bool => in_array($c->kind, [CardKind::SeatRequest->value, CardKind::SeatOffer->value], true)));

        if (count($answers) < 2) {
            return null;
        }

        $top = self::first($answers);
        $badge = fn (HomeCandidate $c): ?string => match (true) {
            $c->card->tag === CardTag::NeedsYou => 'needs_you',
            $c->card->reason === PassengerCardReason::Accepted => 'accepted',
            default => null,
        };

        return [
            'avatars' => array_map(fn (HomeCandidate $c): array => [
                'firstName' => $c->extra['title']['driverFirstName'] ?? null,
                'badge' => $badge($c),
            ], $answers),
            'counts' => [
                'needsYou' => count(array_filter($answers, fn (HomeCandidate $c): bool => $c->card->tag === CardTag::NeedsYou)),
                'waiting' => count(array_filter($answers, fn (HomeCandidate $c): bool => $c->card->tag === CardTag::Waiting)),
                'accepted' => count(array_filter($answers, fn (HomeCandidate $c): bool => $c->card->reason === PassengerCardReason::Accepted)),
            ],
            'top' => $top->toArray(),
        ];
    }

    /**
     * @param  list<HomeCandidate>  $candidates
     */
    public static function forDriver(array $candidates): ?HomePick
    {
        $shown = array_values(array_filter($candidates, fn (HomeCandidate $c): bool => $c->card->priority < CardPriority::forDriver(DriverCardReason::RequestWaitingRider)));
        $top = self::first($shown);

        if ($top === null) {
            return null;
        }

        return new HomePick(self::driverLabel($top->card->reason), count($shown), $top);
    }

    public static function driverLabel(DriverCardReason|PassengerCardReason $reason): string
    {
        return match ($reason) {
            DriverCardReason::DriveLive => self::LABEL_NOW,
            DriverCardReason::DriveToday => self::LABEL_TODAY,
            DriverCardReason::DriveNext => self::LABEL_UP_NEXT,
            DriverCardReason::TripPaused => self::LABEL_PAUSED,
            DriverCardReason::VerificationChecking, DriverCardReason::OpenNoRequest => self::LABEL_WAITING,
            default => self::LABEL_NEEDS_YOU,
        };
    }

    /**
     * @param  list<HomeCandidate>  $candidates
     */
    private static function first(array $candidates): ?HomeCandidate
    {
        usort($candidates, function (HomeCandidate $a, HomeCandidate $b): int {
            return [$a->card->priority, $a->sortAt?->getTimestamp() ?? PHP_INT_MAX, (string) $a->id]
                <=> [$b->card->priority, $b->sortAt?->getTimestamp() ?? PHP_INT_MAX, (string) $b->id];
        });

        return $candidates[0] ?? null;
    }
}
