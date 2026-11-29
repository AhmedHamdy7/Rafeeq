<?php

namespace App\Domains\Rating\Support;

use App\Domains\Identity\Models\UserStat;
use App\Domains\Rating\Enums\RatingSubject;
use App\Domains\Rating\Enums\RatingTagValue;

final class RatingSummary
{
    /**
     * @return array{average: float|null, count: int, tags: list<array{key: string, label: string, count: int}>}
     */
    public static function of(string $userId, RatingSubject $subject): array
    {
        $stat = UserStat::query()->whereKey($userId)->first();

        $isDriver = $subject === RatingSubject::Driver;
        $average = $isDriver ? $stat?->avg_rating_as_driver : $stat?->avg_rating_as_passenger;
        $count = $isDriver ? $stat?->rating_count_as_driver : $stat?->rating_count_as_passenger;
        $counts = ($isDriver ? $stat?->tag_counts_as_driver : $stat?->tag_counts_as_passenger) ?? [];

        $tags = [];

        foreach (RatingTagValue::forSubject($subject) as $tag) {
            $tags[] = [
                'key' => $tag->value,
                'label' => $tag->label(),
                'count' => (int) ($counts[$tag->value] ?? 0),
            ];
        }

        return [
            'average' => $average === null ? null : round((float) $average, 1),
            'count' => (int) ($count ?? 0),
            'tags' => $tags,
        ];
    }
}
