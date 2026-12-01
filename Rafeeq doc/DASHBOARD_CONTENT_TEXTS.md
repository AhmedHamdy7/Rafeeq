# Dashboard content texts

For each card on the dashboard's Content page: click **Write it**, paste the Arabic text in the Arabic box and the English text in the English box, then save.

Taken from the landing pages (terms, privacy, safety, contact, FAQ). The three help topics are not separate pages on the landing, so they are put together from its wording. Review them before you save. The nine shorter help topics after them (seat requests to reliability) are written from the app's rules as they stand today: if a fee, window or ladder changes in Settings, change its text here too. `php artisan db:seed --class=HelpTopicsSeeder` writes them on a server where nobody has yet; it never replaces a text staff already wrote.

---

## Help articles and FAQ (`help`)

### Arabic

```text
هل يوجو تطبيق تاكسي أو طلب سيارات؟
لا. يوجو مصمم للرحلة التي تقطعها كل يوم. يشارك السائقون رحلة يقومون بها أصلًا، وينضم الركاب إلى مجموعة متكررة من أشخاص موثّقين.

كيف يُحدَّد السعر؟
بمساهمة الطريق: تُقسَّم تكلفة الطريق على الركاب المؤكدين وتظهر بتفصيل واضح. لا توجد زيادات في الأسعار.

كيف تحافظون على أمان الأعضاء؟
الأعضاء موثّقو الهوية، والسائقون يوثّقون مركباتهم أيضًا، ويمكن استخدام الترشيحات للسيدات فقط وجهات الاتصال الموثوقة والتأكيد قبل الرحلة والبلاغات والحظر.

هل يمكنني التجربة قبل الالتزام؟
نعم. اطلب رحلة تجريبية واحدة أولًا، ثم اختر مقعدًا متكررًا إن ناسبتك المجموعة.

من يمكنه أن يصبح سائقًا؟
كل من يقود رحلة يومية ويكمل توثيق الهوية والرخصة والمركبة. وأنت توافق على كل طلب مقعد ونقطة التقاء.

كيف أحذف حسابي وبياناتي؟
يمكنك طلب الحذف في أي وقت.
```

### English

```text
Is YuGo a taxi or ride-hailing app?
No. YuGo is built for the commute you make every day. Drivers share a trip they already make, and passengers join a recurring group of verified people.

How is the price decided?
By route contribution: the cost of the route is split across confirmed passengers and shown as a clear breakdown. We do not apply surge pricing.

How do you keep members safe?
Members are ID-verified, drivers also verify their vehicle, and riders can use women-only matching, trusted contacts, pre-trip check-in, incident reports and blocking.

Can I try before committing?
Yes. Request a single trial ride first, then choose a recurring seat if the group works for you.

Who can become a driver?
Anyone already driving a commute who completes identity, licence and vehicle verification. You approve each seat request and pickup point.

How do I delete my account and data?
You can request deletion at any time.
```

---

## Help: verification (`help_verification`)

### Arabic

```text
التوثيق

نوثّق الهويات والمركبات للمساعدة في بناء الثقة، لكننا لا نضمن سلوك أي عضو.

- توثيق الهوية: بطاقة الهوية لكل الأعضاء، ويوثّق السائقون رخصة القيادة وترخيص المركبة أيضًا.
- كل من يقود رحلة يومية يمكنه أن يصبح سائقًا بعد إكمال توثيق الهوية والرخصة والمركبة.
- قبل أن تركب، استخدم التأكيد قبل الرحلة: تأكد أن اسم السائق وصورته وطراز السيارة واللوحة تطابق التطبيق.
- لكل عضو تقييم وعدد رحلات ودرجة موثوقية ظاهرة.
```

### English

```text
Verification

We verify identity and vehicles to help build trust, but we cannot guarantee any member's behaviour.

- Identity verification: government ID for members; drivers also verify licence and vehicle registration.
- Anyone already driving a commute can become a driver once identity, licence and vehicle verification are complete.
- Before you ride, use the pre-trip check-in: confirm the driver's name and photo, the car model and the plate match the app.
- Every member has a visible rating, trip count and reliability score.
```

---

## Help: contributions (`help_contributions`)

### Arabic

```text
المساهمات

- يساهم الركاب في تكلفة الطريق. تُقسَّم تكلفة الطريق على الركاب المؤكدين، ويظهر التفصيل قبل التأكيد.
- لا نطبق زيادات سعرية.
- الأسعار بالجنيه المصري.
- تعالج المدفوعات مزوّدات خارجية (مثل البطاقات وإنستاباي) وتنطبق شروطها أيضًا.
- يجب تسوية المبالغ المستحقة قبل بعض الإجراءات مثل حذف الحساب.
- أبقِ الأموال داخل التطبيق. لا تطلب ولا تقبل مدفوعات خارج يوجو.
- يتحمل السائقون مسؤولية ضرائبهم وأي قواعد تنطبق على تقاسم تكلفة المركبة.
```

### English

```text
Contributions

- Passengers contribute to the cost of the route. The cost of the route is split across confirmed passengers, and the breakdown is shown before you confirm.
- We do not apply surge pricing.
- Prices are in Egyptian pounds.
- Payments are processed by third-party providers (such as cards and InstaPay). Their terms also apply.
- Amounts you owe must be settled before some actions, such as deleting your account.
- Keep money in the app. Do not ask for or accept payments outside YuGo.
- Drivers are responsible for their own taxes and for any rules that apply to sharing costs for a vehicle.
```

