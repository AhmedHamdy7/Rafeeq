<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * @return array<string, array{en: string, ar: string}>
     */
    private function clauses(): array
    {
        return [
            'terms' => [
                'en' => "Reviews\nAfter a trip, the people you rode with can rate you and write a review, and you can rate them. A review shows the reviewer's first name and when it was written (this week, last week, or the month). It never shows a full name or a phone number. A review becomes visible only after both of you have rated, or once the rating window closes.",
                'ar' => "التقييمات\nبعد الرحلة، اللي ركبوا معاك يقدروا يقيّموك ويكتبوا رأيهم، وإنت كمان تقدر تقيّمهم. التقييم بيظهر فيه الاسم الأول للي كتبه وإمتى اتكتب (الأسبوع ده، الأسبوع اللي فات، أو الشهر). عمره ما بيظهر فيه الاسم بالكامل ولا رقم التليفون. التقييم بيظهر بس بعد ما الاتنين يقيّموا، أو لما مدة التقييم تخلص.",
            ],
            'privacy' => [
                'en' => "Reviews\nWhen you rate someone, your review is shown with your first name and when it was written (this week, last week, or the month) to the person you rated and to members who look at their profile or trips. Your full name and phone number are never shown with a review.",
                'ar' => "التقييمات\nلما تقيّم حد، تقييمك بيظهر باسمك الأول وإمتى اتكتب (الأسبوع ده، الأسبوع اللي فات، أو الشهر) للشخص اللي قيّمته ولأي عضو بيشوف صفحته أو رحلاته. اسمك بالكامل ورقم تليفونك عمرهم ما بيظهروا مع التقييم.",
            ],
        ];
    }

    public function up(): void
    {
        foreach ($this->clauses() as $key => $clause) {
            $page = DB::table('content_pages')->where('key', $key)->first();

            if ($page === null || str_contains((string) $page->body_en, $clause['en'])) {
                continue;
            }

            DB::table('content_pages')->where('key', $key)->update([
                'body_en' => rtrim((string) $page->body_en)."\n\n".$clause['en'],
                'body_ar' => rtrim((string) $page->body_ar)."\n\n".$clause['ar'],
                'version' => (int) $page->version + 1,
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        foreach ($this->clauses() as $key => $clause) {
            $page = DB::table('content_pages')->where('key', $key)->first();

            if ($page === null || ! str_contains((string) $page->body_en, $clause['en'])) {
                continue;
            }

            DB::table('content_pages')->where('key', $key)->update([
                'body_en' => str_replace("\n\n".$clause['en'], '', (string) $page->body_en),
                'body_ar' => str_replace("\n\n".$clause['ar'], '', (string) $page->body_ar),
                'version' => (int) $page->version + 1,
                'updated_at' => now(),
            ]);
        }
    }
};
