<?php

namespace App\Domains\Admin\Support;

final class ReviewsClause
{
    private const array CLAUSES = [
        'terms' => [
            'en' => "Reviews\nAfter a trip, the people you rode with can rate you and write a review, and you can rate them. A review shows the reviewer's first name and when it was written (this week, last week, or the month). It never shows a full name or a phone number. A review becomes visible only after both of you have rated, or once the rating window closes.",
            'ar' => "التقييمات\nبعد الرحلة، يمكن لمن ركبوا معك تقييمك وكتابة رأيهم، ويمكنك أنت أيضًا تقييمهم. يظهر في التقييم الاسم الأول لكاتبه ووقت كتابته (هذا الأسبوع، أو الأسبوع الماضي، أو الشهر). لا يظهر فيه الاسم الكامل ولا رقم الهاتف أبدًا. يظهر التقييم فقط بعد أن يقيّم كلاكما، أو عند انتهاء مدة التقييم.",
        ],
        'privacy' => [
            'en' => "Reviews\nWhen you rate someone, your review is shown with your first name and when it was written (this week, last week, or the month) to the person you rated and to members who look at their profile or trips. Your full name and phone number are never shown with a review.",
            'ar' => "التقييمات\nعندما تقيّم شخصًا، يظهر تقييمك باسمك الأول ووقت كتابته (هذا الأسبوع، أو الأسبوع الماضي، أو الشهر) للشخص الذي قيّمته ولأي عضو يطّلع على صفحته أو رحلاته. لا يظهر اسمك الكامل ولا رقم هاتفك مع التقييم أبدًا.",
        ],
    ];

    /**
     * @return array{en: string, ar: string}|null
     */
    public static function for(string $key): ?array
    {
        return self::CLAUSES[$key] ?? null;
    }
}
