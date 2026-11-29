<?php

namespace App\Domains\SupportChat\Support;

use App\Domains\Admin\Models\PlatformSetting;
use Carbon\CarbonImmutable;

/**
 * When a person is answering the support chat: every day, Cairo time, from the opening hour to
 * the closing hour (Settings → Support contact). Outside them the chat still takes messages —
 * nobody is turned away — and the member gets one auto-reply saying when someone will answer.
 */
final class SupportHours
{
    private const string TIMEZONE = 'Africa/Cairo';

    public static function expectedReplyMinutes(): int
    {
        return max(1, (int) PlatformSetting::value('support.expected_reply_minutes', config('rafeeq.support.expected_reply_minutes')));
    }

    public static function opensHour(): int
    {
        return max(0, min(23, (int) PlatformSetting::value('support.chat_opens_hour', config('rafeeq.support.chat_opens_hour', 9))));
    }

    public static function closesHour(): int
    {
        return max(1, min(24, (int) PlatformSetting::value('support.chat_closes_hour', config('rafeeq.support.chat_closes_hour', 21))));
    }

    public static function isOpen(?CarbonImmutable $at = null): bool
    {
        $local = ($at ?? CarbonImmutable::now())->setTimezone(self::TIMEZONE);
        $hour = $local->hour;
        $opens = self::opensHour();
        $closes = self::closesHour();

        // A window that runs past midnight (opens 20, closes 2) wraps around.
        return $opens < $closes
            ? $hour >= $opens && $hour < $closes
            : $hour >= $opens || $hour < $closes;
    }

    /** The next time the chat opens, or now if it is open. */
    public static function nextOpening(?CarbonImmutable $at = null): CarbonImmutable
    {
        $now = $at ?? CarbonImmutable::now();

        if (self::isOpen($now)) {
            return $now;
        }

        $local = $now->setTimezone(self::TIMEZONE);
        $today = $local->setTime(self::opensHour(), 0);

        return ($today->greaterThan($local) ? $today : $today->addDay())->utc();
    }

    /**
     * What the app shows next to the chat.
     *
     * @return array{open: bool, opensAt: string, closesAt: string, nextOpenAt: string, timezone: string}
     */
    public static function availability(): array
    {
        return [
            'open' => self::isOpen(),
            'opensAt' => sprintf('%02d:00', self::opensHour()),
            'closesAt' => sprintf('%02d:00', self::closesHour() % 24),
            'nextOpenAt' => self::nextOpening()->utc()->toIso8601String(),
            'timezone' => self::TIMEZONE,
        ];
    }
}