---

## Help: cancellations (`help_cancellations`)

### Arabic

```text
الإلغاء والغياب

- يخضع الإلغاء قرب موعد الانطلاق لشروط الإلغاء الظاهرة في التطبيق.
- يُسجَّل الغياب والإلغاء المتأخر وتغيير الطريق، ويؤثر ذلك في درجة موثوقيتك.
- قد يؤدي تكرار المخالفات إلى قيود أو إزالة الحساب.
- إن اعترضت على سجل غياب فيمكنك الطعن فيه من التطبيق.
- الرحلة التجريبية هي رحلة واحدة لتجربة المجموعة. والمقعد المتكرر هو مقعد أسبوعي في مجموعة تنقل.
```

### English

```text
Cancellations and no-shows

- Cancelling close to departure is subject to the cancellation terms shown in the app.
- No-shows, late cancellations and route manipulation are recorded and affect your reliability score.
- Repeated issues can lead to limits or removal.
- If you disagree with a no-show record, you can dispute it in the app.
- A trial ride is a single ride to test a group. A recurring seat is a weekly seat in a commute group.
```

---

## Help: seat requests (`help_seat_requests`)

### Arabic

```text
طلبات المقاعد

- اطلب مقعدًا في رحلة لمرة واحدة أو لكل أسبوع. يرى السائق نقطة ركوبك وأيامك قبل أن يرد.
- يرد السائق خلال 24 ساعة، وفي موعد أقصاه الساعة 8 مساءً في الليلة السابقة لأول رحلة لك. ويُرد على الطلب المرسل بعد الساعة 8 مساءً في تلك الليلة خلال ساعتين.
- لا يمكن إرسال طلب قبل موعد الركوب بأقل من 30 دقيقة.
- إذا اكتملت مقاعد الرحلة فانضم إلى قائمة الانتظار، وسنخبرك فور توفر مقعد.
- إذا لم يرد السائق في الوقت المحدد يُغلق الطلب دون أي رسوم، ويمكنك طلب رحلة أخرى.
```

### English

```text
Seat requests

- Ask for a seat on a trip for one ride or for every week. The driver sees your pickup and your days before answering.
- The driver answers within 24 hours, and no later than 8 pm the evening before your first ride. A request sent after 8 pm that evening is answered within 2 hours.
- A request can't be sent less than 30 minutes before pickup.
- When the trip is full, join its waiting list. You are told as soon as a seat opens.
- If the driver doesn't answer in time, the request closes. Nothing is charged, and you can ask for another trip.
```

---

## Help: price (`help_price`)

### Arabic

```text
السعر

- يُحسب سعر المقعد من طول الطريق: 7.50 ج.م لكل كيلومتر (10 ج.م في سيارة Comfort)، مقسومًا على مقاعد السيارة (ولا يُقسم على أقل من 3)، ثم يُقرَّب إلى الجنيه الكامل الأعلى.
- لا يرتفع السعر بسبب الطلب أو وقت اليوم أو الزحام.
- ترى السعر قبل أن ترسل طلبك.
- تحتفظ YuGo من كل مقعد بنسبة 20%، بحد أدنى 8 ج.م، والباقي للسائق.
- خلال الفترة التجريبية تدفع للسائق نقدًا أثناء الرحلة.
```

### English

```text
Price

- The seat price comes from the length of the road: EGP 7.50 a kilometre (EGP 10 in a Comfort car), divided by the car's seats (never by fewer than 3) and rounded up to a whole pound.
- The price never rises with demand, the time of day or traffic.
- You see the price before you send a request.
- Of each seat, YuGo keeps 20%, at least EGP 8. The rest is the driver's.
- During the beta you pay the driver in cash on the ride.
```

---

## Help: cancelling a ride (`help_cancel_ride`)

### Arabic

```text
إلغاء الرحلة

- الإلغاء قبل موعد الركوب بـ12 ساعة أو أكثر مجاني.
- الإلغاء بعد ذلك إلغاء متأخر. أول إلغاء متأخر خلال 90 يومًا تنبيه، ثم تكون الرسوم 7.5% ثم 12.5% ثم 18.75% ثم 25% من سعر المقعد.
- إذا شُغل مقعدك من قائمة الانتظار قبل انطلاق الرحلة فلا يُحتسب شيء.
- إذا غيّر السائق موعد ركوبك بأكثر من 10 دقائق فيمكنك الإلغاء مجانًا.
- يبدأ العد من جديد بعد 90 يومًا دون إلغاء متأخر.
```

### English

```text
Cancelling a ride

- Cancelling 12 hours or more before pickup is free.
- Cancelling later is a late cancel. Your first in 90 days is a warning. After that the fee is 7.5%, 12.5%, 18.75%, then 25% of the seat price.
- If your seat is filled from the waiting list before the trip leaves, nothing counts.
- If the driver moves your pickup time by more than 10 minutes, you can cancel for free.
- The count starts again after 90 days with no late cancel.
```

---

## Help: missed pickups (`help_missed_pickups`)

### Arabic

