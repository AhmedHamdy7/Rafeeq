<?php

namespace Database\Seeders;

use App\Domains\Admin\Models\ContentPage;
use Illuminate\Database\Seeder;

final class HelpTopicsSeeder extends Seeder
{
    public const array TOPICS = [
        'help_seat_requests' => [
            'en' => <<<'TEXT'
                Seat requests

                - Ask for a seat on a trip for one ride or for every week. The driver sees your pickup and your days before answering.
                - The driver answers within 24 hours, and no later than 8 pm the evening before your first ride. A request sent after 8 pm that evening is answered within 2 hours.
                - A request can't be sent less than 30 minutes before pickup.
                - When the trip is full, join its waiting list. You are told as soon as a seat opens.
                - If the driver doesn't answer in time, the request closes. Nothing is charged, and you can ask for another trip.
                TEXT,
            'ar' => <<<'TEXT'
                طلبات المقاعد

                - اطلب مقعدًا في رحلة لمرة واحدة أو لكل أسبوع. يرى السائق نقطة ركوبك وأيامك قبل أن يرد.
                - يرد السائق خلال 24 ساعة، وفي موعد أقصاه الساعة 8 مساءً في الليلة السابقة لأول رحلة لك. ويُرد على الطلب المرسل بعد الساعة 8 مساءً في تلك الليلة خلال ساعتين.
                - لا يمكن إرسال طلب قبل موعد الركوب بأقل من 30 دقيقة.
                - إذا اكتملت مقاعد الرحلة فانضم إلى قائمة الانتظار، وسنخبرك فور توفر مقعد.
                - إذا لم يرد السائق في الوقت المحدد يُغلق الطلب دون أي رسوم، ويمكنك طلب رحلة أخرى.
                TEXT,
        ],
        'help_price' => [
            'en' => <<<'TEXT'
                Price

                - The seat price comes from the length of the road: EGP 7.50 a kilometre (EGP 10 in a Comfort car), divided by the car's seats (never by fewer than 3) and rounded up to a whole pound.
                - The price never rises with demand, the time of day or traffic.
                - You see the price before you send a request.
                - Of each seat, YuGo keeps 20%, at least EGP 8. The rest is the driver's.
                - During the beta you pay the driver in cash on the ride.
                TEXT,
            'ar' => <<<'TEXT'
                السعر

                - يُحسب سعر المقعد من طول الطريق: 7.50 ج.م لكل كيلومتر (10 ج.م في سيارة Comfort)، مقسومًا على مقاعد السيارة (ولا يُقسم على أقل من 3)، ثم يُقرَّب إلى الجنيه الكامل الأعلى.
                - لا يرتفع السعر بسبب الطلب أو وقت اليوم أو الزحام.
                - ترى السعر قبل أن ترسل طلبك.
                - تحتفظ YuGo من كل مقعد بنسبة 20%، بحد أدنى 8 ج.م، والباقي للسائق.
                - خلال الفترة التجريبية تدفع للسائق نقدًا أثناء الرحلة.
                TEXT,
        ],
        'help_cancel_ride' => [
            'en' => <<<'TEXT'
                Cancelling a ride

                - Cancelling 12 hours or more before pickup is free.
                - Cancelling later is a late cancel. Your first in 90 days is a warning. After that the fee is 7.5%, 12.5%, 18.75%, then 25% of the seat price.
                - If your seat is filled from the waiting list before the trip leaves, nothing counts.
                - If the driver moves your pickup time by more than 10 minutes, you can cancel for free.
                - The count starts again after 90 days with no late cancel.
                TEXT,
            'ar' => <<<'TEXT'
                إلغاء الرحلة

                - الإلغاء قبل موعد الركوب بـ12 ساعة أو أكثر مجاني.
                - الإلغاء بعد ذلك إلغاء متأخر. أول إلغاء متأخر خلال 90 يومًا تنبيه، ثم تكون الرسوم 7.5% ثم 12.5% ثم 18.75% ثم 25% من سعر المقعد.
                - إذا شُغل مقعدك من قائمة الانتظار قبل انطلاق الرحلة فلا يُحتسب شيء.
                - إذا غيّر السائق موعد ركوبك بأكثر من 10 دقائق فيمكنك الإلغاء مجانًا.
                - يبدأ العد من جديد بعد 90 يومًا دون إلغاء متأخر.
                TEXT,
        ],
        'help_missed_pickups' => [
            'en' => <<<'TEXT'
                Missed pickups

                - The driver waits 5 minutes at your pickup. If you don't come, the driver can mark the pickup missed.
                - Your first missed pickup in 90 days is a warning. After that the fee is 30%, 50%, 75%, then 100% of the seat price.
                - Keeping the car waiting counts too: two warnings, then 10%, 20%, then 25%.
                - If you were there, contest it from the app within 48 hours. A person checks it, and a missed pickup that is removed costs nothing.
                - The count starts again after 90 days with none.
                TEXT,
            'ar' => <<<'TEXT'
                الركوب الفائت

                - ينتظرك السائق 5 دقائق عند نقطة الركوب، وإذا لم تحضر يمكنه تسجيل الركوب على أنه فائت.
                - أول ركوب فائت خلال 90 يومًا تنبيه، ثم تكون الرسوم 30% ثم 50% ثم 75% ثم 100% من سعر المقعد.
                - تأخير السيارة يُحتسب أيضًا: تنبيهان، ثم 10% ثم 20% ثم 25%.
                - إذا كنت حاضرًا فاعترض من التطبيق خلال 48 ساعة. يراجع أحد أعضاء الفريق الاعتراض، ولا تُحتسب أي رسوم إذا أُلغي التسجيل.
                - يبدأ العد من جديد بعد 90 يومًا دون ركوب فائت.
                TEXT,
        ],
        'help_ratings' => [
            'en' => <<<'TEXT'
                Ratings

                - After each ride, the driver and the riders rate each other from 1 to 5 stars.
                - You have 7 days to rate. Neither side sees the other's rating until both have rated or the 7 days pass.
                - You can change your rating within 15 minutes, as long as it isn't shown yet.
                - Your average rating shows on your profile.
                TEXT,
            'ar' => <<<'TEXT'
                التقييمات

                - بعد كل رحلة يقيّم السائق والركاب بعضهم بعضًا من نجمة واحدة إلى 5 نجوم.
                - لديك 7 أيام للتقييم، ولا يرى أي طرف تقييم الآخر حتى يقيّم الطرفان أو تمضي الأيام السبعة.
                - يمكنك تعديل تقييمك خلال 15 دقيقة ما دام لم يظهر بعد.
                - يظهر متوسط تقييمك في ملفك الشخصي.
                TEXT,
        ],
        'help_driver_fee' => [
            'en' => <<<'TEXT'
                YuGo fee

                - YuGo keeps 20% of each seat a rider pays, at least EGP 8 a seat.
                - The fee adds up over the week, Saturday to Friday, and is due by Friday.
                - Paid after Friday, the week's fee goes up by 10%, once. Until it is paid you can't publish trips or take new riders.
                - Still unpaid at the end of the next week, your trips stop until you pay.
                - Pay with Vodafone Cash or InstaPay from the app, then send a screenshot of the payment.
                TEXT,
            'ar' => <<<'TEXT'
                رسوم YuGo

                - تحتفظ YuGo بنسبة 20% من كل مقعد يدفعه الراكب، بحد أدنى 8 ج.م للمقعد.
                - تُجمع الرسوم على مدار الأسبوع من السبت إلى الجمعة، وتُستحق بحلول الجمعة.
                - إذا دُفعت بعد الجمعة تزيد رسوم الأسبوع بنسبة 10% مرة واحدة. وحتى تُدفع لا يمكنك نشر رحلات أو قبول ركاب جدد.
                - إذا بقيت غير مدفوعة حتى نهاية الأسبوع التالي تتوقف رحلاتك حتى تدفع.
                - ادفع عبر فودافون كاش أو إنستاباي من التطبيق، ثم أرسل لقطة شاشة لعملية الدفع.
                TEXT,
        ],
        'help_cancel_drive' => [
            'en' => <<<'TEXT'
                Cancelling a drive

                - Cancelling 16 hours or more before the drive is free.
                - From 16 to 10 hours before, the fee is 10% of each booked seat. Under 10 hours, 25%.
                - Pausing a trip is priced the same way, on the first day off.
                - Deleting a trip is free 24 hours or more before its next drive, then 10%, and 25% under 10 hours, on that drive's booked seats.
                - Ending a drive after it set off costs 100% of each booked seat. Not starting it at all costs 50%.
                - Cancelling also lowers your reliability score.
                TEXT,
            'ar' => <<<'TEXT'
                إلغاء رحلة القيادة

                - الإلغاء قبل الرحلة بـ16 ساعة أو أكثر مجاني.
                - من 16 إلى 10 ساعات قبلها تكون الرسوم 10% من كل مقعد محجوز، وأقل من 10 ساعات 25%.
                - إيقاف الرحلة مؤقتًا يُحسب بالطريقة نفسها على أول يوم متوقف.
                - حذف الرحلة مجاني قبل رحلتها التالية بـ24 ساعة أو أكثر، ثم 10%، و25% قبلها بأقل من 10 ساعات، على المقاعد المحجوزة في تلك الرحلة.
                - إنهاء الرحلة بعد انطلاقها يكلف 100% من كل مقعد محجوز، وعدم بدئها أصلًا يكلف 50%.
                - الإلغاء يخفض أيضًا درجة موثوقيتك.
                TEXT,
        ],
        'help_no_show' => [
            'en' => <<<'TEXT'
                Riders who don't come

                - Your arrival at a pickup is marked by GPS when you are within 150 m, or tap I've arrived.
                - The rider then has 5 minutes. When they end and the rider hasn't come, mark the pickup missed and drive on.
                - The rider pays a fee from their second missed pickup in 90 days.
                - The rider can contest it within 48 hours, and a person checks it.
                TEXT,
            'ar' => <<<'TEXT'
                الركاب الذين لا يحضرون

                - يُسجَّل وصولك إلى نقطة الركوب عبر GPS عندما تكون على بعد 150 مترًا أو أقل، أو اضغط وصلت.
                - تبدأ بعدها مهلة 5 دقائق للراكب. إذا انتهت ولم يحضر فسجّل الركوب على أنه فائت وواصل الرحلة.
                - يدفع الراكب رسومًا بدءًا من ثاني ركوب فائت خلال 90 يومًا.
                - يمكن للراكب الاعتراض خلال 48 ساعة، ويراجع أحد أعضاء الفريق الاعتراض.
                TEXT,
        ],
        'help_reliability' => [
            'en' => <<<'TEXT'
                Reliability

                - Everyone starts at 100 and loses points for what happened in the last 90 days.
                - Driver: not coming −10, cancelling under 10 hours before −5, 10 to 16 hours before −3, 16 hours or more before −1, late −2, ending a drive early −8.
                - Rider: missed pickup −5, cancelling under 10 hours before −2, keeping the car waiting −1. A rider who cancels earlier loses nothing.
                - If a line is wrong, appeal it from the app. A person answers within 2 days.
                TEXT,
            'ar' => <<<'TEXT'
                الموثوقية

                - يبدأ الجميع من 100 ويخسرون نقاطًا عمّا حدث خلال آخر 90 يومًا.
                - السائق: عدم الحضور −10، الإلغاء قبل الرحلة بأقل من 10 ساعات −5، من 10 إلى 16 ساعة −3، 16 ساعة أو أكثر −1، التأخر −2، إنهاء الرحلة مبكرًا −8.
                - الراكب: الركوب الفائت −5، الإلغاء قبل الرحلة بأقل من 10 ساعات −2، تأخير السيارة −1. ولا يخسر الراكب شيئًا إذا ألغى قبل ذلك.
                - إذا كان أحد السطور خطأ فاعترض عليه من التطبيق، ويصلك الرد خلال يومين.
                TEXT,
        ],
    ];

    public function run(): void
    {
        foreach (self::TOPICS as $key => $text) {
            $page = ContentPage::query()->find($key);

            if ($page !== null && (trim((string) $page->body_en) !== '' || trim((string) $page->body_ar) !== '')) {
                continue;
            }

            ContentPage::query()->updateOrCreate(['key' => $key], [
                'body_en' => $text['en'],
                'body_ar' => $text['ar'],
                'version' => ($page->version ?? 0) + 1,
            ]);
        }
    }
}