```text
الركوب الفائت

- ينتظرك السائق 5 دقائق عند نقطة الركوب، وإذا لم تحضر يمكنه تسجيل الركوب على أنه فائت.
- أول ركوب فائت خلال 90 يومًا تنبيه، ثم تكون الرسوم 30% ثم 50% ثم 75% ثم 100% من سعر المقعد.
- تأخير السيارة يُحتسب أيضًا: تنبيهان، ثم 10% ثم 20% ثم 25%.
- إذا كنت حاضرًا فاعترض من التطبيق خلال 48 ساعة. يراجع أحد أعضاء الفريق الاعتراض، ولا تُحتسب أي رسوم إذا أُلغي التسجيل.
- يبدأ العد من جديد بعد 90 يومًا دون ركوب فائت.
```

### English

```text
Missed pickups

- The driver waits 5 minutes at your pickup. If you don't come, the driver can mark the pickup missed.
- Your first missed pickup in 90 days is a warning. After that the fee is 30%, 50%, 75%, then 100% of the seat price.
- Keeping the car waiting counts too: two warnings, then 10%, 20%, then 25%.
- If you were there, contest it from the app within 48 hours. A person checks it, and a missed pickup that is removed costs nothing.
- The count starts again after 90 days with none.
```

---

## Help: ratings (`help_ratings`)

### Arabic

```text
التقييمات

- بعد كل رحلة يقيّم السائق والركاب بعضهم بعضًا من نجمة واحدة إلى 5 نجوم.
- لديك 7 أيام للتقييم، ولا يرى أي طرف تقييم الآخر حتى يقيّم الطرفان أو تمضي الأيام السبعة.
- يمكنك تعديل تقييمك خلال 15 دقيقة ما دام لم يظهر بعد.
- يظهر متوسط تقييمك في ملفك الشخصي.
```

### English

```text
Ratings

- After each ride, the driver and the riders rate each other from 1 to 5 stars.
- You have 7 days to rate. Neither side sees the other's rating until both have rated or the 7 days pass.
- You can change your rating within 15 minutes, as long as it isn't shown yet.
- Your average rating shows on your profile.
```

---

## Help: YuGo fee (`help_driver_fee`)

### Arabic

```text
رسوم YuGo

- تحتفظ YuGo بنسبة 20% من كل مقعد يدفعه الراكب، بحد أدنى 8 ج.م للمقعد.
- تُجمع الرسوم على مدار الأسبوع من السبت إلى الجمعة، وتُستحق بحلول الجمعة.
- إذا دُفعت بعد الجمعة تزيد رسوم الأسبوع بنسبة 10% مرة واحدة. وحتى تُدفع لا يمكنك نشر رحلات أو قبول ركاب جدد.
- إذا بقيت غير مدفوعة حتى نهاية الأسبوع التالي تتوقف رحلاتك حتى تدفع.
- ادفع عبر فودافون كاش أو إنستاباي من التطبيق، ثم أرسل لقطة شاشة لعملية الدفع.
```

### English

```text
YuGo fee

- YuGo keeps 20% of each seat a rider pays, at least EGP 8 a seat.
- The fee adds up over the week, Saturday to Friday, and is due by Friday.
- Paid after Friday, the week's fee goes up by 10%, once. Until it is paid you can't publish trips or take new riders.
- Still unpaid at the end of the next week, your trips stop until you pay.
- Pay with Vodafone Cash or InstaPay from the app, then send a screenshot of the payment.
```

---

## Help: cancelling a drive (`help_cancel_drive`)

### Arabic

```text
إلغاء رحلة القيادة

- الإلغاء قبل الرحلة بـ16 ساعة أو أكثر مجاني.
- من 16 إلى 10 ساعات قبلها تكون الرسوم 10% من كل مقعد محجوز، وأقل من 10 ساعات 25%.
- إيقاف الرحلة مؤقتًا يُحسب بالطريقة نفسها على أول يوم متوقف.
- حذف الرحلة مجاني قبل رحلتها التالية بـ24 ساعة أو أكثر، ثم 10%، و25% قبلها بأقل من 10 ساعات، على المقاعد المحجوزة في تلك الرحلة.
- إنهاء الرحلة بعد انطلاقها يكلف 100% من كل مقعد محجوز، وعدم بدئها أصلًا يكلف 50%.
- الإلغاء يخفض أيضًا درجة موثوقيتك.
```

### English

```text
Cancelling a drive

- Cancelling 16 hours or more before the drive is free.
- From 16 to 10 hours before, the fee is 10% of each booked seat. Under 10 hours, 25%.
- Pausing a trip is priced the same way, on the first day off.
- Deleting a trip is free 24 hours or more before its next drive, then 10%, and 25% under 10 hours, on that drive's booked seats.
- Ending a drive after it set off costs 100% of each booked seat. Not starting it at all costs 50%.
- Cancelling also lowers your reliability score.
```

---

## Help: riders who don't come (`help_no_show`)

### Arabic

```text
الركاب الذين لا يحضرون

- يُسجَّل وصولك إلى نقطة الركوب عبر GPS عندما تكون على بعد 150 مترًا أو أقل، أو اضغط وصلت.
- تبدأ بعدها مهلة 5 دقائق للراكب. إذا انتهت ولم يحضر فسجّل الركوب على أنه فائت وواصل الرحلة.
- يدفع الراكب رسومًا بدءًا من ثاني ركوب فائت خلال 90 يومًا.
- يمكن للراكب الاعتراض خلال 48 ساعة، ويراجع أحد أعضاء الفريق الاعتراض.
```

### English

```text
Riders who don't come

- Your arrival at a pickup is marked by GPS when you are within 150 m, or tap I've arrived.
- The rider then has 5 minutes. When they end and the rider hasn't come, mark the pickup missed and drive on.
- The rider pays a fee from their second missed pickup in 90 days.
- The rider can contest it within 48 hours, and a person checks it.
```

---

## Help: reliability (`help_reliability`)

### Arabic

```text
الموثوقية

- يبدأ الجميع من 100 ويخسرون نقاطًا عمّا حدث خلال آخر 90 يومًا.
- السائق: عدم الحضور −10، الإلغاء قبل الرحلة بأقل من 10 ساعات −5، من 10 إلى 16 ساعة −3، 16 ساعة أو أكثر −1، التأخر −2، إنهاء الرحلة مبكرًا −8.
- الراكب: الركوب الفائت −5، الإلغاء قبل الرحلة بأقل من 10 ساعات −2، تأخير السيارة −1. ولا يخسر الراكب شيئًا إذا ألغى قبل ذلك.
- إذا كان أحد السطور خطأ فاعترض عليه من التطبيق، ويصلك الرد خلال يومين.
```

### English

```text
Reliability

- Everyone starts at 100 and loses points for what happened in the last 90 days.
- Driver: not coming −10, cancelling under 10 hours before −5, 10 to 16 hours before −3, 16 hours or more before −1, late −2, ending a drive early −8.
- Rider: missed pickup −5, cancelling under 10 hours before −2, keeping the car waiting −1. A rider who cancels earlier loses nothing.
- If a line is wrong, appeal it from the app. A person answers within 2 days.
```

---

## Support contact details (`support_contact`)

### Arabic

```text
تواصل معنا

الدعم
مساعدة الحساب والرحلات والمدفوعات والتطبيق.
sahla.aao007@gmail.com

الخصوصية
طلبات البيانات والاطلاع والحذف.
sahla.aao007@gmail.com

الشؤون القانونية
الشروط والإخطارات والأسئلة القانونية.
sahla.aao007@gmail.com

الإبلاغ عن مشكلة أمان

إن كنت في خطر فاتصل أولًا بـ ١٢٢ (الشرطة) أو ١٢٣ (الإسعاف). ثم بلّغ عن الحادثة من التطبيق لنتصرف، أو راسل الدعم بالتاريخ والطريق وما حدث. راجع إرشادات الأمان.

الصحافة والشراكات

جهات العمل والجامعات والمجتمعات المهتمة ببرامج التنقل الموثّق تراسلنا على sahla.aao007@gmail.com.
```

### English

```text
Get in touch

Support
Account, trips, payments and app help.
sahla.aao007@gmail.com

Privacy
Data requests, access and deletion.
sahla.aao007@gmail.com

Legal
Terms, notices and legal questions.
sahla.aao007@gmail.com

Report a safety issue

If you are in danger, call 122 (police) or 123 (ambulance) first. Then report the incident from the app so we can act, or email support with the date, route and what happened. See our Safety guidelines.

Press and partnerships

Employers, campuses and communities interested in verified commute programs can reach us at sahla.aao007@gmail.com.
```

---

## Terms of Service (`terms`)

### Arabic

```text
الاتفاق

بإنشاء حساب أو استخدام يوجو (التطبيق وهذا الموقع) فإنك توافق على هذه الشروط وعلى سياسة الخصوصية والأمان وإرشادات المجتمع. وإن لم توافق فلا تستخدم الخدمة.

الأهلية

يجب أن يكون عمرك ١٨ عامًا على الأقل وأن تكون مؤهلًا قانونًا للتعاقد، ومقيمًا في مصر أو متنقلًا فيها. ويجب على السائقين حمل رخصة قيادة سارية ومركبة مرخّصة ومؤمّنة.

حسابك

- سجّل الدخول برقم هاتفك الشخصي. لكل شخص حساب واحد.
- قدّم معلومات صحيحة وأكمل فحوصات الهوية المطلوبة. لا تشارك حسابك أو رموز الدخول.
- أنت مسؤول عن النشاط على حسابك.

ما هو يوجو

يوجو منصة تساعد المتنقلين على إيجاد وإدارة رحلات يومية مشتركة ومتكررة. ويوجو ليس ناقلًا ولا شركة تاكسي أو طلب سيارات ولا يوظّف السائقين. السائقون أعضاء مستقلون يشاركون رحلة يقومون بها أصلًا، وليسوا موظفين أو وكلاء لدينا. نوفر أدوات المطابقة والتوثيق والمحادثة والدفع والإبلاغ.

الرحلات والمقاعد

- الرحلة التجريبية هي رحلة واحدة لاختبار المجموعة. والمقعد المتكرر هو مقعد أسبوعي في مجموعة تنقل.
- يوافق السائقون على طلبات المقاعد ونقاط الالتقاء المخصصة أو يرفضونها، وقد تحدّها المقاعد وقوائم الانتظار.
- درجات التطابق والتقديرات (وقت المشي والالتفاف والوصول) إرشادية وليست ضمانًا.

المدفوعات

- يساهم الركاب في تكلفة الطريق. ويظهر التفصيل قبل التأكيد. ولا نطبق زيادات سعرية.
- تعالج المدفوعات مزوّدات خارجية (مثل البطاقات وإنستاباي) وتنطبق شروطها أيضًا.
- الأسعار بالجنيه المصري. ويجب تسوية المبالغ المستحقة قبل بعض الإجراءات مثل حذف الحساب.
- يتحمل السائقون مسؤولية ضرائبهم وأي قواعد تنطبق على تقاسم تكلفة المركبة.

الإلغاء والغياب

يخضع الإلغاء قرب موعد الانطلاق لشروط الإلغاء الظاهرة في التطبيق. ويُسجَّل الغياب والإلغاء المتأخر وتغيير الطريق ويؤثر ذلك في درجة موثوقيتك. وقد يؤدي تكرار المخالفات إلى قيود أو إزالة الحساب.

السلوك

عامل الجميع باحترام. ولا يجوز لك:

- مضايقة أحد أو تهديده أو التمييز ضده أو تعريضه للخطر؛
- انتحال هوية أو استخدام هوية شخص آخر أو مستندات مزورة؛
- القيادة بشكل غير آمن أو تحت تأثير مواد أو بمركبة غير مرخّصة؛
- إجراء مدفوعات أو ترتيبات خارج التطبيق لتفادي الرسوم؛
- استخدام الخدمة في نشاط غير قانوني أو إرسال رسائل مزعجة أو سحب البيانات.

الأمان والتوثيق

نوثّق الهويات والمركبات للمساعدة في بناء الثقة، لكننا لا نضمن سلوك أي عضو. استخدم التأكيد قبل الرحلة، وبلّغ عن المشكلات، واتصل بخدمات الطوارئ عند الخطر (الشرطة ١٢٢، الإسعاف ١٢٣). ولا يغني يوجو عن خدمات الطوارئ.

المحتوى

تظل مالكًا للمحتوى الذي ترسله (رسائل وصور وبلاغات) وتمنحنا ترخيصًا لاستضافته وعرضه لتشغيل الخدمة ومعالجة حالات الأمان. لا تنشر محتوى مخالفًا للقانون أو مسيئًا.

الإيقاف والإنهاء

قد نوقف أو نزيل الحسابات التي تخالف هذه الشروط أو تعرّض الآخرين للخطر أو تُستخدم في احتيال. ويمكنك التوقف عن استخدام يوجو وحذف حسابك في أي وقت (انظر حذف الحساب).

المسؤولية

تُقدَّم الخدمة "كما هي". وبالقدر الذي يسمح به القانون، لا يتحمل يوجو الخسائر غير المباشرة أو التبعية أو تصرفات الأعضاء أو الأحداث خارج سيطرتنا. ولا يحدّ أي بند هنا من مسؤولية لا يجوز تقييدها وفق القانون المصري، ومنها الوفاة أو الإصابة الناتجة عن إهمالنا.

القانون الحاكم

تخضع هذه الشروط لقوانين جمهورية مصر العربية، وتختص محاكم القاهرة، مع مراعاة أي حقوق إلزامية للمستهلك.

التغييرات والتواصل

قد نحدّث هذه الشروط ونُعلمك داخل التطبيق بالتغييرات الجوهرية. واستمرارك في استخدام يوجو يعني قبولها. للاستفسار: sahla.aao007@gmail.com.
```

### English

```text
Agreement

By creating an account or using YuGo (the app and this website) you agree to these Terms and to our Privacy Policy and Safety & Community Guidelines. If you do not agree, do not use the service.

Eligibility

You must be at least 18, legally able to enter a contract, and a resident of or commuter in Egypt. Drivers must hold a valid driving licence and a registered, insured vehicle.

Your account

- Sign in with your own phone number. One person, one account.
- Give accurate information and complete the identity checks we ask for. Do not share your account or one-time codes.
- You are responsible for activity on your account.

What YuGo is

YuGo is a platform that helps commuters find and manage recurring shared commutes. YuGo is not a transport carrier, taxi or ride-hailing operator and does not employ drivers. Drivers are independent members who share a trip they already make; they are not our employees or agents. We provide matching, verification, chat, payment and reporting tools.

Commutes and seats

- A trial ride is a single ride to test a group. A recurring seat is a weekly seat in a commute group.
- Drivers approve or decline seat requests and custom pickup points, and may be limited by seat count and waiting lists.
- Match scores and estimates (walking time, detour, arrival) are guides, not guarantees.

Payments

- Passengers contribute to the cost of the route. The breakdown is shown before you confirm. We do not apply surge pricing.
- Payments are processed by third-party providers (such as cards and InstaPay). Their terms also apply.
- Prices are in Egyptian pounds. Amounts you owe must be settled before some actions, such as deleting your account.
- Drivers are responsible for their own taxes and for any rules that apply to sharing costs for a vehicle.

Cancellations and no-shows

Cancelling close to departure is subject to the cancellation terms shown in the app. No-shows, late cancellations and route manipulation are recorded and affect your reliability score. Repeated issues can lead to limits or removal.

Conduct

Treat everyone with respect. You must not:

- harass, threaten, discriminate against or endanger anyone;
- use fake or another person's identity, or share false documents;
- drive unsafely, impaired, or with an unlicensed or unregistered vehicle;
- take payments or arrangements outside the app to avoid fees;
- use the service for illegal activity, spam or scraping.

Safety and verification

We verify identity and vehicles to help build trust but cannot guarantee any member's behaviour. Use the pre-trip check-in, report problems, and call emergency services in an emergency (Police 122, Ambulance 123). YuGo does not replace emergency services.

Content

You keep ownership of content you submit (messages, photos, reports) and give us a licence to host and display it to run the service and handle safety cases. Do not post unlawful or abusive content.

Suspension and ending

We may suspend or remove accounts that break these Terms, put others at risk, or are used for fraud. You can stop using YuGo and delete your account at any time (see account deletion).

Liability

The service is provided "as is". To the extent the law allows, YuGo is not liable for indirect or consequential losses, for the acts of members, or for events outside our control. Nothing here limits liability that cannot be limited under Egyptian law, including for death or personal injury caused by our negligence.

Governing law

These Terms are governed by the laws of the Arab Republic of Egypt. The courts of Cairo have jurisdiction, subject to any mandatory consumer rights you have.

Changes and contact

We may update these Terms and will notify you in the app of material changes. Continuing to use YuGo after that means you accept them. Questions: sahla.aao007@gmail.com.
```

---

## Privacy Policy (`privacy`)

### Arabic

```text
١. من نحن

يشغّل يوجو ("نحن") خدمة مشاركة الرحلات اليومية في القاهرة الكبرى، وتربط من يقطعون نفس الطريق في مجموعات متكررة وموثّقة. توضح هذه السياسة البيانات الشخصية التي نتعامل معها ولماذا. وهي تنطبق على تطبيق يوجو وموقعنا وقنوات الدعم.

٢. البيانات التي نجمعها

الفئةأمثلة
الحسابرقم الهاتف (لتسجيل الدخول برمز لمرة واحدة)، الاسم، تاريخ الميلاد، النوع (لتفعيل ميزات السيدات فقط)، صورة الملف الشخصي.
التوثيقصور بطاقة الهوية، وصورة شخصية عند الحاجة، وبيانات جهة العمل، وللسائقين رخصة القيادة وترخيص المركبة واللوحة.
الرحلات اليوميةنقطة البداية والوجهة ونوافذ الوقت والأيام والمقاعد والتفضيلات والطلبات والترشيحات والحجوزات والتقييمات وأحداث الموثوقية والبلاغات.
الموقعنقاط الالتقاء والنزول، وأثناء الرحلة موقع السائق الحي لمتابعته من الركاب وجهات الاتصال الموثوقة.
الرسائل والوسائطرسائل محادثة المجموعة والصور التي ترفقها ببلاغات الحوادث.
المدفوعاتمراجع وسيلة الدفع وسجلات المعاملات. تتولى مزوّدات الدفع بيانات البطاقة وإنستاباي ولا نحتفظ بها.
الأمانجهات الاتصال الموثوقة التي تضيفها، وعمليات الحظر والبلاغات التي تقدمها أو تتلقاها.
الجهاز والتشخيصطراز الجهاز ونظام التشغيل وإصدار التطبيق واللغة ورمز الإشعارات وتقارير الأعطال والأخطاء.

٣. كيف نستخدمها

- لإنشاء حسابك والتحقق من هويتك وحماية المجتمع.

- لمطابقة الرحلات وإدارة المقاعد والمجموعات وحساب مساهمات الطريق وتسويتها.

- لتشغيل المحادثة والإشعارات وتتبع الرحلة الحي.

- للتحقيق في البلاغات والغياب والنزاعات، ولتطبيق الشروط.

- لمنع الاحتيال وإساءة الاستخدام وإصلاح الأخطاء وتحسين الخدمة.

- للتواصل معك بشأن التجربة أو حسابك أو تغييرات سياساتنا.

لا نبيع بياناتك الشخصية ولا نستخدمها في إعلانات الأطراف الثالثة.

٤. مع من نشاركها

- الأعضاء الآخرون: فقط ما يحتاجه المنتج. يرى الأعضاء في الترشيحات والمجموعات اسمك الأول وصورتك وتقييمك وموثوقيتك وشارات التوثيق وتفاصيل الرحلة. لا يظهر رقم هاتفك ولا مستندات هويتك ولا عنوان منزلك الدقيق.

- جهات الاتصال الموثوقة: تفاصيل الرحلة التي تختار مشاركتها معهم.

- مزوّدو الخدمة الذين يعالجون البيانات نيابة عنا: الاستضافة السحابية، وخرائط جوجل (الخرائط والبحث عن الأماكن)، وفايربيس (الإشعارات)، وسنتري (مراقبة الأعطال)، ورسائل SMS، وتوثيق الهوية ومزوّدات الدفع.

- الجهات الرسمية والمتطلبات القانونية عند اشتراط القانون المصري أو لحماية السلامة والحقوق.

- التغييرات في الشركة مثل الاندماج أو الاستحواذ، مع الالتزام بهذه السياسة.

٥. الموقع

نطلب إذن الموقع لإظهار الأماكن القريبة وتحديد موضعك على الخريطة، وللسائقين لمشاركة الموقع الحي أثناء الرحلة النشطة. يمكنك تغيير الإذن من إعدادات جهازك. وبدونه لن تعمل بعض الميزات مثل تتبع الرحلة الحي.

٦. الاحتفاظ بالبيانات

نحتفظ بالبيانات ما دام حسابك نشطًا وبقدر الحاجة للأغراض المذكورة. وتُحفظ صور التوثيق فقط للمدة اللازمة للتحقق ومواجهة الاحتيال. عند حذف حسابك نزيل فورًا اسمك وصورتك وبريدك وتاريخ ميلادك وأماكنك المحفوظة وجهات اتصالك الموثوقة. وتبقى سجلات الرحلات والمدفوعات والتقييمات والبلاغات لأسباب قانونية ومحاسبية وأمنية وللنزاعات، منفصلة عنك.

٧. حقوقك

يمكنك الاطلاع على بياناتك وتصحيحها داخل التطبيق، وسحب أذونات الموقع والإشعارات من جهازك، وطلب حذف حسابك وبياناتك. ويمكنك أيضًا طلب نسخة من بياناتك أو الاعتراض على معالجة معينة أو طلب تقييدها، وفق القانون المطبق ومنه قانون حماية البيانات الشخصية المصري رقم ١٥١ لسنة ٢٠٢٠. لممارسة حق، اتبع صفحة حذف الحساب أو راسلنا على sahla.aao007@gmail.com.

٨. الأمان

نستخدم التشفير أثناء النقل وتخزينًا آمنًا لبيانات الاعتماد على جهازك وضوابط وصول ومراقبة. لا يوجد نظام آمن تمامًا، فاحتفظ بسرية هاتفك ورموز الدخول وأبلغنا فورًا إن شككت في إساءة استخدام.

٩. الأطفال

يوجو لمن بلغ ١٨ عامًا فأكثر. لا نجمع بيانات الأطفال عمدًا. وإن اعتقدت أن طفلًا استخدم الخدمة فتواصل معنا وسنحذف بياناته.

١٠. ملفات الارتباط والتخزين المحلي

لا يستخدم هذا الموقع ملفات ارتباط إعلانية أو تحليلية. ويحفظ اختيارك للغة والمظهر في التخزين المحلي بمتصفحك ليتذكره الموقع. يمكنك مسحه في أي وقت من إعدادات المتصفح.

١١. التغييرات والتواصل

قد نحدّث هذه السياسة وننشر التاريخ الجديد هنا ونُعلمك داخل التطبيق بالتغييرات الجوهرية. لديك سؤال؟ راسلنا على sahla.aao007@gmail.com أو استخدم صفحة التواصل.
```

### English

```text
1. Who we are

YuGo ("we", "us") operates a commute-carpooling service for Greater Cairo that matches people who make the same trip into recurring, verified groups. This policy explains what personal data we handle and why. It applies to the YuGo app, our website and related support channels.

2. Data we collect

CategoryExamples
AccountPhone number (used for one-time-code sign-in), name, date of birth, gender (to enable women-only features), profile photo.
VerificationGovernment-ID images, a selfie where required, workplace details, and for drivers the driving licence, vehicle registration and plate.
Commute and tripsOrigin, destination, time windows, days, seats, preferences, requests, matches, bookings, ratings, reliability events and reports.
LocationPickup and drop-off points and, during a trip, the driver's live GPS position so passengers and trusted contacts can follow it.
Messages and mediaGroup chat messages and photos you attach to incident reports.
PaymentsPayment method references and transaction records. Card and InstaPay details are handled by our payment providers, not stored by us.
SafetyTrusted contacts you add, blocks and reports you make or receive.
Device and diagnosticsDevice model, OS version, app version, language, push-notification token, crash and error reports.

3. How we use it

- To create your account, verify your identity and keep the community safe.

- To match commutes, manage seats and groups, and calculate and settle route contributions.

- To power chat, notifications and live trip tracking.

- To investigate reports, no-shows and disputes, and to enforce our Terms.

- To prevent fraud and abuse, fix bugs and improve the service.

- To contact you about the beta, your account or changes to our policies.

We do not sell your personal data and we do not use it for third-party advertising.

4. Who we share it with

- Other members: only what the product needs. Matches and group members see your first name, photo, rating, reliability, verification badges and trip details. Your phone number, ID documents and exact home address are not shown to other members.

- Trusted contacts: trip details you choose to share with them.

- Service providers who process data for us: cloud hosting, Google Maps Platform (maps and place search), Firebase (push notifications), Sentry (crash monitoring), SMS delivery, identity-verification and payment providers.

- Authorities and legal needs when required by Egyptian law or to protect safety and rights.

- Business changes such as a merger or acquisition, subject to this policy.

5. Location

We ask for location permission to show nearby places, place you on the map and, for drivers, to share live position during an active trip. You can change the permission in your device settings. Without it some features, such as live trip tracking, will not work.

6. Retention

We keep data while your account is active and as long as needed for the purposes above. Verification images are kept only as long as needed to verify and defend against fraud. When you delete your account we remove your name, photo, email, date of birth, saved places and trusted contacts straight away. Trip, payment, rating and report records are kept for legal, accounting, safety and dispute reasons, detached from you.

7. Your rights

You can access and correct your data in the app, withdraw location and notification permissions on your device, and ask us to delete your account and data. You may also ask for a copy of your data, object to certain processing or ask us to restrict it, subject to applicable law including Egypt's Personal Data Protection Law (Law No. 151 of 2020). To exercise a right, follow our account deletion page or email sahla.aao007@gmail.com.

8. Security

We use encryption in transit, secure storage for credentials on your device, access controls and monitoring. No system is perfectly secure, so please keep your phone and one-time codes private and tell us at once if you suspect misuse.

9. Children

YuGo is for people aged 18 and over. We do not knowingly collect data from children. If you believe a child has used the service, contact us and we will delete the data.

10. Cookies and local storage

This website does not use advertising or analytics cookies. It stores your language and theme choice in your browser's local storage so the site remembers it. You can clear this at any time in your browser settings.

11. Changes and contact

We may update this policy and will post the new date here and notify you in the app for material changes. Questions? Email sahla.aao007@gmail.com or use our contact page.
```

---

## Community guidelines (`guidelines`)

### Arabic

```text
في حالة الطوارئ

اتصل بالشرطة على ١٢٢ أو بالإسعاف على ١٢٣. يوجو ليس خدمة طوارئ ولا يستطيع إرسال المساعدة.

كيف نحميك

- توثيق الهوية: بطاقة الهوية لكل الأعضاء، ويوثّق السائقون رخصة القيادة وترخيص المركبة أيضًا.

- ترشيحات للسيدات فقط: اقصر ترشيحاتك ومجموعاتك على السيدات.

- جهات اتصال موثوقة: اختر من يستطيع متابعة رحلتك.

- الموثوقية والتقييمات: لكل عضو تقييم وعدد رحلات ودرجة موثوقية ظاهرة.

- تحكم السائق: يوافق السائقون على طلبات المقاعد ونقاط الالتقاء.

قبل أن تركب

- استخدم التأكيد قبل الرحلة: تأكد أن اسم السائق وصورته وطراز السيارة واللوحة تطابق التطبيق.

- قابل المجموعة عند نقطة الالتقاء المتفق عليها، ويفضّل مكان مضاء وعام.

- شارك رحلتك مع جهة اتصال موثوقة.

- إن شعرت أن شيئًا غير صحيح فلا تركب، ثم بلّغ لاحقًا.

قواعد المجتمع

- كن محترمًا ومنضبطًا في المواعيد وصادقًا بشأن طريقك وخططك.

- لا مضايقة ولا تمييز ولا تواصل غير مرغوب ولا تعليقات عن المظهر.

- للسائقين: قُد بأمان وبوعي كامل وفي حدود القانون برخصة سارية ومركبة مرخّصة. ولا تغيّر الطريق المتفق عليه دون إبلاغ المجموعة.

- للركاب: اربط حزام الأمان واحترم السيارة وقواعد المجموعة (صباح هادئ، تكييف، منع التدخين).

- أبقِ الأموال داخل التطبيق. لا تطلب ولا تقبل مدفوعات خارج يوجو.

- لا تشارك البيانات الشخصية للأعضاء الآخرين.

الإبلاغ والحظر

يمكنك الإبلاغ من التطبيق عن: المضايقة أو السلوك غير الآمن، والقيادة غير الآمنة، وعدم تطابق الهوية أو المركبة، ومشكلات الدفع، والغياب أو تغيير الطريق. ويمكنك إرفاق صور كدليل وذكر النتيجة التي تريدها. ويمكنك أيضًا حظر أي شخص فلا يستطيع التواصل معك أو يُرشَّح لك.

ماذا يحدث بعد ذلك

نراجع البلاغات وقد ننذر الأعضاء أو نقيّدهم أو نزيلهم، ونتعاون مع الجهات الرسمية حيث يقتضي القانون. وإن اعترضت على سجل غياب فيمكنك الطعن فيه من التطبيق. للمساعدة راجع صفحة التواصل.
```

### English

```text
In an emergency

Call the police on 122 or an ambulance on 123. YuGo is not an emergency service and cannot dispatch help.

How we protect you

- Identity verification: government ID for members; drivers also verify licence and vehicle registration.

- Women-only matching: restrict your matches and groups to women.

- Trusted contacts: choose people who can follow your trip.

- Reliability and ratings: every member has a visible rating, trip count and reliability score.

- Driver control: drivers approve seat requests and pickup points.

Before you ride

- Use the pre-trip check-in: confirm the driver's name and photo, the car model and the plate match the app.

- Meet at the agreed pickup point, preferably somewhere well lit and public.

- Share your trip with a trusted contact.

- If anything feels wrong, do not get in. Report it afterwards.

Community rules

- Be respectful, on time, and honest about your route and plans.

- No harassment, discrimination, unwanted contact or comments about appearance.

- Drivers: drive safely, sober, within the law, with a valid licence and registered vehicle. Do not change the agreed route without telling the group.

- Passengers: wear a seatbelt, respect the car and the group's rules (quiet mornings, A/C, no smoking).

- Keep money in the app. Do not ask for or accept payments outside YuGo.

- Do not share other members' personal details.

Reporting and blocking

You can report from the app: harassment or unsafe behaviour, unsafe driving, identity or vehicle mismatch, payment problems, and no-shows or route manipulation. You can attach photos as evidence and say what outcome you want. You can also block anyone so they cannot contact or be matched with you.

What happens next

We review reports and may warn, limit or remove members, and cooperate with authorities where the law requires. If you disagree with a no-show record, you can dispute it in the app. For help, see our contact page.
```
